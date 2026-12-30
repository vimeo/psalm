<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_filter;
use function array_slice;
use function count;
use function is_string;

/**
 * What a row gives under a column: a null type if it never has it, and whether its type names the column
 *
 * @psalm-type Column = array{type: ?Union, may_be_missing: bool, is_listed: bool}
 * @internal
 */
final class ArrayColumnReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_column'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        // an unpacked argument may give the rows or the value column; one in the place of the index is an unknown one
        if (array_any(array_slice($call_args, 0, 2), static fn(Arg $arg): bool => $arg->unpack)) {
            return null;
        }
        if (!$statements_source instanceof StatementsAnalyzer
            || count($call_args) < 2
        ) {
            return Type::getMixed();
        }
        $context = $event->getContext();
        $code_location = $event->getCodeLocation();
        $codebase = $statements_source->getCodebase();

        $array_type = $statements_source->node_data->getType($call_args[0]->value);
        $value_column = $statements_source->node_data->getType($call_args[1]->value) ?? Type::getMixed();
        // without an index column, or with a null one, the values are appended
        $index_column = isset($call_args[2])
            ? $statements_source->node_data->getType($call_args[2]->value) ?? Type::getMixed()
            : Type::getNull();

        $array = $array_type
            ? ArrayType::getOnlyArray(ArrayAnalyzer::getUnpackedType($codebase, $array_type))
            : null;

        // an empty array has no rows to take a column from
        if ($array instanceof TArray && $array->isEmptyArray()) {
            return Type::getEmptyArray();
        }

        $row_type = $array ? ArrayType::infer($array)?->value : null;

        if ($row_type) {
            // the columns of rows that are objects are read as their properties
            self::addColumnPropertyReferences(
                $statements_source,
                $context,
                $code_location,
                $row_type,
                [...self::getColumnNames($value_column), ...self::getColumnNames($index_column)],
            );
        }

        if ($array instanceof TKeyedArray && $array->fallback_params === null) {
            $shape = self::getShapeOfColumn(
                $statements_source,
                $context,
                $code_location,
                $array->properties,
                $value_column,
                $index_column,
            );

            if ($shape) {
                return $shape;
            }
        }

        $columns = $row_type
            ? self::readRow($statements_source, $context, $code_location, $row_type, $value_column, $index_column)
            : null;

        $value_type = $columns['value']['type'] ?? Type::getMixed();
        $is_non_empty = $array && $columns && ArrayType::isNonEmpty($array) && !$columns['value']['may_be_missing'];

        if ($index_column->isNull()) {
            return $is_non_empty ? Type::getNonEmptyList($value_type) : Type::getList($value_type);
        }

        $key_type = $columns
            ? self::getKeyType($statements_source, $code_location, $columns['value'], $columns['index'])
            : Type::getArrayKey();

        if ($key_type->isNever()) {
            return Type::getNever();
        }

        return new Union([
            $is_non_empty ? new TNonEmptyArray([$key_type, $value_type]) : new TArray([$key_type, $value_type]),
        ]);
    }

    /**
     * The shape of the result for a shape of rows, or null if the keys it would have aren't known
     *
     * @param non-empty-array<int|string, Union> $rows
     */
    private static function getShapeOfColumn(
        StatementsAnalyzer $statements_source,
        Context $context,
        CodeLocation $code_location,
        array $rows,
        Union $value_column,
        Union $index_column,
    ): ?Union {
        $properties = [];
        $class_strings = [];
        $is_list = true;
        $had_possibly_undefined = false;

        // This incorrectly assumes that the array is sorted, may be problematic
        // Will be fixed when order is enforced
        foreach ($rows as $row_type) {
            ['value' => $value, 'index' => $index] = self::readRow(
                $statements_source,
                $context,
                $code_location,
                $row_type,
                $value_column,
                $index_column,
            );

            if ($value['type'] === null) {
                continue;
            }

            if (!$value['is_listed']) {
                return null;
            }

            if ($index_column->isNull()) {
                // after a skipped row, the following values may move to a lower offset
                if ($had_possibly_undefined) {
                    return null;
                }

                $key = count($properties);
            } else {
                // a row without the index column is appended under the next int key
                if ($index['type'] === null || $index['may_be_missing']) {
                    return null;
                }

                $keys = self::getColumnNames($index['type']);

                if (count($keys) !== 1) {
                    return null;
                }

                $key = $keys[0];

                if ($index['type']->getSingleAtomic() instanceof TLiteralClassString) {
                    $class_strings[(string) $key] = true;
                }

                $is_list = $is_list && !$had_possibly_undefined && $key === count($properties);
            }

            $value_type = $value['type'];
            // array_column() skips a missing row, and a row without the value column
            $possibly_undefined = ($row_type->flags & Union::POSSIBLY_UNDEFINED) !== 0 || $value['may_be_missing'];
            $had_possibly_undefined = $had_possibly_undefined || $possibly_undefined;

            if ($possibly_undefined && isset($properties[$key])) {
                // an earlier row's value stays under this key when this row is skipped
                $value_type = Type::combineUnionTypes($properties[$key], $value_type);
                $possibly_undefined = ($properties[$key]->flags & Union::POSSIBLY_UNDEFINED) !== 0;
            }

            $properties[$key] = $value_type->setPossiblyUndefined($possibly_undefined);
        }

        return $properties !== []
            ? new Union([TKeyedArray::make($properties, $class_strings ?: null, null, $is_list)])
            : Type::getEmptyArray();
    }

    /**
     * What array_column() reads of a row that may be of several types. The index column is that of the rows that have
     * the value column, if any, as array_column() skips the others.
     *
     * @return array{value: Column, index: Column}
     */
    private static function readRow(
        StatementsAnalyzer $statements_source,
        Context $context,
        CodeLocation $code_location,
        Union $row_type,
        Union $value_column,
        Union $index_column,
    ): array {
        $whole_row = $value_column->isNull();
        $values = [];
        $indexes = [];
        $indexes_of_skipped_rows = [];
        $rows = ArrayAnalyzer::getUnpackedType($statements_source->getCodebase(), $row_type)->getAtomicTypes();

        foreach ($rows as $row) {
            $row_shape = self::getRowShape($row, $statements_source, $context, $code_location);
            $value = $whole_row
                ? ['type' => $row_type->setPossiblyUndefined(false), 'may_be_missing' => false, 'is_listed' => true]
                : self::readColumn($row_shape, $value_column);
            $index = self::readColumn($row_shape, $index_column);
            $values[] = $value;

            if ($value['type'] !== null) {
                $indexes[] = $index;
            } else {
                $indexes_of_skipped_rows[] = $index;
            }
        }

        return [
            'value' => $whole_row ? $values[0] : self::combineColumns($values),
            'index' => self::combineColumns($indexes ?: $indexes_of_skipped_rows),
        ];
    }

    /**
     * @param TArray|TKeyedArray|null $row_shape null if nothing is known of the row
     * @return Column
     * @psalm-capabilities read-props|write-this-props
     */
    private static function readColumn(?Atomic $row_shape, Union $column): array
    {
        // a null column takes the whole row, even one without columns
        if ($row_shape === null || !self::isNeverNull($column)) {
            return ['type' => Type::getMixed(), 'may_be_missing' => true, 'is_listed' => false];
        }

        if ($row_shape instanceof TArray) {
            return $row_shape->isEmptyArray()
                ? ['type' => null, 'may_be_missing' => true, 'is_listed' => true]
                : ['type' => $row_shape->type_params[1], 'may_be_missing' => true, 'is_listed' => false];
        }

        $names = self::getColumnNames($column);

        if ($names === []) {
            return [
                'type' => $row_shape->getValueTypeOfUnknownKey()->setPossiblyUndefined(false),
                'may_be_missing' => true,
                'is_listed' => false,
            ];
        }

        $columns = [];

        foreach ($names as $name) {
            $type = $row_shape->properties[$name] ?? null;
            $is_listed = $type !== null || $row_shape->fallback_params === null;

            $columns[] = [
                // a column the shape doesn't list is one of the other items of an unsealed shape
                'type' => $is_listed ? $type?->setPossiblyUndefined(false) : $row_shape->fallback_params[1] ?? null,
                'may_be_missing' => (($type->flags ?? Union::POSSIBLY_UNDEFINED) & Union::POSSIBLY_UNDEFINED) !== 0,
                'is_listed' => $is_listed,
            ];
        }

        return self::combineColumns($columns);
    }

    /**
     * @param list<Column> $columns
     * @return Column
     * @psalm-capabilities read-props|write-this-props
     */
    private static function combineColumns(array $columns): array
    {
        $type = null;

        foreach ($columns as $column) {
            if ($column['type'] !== null) {
                $type = Type::combineUnionTypes($type, $column['type'], allow_mixed_union: false);
            }
        }

        return [
            'type' => $type,
            'may_be_missing' => array_any($columns, static fn(array $column): bool => $column['may_be_missing']),
            'is_listed' => array_all($columns, static fn(array $column): bool => $column['is_listed']),
        ];
    }

    /**
     * The names a column may have, or none if they aren't all known
     *
     * @return list<int|string>
     * @psalm-pure
     */
    private static function getColumnNames(Union $column): array
    {
        $names = [];

        foreach ($column->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralInt && !$atomic instanceof TLiteralString) {
                return [];
            }

            $names[] = $atomic->value;
        }

        return $names;
    }

    /**
     * The type of the keys made of an index column, after reporting what can't be a key: never if no row has a
     * valid one
     *
     * @param Column $value
     * @param Column $index
     */
    private static function getKeyType(
        StatementsAnalyzer $statements_source,
        CodeLocation $code_location,
        array $value,
        array $index,
    ): Union {
        $index_type = $index['type'];

        if ($index_type === null || !$index['is_listed']) {
            return Type::getArrayKey();
        }

        $codebase = $statements_source->getCodebase();
        $key_types = [];
        $has_invalid_type = false;

        foreach ($index_type->getAtomicTypes() as $atomic_type) {
            $cast_types = self::castToArrayKeys($codebase, $atomic_type);
            $has_invalid_type = $has_invalid_type || $cast_types === [];
            $key_types = [...$key_types, ...$cast_types];
        }

        // the index of a row without the value column is not read
        if ($has_invalid_type && $value['type'] !== null) {
            // a row without the index column is appended
            $all_invalid = !$value['may_be_missing'] && !$index['may_be_missing'] && $key_types === [];

            IssueBuffer::maybeAdd(
                $all_invalid
                    ? new InvalidArgument(
                        'The index column has the type ' . $index_type->getId() . ', which cannot be an array key',
                        $code_location,
                        'array_column',
                    )
                    : new PossiblyInvalidArgument(
                        'The index column has the type ' . $index_type->getId() . ', which may not be an array key',
                        $code_location,
                        'array_column',
                    ),
                $statements_source->getSuppressedIssues(),
            );

            if ($all_invalid && $codebase->analysis_php_version_id >= 8_00_00) {
                return Type::getNever();
            }
        }

        if ($key_types === []) {
            return Type::getArrayKey();
        }

        // a row without the index column is appended under the next int key
        if ($index['may_be_missing']) {
            $key_types[] = new TInt();
        }

        return ArrayAnalyzer::castArrayKeyType(TypeCombiner::combine($key_types));
    }

    /**
     * A null column returns whole rows, so a column type that may hold null (also mixed or a template) can't be read
     * as a value column
     *
     * @psalm-pure
     */
    private static function isNeverNull(Union $column_type): bool
    {
        foreach ($column_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TString && !$atomic instanceof TInt && !$atomic instanceof TArrayKey) {
                return false;
            }
        }

        return true;
    }

    /**
     * The keys array_column() sets for a value of the index column: null, bools, floats and, before PHP 8, objects
     * with a __toString() are cast to the array key they stand for. None for what it throws a TypeError for: arrays,
     * and the other objects.
     *
     * @return list<Atomic>
     */
    private static function castToArrayKeys(Codebase $codebase, Atomic $type): array
    {
        if ($type instanceof TArray || $type instanceof TKeyedArray) {
            return [];
        }

        if ($type instanceof TNamedObject) {
            return $codebase->analysis_php_version_id < 8_00_00
                && $codebase->classOrInterfaceExists($type->value)
                && $codebase->methodExists(new MethodIdentifier($type->value, '__tostring'))
                    ? [new TString()]
                    : [];
        }

        if ($type instanceof TNull) {
            return [Type::getAtomicStringFromLiteral('')];
        }

        if ($type instanceof TInt
            || $type instanceof TString
            || $type instanceof TArrayKey
            || $type instanceof TTemplateParam
        ) {
            return [$type];
        }

        return ArrayFetchAnalyzer::getOffsetCastTypes($type);
    }

    /**
     * The columns of a row, or null if nothing is known of them
     *
     * @return TArray|TKeyedArray|null
     */
    private static function getRowShape(
        Atomic $row,
        StatementsAnalyzer $statements_source,
        Context $context,
        CodeLocation $code_location,
    ): ?Atomic {
        if ($row instanceof TArray || $row instanceof TKeyedArray) {
            return $row;
        }

        if (!$row instanceof TObject && !$row instanceof TNamedObject) {
            // a row that is neither an array nor an object has no columns
            return AtomicKind::isNeverArray($row) ? Type::getEmptyArrayAtomic() : null;
        }

        $row_shape = GetObjectVarsReturnTypeProvider::getGetObjectVarsReturnType(
            new Union([$row]),
            $statements_source,
            $context,
            $code_location,
        );

        if (!self::mayHaveOtherColumns($statements_source->getCodebase(), $row)) {
            return $row_shape;
        }

        return $row_shape instanceof TKeyedArray
            ? TKeyedArray::make($row_shape->properties, null, [Type::getString(), Type::getMixed()])
            : new TArray([Type::getString(), Type::getMixed()]);
    }

    /**
     * Whether an object may have columns that its type doesn't declare: those that __isset() says are set, dynamic
     * properties, and those of the classes that `object{id: int}` or an interface stand for
     */
    private static function mayHaveOtherColumns(Codebase $codebase, TObject|TNamedObject $row): bool
    {
        if (!$row instanceof TNamedObject) {
            return $row instanceof TObjectWithProperties;
        }

        $storage = $codebase->classlikes->getStorageFor($row->value);

        return $storage === null
            || $storage->is_interface
            || isset($storage->parent_classes['stdclass'])
            || $storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase)
            || $codebase->methodExists(new MethodIdentifier($row->value, '__isset'));
    }

    /**
     * @param list<int|string> $column_names
     */
    private static function addColumnPropertyReferences(
        StatementsAnalyzer $statements_source,
        Context $context,
        CodeLocation $code_location,
        Union $row_type,
        array $column_names,
    ): void {
        $column_names = array_filter($column_names, is_string(...));

        if ($column_names === []) {
            return;
        }

        $codebase = $statements_source->getCodebase();

        foreach (ArrayAnalyzer::getUnpackedType($codebase, $row_type)->getAtomicTypes() as $row_atomic) {
            if (!$row_atomic instanceof TNamedObject
                || !$codebase->classOrInterfaceExists($row_atomic->value)
            ) {
                continue;
            }

            $declaring_property_ids = $codebase->classlike_storage_provider->get($row_atomic->value)
                ->declaring_property_ids;

            foreach ($column_names as $column_name) {
                $property_id = $row_atomic->value . '::$' . $column_name;

                // array_column() reads the properties of an object that are visible where it is called
                if (isset($declaring_property_ids[$column_name])
                    && ClassLikeAnalyzer::checkPropertyVisibility(
                        $property_id,
                        $context,
                        $statements_source,
                        $code_location,
                        $statements_source->getSuppressedIssues(),
                        false,
                    ) === true
                ) {
                    $codebase->properties->propertyExists(
                        $codebase,
                        $property_id,
                        true,
                        $statements_source,
                        $context,
                        $code_location,
                    );
                }
            }
        }
    }
}
