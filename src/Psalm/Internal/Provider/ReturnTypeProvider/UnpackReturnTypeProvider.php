<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function array_key_first;
use function array_pop;
use function count;
use function end;
use function explode;
use function is_int;
use function preg_match;
use function str_contains;

/**
 * @internal
 */
final class UnpackReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * A code, its repeater and the name of its values. `<` and `>` are the start of a name or, in later PHP versions,
     * the byte order of the code.
     */
    private const ELEMENT = '~^([aAZhHcCsSnviIlLNVqQJPfgGdeExX@])(\*|\d+)?((?![<>])[^/]{0,200})$~D';

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['unpack'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $format_type = null;

        foreach ($event->getCallArgs() as $i => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name === null ? $i === 0 : $arg->name->name === 'format') {
                $format_type = $statements_source->getNodeTypeProvider()->getType($arg->value);
            }
        }

        if ($format_type === null) {
            return null;
        }

        $max_shape_size = $statements_source->getCodebase()->config->max_shaped_array_size;
        $return_type = new Union([new TFalse()]);

        foreach ($format_type->getAtomicTypes() as $format) {
            $array = $format instanceof TLiteralString ? self::getArray($format->value, $max_shape_size) : null;

            if ($array === null) {
                return null;
            }

            $return_type = Type::combineUnionTypes($return_type, new Union([$array]));
        }

        // it only returns false when the data is too short for the format
        return $return_type->setProperties(['ignore_falsable_issues' => true]);
    }

    /**
     * @return TKeyedArray|TArray|null null if the format is invalid
     * @psalm-pure
     */
    private static function getArray(string $format, int $max_shape_size): TKeyedArray|TArray|null
    {
        $elements = explode('/', $format);

        if (end($elements) === '') {
            array_pop($elements);
        }

        $properties = [];
        $other_keys = null;
        $other_values = null;

        foreach ($elements as $element) {
            if (!preg_match(self::ELEMENT, $element, $matches)) {
                return null;
            }

            [, $code, $repeater, $name] = $matches;

            // these move in the data
            if (str_contains('xX@', $code)) {
                continue;
            }

            // the repeater of these is the length of their only value
            $is_string = str_contains('aAZhH', $code);
            $value_type = match (true) {
                $is_string => Type::getString(),
                str_contains('fgGdeE', $code) => Type::getFloat(),
                default => Type::getInt(),
            };

            if ($is_string || $repeater === '' || ($repeater !== '*' && (int) $repeater === 1)) {
                $properties[$name === '' ? 1 : $name] = $value_type;
                continue;
            }

            if ($repeater !== '*' && count($properties) + (int) $repeater <= $max_shape_size) {
                for ($i = 1; $i <= (int) $repeater; ++$i) {
                    $properties[$name . $i] = $value_type;
                }
                continue;
            }

            // as in any array, `-` followed by 1 is the integer -1
            $has_int_keys = is_int(array_key_first([$name . '1' => true]));

            foreach ($properties as $key => $type) {
                if (is_int($key) === $has_int_keys) {
                    $properties[$key] = Type::combineUnionTypes($type, $value_type);
                }
            }

            $other_keys = Type::combineUnionTypes($other_keys, $has_int_keys ? Type::getInt() : Type::getString());
            $other_values = Type::combineUnionTypes($other_values, $value_type);
        }

        $others = $other_keys !== null && $other_values !== null ? [$other_keys, $other_values] : null;

        if ($properties === []) {
            return $others === null ? Type::getEmptyArrayAtomic() : new TArray($others);
        }

        return TKeyedArray::make($properties, null, $others);
    }
}
