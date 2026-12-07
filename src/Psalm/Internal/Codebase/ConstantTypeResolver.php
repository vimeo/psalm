<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use InvalidArgumentException;
use Psalm\Codebase;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayOffsetFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\ArraySpread;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayValue;
use Psalm\Internal\Scanner\UnresolvedConstant\ClassConstant;
use Psalm\Internal\Scanner\UnresolvedConstant\ClosureValue;
use Psalm\Internal\Scanner\UnresolvedConstant\Constant;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumNameFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumPropertyFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumValueFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\FirstClassCallable;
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
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClosure;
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
use function array_values;
use function ctype_digit;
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
     * Without an analyzer to resolve the name, the constant is looked up in the scanned files
     */
    private static function resolveScannedConstant(
        ClassLikes $classlikes,
        Constant $c,
        array $visited_constant_ids,
    ): Atomic {
        $names = [ltrim($c->name, '\\')];

        if (!$c->is_fully_qualified && $c->namespace !== '') {
            array_unshift($names, $c->namespace . '\\' . $c->name);
        }

        // PHP resolves `A\SOME` of any file before the global `SOME`
        foreach ($names as $name) {
            foreach (FileStorageProvider::getAll() as $file_storage) {
                if (isset($file_storage->unresolved_constants[$name])) {
                    return self::resolve(
                        $classlikes,
                        $file_storage->unresolved_constants[$name],
                        null,
                        $visited_constant_ids,
                    );
                }

                if (isset($file_storage->constants[$name])) {
                    return $file_storage->constants[$name]->getSingleAtomic();
                }
            }
        }

        return new TMixed;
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

    public static function resolve(
        ClassLikes $classlikes,
        UnresolvedConstantComponent $c,
        ?StatementsAnalyzer $statements_analyzer = null,
        array $visited_constant_ids = [],
        bool &$from_calculation = false,
    ): Atomic {
        $c_id = spl_object_id($c);

        if (isset($visited_constant_ids[$c_id])) {
            throw new CircularReferenceException('Found a circular reference');
        }

        $visited_constant_ids[$c_id] = true;

        if ($c instanceof ScalarValue) {
            return self::getLiteralTypeFromScalarValue($c->value);
        }

        if ($c instanceof ClosureValue || $c instanceof FirstClassCallable) {
            return self::resolveClosure($c, $statements_analyzer);
        }

        if ($c instanceof UnresolvedBinaryOp) {
            $left = self::resolve(
                $classlikes,
                $c->left,
                $statements_analyzer,
                $visited_constant_ids,
            );
            $right = self::resolve(
                $classlikes,
                $c->right,
                $statements_analyzer,
                $visited_constant_ids,
            );

            if ($left instanceof TMixed || $right instanceof TMixed) {
                return new TMixed;
            }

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

        if ($c instanceof UnresolvedTernary) {
            $cond = self::resolve(
                $classlikes,
                $c->cond,
                $statements_analyzer,
                $visited_constant_ids,
            );
            $if = $c->if ? self::resolve(
                $classlikes,
                $c->if,
                $statements_analyzer,
                $visited_constant_ids,
            ) : null;
            $else = self::resolve(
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
                    return $if ?? $cond;
                }
            } elseif ($cond instanceof TFalse || $cond instanceof TNull) {
                return $else;
            } elseif ($cond instanceof TTrue) {
                return $if ?? $cond;
            }
        }

        if ($c instanceof ArrayValue) {
            $properties = [];
            $auto_key = 0;

            if (!$c->entries) {
                return new TArray([Type::getNever(), Type::getNever()]);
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
                        return Type::getArrayAtomic();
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
                    return Type::getArrayAtomic();
                }

                $value_type = new Union([self::resolve(
                    $classlikes,
                    $entry->value,
                    $statements_analyzer,
                    $visited_constant_ids,
                )]);

                $properties[$key_value] = $value_type;
            }

            if (empty($properties)) {
                $resolved_type = Type::getEmptyArrayAtomic();
            } else {
                $resolved_type = TKeyedArray::make($properties, null, null, $is_list);
            }

            return $resolved_type;
        }

        if ($c instanceof ClassConstant) {
            if ($c->name === 'class') {
                return new TLiteralClassString($c->fqcln);
            }

            $found_type = $classlikes->getClassConstantType(
                $c->fqcln,
                $c->name,
                ReflectionProperty::IS_PRIVATE,
                $statements_analyzer,
                $visited_constant_ids,
            );

            if ($found_type) {
                // the atomic loses the flag of a constant that may be a float from an overflow
                $from_calculation = $found_type->from_calculation;

                return $found_type->getSingleAtomic();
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

                if ($union && $union->isSingleAtomic()) {
                    return $union->getSingleAtomic();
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
                    return $found_type->getSingleAtomic();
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
                                return self::resolve(
                                    $classlikes,
                                    $value,
                                    $statements_analyzer,
                                    $visited_constant_ids,
                                );
                            } else {
                                return $value;
                            }
                        }
                    } elseif ($c instanceof EnumNameFetch) {
                        return Type::getString($c->case)->getSingleAtomic();
                    }
                }
            }
        }

        return new TMixed;
    }

    private static function resolveClosure(
        ClosureValue|FirstClassCallable $c,
        ?StatementsAnalyzer $statements_analyzer,
    ): TClosure {
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();

        if ($c instanceof ClosureValue) {
            $storage = $codebase->file_storage_provider->get($c->file_path)->functions[$c->closure_id] ?? null;

            // the closure is not scanned yet when a parameter default earlier in the file reads the constant;
            // the constant is resolved again once it is
            if ($storage === null) {
                return new TClosure();
            }

            return new TClosure(
                $storage->params,
                $storage->return_type ?? Type::getMixed(),
                $storage->capabilities,
                $storage->byref_uses,
                callable_id: $c->closure_id,
            );
        }

        if ($c->fqcln !== null) {
            return self::resolveStaticMethodClosure($codebase, $c->fqcln, $c->name);
        }

        $closure = CallableTypeComparator::getClosureFromFunctionId($codebase, $c->name, $statements_analyzer);

        // the global function is called only if the namespace does not declare one of that name
        if (!$closure
            && $c->global_fallback_name !== null
            && !$codebase->functions->isDeclaredInCode($c->name, $codebase->scanner)
            && !$codebase->functions->hasStubbedFunction($c->name)
        ) {
            $closure = CallableTypeComparator::getClosureFromFunctionId(
                $codebase,
                $c->global_fallback_name,
                $statements_analyzer,
            );
        }

        return $closure ?? new TClosure();
    }

    /**
     * Like the closure that a static method call with a first-class callable creates
     */
    private static function resolveStaticMethodClosure(Codebase $codebase, string $fqcln, string $name): TClosure
    {
        if (!$codebase->classlikes->classOrInterfaceOrEnumExists($fqcln)
            && !$codebase->classlikes->traitExists($fqcln)
        ) {
            return new TClosure();
        }

        $method_id = new MethodIdentifier($fqcln, strtolower($name));
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null) {
            return new TClosure();
        }

        // getMethodReturnType() replaces it with the class declaring the method
        $self_class = $fqcln;

        $expanded = TypeExpander::expandUnion(
            $codebase,
            new Union([new TClosure(
                array_values($codebase->getMethodParams($method_id)),
                $codebase->getMethodReturnType($method_id, $self_class),
                $codebase->methods->getStorage($declaring_method_id)->capabilities,
            )]),
            $declaring_method_id->fq_class_name,
            $fqcln,
            $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name)->parent_class,
            false,
            false,
            true,
        )->getSingleAtomic();

        return $expanded instanceof TClosure ? $expanded : new TClosure();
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
