<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Closure;
use InvalidArgumentException;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayOffsetFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\ArraySpread;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayValue;
use Psalm\Internal\Scanner\UnresolvedConstant\ClassConstant;
use Psalm\Internal\Scanner\UnresolvedConstant\Constant;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumNameFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumPropertyFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumValueFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedAdditionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBinaryOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseAnd;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseOr;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseXor;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedComparison;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedConcatOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedDivisionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedExpression;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedMultiplicationOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedShift;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedShiftLeft;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedSubtractionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedTernary;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Storage\FileStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;
use ReflectionProperty;
use UnitEnum;

use function array_key_exists;
use function ctype_digit;
use function defined;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function ltrim;
use function serialize;
use function spl_object_id;
use function str_contains;
use function strtolower;

/**
 * @internal
 */
final class ConstantTypeResolver
{
    /**
     * The expressions being inferred, by object id: an expression reached again through the constants it reads is
     * circular
     *
     * @var array<int, true>
     */
    private static array $inferring_expression_ids = [];

    /**
     * The global constants being resolved, by name: a constant reached again through the constants it reads is
     * circular
     *
     * @var array<string, true>
     */
    private static array $resolving_constant_names = [];

    /**
     * The number of cycles found: a type resolved while one was cut may lack the definitions it skipped
     */
    private static int $cycles_found = 0;

    /** @var array<string, ?Union>|null */
    private static ?array $scan_time_memo = null;

    /**
     * Reuse dependencies only while evaluating one scan-time name, before storage can change.
     *
     * @param Closure(): ?Union $infer
     */
    public static function withScanTimeMemo(Closure $infer): ?Union
    {
        if (self::$scan_time_memo !== null) {
            return $infer();
        }

        self::$scan_time_memo = [];
        try {
            return $infer();
        } finally {
            self::$scan_time_memo = null;
        }
    }

    /**
     * Replay handles the expressions the scanner can infer. Use the structural form only for unsupported shapes,
     * so a constant read during replay does not need to be resolved again by the fallback.
     */
    private static function inferExpression(
        Codebase $codebase,
        UnresolvedExpression $c,
        ?StatementsAnalyzer $statements_analyzer,
        array $visited_constant_ids,
    ): ?Union {
        $c_id = spl_object_id($c);

        if (isset(self::$inferring_expression_ids[$c_id])) {
            self::$cycles_found++;
            throw new CircularReferenceException('Found a circular reference');
        }

        self::$inferring_expression_ids[$c_id] = true;

        try {
            $type = SimpleTypeInferer::infer(
                $codebase,
                new NodeDataProvider(),
                $c->expr,
                new Aliases($c->namespace),
                null,
                null,
                $c->fq_classlike_name,
                replay_constants: true,
            );

            if ($type !== null || $c->fallback === null) {
                return $type;
            }

            return self::resolveUnion(
                $codebase->classlikes,
                $c->fallback,
                $statements_analyzer,
                $visited_constant_ids,
            );
        } finally {
            unset(self::$inferring_expression_ids[$c_id]);
        }
    }

    /**
     * The type of the global constant the names refer to, as PHP resolves them: the first name a definition has,
     * `A\SOME` before the global `SOME`. Defined in several branches, the constant has the value of one of the
     * definitions, known or resolved later. With an analyzer, only the definitions its code sees: global ones, and
     * those of its file and of the files it includes.
     *
     * @param non-empty-list<string> $names
     */
    public static function resolveGlobalConstant(
        Codebase $codebase,
        array $names,
        ?StatementsAnalyzer $statements_analyzer = null,
    ): ?Union {
        if ($codebase->scanner->is_scanning) {
            if (self::$scan_time_memo === null) {
                return self::findGlobalConstant($codebase, $names, $statements_analyzer);
            }
            $memo =& self::$scan_time_memo;
        } else {
            $memo =& $codebase->global_constant_types;
        }

        $key = serialize([
            $names,
            $statements_analyzer?->getRootFilePath(),
            $statements_analyzer?->getFilePath(),
        ]);

        if (array_key_exists($key, $memo)) {
            return $memo[$key];
        }

        $cycles_found = self::$cycles_found;
        $type = self::findGlobalConstant($codebase, $names, $statements_analyzer);

        if ($cycles_found === self::$cycles_found) {
            $memo[$key] = $type;
        }

        return $type;
    }

    /**
     * @param non-empty-list<string> $names
     */
    private static function findGlobalConstant(
        Codebase $codebase,
        array $names,
        ?StatementsAnalyzer $statements_analyzer,
    ): ?Union {
        foreach ($names as $name) {
            if (isset(self::$resolving_constant_names[$name])) {
                self::$cycles_found++;
                throw new CircularReferenceException('Found a circular reference');
            }

            self::$resolving_constant_names[$name] = true;

            try {
                $type = self::resolveDefinitionsOf($codebase, $name, $statements_analyzer);
            } finally {
                unset(self::$resolving_constant_names[$name]);
            }

            if ($type !== null) {
                return $type;
            }
        }

        // the constants of PHP, and of the files the autoloader included
        foreach ($names as $name) {
            $type = ConstFetchAnalyzer::getGlobalConstType($codebase, $name, $name);

            if ($type !== null) {
                return $type;
            }
        }

        return null;
    }

    private static function resolveDefinitionsOf(
        Codebase $codebase,
        string $name,
        ?StatementsAnalyzer $statements_analyzer,
    ): ?Union {
        $definitions = [];

        // the registry of global constants: stubs, files the autoloader included, constants made global
        $definitions[] = $codebase->getUnresolvedGlobalConstant($name) ?? $codebase->getStubbedConstantType($name);

        $file_storages = [];

        if ($statements_analyzer) {
            foreach ([$statements_analyzer->getRootFilePath(), $statements_analyzer->getFilePath()] as $file_path) {
                $file_storage = $codebase->file_storage_provider->get($file_path);
                $file_storages[] = $file_storage;

                if (isset($file_storage->declaring_constants[$name])) {
                    $declaring_storage = $codebase->file_storage_provider->get(
                        $file_storage->declaring_constants[$name],
                    );
                    // a define() whose value is resolved later is among the definitions resolved later
                    $definitions[] = $declaring_storage->unresolved_constants[$name]
                        ?? $declaring_storage->constants[$name]
                        ?? null;
                }
            }
        } elseif (!$codebase->scanner->is_scanning && $definitions === [null]) {
            // the registry has the constants of every file where they are global; as there, a definition that doesn't
            // tell its type doesn't replace the constant defined in this process (by the autoloader)
            $is_defined = defined($name);

            foreach (FileStorageProvider::getAll() as $file_storage) {
                $definition = $file_storage->unresolved_constants[$name] ?? $file_storage->constants[$name] ?? null;

                if ($definition !== null && !($is_defined && $definition instanceof Union && $definition->isMixed())) {
                    $definitions[] = $definition;
                }
            }
        }

        foreach ($codebase->getDefinitionsResolvedLater($name) as [$declaring_file_path, $value, $global]) {
            if ($global || (!$codebase->scanner->is_scanning
                && (!$file_storages || self::sees($file_storages, $declaring_file_path)))
            ) {
                $definitions[] = $value;
            }
        }

        $type = null;
        $cycle = null;

        foreach ($definitions as $definition) {
            if ($definition === null) {
                continue;
            }

            try {
                $type = Type::combineUnionTypes(
                    $type,
                    $definition instanceof UnresolvedConstantComponent
                        ? self::resolveUnion($codebase->classlikes, $definition, $statements_analyzer)
                        : $definition,
                );
            } catch (CircularReferenceException $e) {
                $cycle = $e;
            }
        }

        if ($cycle !== null) {
            // a constant whose every definition reads itself is circular for the expression reading it, as an enum
            // case; one defined otherwise too may have any value
            if ($type === null) {
                throw $cycle;
            }

            $type = Type::getMixed();
        }

        return $type;
    }

    /**
     * Whether the code of the files sees the constants of the declaring file: its own, or one it includes
     *
     * @param non-empty-list<FileStorage> $file_storages
     * @psalm-capabilities read-props
     */
    private static function sees(array $file_storages, string $declaring_file_path): bool
    {
        $declaring_file_path_lc = strtolower($declaring_file_path);

        foreach ($file_storages as $file_storage) {
            if (strtolower($file_storage->file_path) === $declaring_file_path_lc
                || isset($file_storage->required_file_paths[$declaring_file_path_lc])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names the constant may have where it was written: PHP resolves an unqualified `SOME` of namespace `A` to
     * `A\SOME` if it exists, otherwise to the global `SOME`
     *
     * @return non-empty-list<string>
     * @psalm-pure
     */
    private static function getNamesInItsScope(Constant $c): array
    {
        $name = ltrim($c->name, '\\');

        if ($c->is_fully_qualified || $c->namespace === '') {
            return [$name];
        }

        return str_contains($name, '\\')
            ? [$c->namespace . '\\' . $name]
            : [$c->namespace . '\\' . $name, $name];
    }

    /**
     * The resolver computes with one atomic: of a union, as of a ternary, the type all its members are of
     *
     * @psalm-pure
     */
    private static function toAtomic(Union $type): Atomic
    {
        if ($type->isSingleAtomic()) {
            return $type->getSingleAtomic();
        }

        if ($type->isInt()) {
            return new TInt();
        }

        if ($type->isString()) {
            return $type->isNonEmptyString() ? new TNonEmptyString() : new TString();
        }

        return new TMixed();
    }

    /**
     * A concat is a string whatever its operands are, also ones the resolver can't tell
     */
    private static function resolveConcat(Atomic $left, Atomic $right): Atomic
    {
        if (($left instanceof TLiteralString || $left instanceof TLiteralFloat || $left instanceof TLiteralInt)
            && ($right instanceof TLiteralString || $right instanceof TLiteralFloat || $right instanceof TLiteralInt)
        ) {
            return Type::getAtomicStringFromLiteral(
                LiteralCast::toString($left->value) . LiteralCast::toString($right->value),
            );
        }

        if (self::isNonEmptyConcatOperand($left) || self::isNonEmptyConcatOperand($right)) {
            return new TNonEmptyString();
        }

        return new TString();
    }

    /**
     * Whether a concat with this operand can't be empty: a non-empty string, or a literal int or float, which is
     * never cast to ''
     *
     * @psalm-pure
     */
    private static function isNonEmptyConcatOperand(Atomic $operand): bool
    {
        return $operand instanceof TNonEmptyString
            || ($operand instanceof TLiteralString && $operand->value !== '')
            || $operand instanceof TLiteralInt
            || $operand instanceof TLiteralFloat;
    }

    private static function resolveArray(
        ClassLikes $classlikes,
        ArrayValue $c,
        ?StatementsAnalyzer $statements_analyzer,
        array $visited_constant_ids,
    ): Atomic {
        if (!$c->entries) {
            return new TArray([Type::getNever(), Type::getNever()]);
        }

        $properties = [];
        // null once a spread of unknown size or a key of unknown value hides the next int key
        $auto_key = 0;
        $is_list = true;
        $is_non_empty = false;
        // the keys and values of the entries whose key isn't known
        $generic_key_types = [];
        $generic_value_types = [];

        foreach ($c->entries as $entry) {
            if ($entry instanceof ArraySpread) {
                $spread_array = self::resolve(
                    $classlikes,
                    $entry->array,
                    $statements_analyzer,
                    $visited_constant_ids,
                );

                if ($spread_array instanceof TArray && $spread_array->isEmptyArray()) {
                    continue;
                }

                if ($spread_array instanceof TKeyedArray && $spread_array->fallback_params === null) {
                    foreach ($spread_array->properties as $k => $spread_array_type) {
                        if (is_string($k)) {
                            $properties[$k] = $spread_array_type;
                        } elseif ($auto_key !== null) {
                            $properties[$auto_key++] = $spread_array_type;
                        } else {
                            $generic_key_types[] = Type::getInt();
                            $generic_value_types[] = $spread_array_type;
                        }
                    }
                    $is_non_empty = $is_non_empty || $spread_array->isNonEmpty();
                    continue;
                }

                if (!$spread_array instanceof TArray && !$spread_array instanceof TKeyedArray) {
                    return Type::getArrayAtomic();
                }

                [$spread_key_type, $spread_value_type] = $spread_array instanceof TKeyedArray
                    ? [$spread_array->getGenericKeyType(), $spread_array->getGenericValueType()]
                    : $spread_array->type_params;

                // a spread renumbers the int keys
                $spread_key_types = [];
                foreach ($spread_key_type->getAtomicTypes() as $spread_key_atomic) {
                    $spread_key_types[] = $spread_key_atomic instanceof TInt ? new TInt() : $spread_key_atomic;
                }

                $generic_key_types[] = new Union($spread_key_types);
                $generic_value_types[] = $spread_value_type;
                $auto_key = null;
                $is_list = false;
                $is_non_empty = $is_non_empty
                    || $spread_array instanceof TNonEmptyArray
                    || ($spread_array instanceof TKeyedArray && $spread_array->isNonEmpty());
                continue;
            }

            $is_non_empty = true;

            if ($entry->key) {
                $key_type = self::resolve(
                    $classlikes,
                    $entry->key,
                    $statements_analyzer,
                    $visited_constant_ids,
                );

                if (!$key_type instanceof TLiteralInt
                    || $key_type->value !== $auto_key
                ) {
                    $is_list = false;
                }
            } else {
                $key_type = $auto_key === null ? new TInt() : new TLiteralInt($auto_key);
            }

            $value_type = self::resolveUnion(
                $classlikes,
                $entry->value,
                $statements_analyzer,
                $visited_constant_ids,
            );

            if ($key_type instanceof TLiteralInt
                || $key_type instanceof TLiteralString
            ) {
                $key_value = $key_type->value;
                if ($auto_key === null) {
                    // the next int key stays unknown
                } elseif ($key_type instanceof TLiteralInt) {
                    $auto_key = $key_type->value + 1;
                } elseif (ctype_digit($key_type->value)
                    && ($int_key = ArrayAnalyzer::getLiteralArrayKeyInt($key_type->value)) !== false
                ) {
                    $auto_key = $int_key + 1;
                }

                $properties[$key_value] = $value_type;
                continue;
            }

            // a string key may be a decimal int, which moves the next int key
            $auto_key = null;
            $generic_key_types[] = new Union([
                $key_type instanceof TInt || $key_type instanceof TString ? $key_type : new TArrayKey(),
            ]);
            $generic_value_types[] = $value_type;
        }

        if (!$generic_key_types || !$generic_value_types) {
            return $properties
                ? TKeyedArray::make($properties, null, null, $is_list)
                : Type::getEmptyArrayAtomic();
        }

        foreach ($properties as $key => $property_type) {
            $generic_key_types[] = new Union([
                is_string($key) ? Type::getAtomicStringFromLiteral($key) : new TLiteralInt($key),
            ]);
            $generic_value_types[] = $property_type->setPossiblyUndefined(false);
        }

        $type_params = [
            Type::combineUnionTypeArray($generic_key_types, null),
            Type::combineUnionTypeArray($generic_value_types, null),
        ];

        return $is_non_empty ? new TNonEmptyArray($type_params) : new TArray($type_params);
    }

    private static function resolveArithmeticOp(UnresolvedBinaryOp $c, Atomic $left, Atomic $right): Atomic
    {
        if (($left instanceof TLiteralFloat || $left instanceof TLiteralInt)
            && ($right instanceof TLiteralFloat || $right instanceof TLiteralInt)
        ) {
            if ($c instanceof UnresolvedAdditionOp) {
                return self::getLiteralTypeFromScalarValue($left->value + $right->value);
            }

            if ($c instanceof UnresolvedSubtractionOp) {
                return self::getLiteralTypeFromScalarValue($left->value - $right->value);
            }

            if ($c instanceof UnresolvedDivisionOp) {
                // a division by zero throws, so the constant has no value
                if ((float) $right->value === 0.0) {
                    return new TNever();
                }

                return self::getLiteralTypeFromScalarValue($left->value / $right->value);
            }

            return self::getLiteralTypeFromScalarValue($left->value * $right->value);
        }

        if ($left instanceof TKeyedArray && $right instanceof TKeyedArray) {
            $type = TKeyedArray::make(
                $left->properties + $right->properties,
                null,
            );
            return $type;
        }

        return new TMixed;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function resolveComparison(UnresolvedComparison $c, Atomic $left, Atomic $right): Atomic
    {
        $type = BinaryOpAnalyzer::getComparisonType(
            $c->operator,
            $left instanceof TMixed ? null : new Union([$left]),
            $right instanceof TMixed ? null : new Union([$right]),
            ProjectAnalyzer::getInstance()->getCodebase()->analysis_php_version_id,
        );

        return $type->isSingleAtomic() ? $type->getSingleAtomic() : new TBool();
    }

    private static function resolveShift(UnresolvedShift $c, Atomic $left, Atomic $right): Atomic
    {
        if ($left instanceof TLiteralInt && $right instanceof TLiteralInt) {
            // a negative shift throws, as it does in ArithmeticOpAnalyzer
            if ($right->value < 0) {
                return new TNever();
            }

            return self::getLiteralTypeFromScalarValue(
                $c instanceof UnresolvedShiftLeft ? $left->value << $right->value : $left->value >> $right->value,
            );
        }

        return new TInt();
    }

    /**
     * The type of a constant expression where one atomic type is needed, such as an array key
     */
    public static function resolve(
        ClassLikes $classlikes,
        UnresolvedConstantComponent $c,
        ?StatementsAnalyzer $statements_analyzer = null,
        array $visited_constant_ids = [],
        bool &$from_calculation = false,
    ): Atomic {
        $type = self::resolveUnion($classlikes, $c, $statements_analyzer, $visited_constant_ids);
        // the atomic loses the flag of a constant that may be a float from an overflow
        $from_calculation = $type->from_calculation;

        return self::toAtomic($type);
    }

    /**
     * The type of a constant expression, which keeps the union of a constant it reads, such as `float|int` of a
     * division
     */
    public static function resolveUnion(
        ClassLikes $classlikes,
        UnresolvedConstantComponent $c,
        ?StatementsAnalyzer $statements_analyzer = null,
        array $visited_constant_ids = [],
    ): Union {
        $c_id = spl_object_id($c);

        if (isset($visited_constant_ids[$c_id])) {
            self::$cycles_found++;
            throw new CircularReferenceException('Found a circular reference');
        }

        $visited_constant_ids[$c_id] = true;

        if ($c instanceof ScalarValue) {
            return new Union([self::getLiteralTypeFromScalarValue($c->value)]);
        }

        if ($c instanceof UnresolvedExpression) {
            return self::inferExpression(
                $statements_analyzer?->getCodebase() ?? ProjectAnalyzer::getInstance()->getCodebase(),
                $c,
                $statements_analyzer,
                $visited_constant_ids,
            ) ?? Type::getMixed();
        }

        if ($c instanceof UnresolvedBinaryOp) {
            $left_type = self::resolveUnion(
                $classlikes,
                $c->left,
                $statements_analyzer,
                $visited_constant_ids,
            );
            $right_type = self::resolveUnion(
                $classlikes,
                $c->right,
                $statements_analyzer,
                $visited_constant_ids,
            );

            // an operand of a union type gives the result of each of its types
            $result_types = [];

            foreach ($left_type->getAtomicTypes() as $left) {
                foreach ($right_type->getAtomicTypes() as $right) {
                    $result_types[] = self::resolveBinaryOp($c, $left, $right);
                }
            }

            return TypeCombiner::combine($result_types);
        }

        if ($c instanceof UnresolvedTernary) {
            return self::resolveTernary($classlikes, $c, $statements_analyzer, $visited_constant_ids);
        }

        if ($c instanceof ArrayValue) {
            return new Union([self::resolveArray($classlikes, $c, $statements_analyzer, $visited_constant_ids)]);
        }

        if ($c instanceof ClassConstant) {
            if (strtolower($c->name) === 'class') {
                return new Union([new TLiteralClassString($c->fqcln)]);
            }

            $found_type = $classlikes->getClassConstantType(
                $c->fqcln,
                $c->name,
                ReflectionProperty::IS_PRIVATE,
                $statements_analyzer,
                $visited_constant_ids,
            );

            if ($found_type) {
                return $found_type;
            }
        }

        if ($c instanceof ArrayOffsetFetch) {
            $var_type = self::resolve(
                $classlikes,
                $c->array,
                $statements_analyzer,
                $visited_constant_ids,
            );

            $offset_type = self::resolve(
                $classlikes,
                $c->offset,
                $statements_analyzer,
                $visited_constant_ids,
            );

            if ($var_type instanceof TKeyedArray
                && ($offset_type instanceof TLiteralInt
                    || $offset_type instanceof TLiteralString)
            ) {
                $union = $var_type->properties[$offset_type->value] ?? null;

                if ($union) {
                    return $union;
                }
            }
        }

        if ($c instanceof Constant) {
            $codebase = $statements_analyzer?->getCodebase() ?? ProjectAnalyzer::getInstance()->getCodebase();
            $names = self::getNamesInItsScope($c);

            if (!$statements_analyzer) {
                return self::resolveGlobalConstant($codebase, $names) ?? Type::getMixed();
            }

            try {
                // the file fetching a class constant may not see a define() of the file declaring it
                return self::resolveGlobalConstant($codebase, $names, $statements_analyzer)
                    ?? self::resolveGlobalConstant($codebase, $names)
                    ?? Type::getMixed();
            } catch (CircularReferenceException) {
                // reported where the constants are declared, as for a fetch of the constant
                return Type::getMixed();
            }
        }

        if ($c instanceof EnumPropertyFetch) {
            if ($classlikes->enumExists($c->fqcln)) {
                $enum_storage = $classlikes->getStorageFor($c->fqcln);
                if (isset($enum_storage->enum_cases[$c->case])) {
                    if ($c instanceof EnumValueFetch) {
                        $value = $enum_storage->enum_cases[$c->case]->value;

                        if ($value !== null) {
                            if ($value instanceof UnresolvedConstantComponent) {
                                return self::resolveUnion(
                                    $classlikes,
                                    $value,
                                    $statements_analyzer,
                                    $visited_constant_ids,
                                );
                            } else {
                                return new Union([$value]);
                            }
                        }
                    } elseif ($c instanceof EnumNameFetch) {
                        return Type::getString($c->case);
                    }
                }
            }
        }

        return Type::getMixed();
    }

    private static function resolveBinaryOp(UnresolvedBinaryOp $c, Atomic $left, Atomic $right): Atomic
    {
        if ($c instanceof UnresolvedConcatOp) {
            return self::resolveConcat($left, $right);
        }

        if ($c instanceof UnresolvedComparison) {
            return self::resolveComparison($c, $left, $right);
        }

        if ($left instanceof TMixed || $right instanceof TMixed) {
            return new TMixed;
        }

        if ($c instanceof UnresolvedBitwiseOr
            || $c instanceof UnresolvedBitwiseXor
            || $c instanceof UnresolvedBitwiseAnd
        ) {
            return self::resolveBitwiseOp($c, $left, $right);
        }

        if ($c instanceof UnresolvedShift) {
            return self::resolveShift($c, $left, $right);
        }

        if ($c instanceof UnresolvedAdditionOp
            || $c instanceof UnresolvedSubtractionOp
            || $c instanceof UnresolvedDivisionOp
            || $c instanceof UnresolvedMultiplicationOp
        ) {
            return self::resolveArithmeticOp($c, $left, $right);
        }

        return new TMixed;
    }

    private static function resolveTernary(
        ClassLikes $classlikes,
        UnresolvedTernary $c,
        ?StatementsAnalyzer $statements_analyzer,
        array $visited_constant_ids,
    ): Union {
        $cond = self::resolve($classlikes, $c->cond, $statements_analyzer, $visited_constant_ids);

        // as in PHP, only the branch taken is evaluated: the other one may refer back to the constant
        if ($cond instanceof TTrue
            || $cond instanceof TFalse
            || $cond instanceof TNull
            || $cond instanceof TLiteralFloat
            || $cond instanceof TLiteralInt
            || $cond instanceof TLiteralString
        ) {
            if ($cond instanceof TTrue
                || (!$cond instanceof TFalse && !$cond instanceof TNull && LiteralCast::toBool($cond->value))
            ) {
                return $c->if
                    ? self::resolveUnion($classlikes, $c->if, $statements_analyzer, $visited_constant_ids)
                    : new Union([$cond]);
            }

            return self::resolveUnion($classlikes, $c->else, $statements_analyzer, $visited_constant_ids);
        }

        // the branch taken is unknown: resolve both to report cycles in either
        if ($c->if) {
            self::resolveUnion($classlikes, $c->if, $statements_analyzer, $visited_constant_ids);
        }
        self::resolveUnion($classlikes, $c->else, $statements_analyzer, $visited_constant_ids);

        return Type::getMixed();
    }

    /**
     * @psalm-pure
     */
    private static function resolveBitwiseOp(UnresolvedBinaryOp $c, Atomic $left, Atomic $right): Atomic
    {
        if (!($left instanceof TInt || $left instanceof TLiteralFloat)
            || !($right instanceof TInt || $right instanceof TLiteralFloat)
        ) {
            return new TMixed;
        }

        if (!($left instanceof TLiteralInt || $left instanceof TLiteralFloat)
            || !($right instanceof TLiteralInt || $right instanceof TLiteralFloat)
        ) {
            return new TInt();
        }

        $left_int = LiteralCast::toInt($left->value);
        $right_int = LiteralCast::toInt($right->value);

        if ($left_int === null || $right_int === null) {
            return new TInt();
        }

        return new TLiteralInt(match (true) {
            $c instanceof UnresolvedBitwiseOr => $left_int | $right_int,
            $c instanceof UnresolvedBitwiseXor => $left_int ^ $right_int,
            default => $left_int & $right_int,
        });
    }

    /**
     * Note: This takes an array, but any array should only contain other arrays and scalars.
     */
    public static function getLiteralTypeFromScalarValue(array|string|int|float|bool|UnitEnum|null $value): Atomic
    {
        if ($value instanceof UnitEnum) {
            return new TEnumCase($value::class, $value->name);
        }
        if (is_array($value)) {
            if (empty($value)) {
                return Type::getEmptyArrayAtomic();
            }

            $types = [];
            /** @var array|scalar|null $val */
            foreach ($value as $key => $val) {
                $types[$key] = new Union([self::getLiteralTypeFromScalarValue($val)]);
            }
            return TKeyedArray::make($types, null);
        }

        if (is_string($value)) {
            return Type::getAtomicStringFromLiteral($value);
        }

        if (is_int($value)) {
            return new TLiteralInt($value);
        }

        if (is_float($value)) {
            return new TLiteralFloat($value);
        }

        if ($value === false) {
            return new TFalse();
        }

        if ($value === true) {
            return new TTrue();
        }

        if ($value === null) {
            return new TNull();
        }

        throw new InvalidArgumentException('$value must be a scalar.');
    }
}
