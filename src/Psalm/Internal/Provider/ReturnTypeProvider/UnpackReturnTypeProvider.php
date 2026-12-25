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

use function array_pop;
use function count;
use function end;
use function explode;
use function is_int;
use function ltrim;
use function preg_match;
use function strlen;

/**
 * @internal
 */
final class UnpackReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * A code, its repeater and the name of its values. `<` and `>` give the byte order of the code in the PHP versions
     * that support it, and start the name in the others.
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
        $has_offset = false;

        foreach ($event->getCallArgs() as $i => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name === null ? $i === 0 : $arg->name->name === 'format') {
                $format_type = $statements_source->getNodeTypeProvider()->getType($arg->value);
            } elseif ($arg->name === null ? $i === 2 : $arg->name->name === 'offset') {
                $has_offset = true;
            }
        }

        if ($format_type === null) {
            return null;
        }

        $codebase = $statements_source->getCodebase();
        $config = $codebase->config;
        // before PHP 8.0, an offset outside of the data returns false
        $return_type = $has_offset && $codebase->analysis_php_version_id < 8_00_00 ? Type::getFalse() : null;

        foreach ($format_type->getAtomicTypes() as $format) {
            $array = $format instanceof TLiteralString
                ? self::getArray($format->value, $config->max_shaped_array_size)
                : null;

            if ($array === null) {
                return null;
            }

            $return_type = Type::combineUnionTypes($return_type, $array);
        }

        return $return_type->setProperties(['ignore_falsable_issues' => $config->ignore_internal_falsable_issues]);
    }

    /**
     * @return Union|null null if the format is invalid
     */
    private static function getArray(string $format, int $max_shape_size): ?Union
    {
        $elements = explode('/', $format);

        if (end($elements) === '') {
            array_pop($elements);
        }

        $properties = [];
        $other_keys = null;
        $other_values = null;
        $may_fail = false;

        foreach ($elements as $element) {
            if (!preg_match(self::ELEMENT, $element, $matches)) {
                return null;
            }

            [, $code, $repeater, $name] = $matches;

            // the data may be too short for the values, and a repeater past the largest integer fails
            if ($repeater !== '*'
                && (strlen(ltrim($repeater, '0')) > 9
                    || ($code !== 'X' && $code !== '@' && ($repeater === '' || (int) $repeater !== 0)))
            ) {
                $may_fail = true;
            }

            $value_type = match ($code) {
                // these move in the data
                'x', 'X', '@' => null,
                // the repeater of these is the length of their only value
                'a', 'A', 'Z', 'h', 'H' => Type::getString(),
                'f', 'g', 'G', 'd', 'e', 'E' => Type::getFloat(),
                'C' => Type::getIntRange(0, 255),
                'c' => Type::getIntRange(-128, 127),
                'n', 'v', 'S' => Type::getIntRange(0, 65_535),
                's' => Type::getIntRange(-32_768, 32_767),
                'N', 'V', 'L', 'I' => Type::getIntRange(0, 4_294_967_295),
                'l', 'i' => Type::getIntRange(-2_147_483_648, 2_147_483_647),
                default => Type::getInt(),
            };

            if ($value_type === null) {
                continue;
            }

            if ($value_type->hasString() || $repeater === '' || ($repeater !== '*' && (int) $repeater === 1)) {
                $properties[$name === '' ? 1 : $name] = $value_type;
                continue;
            }

            if ($repeater !== '*' && count($properties) + (int) $repeater <= $max_shape_size) {
                for ($i = 1; $i <= (int) $repeater; ++$i) {
                    $properties[$name . $i] = $value_type;
                }
                continue;
            }

            // as in any array, a name and a number make an integer key when they read as one: `-` and 1 make -1
            // past the largest integer, the keys are strings
            $may_pass_the_largest_int = (bool) preg_match('~^-?[1-9]\d{8,}$~D', $name);
            $int_keys = $may_pass_the_largest_int || preg_match('~^-?([1-9]\d{0,7})?$~D', $name);
            $string_keys = !$int_keys || $may_pass_the_largest_int;

            foreach ($properties as $key => $type) {
                if (is_int($key) ? $int_keys : $string_keys) {
                    $properties[$key] = Type::combineUnionTypes($type, $value_type);
                }
            }

            $other_keys = Type::combineUnionTypes(
                $other_keys,
                $string_keys ? ($int_keys ? Type::getArrayKey() : Type::getString()) : Type::getInt(),
            );
            $other_values = Type::combineUnionTypes($other_values, $value_type);
        }

        $others = $other_keys !== null && $other_values !== null ? [$other_keys, $other_values] : null;

        $array = match (true) {
            $properties !== [] => TKeyedArray::make($properties, null, $others),
            $others !== null => new TArray($others),
            default => Type::getEmptyArrayAtomic(),
        };

        return new Union($may_fail ? [$array, new TFalse()] : [$array]);
    }
}
