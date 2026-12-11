<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function in_array;
use function strtolower;

/**
 * `===` and strcmp() return as soon as two strings differ, so comparing a secret takes a time that tells how much of it
 * the other string matches, and an attacker can guess the secret byte by byte. The strings compared are sinks of
 * secrets (see TaintFlowGraph::connectTimingComparisons()). hash_equals() takes the same time whatever the strings are:
 * it is only recorded for the MACs it checks, whose key must not be written in the code (see
 * HardcodedSecrets).
 *
 * @internal
 */
final class TimingComparisonAnalyzer
{
    /**
     * The functions comparing two of their arguments byte by byte => the names (null if variadic) and offsets of
     * their parameters, and whether each is an array of the strings compared
     */
    private const COMPARING_FUNCTIONS = [
        'array_diff' => ['array', null, 0, 1, true, true],
        'array_intersect' => ['array', null, 0, 1, true, true],
        'array_keys' => ['filter_value', 'array', 1, 0, false, true],
        'array_search' => ['needle', 'haystack', 0, 1, false, true],
        'in_array' => ['needle', 'haystack', 0, 1, false, true],
        'levenshtein' => ['string1', 'string2', 0, 1, false, false],
        'similar_text' => ['string1', 'string2', 0, 1, false, false],
        'str_ends_with' => ['needle', 'haystack', 1, 0, false, false],
        'str_starts_with' => ['needle', 'haystack', 1, 0, false, false],
        'strcasecmp' => ['string1', 'string2', 0, 1, false, false],
        'strcmp' => ['string1', 'string2', 0, 1, false, false],
        'strcoll' => ['string1', 'string2', 0, 1, false, false],
        'strnatcasecmp' => ['string1', 'string2', 0, 1, false, false],
        'strnatcmp' => ['string1', 'string2', 0, 1, false, false],
        'strncasecmp' => ['string1', 'string2', 0, 1, false, false],
        'strncmp' => ['string1', 'string2', 0, 1, false, false],
        'substr_compare' => ['needle', 'haystack', 1, 0, false, false],
    ];

    private const COMPARING_OPERATORS = ['===', '!==', '==', '!=', '<=>'];

    /** The comparisons of two strings for equality, which may check a MAC (see HardcodedSecrets) */
    private const EQUALITY_COMPARISONS = ['===', '!==', '==', '!=', 'strcmp', 'strcasecmp', 'hash_equals'];

    /** The functions comparing two strings in a constant time, as COMPARING_FUNCTIONS */
    private const CONSTANT_TIME_FUNCTIONS = [
        'hash_equals' => ['known_string', 'user_string', 0, 1, false, false],
    ];

    public static function analyzeBinaryOp(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
    ): void {
        $operator = $stmt->getOperatorSigil();

        if (in_array($operator, self::COMPARING_OPERATORS, true)) {
            self::analyzeComparison($statements_analyzer, $stmt, $operator, $stmt->left, $stmt->right);
        }
    }

    public static function analyzeComparison(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $comparison,
        string $operator,
        PhpParser\Node\Expr $first,
        PhpParser\Node\Expr $second,
    ): void {
        $first_type = $statements_analyzer->node_data->getType($first);
        $second_type = $statements_analyzer->node_data->getType($second);

        if ($first_type && $second_type) {
            self::addComparison(
                $statements_analyzer,
                $comparison,
                $operator,
                [[$first_type, false]],
                [[$second_type, false]],
            );
        }
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function analyzeFunctionCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        array $args,
    ): void {
        $function_id = strtolower($function_id);
        $is_constant_time = isset(self::CONSTANT_TIME_FUNCTIONS[$function_id]);
        $params = self::COMPARING_FUNCTIONS[$function_id] ?? self::CONSTANT_TIME_FUNCTIONS[$function_id] ?? null;
        if ($params === null) {
            return;
        }

        [$first_name, $second_name, $first_offset, $second_offset, $is_first_array, $is_second_array] = $params;

        $first = self::getArgTypes($statements_analyzer, $args, $first_offset, $first_name);
        $second = self::getArgTypes($statements_analyzer, $args, $second_offset, $second_name);

        foreach ($first as $i => [$type, $is_array]) {
            $first[$i] = [$type, $is_array || $is_first_array];
        }

        foreach ($second as $i => [$type, $is_array]) {
            $second[$i] = [$type, $is_array || $is_second_array];
        }

        self::addComparison($statements_analyzer, $stmt, $function_id, $first, $second, $is_constant_time);
    }

    /**
     * @param list<array{Union, bool}> $first the types the operand may be of, or that of an array with the operand as
     *                                        one of its values
     * @param list<array{Union, bool}> $second
     */
    private static function addComparison(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $comparison,
        string $label,
        array $first,
        array $second,
        bool $is_constant_time = false,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($graph === null) {
            return;
        }

        $first_paths = self::getPaths($first, $second);
        $second_paths = self::getPaths($second, $first);

        if ($first_paths === [] && $second_paths === []) {
            return;
        }

        $location = new CodeLocation($statements_analyzer->getSource(), $comparison);

        $graph->addTimingComparison(
            [DataFlowNode::getForAssignment($label . '#1', $location), $first_paths],
            [DataFlowNode::getForAssignment($label . '#2', $location), $second_paths],
            $is_constant_time,
            in_array($label, self::EQUALITY_COMPARISONS, true),
        );
    }

    /**
     * The types of the paths into the sink of an operand compared with $other, by the ids of the nodes they are from
     *
     * @param list<array{Union, bool}> $operand
     * @param list<array{Union, bool}> $other
     * @return array<string, non-empty-list<string>>
     * @psalm-pure
     */
    private static function getPaths(array $operand, array $other): array
    {
        $other_may_be_string = false;
        $other_may_be_array = false;

        foreach ($other as [$type, $is_array]) {
            foreach ($is_array ? self::getValues($type) : [$type] as $value) {
                $other_may_be_string = $other_may_be_string || self::mayBeString($value, true);

                foreach (self::getValues($value) as $nested_value) {
                    $other_may_be_array = $other_may_be_array || self::mayBeString($nested_value, true);
                }
            }
        }

        $paths = [];

        foreach ($operand as [$type, $is_array]) {
            $path_types = [];

            foreach ($is_array ? self::getValues($type) : [$type] as $value) {
                if ($other_may_be_string && self::mayBeString($value, false)) {
                    $path_types[$is_array ? 'arrayvalue-fetch' : 'arg'] = true;
                }

                if ($other_may_be_array && !$is_array && self::getValues($value) !== []) {
                    $path_types['arrayvalue-fetch'] = true;
                }
            }

            foreach ($path_types as $path_type => $_) {
                foreach ($type->parent_nodes as $id => $_) {
                    $paths[$id][] = $path_type;
                }

                if ($type->parent_nodes === [] && $path_type === 'arrayvalue-fetch') {
                    foreach (self::getValues($type) as $value) {
                        foreach ($value->parent_nodes as $id => $_) {
                            $paths[$id][] = 'arg';
                        }
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * Whether the value may be a string, and if $unknown, one the analysis doesn't know: a literal compares with
     * anything in a time that tells nothing more than the result
     *
     * @psalm-pure
     */
    private static function mayBeString(Union $type, bool $unknown): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if (($atomic instanceof TString && (!$unknown || !$atomic instanceof TLiteralString))
                || $atomic instanceof TMixed
                || $atomic instanceof TScalar
                || $atomic instanceof TArrayKey
                || $atomic instanceof TNumeric
                || $atomic instanceof TTemplateParam
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The types of the values of the arrays of $type
     *
     * @return list<Union>
     * @psalm-pure
     */
    private static function getValues(Union $type): array
    {
        $values = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                foreach ($atomic->properties as $property) {
                    $values[] = $property;
                }

                if ($atomic->fallback_params !== null) {
                    $values[] = $atomic->fallback_params[1];
                }
            } elseif ($atomic instanceof TArray) {
                $values[] = $atomic->type_params[1];
            } elseif ($atomic instanceof TMixed) {
                $values[] = new Union([$atomic]);
            }
        }

        return $values;
    }

    /**
     * The types the arguments given to the parameter at $offset named $name, or the variadic one at $offset, may be of,
     * or those of the arrays unpacked they may be a value of
     *
     * @param list<PhpParser\Node\Arg> $args
     * @return list<array{Union, bool}>
     * @psalm-capabilities read-props
     */
    private static function getArgTypes(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        int $offset,
        ?string $name,
    ): array {
        $types = [];
        $is_unpacked = false;

        foreach ($args as $i => $arg) {
            $type = $statements_analyzer->node_data->getType($arg->value);

            if ($arg->unpack) {
                $is_unpacked = true;

                if ($type && $name === null) {
                    // the arrays unpacked are those compared
                    foreach (self::getValues($type) as $value) {
                        $types[] = [$value, false];
                    }
                } elseif ($type) {
                    $types[] = [$type, true];
                }
            } elseif ($name === null) {
                if ($type && $arg->name === null && ($is_unpacked || $i >= $offset)) {
                    $types[] = [$type, false];
                }
            } elseif ($arg->name !== null ? $arg->name->name === $name : (!$is_unpacked && $i === $offset)) {
                return $type ? [[$type, false]] : [];
            }
        }

        return $types;
    }
}
