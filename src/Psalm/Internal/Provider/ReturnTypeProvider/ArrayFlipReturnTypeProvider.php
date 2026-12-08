<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyArray;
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
                foreach ($array->properties as $key => $value_type) {
                    $literal = $value_type->isSingleIntLiteral()
                        ? $value_type->getSingleIntLiteral()->value
                        : $value_type->getSingleStringLiteral()->value;
                    // PHP casts decimal int strings to int keys
                    if (!is_int($literal)) {
                        $int_key = ArrayAnalyzer::getLiteralArrayKeyInt($literal);
                        if ($int_key !== false) {
                            $literal = $int_key;
                        }
                    }
                    $flipped_value = new Union([is_int($key)
                        ? new TLiteralInt($key)
                        : TLiteralString::make($key)]);
                    $properties[$literal] = $flipped_value->setPossiblyUndefined(
                        $value_type->possibly_undefined,
                    );
                }
                return new Union([TKeyedArray::make(
                    $properties,
                    null,
                    null,
                    false,
                )]);
            }
        }

        // generic path: the result keys are the input values that can actually
        // be flipped (intersected with array-key), the result values the input
        // keys; when nothing can flip the runtime result is an empty array
        if ($array instanceof TKeyedArray) {
            $value_type = $array->getGenericValueType();
            $key_type = $array->getGenericKeyType();
            // non-empty input requires a sealed shape (unsealed shapes accept
            // empty arrays, e.g. list<string> matches []) with at least one
            // required entry — the empty sealed shape already returned above
            $non_empty_input = false;
            if ($array->fallback_params === null) {
                foreach ($array->properties as $property_type) {
                    if (!$property_type->possibly_undefined) {
                        $non_empty_input = true;
                        break;
                    }
                }
            }
        } else {
            $value_type = $array->type_params[1];
            $key_type = $array->type_params[0];
            $non_empty_input = $array instanceof TNonEmptyArray;
        }

        $flippable = Type::intersectUnionTypes($value_type, $array_key, $codebase);
        if ($flippable === null || $flippable->isNever()) {
            return Type::getEmptyArray();
        }
        // keys undergo the usual PHP array key casts, e.g. decimal int
        // strings become ints
        $flippable = ArrayAnalyzer::castArrayKeyType($flippable);

        // the flip of a non-empty input is itself non-empty only when every
        // value is flippable; otherwise entries may be skipped at runtime
        $non_empty = $non_empty_input
            && $codebase->isTypeContainedByType($value_type, $array_key);

        return new Union([$non_empty
            ? new TNonEmptyArray([$flippable, $key_type])
            : new TArray([$flippable, $key_type])]);
    }
}
