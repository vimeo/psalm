<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use InvalidArgumentException;
use PhpParser\Node\Expr\BinaryOp;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayCreationInfo;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayOffsetFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\ArraySpread;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayValue;
use Psalm\Internal\Scanner\UnresolvedConstant\ClassConstant;
use Psalm\Internal\Scanner\UnresolvedConstant\Constant;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumNameFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumPropertyFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumValueFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\InferredType;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBinaryOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedTernary;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;
use ReflectionProperty;
use UnitEnum;

use function array_unshift;
use function array_values;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function ltrim;
use function spl_object_id;
use function strtolower;

/**
 * @internal
 */
final class ConstantTypeResolver
{
    /**
     * The fully qualified names a constant may have, in the order PHP tries them: an unqualified name in a namespace
     * is the constant of that namespace, else the global one
     *
     * @return non-empty-list<string>
     * @psalm-pure
     */
    private static function getConstantNames(Constant $c): array
    {
        $names = [ltrim($c->name, '\\')];

        if (!$c->is_fully_qualified && $c->namespace !== '') {
            array_unshift($names, $c->namespace . '\\' . $c->name);
        }

        return $names;
    }

    /**
     * The name of a constant is resolved in the namespace declaring it, not in that of the code fetching it
     */
    private static function resolveConstant(
        ClassLikes $classlikes,
        Constant $c,
        ?StatementsAnalyzer $statements_analyzer,
        array $visited_constant_ids,
    ): Union {
        if (!$statements_analyzer) {
            return self::resolveScannedConstant($classlikes, $c, $visited_constant_ids);
        }

        foreach (self::getConstantNames($c) as $name) {
            $found_type = ConstFetchAnalyzer::getConstType($statements_analyzer, $name, null);

            if ($found_type) {
                return $found_type;
            }
        }

        // the file fetching a class constant may not see a define() of the file declaring it
        return self::resolveScannedConstant($classlikes, $c, $visited_constant_ids);
    }

    /**
     * Without an analyzer to resolve the name, the constant is looked up in the scanned files
     */
    private static function resolveScannedConstant(
        ClassLikes $classlikes,
        Constant $c,
        array $visited_constant_ids,
    ): Union {
        // PHP resolves `A\SOME` of any file before the global `SOME`
        foreach (self::getConstantNames($c) as $name) {
            // files may define the constant with different values
            $types = [];

            foreach (FileStorageProvider::getAll() as $file_storage) {
                if (isset($file_storage->unresolved_constants[$name])) {
                    $types = [...$types, ...array_values(self::resolveUnion(
                        $classlikes,
                        $file_storage->unresolved_constants[$name],
                        null,
                        $visited_constant_ids,
                    )->getAtomicTypes())];
                } elseif (isset($file_storage->constants[$name])) {
                    $types = [...$types, ...array_values($file_storage->constants[$name]->getAtomicTypes())];
                }
            }

            if ($types !== []) {
                return TypeCombiner::combine($types);
            }
        }

        return Type::getMixed();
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
    private static function resolveConcat(Atomic $left, Atomic $right): TString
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
    ): Union {
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $array_creation_info = new ArrayCreationInfo();

        foreach ($c->entries as $entry) {
            if ($entry instanceof ArraySpread) {
                $is_added = $array_creation_info->addConstantUnpackedArray(self::resolveUnion(
                    $classlikes,
                    $entry->array,
                    $statements_analyzer,
                    $visited_constant_ids,
                ));
            } else {
                $is_added = $array_creation_info->addConstantItem(
                    $codebase,
                    $entry->key
                        ? self::resolveUnion($classlikes, $entry->key, $statements_analyzer, $visited_constant_ids)
                        : null,
                    self::resolveUnion($classlikes, $entry->value, $statements_analyzer, $visited_constant_ids),
                );
            }

            if (!$is_added) {
                return Type::getArray();
            }
        }

        return $array_creation_info->getConstantArrayType();
    }

    private static function resolveArithmeticOp(UnresolvedBinaryOp $c, Atomic $left, Atomic $right): Atomic
    {
        if (($left instanceof TLiteralFloat || $left instanceof TLiteralInt)
            && ($right instanceof TLiteralFloat || $right instanceof TLiteralInt)
        ) {
            if ($c->operator === BinaryOp\Plus::class) {
                return self::getLiteralTypeFromScalarValue($left->value + $right->value);
            }

            if ($c->operator === BinaryOp\Minus::class) {
                return self::getLiteralTypeFromScalarValue($left->value - $right->value);
            }

            if ($c->operator === BinaryOp\Pow::class) {
                // zero to a negative power is INF, with a deprecation since PHP 8.4
                return (float) $left->value === 0.0 && $right->value < 0
                    ? new TFloat()
                    : self::getLiteralTypeFromScalarValue($left->value ** $right->value);
            }

            if ($c->operator === BinaryOp\Div::class) {
                // a division by zero throws, so the constant has no value
                if ((float) $right->value === 0.0) {
                    return new TNever();
                }

                return self::getLiteralTypeFromScalarValue($left->value / $right->value);
            }

            return self::getLiteralTypeFromScalarValue($left->value * $right->value);
        }

        if ($c instanceof UnresolvedAdditionOp
            && ($left instanceof TArray || $left instanceof TKeyedArray)
            && ($right instanceof TArray || $right instanceof TKeyedArray)
        ) {
            return self::toAtomic(ArithmeticOpAnalyzer::addArrays(
                ProjectAnalyzer::getInstance()->getCodebase(),
                $left,
                $right,
            ));
        }

        return new TMixed;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function resolveComparison(UnresolvedBinaryOp $c, Atomic $left, Atomic $right): Atomic
    {
        $type = BinaryOpAnalyzer::getComparisonType(
            $c->operator,
            $left instanceof TMixed ? null : new Union([$left]),
            $right instanceof TMixed ? null : new Union([$right]),
            ProjectAnalyzer::getInstance()->getCodebase()->analysis_php_version_id,
        );

        if ($type->isSingleAtomic()) {
            return $type->getSingleAtomic();
        }

        return $c->operator === BinaryOp\Spaceship::class ? new TIntRange(-1, 1) : new TBool();
    }

    private static function resolveShift(UnresolvedBinaryOp $c, Atomic $left, Atomic $right): Atomic
    {
        if ($left instanceof TLiteralInt && $right instanceof TLiteralInt) {
            // a negative shift throws, as it does in ArithmeticOpAnalyzer
            if ($right->value < 0) {
                return new TNever();
            }

            return self::getLiteralTypeFromScalarValue(
                $c->operator === BinaryOp\ShiftLeft::class
                    ? $left->value << $right->value
                    : $left->value >> $right->value,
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
            throw new CircularReferenceException('Found a circular reference');
        }

        $visited_constant_ids[$c_id] = true;

        if ($c instanceof ScalarValue) {
            return new Union([self::getLiteralTypeFromScalarValue($c->value)]);
        }

        if ($c instanceof InferredType) {
            return $c->type;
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
            return self::resolveArray($classlikes, $c, $statements_analyzer, $visited_constant_ids);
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
            return self::resolveConstant($classlikes, $c, $statements_analyzer, $visited_constant_ids);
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
        switch ($c->operator) {
            case BinaryOp\Concat::class:
                return self::resolveConcat($left, $right);

            case BinaryOp\Equal::class:
            case BinaryOp\NotEqual::class:
            case BinaryOp\Identical::class:
            case BinaryOp\NotIdentical::class:
            case BinaryOp\Greater::class:
            case BinaryOp\GreaterOrEqual::class:
            case BinaryOp\Smaller::class:
            case BinaryOp\SmallerOrEqual::class:
            case BinaryOp\Spaceship::class:
                return self::resolveComparison($c, $left, $right);

            case BinaryOp\BooleanAnd::class:
            case BinaryOp\BooleanOr::class:
            case BinaryOp\LogicalAnd::class:
            case BinaryOp\LogicalOr::class:
            case BinaryOp\LogicalXor::class:
                return new TBool();

            case BinaryOp\Coalesce::class:
                return $left instanceof TNull ? $right : $left;
        }

        if ($left instanceof TMixed || $right instanceof TMixed) {
            return new TMixed;
        }

        return match ($c->operator) {
            BinaryOp\BitwiseOr::class,
            BinaryOp\BitwiseXor::class,
            BinaryOp\BitwiseAnd::class,
            BinaryOp\Mod::class => self::resolveIntOp($c, $left, $right),
            BinaryOp\ShiftLeft::class,
            BinaryOp\ShiftRight::class => self::resolveShift($c, $left, $right),
            BinaryOp\Plus::class,
            BinaryOp\Minus::class,
            BinaryOp\Mul::class,
            BinaryOp\Pow::class,
            BinaryOp\Div::class => self::resolveArithmeticOp($c, $left, $right),
            default => new TMixed,
        };
    }

    private static function resolveTernary(
        ClassLikes $classlikes,
        UnresolvedTernary $c,
        ?StatementsAnalyzer $statements_analyzer,
        array $visited_constant_ids,
    ): Union {
        $cond_type = self::resolveUnion($classlikes, $c->cond, $statements_analyzer, $visited_constant_ids);
        $cond = self::toAtomic($cond_type);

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
        $if = $c->if
            ? self::resolveUnion($classlikes, $c->if, $statements_analyzer, $visited_constant_ids)
            // a short ternary holds the condition where it is truthy
            : SimpleTypeInferer::getTruthyPart($cond_type);
        $else = self::resolveUnion($classlikes, $c->else, $statements_analyzer, $visited_constant_ids);

        return $if === null ? $else : Type::combineUnionTypes($if, $else);
    }

    /**
     * @psalm-pure
     */
    private static function resolveIntOp(UnresolvedBinaryOp $c, Atomic $left, Atomic $right): Atomic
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

        // a modulo by zero throws, so the constant has no value
        if ($c->operator === BinaryOp\Mod::class && $right_int === 0) {
            return new TNever();
        }

        return new TLiteralInt(match ($c->operator) {
            BinaryOp\BitwiseOr::class => $left_int | $right_int,
            BinaryOp\BitwiseXor::class => $left_int ^ $right_int,
            BinaryOp\Mod::class => $left_int % $right_int,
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
            if ($value === []) {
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
