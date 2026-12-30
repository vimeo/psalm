<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\InvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_any;
use function array_combine;
use function array_fill;
use function count;

/**
 * @internal
 */
final class ArrayCombineReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_combine'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        // an unpacked argument may give several
        if (array_any($call_args, static fn(Arg $arg): bool => $arg->unpack)) {
            return null;
        }
        if (!$statements_source instanceof StatementsAnalyzer
            || count($call_args) < 2
        ) {
            return Type::getNever();
        }

        if (!$keys_type = $statements_source->node_data->getType($call_args[0]->value)) {
            return null;
        }
        if (!$keys_type->isArray()) {
            return null;
        }

        $keys = $keys_type->getArray();
        $are_keys_ordered = self::isOrderKnown($keys);
        if ($keys instanceof TArray && $keys->isEmptyArray()) {
            $keys = [];
        } elseif (!$keys instanceof TKeyedArray || $keys->fallback_params) {
            return null;
        } else {
            $keys = $keys->properties;
        }

        if (!$values_type = $statements_source->node_data->getType($call_args[1]->value)) {
            return null;
        }
        if (!$values_type->isArray()) {
            return null;
        }

        $values = $values_type->getArray();
        $are_values_ordered = self::isOrderKnown($values);
        if ($values instanceof TArray && $values->isEmptyArray()) {
            $values = [];
        } elseif (!$values instanceof TKeyedArray || $values->fallback_params) {
            return null;
        } else {
            $values = $values->properties;
        }


        $keys_array = [];
        $is_list = true;
        $prev_key = -1;
        foreach ($keys as $key) {
            if (($key->flags & Union::POSSIBLY_UNDEFINED) !== 0) {
                return null;
            }
            if ($key->isSingleIntLiteral()) {
                $key = $key->getSingleIntLiteral()->value;
                $keys_array []= $key;
                if ($is_list && $key-1 !== $prev_key) {
                    $is_list = false;
                }
                $prev_key = $key;
            } elseif ($key->isSingleStringLiteral()) {
                $keys_array []= $key->getSingleStringLiteral()->value;
                $is_list = false;
            } else {
                return null;
            }
        }

        foreach ($values as $value) {
            if (($value->flags & Union::POSSIBLY_UNDEFINED) !== 0) {
                return null;
            }
        }

        if (count($keys_array) !== count($values)) {
            IssueBuffer::maybeAdd(
                new InvalidArgument(
                    'The keys array ' . $keys_type->getId() . ' must have exactly the same '
                    . 'number of elements as the values array '
                            . $values_type->getId(),
                    $event->getCodeLocation(),
                    'array_combine',
                ),
                $statements_source->getSuppressedIssues(),
            );
            return $statements_source->getCodebase()->analysis_php_version_id >= 8_00_00
                ? Type::getNever()
                : Type::getFalse();
        }

        if (!$are_keys_ordered || !$are_values_ordered) {
            // any value may be under any key
            $value_type = Type::getNever();
            foreach ($values as $value) {
                $value_type = Type::combineUnionTypes($value_type, $value, $statements_source->getCodebase());
            }

            $values = array_fill(0, count($values), $value_type);
            $is_list = $is_list && $are_keys_ordered;
        }

        $result = array_combine(
            $keys_array,
            $values,
        );

        if ($result === []) {
            return Type::getEmptyArray();
        }

        return new Union([TKeyedArray::make($result, null, null, $is_list)]);
    }

    /**
     * A shape of several keys that is not a list doesn't fix their order
     *
     * @psalm-pure
     */
    private static function isOrderKnown(Atomic $array): bool
    {
        return !$array instanceof TKeyedArray || $array->is_list || count($array->properties) === 1;
    }
}
