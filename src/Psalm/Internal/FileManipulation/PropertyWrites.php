<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\StaticPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Type;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_intersect;
use function array_replace_recursive;
use function strtolower;

/**
 * The writes of properties that the types suggested for them leave out: a native type could make them fail
 *
 * @internal
 */
final class PropertyWrites
{
    /**
     * The lowercase names of the classes whose code writes, by the name of the property and the lowercase name of the
     * class of the object: a name that isn't known is ''
     *
     * @var array<array-key, array<string, array<string, true>>>
     */
    private static array $writes = [];

    /**
     * Records what $target may write, or gives the type of the value to the class if it is the one suggesting the type
     *
     * @param ?Union $value_type null when it may be any, as for a reference to $target
     * @param ?string $property_name what the name of $target may be, when it isn't a single one
     */
    public static function record(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Expr $target,
        ?Union $value_type = null,
        ?string $property_name = null,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!$codebase->alter_code
            || (!$target instanceof PropertyFetch && !$target instanceof StaticPropertyFetch)
        ) {
            return;
        }

        $property_name ??= InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $target) ?? '';
        $object = $target instanceof PropertyFetch ? $target->var : $target->class;
        $object_type = $statements_analyzer->node_data->getType($object)
            // the target of a reference assignment isn't analysed
            ?? $context->vars_in_scope[$object instanceof Expr
                ? ExpressionIdentifier::getExtendedVarId($object, null) ?? ''
                : '']
            ?? Type::getMixed();
        $class_analyzer = $statements_analyzer->getClassLikeAnalyzer();

        foreach (StaticPropertyFetchAnalyzer::getReceiverTypes($object_type) as $type) {
            if ($type instanceof TNull || $type instanceof TFalse) {
                continue;
            }

            $class_names = StaticPropertyFetchAnalyzer::getClassNames($codebase, $type, null) ?? [''];

            foreach ($type instanceof TNamedObject ? $type->extra_types : [] as $extra_type) {
                if ($extra_type instanceof TNamedObject) {
                    $class_names[] = $extra_type->value;
                }
            }

            // an object is of all the classes, the name of a class is one of them
            if ($type instanceof TNamedObject) {
                $class_names = array_intersect($class_names, [$context->self]) ?: $class_names;
            }

            foreach ($class_names as $class_name) {
                if ($value_type !== null
                    && $class_analyzer instanceof ClassAnalyzer
                    && !$class_analyzer->analyzes_properties
                    && $class_analyzer->getFQCLN() === ($codebase->classlikes->getStorageFor($class_name)
                        ->declaring_property_ids[$property_name] ?? null)
                ) {
                    $class_analyzer->inferred_property_types[$property_name] = Type::combineUnionTypes(
                        $value_type,
                        $class_analyzer->inferred_property_types[$property_name] ?? null,
                    );
                } elseif (!$context->collect_initializations) {
                    // the code of a parent analysed as that of the child is left out: its own analysis records it
                    self::$writes[$property_name][$codebase->classlikes->getUnAliasedNameLc($class_name)]
                        [strtolower($context->self ?? '')] = true;
                }
            }
        }
    }

    /**
     * Whether one of the writes may be of the property $property_name that the class declares
     */
    public static function mayBeOf(
        Codebase $codebase,
        string $class_name,
        string $property_name,
        bool $is_private,
    ): bool {
        $class_name_lc = strtolower($class_name);
        $classes = null;

        foreach ([$property_name, ''] as $written_name) {
            foreach (self::$writes[$written_name] ?? [] as $object_class => $writers) {
                $is_written_in_class = isset($writers[$class_name_lc]);

                if ($is_private && !$is_written_in_class) {
                    continue;
                }

                if ($object_class === $class_name_lc
                    // any name for an object of any class would stand for every property there is
                    || ($object_class === '' && ($is_written_in_class || $written_name !== ''))
                ) {
                    return true;
                }

                $classes ??= [
                    $codebase->classlikes->getStorageFor($class_name),
                    ...$codebase->classlikes->getDescendants($class_name),
                ];

                // an object that has the property may also be of the class of the written one
                foreach ($classes as $storage) {
                    if (strtolower($storage->name ?? '') === $object_class
                        || isset($storage->parent_classes[$object_class])
                        || isset($storage->class_implements[$object_class])
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<array-key, array<string, array<string, true>>> $writes those of a worker
     * @psalm-capabilities read-globals|write-globals
     */
    public static function add(array $writes): void
    {
        self::$writes = array_replace_recursive(self::$writes, $writes);
    }

    /**
     * @return array<array-key, array<string, array<string, true>>>
     * @psalm-capabilities read-globals
     */
    public static function getAll(): array
    {
        return self::$writes;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$writes = [];
    }
}
