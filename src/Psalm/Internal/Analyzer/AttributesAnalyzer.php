<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Attribute as GlobalAttribute;
use Generator;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\VariadicPlaceholder;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Codebase\ConstantTypeResolver;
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
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_key_first;
use function array_shift;
use function assert;
use function count;
use function implode;
use function strtolower;

/**
 * @internal
 */
final class AttributesAnalyzer
{
    private const TARGETS_ATTRIBUTE = 'psalmGetAttributesTargets';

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
        $statements_analyzer->addSuppressedIssues($suppressed_issues);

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
     * Analyze Reflection getAttributes method calls.

     * @param list<Arg> $args
     */
    public static function analyzeGetAttributes(
        StatementsAnalyzer $statements_analyzer,
        string $method_id,
        array $args,
    ): void {
        if (count($args) !== 1) {
            // We skip this analysis if $flags is specified on getAttributes, since the only option
            // is ReflectionAttribute::IS_INSTANCEOF, which causes getAttributes to return children.
            // When returning children we don't want to limit this since a child could add a target.
            return;
        }

        $target = self::getTargetOfGetAttributes($method_id);

        if ($target === null) {
            return;
        }

        $arg = $args[0];
        // a receiver of several types has the attributes of each of them: the attribute only has to fit one
        $marked_targets = (int) $arg->getAttribute(self::TARGETS_ATTRIBUTE);
        $target = $marked_targets !== 0 ? $marked_targets : $target;
        if ($arg->name !== null) {
            for (; !empty($args) && ($arg->name->name ?? null) !== "name"; $arg = array_shift($args));
            if ($arg->name->name ?? null !== "name") {
                // No named argument for "name" parameter
                return;
            }
        }

        $arg_type = $statements_analyzer->getNodeTypeProvider()->getType($arg->value);
        if ($arg_type === null || !$arg_type->isSingleAtomic() || !$arg_type->hasLiteralString()) {
            return;
        }

        $class_string = $arg_type->getSingleAtomic();
        assert($class_string instanceof TLiteralString);

        $codebase = $statements_analyzer->getCodebase();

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
                if (($target & $bit) === $bit && $bit !== 40) {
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

    /**
     * Gives the arguments of a `getAttributes()` call on a union of reflectors the targets of all of its members, for
     * analyzeGetAttributes(), which runs once per member. A member that is not a known reflector may accept any
     * attribute, so the call is then not reported.
     *
     * @param array<array-key, Arg|ArgPlaceholder|VariadicPlaceholder> $args
     * @param array<array-key, Atomic> $receiver_types
     */
    public static function markGetAttributesTargets(array $args, array $receiver_types): void
    {
        $targets = 0;
        $members = 0;

        self::collectGetAttributesTargets($receiver_types, $targets, $members);

        if ($members < 2) {
            return;
        }

        foreach ($args as $arg) {
            if ($arg instanceof Arg) {
                $arg->setAttribute(self::TARGETS_ATTRIBUTE, $targets);
            }
        }
    }

    /**
     * @param array<array-key, Atomic> $types
     * @psalm-capabilities write-refs
     */
    private static function collectGetAttributesTargets(array $types, int &$targets, int &$members): void
    {
        foreach ($types as $type) {
            if ($type instanceof TNull) {
                continue;
            }

            if ($type instanceof TTemplateParam) {
                self::collectGetAttributesTargets($type->as->getAtomicTypes(), $targets, $members);

                continue;
            }

            $members++;

            $target = $type instanceof TNamedObject
                ? self::getTargetOfGetAttributes($type->value . '::getattributes')
                : null;

            $targets |= $target ?? GlobalAttribute::TARGET_ALL;
        }
    }
}
