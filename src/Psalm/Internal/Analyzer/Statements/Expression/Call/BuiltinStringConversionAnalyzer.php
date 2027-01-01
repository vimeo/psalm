<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Type;
use Psalm\Type\Union;

use function array_column;
use function array_slice;
use function count;
use function in_array;
use function is_int;

use const SORT_ASC;
use const SORT_DESC;
use const SORT_FLAG_CASE;
use const SORT_NATURAL;
use const SORT_REGULAR;
use const SORT_STRING;

/**
 * The `__toString()` calls of the builtins that convert the objects they are given to strings
 *
 * @internal
 */
final class BuiltinStringConversionAnalyzer
{
    /**
     * Builtins comparing their needle loosely to the values of their haystack, unless their third argument (strict)
     * is true: [haystack offset, needle offset]
     */
    public const LOOSE_SEARCH_ARGS = [
        'in_array' => [[1, 'haystack'], [0, 'needle']],
        'array_search' => [[1, 'haystack'], [0, 'needle']],
        'array_keys' => [[0, 'array'], [1, 'filter_value']],
    ];

    /**
     * Builtins converting the values of array arguments to strings: the [offset, name] of each such argument, or the
     * number of trailing arguments (callbacks) that aren't
     */
    private const STRING_CONVERTED_VALUES_ARGS = [
        'implode' => 0,
        'join' => 0,
        'natsort' => [[0, 'array']],
        'natcasesort' => [[0, 'array']],
        'array_diff' => 0,
        'array_diff_assoc' => 0,
        'array_diff_uassoc' => 1,
        'array_intersect' => 0,
        'array_intersect_assoc' => 0,
        'array_intersect_uassoc' => 1,
        'array_fill_keys' => [[0, 'keys']],
        'strtr' => [[1, 'from']],
        'collator_sort' => [[1, 'array']],
        'collator_asort' => [[1, 'array']],
    ];

    /**
     * Builtins comparing the values of their first argument as their second one (flags) says: [default flags]
     */
    private const SORT_FLAGS_DEFAULTS = [
        'array_unique' => SORT_STRING,
        'sort' => SORT_REGULAR,
        'rsort' => SORT_REGULAR,
        'asort' => SORT_REGULAR,
        'arsort' => SORT_REGULAR,
    ];

    /**
     * The value of `SORT_LOCALE_STRING`, which is deprecated since PHP 8.6: reading it would emit a deprecation.
     */
    private const SORT_LOCALE_STRING = 5;

    /**
     * A builtin converting a value, or the values of its arrays, to strings calls their objects' __toString
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        Context $context,
        string $function_id,
    ): void {
        if (isset(self::LOOSE_SEARCH_ARGS[$function_id])) {
            self::analyzeLooseSearch(
                $statements_analyzer,
                $stmt,
                $context,
                ...self::LOOSE_SEARCH_ARGS[$function_id],
            );

            return;
        }

        if ($function_id === 'strval') {
            $value_arg = ArgumentsAnalyzer::getArgByPositionOrName($stmt->getArgs(), 0, 'value', stop_at_unpack: false);
            $value_type = $value_arg ? $statements_analyzer->node_data->getType($value_arg->value) : null;

            if ($value_arg && $value_type && $value_type->hasObjectType()) {
                self::chargeToString($statements_analyzer, $context, $value_type, $value_arg->value);
            }

            return;
        }

        if ($function_id === 'max' || $function_id === 'min') {
            // a single argument is an array of the compared values, and so is an unpacked one
            $args = $stmt->getArgs();
            $compared = [];

            foreach ($args as $arg) {
                $type = $statements_analyzer->node_data->getType($arg->value);

                if ($type && ($arg->unpack || count($args) === 1)) {
                    $type = CastAnalyzer::getArrayValueType($type);
                }

                if (!$type) {
                    return;
                }

                $compared[] = [$arg, $type];
            }

            // compared like SORT_REGULAR does, an object is only converted to be compared to a string
            if (!$compared
                || !CastAnalyzer::mayBeString(Type::combineUnionTypeArray(array_column($compared, 1), null))
            ) {
                return;
            }

            foreach ($compared as [$arg, $type]) {
                if ($type->hasObjectType()) {
                    self::chargeToString($statements_analyzer, $context, $type, $arg->value);
                }
            }

            return;
        }

        if ($function_id === 'array_multisort') {
            self::analyzeMultisort($statements_analyzer, $stmt, $context);

            return;
        }

        // compared with SORT_REGULAR, an object is only converted to be compared to a string
        $only_compared_to_strings = false;
        // whether the values of an unpacked argument are each an argument whose values are converted
        $unpacked_values_are_converted = false;

        if (isset(self::SORT_FLAGS_DEFAULTS[$function_id])) {
            $flags = self::SORT_FLAGS_DEFAULTS[$function_id];
            $flags_arg = ArgumentsAnalyzer::getArgByPositionOrName($stmt->getArgs(), 1, 'flags', stop_at_unpack: false);

            if ($flags_arg) {
                $flags_type = $statements_analyzer->node_data->getType($flags_arg->value);
                // flags that aren't known may be SORT_STRING
                $flags = $flags_type && $flags_type->isSingleIntLiteral()
                    ? $flags_type->getSingleIntLiteral()->value & ~SORT_FLAG_CASE
                    : SORT_STRING;
            }

            if (!in_array($flags, [SORT_STRING, self::SORT_LOCALE_STRING, SORT_NATURAL, SORT_REGULAR], true)) {
                return;
            }

            $only_compared_to_strings = $flags === SORT_REGULAR;
            $array_arg = ArgumentsAnalyzer::getArgByPositionOrName($stmt->getArgs(), 0, 'array', stop_at_unpack: false);
            $array_args = $array_arg ? [$array_arg] : [];
        } elseif (isset(self::STRING_CONVERTED_VALUES_ARGS[$function_id])) {
            $converted_args = self::STRING_CONVERTED_VALUES_ARGS[$function_id];

            if (is_int($converted_args)) {
                $args = $stmt->getArgs();
                $array_args = array_slice($args, 0, count($args) - $converted_args);
                // with callbacks at the end, which of the unpacked values are arrays to convert isn't known
                $unpacked_values_are_converted = $converted_args === 0;
            } else {
                $array_args = [];

                foreach ($converted_args as [$offset, $name]) {
                    $array_arg = ArgumentsAnalyzer::getArgByPositionOrName(
                        $stmt->getArgs(),
                        $offset,
                        $name,
                        stop_at_unpack: false,
                    );

                    if ($array_arg) {
                        $array_args[] = $array_arg;
                    }
                }
            }
        } else {
            return;
        }

        foreach ($array_args as $array_arg) {
            $array_type = $statements_analyzer->node_data->getType($array_arg->value);

            if ($array_arg->unpack) {
                if (!$unpacked_values_are_converted) {
                    continue;
                }

                $array_type = CastAnalyzer::getArrayValueType($array_type);
            }

            $value_type = CastAnalyzer::getArrayValueType($array_type);

            if (!$value_type
                || !$value_type->hasObjectType()
                || ($only_compared_to_strings && !CastAnalyzer::mayBeString($value_type))
            ) {
                continue;
            }

            self::chargeToString($statements_analyzer, $context, $value_type, $array_arg->value);
        }
    }

    /**
     * A loose search converts with its __toString an object needle compared to strings, and object values compared to
     * a string needle
     *
     * @param array{int, string} $haystack_param
     * @param array{int, string} $needle_param
     */
    private static function analyzeLooseSearch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        Context $context,
        array $haystack_param,
        array $needle_param,
    ): void {
        $args = $stmt->getArgs();
        $haystack_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, ...$haystack_param, stop_at_unpack: false);
        $needle_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, ...$needle_param, stop_at_unpack: false);
        $strict_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 2, 'strict', stop_at_unpack: false);

        if (!$haystack_arg || !$needle_arg) {
            return;
        }

        if ($strict_arg && $statements_analyzer->node_data->getType($strict_arg->value)?->isTrue()) {
            return;
        }

        $needle_type = $statements_analyzer->node_data->getType($needle_arg->value);

        if (!$needle_type) {
            return;
        }

        $haystack_values = CastAnalyzer::getArrayValueType(
            $statements_analyzer->node_data->getType($haystack_arg->value),
        );

        if ($needle_type->hasObjectType() && (!$haystack_values || CastAnalyzer::mayBeString($haystack_values))) {
            self::chargeToString($statements_analyzer, $context, $needle_type, $needle_arg->value);
        }

        if ($haystack_values && $haystack_values->hasObjectType() && CastAnalyzer::mayBeString($needle_type)) {
            self::chargeToString($statements_analyzer, $context, $haystack_values, $haystack_arg->value);
        }
    }

    /**
     * array_multisort() compares the values of each array as the flags after it say, SORT_REGULAR by default
     */
    private static function analyzeMultisort(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        Context $context,
    ): void {
        /** @var list<array{PhpParser\Node\Arg, Union, non-empty-list<int>}> $arrays */
        $arrays = [];

        foreach ($stmt->getArgs() as $arg) {
            // which of the unpacked values are arrays, orders or flags isn't known
            if ($arg->unpack) {
                return;
            }

            $type = $statements_analyzer->node_data->getType($arg->value);

            if (!$type) {
                continue;
            }

            $value_type = CastAnalyzer::getArrayValueType($type);

            if ($value_type) {
                $arrays[] = [$arg, $value_type, [SORT_REGULAR]];
            } elseif ($arrays !== []) {
                $last = count($arrays) - 1;

                if (!$type->allIntLiterals()) {
                    // flags that aren't known may be SORT_STRING
                    $arrays[$last][2] = [SORT_STRING];
                    continue;
                }

                $possible_flags = [];

                foreach ($type->getLiteralInts() as $literal) {
                    if ($literal->value === SORT_ASC || $literal->value === SORT_DESC) {
                        // an order leaves the flags as they are
                        $possible_flags = [...$possible_flags, ...$arrays[$last][2]];
                    } else {
                        $possible_flags[] = $literal->value & ~SORT_FLAG_CASE;
                    }
                }

                if ($possible_flags !== []) {
                    $arrays[$last][2] = $possible_flags;
                }
            }
        }

        foreach ($arrays as [$arg, $value_type, $possible_flags]) {
            if (!$value_type->hasObjectType()) {
                continue;
            }

            foreach ($possible_flags as $flags) {
                if ($flags === SORT_REGULAR
                    ? CastAnalyzer::mayBeString($value_type)
                    : in_array($flags, [SORT_STRING, self::SORT_LOCALE_STRING, SORT_NATURAL], true)
                ) {
                    self::chargeToString($statements_analyzer, $context, $value_type, $arg->value);
                    break;
                }
            }
        }
    }

    private static function chargeToString(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $type,
        PhpParser\Node\Expr $expr,
    ): void {
        CastAnalyzer::castStringAttempt($statements_analyzer, $context, $type, $expr, false);
    }
}
