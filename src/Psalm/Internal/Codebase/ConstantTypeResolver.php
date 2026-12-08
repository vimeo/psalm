<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use InvalidArgumentException;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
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
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedAdditionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBinaryOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseAnd;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseOr;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseXor;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedConcatOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedDivisionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedMultiplicationOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedShift;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedShiftLeft;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedSubtractionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedTernary;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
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
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;
use ReflectionProperty;
use UnitEnum;

use function array_unshift;
use function ctype_digit;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function ltrim;
use function spl_object_id;

/**
 * @internal
 */
final class ConstantTypeResolver
{
    /**
     * Without an analyzer to resolve the name, the constant is looked up in the scanned files
     */
    private static function resolveScannedConstant(
        ClassLikes $classlikes,
        Constant $c,
        array $visited_constant_ids,
    ): Union {
        $names = [ltrim($c->name, '\\')];

        if (!$c->is_fully_qualified && $c->namespace !== '') {
            array_unshift($names, $c->namespace . '\\' . $c->name);
        }

        // PHP resolves `A\SOME` of any file before the global `SOME`
        foreach ($names as $name) {
            foreach (FileStorageProvider::getAll() as $file_storage) {
                if (isset($file_storage->unresolved_constants[$name])) {
                    return self::resolveUnion(
                        $classlikes,
                        $file_storage->unresolved_constants[$name],
                        null,
                        $visited_constant_ids,
                    );
                }

                if (isset($file_storage->constants[$name])) {
                    return $file_storage->constants[$name];
                }
            }
        }

        return Type::getMixed();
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
     * The type of a constant expression where one atomic type is needed: a key, an operand or the value of an enum
     * case. A constant whose type is a union, as `float|int` of a division, is mixed here.
     */
    public static function resolve(
        ClassLikes $classlikes,
        UnresolvedConstantComponent $c,
        ?StatementsAnalyzer $statements_analyzer = null,
        array $visited_constant_ids = [],
    ): Atomic {
        $type = self::resolveUnion($classlikes, $c, $statements_analyzer, $visited_constant_ids);

        return $type->isSingleAtomic() ? $type->getSingleAtomic() : new TMixed();
    }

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

            if ($left_type->hasMixed() || $right_type->hasMixed()) {
                return Type::getMixed();
            }

            // an operand of a union type, as `float|int` of a division, gives the result of each of its types
            $result_types = [];

            foreach ($left_type->getAtomicTypes() as $left) {
                foreach ($right_type->getAtomicTypes() as $right) {
                    $result_types[] = self::resolveBinaryOp($c, $left, $right);
                }
            }

            return TypeCombiner::combine($result_types);
        }

        if ($c instanceof UnresolvedTernary) {
            $cond = self::resolve(
                $classlikes,
                $c->cond,
                $statements_analyzer,
                $visited_constant_ids,
            );
            $if = $c->if ? self::resolveUnion(
                $classlikes,
                $c->if,
                $statements_analyzer,
                $visited_constant_ids,
            ) : null;
            $else = self::resolveUnion(
                $classlikes,
                $c->else,
                $statements_analyzer,
                $visited_constant_ids,
            );

            if ($cond instanceof TLiteralFloat
                || $cond instanceof TLiteralInt
                || $cond instanceof TLiteralString
            ) {
                if ($cond->value) {
                    return $if ?? new Union([$cond]);
                }
            } elseif ($cond instanceof TFalse || $cond instanceof TNull) {
                return $else;
            } elseif ($cond instanceof TTrue) {
                return $if ?? new Union([$cond]);
            }
        }

        if ($c instanceof ArrayValue) {
            $properties = [];
            $auto_key = 0;

            if (!$c->entries) {
                return new Union([new TArray([Type::getNever(), Type::getNever()])]);
            }

            $is_list = true;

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

                    if (!$spread_array instanceof TKeyedArray) {
                        return Type::getArray();
                    }

                    foreach ($spread_array->properties as $k => $spread_array_type) {
                        $properties[is_string($k) ? $k : $auto_key++] = $spread_array_type;
                    }
                    continue;
                }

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
                    $key_type = new TLiteralInt($auto_key);
                }

                if ($key_type instanceof TLiteralInt
                    || $key_type instanceof TLiteralString
                ) {
                    $key_value = $key_type->value;
                    if ($key_type instanceof TLiteralInt) {
                        $auto_key = $key_type->value + 1;
                    } elseif (ctype_digit($key_type->value)
                        && ($int_key = ArrayAnalyzer::getLiteralArrayKeyInt($key_type->value)) !== false
                    ) {
                        $auto_key = $int_key + 1;
                    }
                } else {
                    return Type::getArray();
                }

                $value_type = self::resolveUnion(
                    $classlikes,
                    $entry->value,
                    $statements_analyzer,
                    $visited_constant_ids,
                );

                $properties[$key_value] = $value_type;
            }

            if (empty($properties)) {
                $resolved_type = Type::getEmptyArray();
            } else {
                $resolved_type = new Union([TKeyedArray::make($properties, null, null, $is_list)]);
            }

            return $resolved_type;
        }

        if ($c instanceof ClassConstant) {
            if ($c->name === 'class') {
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
            if ($statements_analyzer) {
                $found_type = ConstFetchAnalyzer::getConstType(
                    $statements_analyzer,
                    $c->name,
                    $c->is_fully_qualified,
                    null,
                );

                if ($found_type) {
                    return $found_type;
                }
            } else {
                return self::resolveScannedConstant($classlikes, $c, $visited_constant_ids);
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
            if (($left instanceof TLiteralString
                    || $left instanceof TLiteralFloat
                    || $left instanceof TLiteralInt)
                && ($right instanceof TLiteralString
                    || $right instanceof TLiteralFloat
                    || $right instanceof TLiteralInt)
            ) {
                return Type::getAtomicStringFromLiteral(
                    LiteralCast::toString($left->value) . LiteralCast::toString($right->value),
                );
            }

            return new TString();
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
                    if ($right->value == 0) {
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

        return new TMixed;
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
