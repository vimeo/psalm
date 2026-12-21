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
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Expression;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\AtomicMethodCallAnalysisResult;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\PartialApplicationVisitor;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Issue\InvalidAttribute;
use Psalm\Issue\ParseError;
use Psalm\Issue\UndefinedClass;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\HasAttributesInterface;
use Psalm\Type\Union;

use function array_diff_key;
use function array_key_first;
use function count;
use function implode;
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
        $has_delayed_target_validation = false;
        foreach (self::iterateAttributeNodes($attribute_groups) as $attribute) {
            if (strtolower(self::getFqAttributeName($source, $attribute)) === 'delayedtargetvalidation') {
                // PHP 8.5 defers the target check of every internal attribute (even #[\Attribute]) to runtime;
                // older versions still check it at compile time, even with a polyfilled DelayedTargetValidation.
                $has_delayed_target_validation = $codebase->analysis_php_version_id >= 8_05_00;
                break;
            }
        }

        self::reportPlaceholders($source, $attribute_groups, $suppressed_issues);

        foreach (self::iterateAttributeNodes($attribute_groups) as $attribute) {
            $fq_attribute_name = self::getFqAttributeName($source, $attribute);

            $attribute_name = (string) $attribute->name;
            $attribute_name_location = new CodeLocation($source, $attribute->name);

            // only the storage read resolves an alias: PHP checks repetition by the written name
            $attribute_class_storage = $codebase->classlikes->classExists($fq_attribute_name, null, $context)
                ? $codebase->classlike_storage_provider->get(
                    $codebase->classlikes->getUnAliasedName($fq_attribute_name),
                )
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
                    $suppressed_issues,
                    $storage instanceof ClassLikeStorage ? $storage : null,
                );
            }

            if (($attribute_class_flags & GlobalAttribute::IS_REPEATABLE) === 0) {
                // Not IS_REPEATABLE
                if (isset($appearing_non_repeatable_attributes[$fq_attribute_name])) {
                    IssueBuffer::maybeAdd(
                        new InvalidAttribute(
                            "Attribute {$attribute_name} is not repeatable",
                            $attribute_name_location,
                        ),
                        $suppressed_issues,
                    );
                }
                $appearing_non_repeatable_attributes[$fq_attribute_name] = true;
            }

            // PHP 8.5 accepts #[\Deprecated] on traits (but still not on classes, interfaces or enums)
            // through a special-case validator rather than via the attribute's declared targets.
            $is_deprecated_on_trait = $fq_attribute_name === 'Deprecated'
                && $storage instanceof ClassLikeStorage
                && $storage->is_trait
                && $codebase->analysis_php_version_id >= 8_05_00;

            if (($attribute_class_flags & $target) === 0
                && !$is_deprecated_on_trait
                && !($has_delayed_target_validation && $attribute_class_storage?->user_defined === false)
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidAttribute(
                        "Attribute {$attribute_name} cannot be used on a "
                            . self::TARGET_DESCRIPTIONS[$target],
                        $attribute_name_location,
                    ),
                    $suppressed_issues,
                );
            }

            // PHP 8.5 rejects #[\NoDiscard] at declaration time when there is no return value
            // to discard (a fatal error for void/never native return types). A polyfilled
            // attribute on an older version carries the same contract, so this is not gated.
            if ($fq_attribute_name === 'NoDiscard'
                && $storage instanceof FunctionLikeStorage
                && $storage->signature_return_type !== null
                && ($storage->signature_return_type->isVoid() || $storage->signature_return_type->isNever())
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidAttribute(
                        "Attribute {$attribute_name} cannot be used on a function or method with a "
                            . 'void or never return type',
                        $attribute_name_location,
                    ),
                    $suppressed_issues,
                );
            }
        }
    }

    /**
     * Reports the argument placeholders PHP rejects in attributes, on every target (including those with no other
     * attribute checks)
     *
     * @param array<array-key, AttributeGroup> $attribute_groups
     * @param array<array-key, string> $suppressed_issues
     */
    public static function reportPlaceholders(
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
        }
    }

    private static function getFqAttributeName(SourceAnalyzer $source, Attribute $attribute): string
    {
        return $attribute->name instanceof FullyQualified
            ? (string) $attribute->name
            : ClassLikeAnalyzer::getFQCLNFromNameObject($attribute->name, $source->getAliases());
    }

    /**
     * @param array<array-key, string> $suppressed_issues
     */
    private static function analyzeAttributeConstruction(
        SourceAnalyzer $source,
        Context $context,
        string $fq_attribute_name,
        Attribute $attribute,
        array $suppressed_issues,
        ?ClassLikeStorage $classlike_storage = null,
    ): void {
        $attribute_name_location = new CodeLocation($source, $attribute->name);

        if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
            $source,
            $fq_attribute_name,
            $attribute_name_location,
            $context,
            $suppressed_issues,
            new ClassLikeNameOptions(
                false,
                false,
                false,
                false,
                false,
                true,
            ),
        ) === false) {
            return;
        }

        if (strtolower($fq_attribute_name) === 'attribute' && $classlike_storage) {
            if ($classlike_storage->is_trait) {
                IssueBuffer::maybeAdd(
                    new InvalidAttribute(
                        'Traits cannot act as attribute classes',
                        $attribute_name_location,
                    ),
                    $suppressed_issues,
                );
            } elseif ($classlike_storage->is_interface) {
                IssueBuffer::maybeAdd(
                    new InvalidAttribute(
                        'Interfaces cannot act as attribute classes',
                        $attribute_name_location,
                    ),
                    $suppressed_issues,
                );
            } elseif ($classlike_storage->abstract) {
                IssueBuffer::maybeAdd(
                    new InvalidAttribute(
                        'Abstract classes cannot act as attribute classes',
                        $attribute_name_location,
                    ),
                    $suppressed_issues,
                );
            } elseif (isset($classlike_storage->methods['__construct'])
                && $classlike_storage->methods['__construct']->visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidAttribute(
                        'Classes with protected/private constructors cannot act as attribute classes',
                        $attribute_name_location,
                    ),
                    $suppressed_issues,
                );
            } elseif ($classlike_storage->is_enum) {
                IssueBuffer::maybeAdd(
                    new InvalidAttribute(
                        'Enums cannot act as attribute classes',
                        $attribute_name_location,
                    ),
                    $suppressed_issues,
                );
            }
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
        if (strtolower($fq_attribute_name) === "attribute") {
            // We override this here because we still want to analyze attributes
            // for PHP 7.4 when the Attribute class doesn't yet exist.
            return GlobalAttribute::TARGET_CLASS;
        }

        if ($attribute_class_storage === null) {
            return GlobalAttribute::TARGET_ALL; // Defaults to TARGET_ALL
        }

        foreach ($attribute_class_storage->attributes as $attribute_attribute) {
            if ($attribute_attribute->fq_class_name === 'Attribute') {
                if (!$attribute_attribute->args) {
                    return GlobalAttribute::TARGET_ALL; // Defaults to TARGET_ALL
                }

                $first_arg = $attribute_attribute->args[array_key_first($attribute_attribute->args)];

                $first_arg_type = $first_arg->type;

                if ($first_arg_type instanceof UnresolvedConstantComponent) {
                    $first_arg_type = new Union([
                        ConstantTypeResolver::resolve(
                            $source->getCodebase()->classlikes,
                            $first_arg_type,
                            $source instanceof StatementsAnalyzer ? $source : null,
                        ),
                    ]);
                }

                if (!$first_arg_type->isSingleIntLiteral()) {
                    return GlobalAttribute::TARGET_ALL; // Fall back to default if it's invalid
                }

                $flags = $first_arg_type->getSingleIntLiteral()->value;

                // the stub declares the targets of the latest PHP: #[\Override] reached class constants in 8.6
                // (RFC override_constants)
                if ($fq_attribute_name === 'Override'
                    && $attribute_class_storage->user_defined === false
                    && $source->getCodebase()->analysis_php_version_id < 8_06_00
                ) {
                    $flags &= ~GlobalAttribute::TARGET_CLASS_CONSTANT;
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
    public static function analyzeGetAttributes(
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

        $class_storage = $codebase->classlike_storage_provider->get(
            $codebase->classlikes->getUnAliasedName($class_string->value),
        );
        $arg_location = new CodeLocation($statements_analyzer, $arg);
        $class_attribute_target = self::getAttributeClassFlags(
            $statements_analyzer,
            $class_string->value,
            $class_string->value,
            $arg_location,
            $class_storage,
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
