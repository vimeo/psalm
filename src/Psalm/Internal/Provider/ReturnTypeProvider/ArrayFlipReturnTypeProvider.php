<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function count;
use function is_int;

/**
 * array_flip() only flips integer and string values at runtime; anything else
 * raises a warning and is skipped. The keys of the result therefore always
 * come from the input values intersected with array-key, never from the
 * unbounded input value type.
 *
 * @internal
 */
final class ArrayFlipReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_flip'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if (!$statements_source instanceof StatementsAnalyzer
            || count($call_args) !== 1
            || $call_args[0]->unpack
        ) {
            return null;
        }

        $array_type = $statements_source->node_data->getType($call_args[0]->value);
        if (!$array_type || !$array_type->isArray()) {
            return null;
        }

        $array = $array_type->getArray();
        if (!$array instanceof TArray && !$array instanceof TKeyedArray) {
            return null;
        }
        if ($array instanceof TArray && $array->isEmptyArray()) {
            return $array_type;
        }

        $codebase = $statements_source->getCodebase();
        $array_key = Type::getArrayKey();

        if ($array instanceof TKeyedArray && !$array->fallback_params) {
            $all_literals = true;
            foreach ($array->properties as $value_type) {
                if (!$value_type->isSingleIntLiteral() && !$value_type->isSingleStringLiteral()) {
                    $all_literals = false;
                    break;
                }
            }
            if ($all_literals) {
                // every value is a literal integer or string, so the flip is
                // exact: literal values become the keys, the original keys the
                // values
                $properties = [];
                $class_strings = [];
                foreach ($array->properties as $key => $value_type) {
                    $value_atomic = $value_type->isSingleIntLiteral()
                        ? $value_type->getSingleIntLiteral()
                        : $value_type->getSingleStringLiteral();
                    $literal = $value_atomic->value;
                    // PHP casts decimal int strings to int keys
                    if (!is_int($literal)) {
                        $int_key = ArrayAnalyzer::getLiteralArrayKeyInt($literal);
                        if ($int_key !== false) {
                            $literal = $int_key;
                        }
                    }
                    $flipped_value = new Union([is_int($key)
                        ? new TLiteralInt($key)
                        : (isset($array->class_strings[$key])
                            ? new TLiteralClassString($key)
                            : Type::getAtomicStringFromLiteral($key))]);
                    $flipped_value = $flipped_value->setPossiblyUndefined(
                        $value_type->possibly_undefined,
                    );
                    if (isset($properties[$literal])) {
                        if (!$value_type->possibly_undefined && $array->is_list) {
                            // a list's property order is the runtime order, so
                            // a later entry that is always present wins there;
                            // other shapes don't encode the order their entries
                            // were inserted in
                            $properties[$literal] = $flipped_value;
                        } else {
                            // the runtime value is either entry's, and the key
                            // is absent only when every entry that could produce
                            // it is absent
                            $combined = Type::combineUnionTypes(
                                $properties[$literal]->setPossiblyUndefined(false),
                                $flipped_value->setPossiblyUndefined(false),
                            );
                            $properties[$literal] = $combined->setPossiblyUndefined(
                                $properties[$literal]->possibly_undefined && $value_type->possibly_undefined,
                            );
                        }
                    } else {
                        $properties[$literal] = $flipped_value;
                    }
                    if (!is_int($literal) && $value_atomic instanceof TLiteralClassString) {
                        $class_strings[$literal] = true;
                    }
                }
                $flipped = TKeyedArray::make(
                    $properties,
                    $class_strings ?: null,
                    null,
                    false,
                );
                if ($flipped instanceof TKeyedArray && $array->isNonEmpty()) {
                    // every value is a literal, so nothing is skipped at runtime
                    // and a non-empty input always flips to a non-empty result
                    $flipped = $flipped->setNonEmpty();
                }
                return new Union([$flipped]);
            }
        }

        // generic path: the result keys are the input values that can actually
        // be flipped (intersected with array-key), the result values the input
        // keys; when nothing can flip the runtime result is an empty array
        if ($array instanceof TKeyedArray) {
            $value_type = $array->getGenericValueType();
            $key_type = $array->getGenericKeyType();
            // isNonEmpty() covers sealed shapes with a required entry as well
            // as non-empty unsealed shapes like non-empty-list<string>; plain
            // unsealed shapes (list<string>) can still be empty at runtime
            $non_empty_input = $array->isNonEmpty();
        } else {
            $value_type = $array->type_params[1];
            $key_type = $array->type_params[0];
            $non_empty_input = $array instanceof TNonEmptyArray;
        }

        $flippable = self::getFlippableKeys($value_type, $array_key, $codebase);
        if ($flippable === null) {
            return Type::getEmptyArray();
        }
        // keys undergo the usual PHP array key casts, e.g. decimal int
        // strings become ints
        $flippable = ArrayAnalyzer::castArrayKeyType($flippable);

        $key_type = ArrayAnalyzer::getReadKeyType($key_type);

        // the flip of a non-empty input is itself non-empty only when every
        // value is flippable; otherwise entries may be skipped at runtime
        $non_empty = $non_empty_input && self::allValuesFlippable($value_type);

        return new Union([$non_empty
            ? new TNonEmptyArray([$flippable, $key_type])
            : new TArray([$flippable, $key_type])]);
    }

    /**
     * The part of a value type that array_flip() can actually flip. Floats and
     * non-numeric-string scalars never become keys, so the intersection with
     * array-key must not treat ints as contained by floats, and numeric — which
     * includes floats — only contributes its int and numeric-string parts.
     * Templates flip according to their bound: kept as-is when the bound is
     * entirely flippable, narrowed to the flippable part of the bound when it
     * only overlaps.
     */
    private static function getFlippableKeys(Union $value_type, Union $array_key, Codebase $codebase): ?Union
    {
        $ordinary = [];
        $flippable = null;
        foreach ($value_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTemplateParam) {
                if (self::allValuesFlippable($atomic->as)) {
                    // every value of the template can flip, so the result keys
                    // keep the template type; the array key casts apply to it
                    // the same way they apply to the values at runtime
                    $flippable = $flippable === null
                        ? new Union([$atomic])
                        : Type::combineUnionTypes($flippable, new Union([$atomic]));
                    continue;
                }
                $bound_flippable = self::getFlippableKeys($atomic->as, $array_key, $codebase);
                if ($bound_flippable === null) {
                    continue;
                }
                // only part of the bound can flip: the keys stay the template,
                // narrowed to the flippable part of its bound
                $narrowed = new Union([$atomic->replaceAs($bound_flippable)]);
                $flippable = $flippable === null
                    ? $narrowed
                    : Type::combineUnionTypes($flippable, $narrowed);
                continue;
            }
            if ($atomic instanceof TNumeric) {
                $ordinary[] = new TInt();
                $ordinary[] = new TNumericString();
                continue;
            }
            $ordinary[] = $atomic;
        }

        if ($ordinary !== []) {
            $ordinary_type = new Union($ordinary);
            $ordinary_flippable = Type::intersectUnionTypes(
                $ordinary_type,
                $array_key,
                $codebase,
                false,
                false,
            );
            if ($ordinary_flippable !== null && !$ordinary_flippable->isNever()) {
                $flippable = $flippable === null
                    ? $ordinary_flippable
                    : Type::combineUnionTypes($flippable, $ordinary_flippable);
            }
        }

        return $flippable;
    }

    /**
     * Whether every value of the type can be flipped, strictly: ints and
     * strings only, templates according to their bound.
     *
     * @psalm-pure
     */
    private static function allValuesFlippable(Union $value_type): bool
    {
        foreach ($value_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TInt || $atomic instanceof TString || $atomic instanceof TArrayKey) {
                continue;
            }
            if ($atomic instanceof TTemplateParam && self::allValuesFlippable($atomic->as)) {
                continue;
            }
            return false;
        }
        return true;
    }
}
