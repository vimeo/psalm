<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Attribute as GlobalAttribute;
use Generator;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Expression;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\AtomicMethodCallAnalysisResult;
use Psalm\Internal\Analyzer\Statements\Expression\SyntaxVersionAnalyzer;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\PartialApplicationVisitor;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Issue\InvalidAttribute;
use Psalm\Issue\ParseError;
use Psalm\Issue\UndefinedClass;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\HasAttributesInterface;
use Psalm\Storage\MethodStorage;

use function array_diff_key;
use function count;
use function implode;
use function in_array;
use function strtolower;

/**
 * @internal
 */
final class AttributesAnalyzer
{
    private const TARGET_DESCRIPTIONS = [
        1 => 'class',
        2 => 'function',
        4 => 'method',
        8 => 'property',
        16 => 'class constant',
        32 => 'function/method parameter',
        40 => 'promoted property',
    ];

    /** The magic methods whose return value PHP ignores, or that can't have one */
    private const METHODS_WITHOUT_NO_DISCARD = [
        '__construct',
        '__destruct',
        '__clone',
        '__set',
        '__unset',
        '__unserialize',
        '__wakeup',
    ];

    /**
     * @param array<array-key, AttributeGroup> $attribute_groups
     * @param key-of<self::TARGET_DESCRIPTIONS> $target
     * @param array<array-key, string> $suppressed_issues
     */
    public static function analyze(
        SourceAnalyzer $source,
        Context $context,
        HasAttributesInterface $storage,
        array $attribute_groups,
        int $target,
        array $suppressed_issues,
    ): void {
        if ($attribute_groups === []) {
            return;
        }

        $codebase = $source->getCodebase();
        $appearing_non_repeatable_attributes = [];
        $has_delayed_target_validation = self::hasDelayedTargetValidation($source, $attribute_groups);

        self::reportArgumentErrors($source, $attribute_groups, $suppressed_issues);

        foreach (self::iterateAttributeNodes($attribute_groups) as $attribute) {
            $fq_attribute_name = ClassLikeAnalyzer::getFQCLNFromNameObject($attribute->name, $source->getAliases());
            $lc_attribute_name = strtolower($fq_attribute_name);
            $attribute_name = (string) $attribute->name;
            $attribute_name_location = new CodeLocation($source, $attribute->name);

            // only the storage read resolves an alias: PHP checks repetition by the written name
            $attribute_class_storage = $codebase->classlikes->classExists($fq_attribute_name, null, $context)
                ? $codebase->classlikes->getStorageFor($fq_attribute_name)
                : null;

            $attribute_class_flags = self::getAttributeClassFlags(
                $source,
                $attribute_name,
                $fq_attribute_name,
                $attribute_name_location,
                $attribute_class_storage,
                $suppressed_issues,
            );

            // the placeholders are gone from the arguments, which PHP never passes
            if ($attribute->getAttribute(PartialApplicationVisitor::PLACEHOLDER_IN_ATTRIBUTE) !== true) {
                self::analyzeAttributeConstruction(
                    $source,
                    $context,
                    $fq_attribute_name,
                    $attribute,
                    $attribute_name_location,
                    $suppressed_issues,
                );
            }

            if (($attribute_class_flags & GlobalAttribute::IS_REPEATABLE) === 0) {
                // Not IS_REPEATABLE
                if (isset($appearing_non_repeatable_attributes[$lc_attribute_name])) {
                    IssueBuffer::maybeAdd(
                        new InvalidAttribute(
                            "Attribute {$attribute_name} is not repeatable",
                            $attribute_name_location,
                        ),
                        $suppressed_issues,
                    );
                }
                $appearing_non_repeatable_attributes[$lc_attribute_name] = true;
            }

            // PHP 8.5 accepts #[\Deprecated] on traits (but still not on classes, interfaces or enums)
            // through a special-case validator rather than via the attribute's declared targets.
            $is_deprecated_on_trait = $lc_attribute_name === 'deprecated'
                && $storage instanceof ClassLikeStorage
                && ($storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
                && $codebase->analysis_php_version_id >= 8_05_00;

            if (($attribute_class_flags & $target) === 0
                && !$is_deprecated_on_trait
                && !($has_delayed_target_validation && (($attribute_class_storage?->flags ?? ClassLikeStorage::USER_DEFINED) & ClassLikeStorage::USER_DEFINED) === 0)
            ) {
                $rejection = "Attribute {$attribute_name} cannot be used on a " . self::TARGET_DESCRIPTIONS[$target];
            } elseif ($attribute_class_storage !== null) {
                $rejection = self::getRejection(
                    $lc_attribute_name,
                    $attribute_name,
                    $storage,
                    $target,
                    $codebase->analysis_php_version_id,
                    $has_delayed_target_validation,
                );
            } else {
                $rejection = null;
            }

            if ($rejection !== null) {
                IssueBuffer::maybeAdd(
                    new InvalidAttribute($rejection, $attribute_name_location),
                    $suppressed_issues,
                );
            }
        }
    }

    /**
     * Reports the argument placeholders PHP rejects in attributes, and `new` in the versions that reject it, on every
     * target (including those with no other attribute checks)
     *
     * @param array<array-key, AttributeGroup> $attribute_groups
     * @param array<array-key, string> $suppressed_issues
     */
    public static function reportArgumentErrors(
        SourceAnalyzer $source,
        array $attribute_groups,
        array $suppressed_issues,
    ): void {
        foreach (self::iterateAttributeNodes($attribute_groups) as $attribute) {
            if ($attribute->getAttribute(PartialApplicationVisitor::PLACEHOLDER_IN_ATTRIBUTE) === true) {
                IssueBuffer::maybeAdd(
                    new ParseError(
                        'Cannot create Closure as attribute argument',
                        new CodeLocation($source, $attribute),
                    ),
                    $suppressed_issues,
                );
            }

            // PHP 7 reads an attribute as a comment
            if ($source->getCodebase()->analysis_php_version_id >= 8_00_00) {
                SyntaxVersionAnalyzer::analyzeInitializer($source, $attribute->args, $suppressed_issues);
            }
        }
    }

    /**
     * PHP 8.5 defers the target check of every internal attribute (even #[\Attribute]) to runtime; older versions
     * still check it at compile time, even with a polyfilled DelayedTargetValidation.
     *
     * @param array<array-key, AttributeGroup> $attribute_groups
     */
    private static function hasDelayedTargetValidation(SourceAnalyzer $source, array $attribute_groups): bool
    {
        if (StatementsProvider::getPhpVersionIdOfFile($source->getCodebase(), $source->getFilePath()) < 8_05_00) {
            return false;
        }

        foreach (self::iterateAttributeNodes($attribute_groups) as $attribute) {
            $fq_attribute_name = ClassLikeAnalyzer::getFQCLNFromNameObject($attribute->name, $source->getAliases());

            if (strtolower($fq_attribute_name) === 'delayedtargetvalidation') {
                return true;
            }
        }

        return false;
    }

    /**
     * Why PHP rejects one of its own attributes on an element of a target the attribute accepts, null if it doesn't
     *
     * @psalm-mutation-free
     */
    private static function getRejection(
        string $lc_attribute_name,
        string $attribute_name,
        HasAttributesInterface $storage,
        int $target,
        int $analysis_php_version_id,
        bool $has_delayed_target_validation,
    ): ?string {
        if ($storage instanceof ClassLikeStorage) {
            if ($lc_attribute_name === 'attribute') {
                $constructor = $storage->methods['__construct'] ?? null;
                $kind = match (true) {
                    ($storage->flags & ClassLikeStorage::IS_TRAIT) !== 0 => 'Traits',
                    ($storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0 => 'Interfaces',
                    ($storage->flags & ClassLikeStorage::ABSTRACT) !== 0 => 'Abstract classes',
                    $constructor !== null && $constructor->visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
                        => 'Classes with protected/private constructors',
                    ($storage->flags & ClassLikeStorage::IS_ENUM) !== 0 => 'Enums',
                    default => null,
                };

                return $kind === null ? null : "$kind cannot act as attribute classes";
            }

            // below PHP 8.2, a polyfilled attribute is not checked
            if ($lc_attribute_name === 'allowdynamicproperties'
                && $analysis_php_version_id >= 8_02_00
                && !$has_delayed_target_validation
            ) {
                $kind = match (true) {
                    ($storage->flags & ClassLikeStorage::IS_TRAIT) !== 0 => 'a trait',
                    ($storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0 => 'an interface',
                    ($storage->flags & ClassLikeStorage::IS_ENUM) !== 0 => 'an enum',
                    default => null,
                };

                return $kind === null ? null : "Attribute {$attribute_name} cannot be used on $kind";
            }

            return null;
        }

        // A polyfilled #[\NoDiscard] on an older version carries the same contract, so this is not gated.
        if ($lc_attribute_name !== 'nodiscard' || !$storage instanceof FunctionLikeStorage) {
            return null;
        }

        $return_type = $storage->signature_return_type;

        $element = match (true) {
            $storage instanceof MethodStorage
                && in_array(strtolower($storage->cased_name ?? ''), self::METHODS_WITHOUT_NO_DISCARD, true)
                => "the magic method {$storage->cased_name}()",
            $return_type !== null && ($return_type->isVoid() || $return_type->isNever())
                => 'a function or method with a void or never return type',
            // the storage of a property hook is not that of a method
            $target === GlobalAttribute::TARGET_METHOD
                && !$storage instanceof MethodStorage
                && !$has_delayed_target_validation
                => 'a property hook',
            default => null,
        };

        return $element === null ? null : "Attribute {$attribute_name} cannot be used on $element";
    }

    /**
     * @param array<array-key, string> $suppressed_issues
     */
    private static function analyzeAttributeConstruction(
        SourceAnalyzer $source,
        Context $context,
        string $fq_attribute_name,
        Attribute $attribute,
        CodeLocation $attribute_name_location,
        array $suppressed_issues,
    ): void {
        if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
            $source,
            $fq_attribute_name,
            $attribute_name_location,
            $context,
            $suppressed_issues,
            new ClassLikeNameOptions(allow_interface: false, allow_enum: false, from_attribute: true),
        ) === false) {
            return;
        }

        $statements_analyzer = new StatementsAnalyzer(
            $source,
            new NodeDataProvider(),
            false,
        );
        // keep the char-offset keys so --find-unused-psalm-suppress can mark
        // these suppressions as used (array_values would turn them into a list,
        // which addSuppressedIssues re-keys by issue name, defeating the check)
        $added_suppressions = array_diff_key($suppressed_issues, $statements_analyzer->getSuppressedIssues());
        $statements_analyzer->addSuppressedIssues($added_suppressions);

        $had_returned = $context->has_returned;
        $context->has_returned = false;
        $was_inside_attribute = $context->inside_attribute;
        $context->inside_attribute = true;

        IssueBuffer::startRecording();
        $statements_analyzer->analyze(
            [new Expression(new New_($attribute->name, $attribute->args, $attribute->getAttributes()))],
            // Use a new Context for the Attribute attribute so that it can't access `self`
            strtolower($fq_attribute_name) === "attribute" ? new Context() : $context,
        );
        $statements_analyzer->removeSuppressedIssues($added_suppressions);
        $context->has_returned = $had_returned;
        $context->inside_attribute = $was_inside_attribute;

        $issues = IssueBuffer::clearRecordingLevel();
        IssueBuffer::stopRecording();
        foreach ($issues as $issue) {
            if ($issue instanceof UndefinedClass && $issue->fq_classlike_name === $fq_attribute_name) {
                // Remove UndefinedClass for the attribute, since we already added UndefinedAttribute
                continue;
            }
            IssueBuffer::bubbleUp($issue);
        }
    }

    /**
     * @param array<array-key, string> $suppressed_issues
     */
    private static function getAttributeClassFlags(
        SourceAnalyzer $source,
        string $attribute_name,
        string $fq_attribute_name,
        CodeLocation $attribute_name_location,
        ?ClassLikeStorage $attribute_class_storage,
        array $suppressed_issues,
    ): int {
        $lc_attribute_name = strtolower($fq_attribute_name);

        if ($lc_attribute_name === 'attribute') {
            // We override this here because we still want to analyze attributes
            // for PHP 7.4 when the Attribute class doesn't yet exist.
            return GlobalAttribute::TARGET_CLASS;
        }

        if ($attribute_class_storage === null) {
            return GlobalAttribute::TARGET_ALL; // Defaults to TARGET_ALL
        }

        foreach ($attribute_class_storage->attributes as $attribute_attribute) {
            if (strtolower($attribute_attribute->fq_class_name) === 'attribute') {
                if (!$attribute_attribute->args) {
                    return GlobalAttribute::TARGET_ALL; // Defaults to TARGET_ALL
                }

                $first_arg_type = $attribute_attribute->args[0]->type;

                if ($first_arg_type instanceof UnresolvedConstantComponent) {
                    $first_arg_type = ConstantTypeResolver::resolveUnion(
                        $source->getCodebase()->classlikes,
                        $first_arg_type,
                        $source instanceof StatementsAnalyzer ? $source : null,
                    );
                }

                if (!$first_arg_type->isSingleIntLiteral()) {
                    return GlobalAttribute::TARGET_ALL; // Fall back to default if it's invalid
                }

                $flags = $first_arg_type->getSingleIntLiteral()->value;

                // The stub declares the targets of the latest PHP version.
                if ($lc_attribute_name === 'override' && ($attribute_class_storage->flags & ClassLikeStorage::USER_DEFINED) === 0) {
                    $php_version = StatementsProvider::getPhpVersionIdOfFile(
                        $source->getCodebase(),
                        $source->getFilePath(),
                    );
                    if ($php_version < 8_06_00) {
                        $flags &= ~GlobalAttribute::TARGET_CLASS_CONSTANT;
                    }
                    if ($php_version < 8_05_00) {
                        $flags &= ~GlobalAttribute::TARGET_PROPERTY;
                    }
                }

                return $flags;
            }
        }

        IssueBuffer::maybeAdd(
            new InvalidAttribute(
                "The class {$attribute_name} doesn't have the Attribute attribute",
                $attribute_name_location,
            ),
            $suppressed_issues,
        );

        return GlobalAttribute::TARGET_ALL; // Fall back to default if it's invalid
    }

    /**
     * @param iterable[_]<AttributeGroup> $attribute_groups
     * @return Generator<int, Attribute>
     * @psalm-capabilities read-props
     */
    private static function iterateAttributeNodes(iterable $attribute_groups): Generator
    {
        foreach ($attribute_groups as $attribute_group) {
            foreach ($attribute_group->attrs as $attribute) {
                yield $attribute;
            }
        }
    }

    /**
     * Analyzes a `getAttributes()` call once, for all the methods it can run (`$r->$name()` can run several): the
     * attribute only has to fit the targets of one of them. A method that is not a known reflector's may accept any
     * attribute.
     */
    public static function analyzeGetAttributesCall(
        StatementsAnalyzer $statements_analyzer,
        AtomicMethodCallAnalysisResult $result,
        MethodCall $stmt,
    ): void {
        if (!$result->existent_method_ids
            || $result->has_mixed_method_call
            || ($stmt->name instanceof Identifier && $stmt->name->toLowerString() !== 'getattributes')
            || $stmt->isPartialFunctionApplication()
        ) {
            return;
        }

        $codebase = $statements_analyzer->getCodebase();
        $target = 0;

        foreach ($result->existent_method_ids as $existent_method_id => $_) {
            $method_id = MethodIdentifier::wrap($existent_method_id);

            // the other methods get no attribute name
            if ($method_id->method_name !== 'getattributes') {
                continue;
            }

            $method_target = self::getTargetOfGetAttributesMethod($codebase, $method_id);

            if ($method_target === null) {
                return;
            }

            $target |= $method_target;
        }

        if ($target !== 0) {
            self::analyzeGetAttributes($statements_analyzer, $target, $stmt->getArgs());
        }
    }

    /**
     * Analyzes a `getAttributes()` call made statically, such as `parent::getAttributes()` in a reflector's subclass
     */
    public static function analyzeStaticGetAttributesCall(
        StatementsAnalyzer $statements_analyzer,
        MethodIdentifier $method_id,
        StaticCall $stmt,
    ): void {
        if ($method_id->method_name !== 'getattributes' || $stmt->isPartialFunctionApplication()) {
            return;
        }

        $target = self::getTargetOfGetAttributesMethod($statements_analyzer->getCodebase(), $method_id);

        if ($target !== null) {
            self::analyzeGetAttributes($statements_analyzer, $target, $stmt->getArgs());
        }
    }

    /**
     * The targets of the attributes `getAttributes()` of $method_id returns, null if it is not a known reflector's
     *
     * @psalm-capabilities read-props
     */
    private static function getTargetOfGetAttributesMethod(Codebase $codebase, MethodIdentifier $method_id): ?int
    {
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;
        $method_target = self::getTargetOfGetAttributes((string) $declaring_method_id);

        // ReflectionFunction and ReflectionMethod inherit the method from ReflectionFunctionAbstract
        if ($method_target === null && $declaring_method_id->fq_class_name === 'ReflectionFunctionAbstract') {
            foreach (['ReflectionFunction', 'ReflectionMethod'] as $reflector) {
                if ($method_id->fq_class_name === $reflector
                    || $codebase->classExtends($method_id->fq_class_name, $reflector)
                ) {
                    return self::getTargetOfGetAttributes($reflector . '::getattributes');
                }
            }
        }

        return $method_target;
    }

    /**
     * Analyze Reflection getAttributes method calls.
     *
     * @param int $target the targets the attribute may have
     * @param list<Arg> $args
     */
    private static function analyzeGetAttributes(
        StatementsAnalyzer $statements_analyzer,
        int $target,
        array $args,
    ): void {
        if (count($args) !== 1) {
            // We skip this analysis if $flags is specified on getAttributes, since the only option
            // is ReflectionAttribute::IS_INSTANCEOF, which causes getAttributes to return children.
            // When returning children we don't want to limit this since a child could add a target.
            return;
        }

        $arg = $args[0];
        if ($arg->name !== null && $arg->name->name !== 'name') {
            // a lone named argument for another parameter, such as flags:
            return;
        }

        $arg_type = $statements_analyzer->getNodeTypeProvider()->getType($arg->value);
        if ($arg_type === null || !$arg_type->isSingleStringLiteral()) {
            return;
        }

        $class_string = $arg_type->getSingleStringLiteral();

        $codebase = $statements_analyzer->codebase;

        if (!$codebase->classExists($class_string->value)) {
            return;
        }

        $arg_location = new CodeLocation($statements_analyzer, $arg);
        $class_attribute_target = self::getAttributeClassFlags(
            $statements_analyzer,
            $class_string->value,
            $class_string->value,
            $arg_location,
            $codebase->classlikes->getStorageFor($class_string->value),
            $statements_analyzer->getSuppressedIssues(),
        );

        if (($class_attribute_target & $target) === 0) {
            $descriptions = [];

            foreach (self::TARGET_DESCRIPTIONS as $bit => $description) {
                if (($target & $bit) === $bit && ($bit & ($bit - 1)) === 0) {
                    $descriptions[] = $description;
                }
            }

            IssueBuffer::maybeAdd(
                new InvalidAttribute(
                    "Attribute {$class_string->value} cannot be used on a " . implode(' or ', $descriptions),
                    $arg_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * What `ReflectionFunction::getAttributes()` returns for a closure of a method is the attributes of the method
     *
     * @psalm-pure
     */
    private static function getTargetOfGetAttributes(string $method_id): ?int
    {
        return match ($method_id) {
            'ReflectionClass::getattributes' => GlobalAttribute::TARGET_CLASS,
            'ReflectionFunction::getattributes' => GlobalAttribute::TARGET_FUNCTION | GlobalAttribute::TARGET_METHOD,
            'ReflectionMethod::getattributes' => GlobalAttribute::TARGET_METHOD,
            'ReflectionProperty::getattributes' => GlobalAttribute::TARGET_PROPERTY,
            'ReflectionClassConstant::getattributes' => GlobalAttribute::TARGET_CLASS_CONSTANT,
            'ReflectionParameter::getattributes' => GlobalAttribute::TARGET_PARAMETER,
            default => null,
        };
    }
}
