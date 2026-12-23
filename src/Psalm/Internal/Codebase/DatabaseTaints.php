<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_filter;
use function array_keys;
use function array_values;
use function count;
use function dirname;
use function in_array;
use function is_int;
use function ltrim;
use function preg_match_all;
use function preg_split;
use function sprintf;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * What the database holds: the values an INSERT, REPLACE or UPDATE stores in a column flow into what the SELECTs of
 * that column give, wherever they are (see SqlStatement). The database is a keyed store (see TaintStore) whose names
 * are `table.column`: a query the analysis can't parse, or whose table or column isn't known, writes or reads under
 * the names starting with what it knows (any name, `table.`), so that no value is lost. The rows of a table, each
 * column under its name, are another keyed store, whose names are the tables: `SELECT *` reads them.
 *
 * The calls that run queries are described by `@psalm-database-*` annotations (see
 * FunctionLikeStorage::$database_calls)
 * or, for the builtins, by dictionaries/InternalDatabaseMap.php, as lists of these operations:
 * - `query`: runs the SQL given to `sql`, with the values of the placeholders given to `params` if any; what the call
 *   returns holds the rows the query selects, as `result` says (see addResult()). With `readonly`, the queries can only
 *   read (the server refuses the others): they store nothing, even if the analysis can't parse them;
 * - `prepare`: the same, but the values of the placeholders are given later to the statement the call returns, by
 *   `execute` (`params`) and `bind` (`value` under the placeholder `key`, `base` being the number of the first
 *   positional placeholder, or the values given from `values` on, in the order of the placeholders);
 * - `insert` and `update`: store the values of the array given to `data`, under its keys, in the columns of the table
 *   given to `table`; under integer keys, which name no column, it holds rows (`[$row]`, a list of rows), each storing
 *   its values in the columns of its own keys;
 * - `fetch`: what the call returns is from the rows the result given to `from` (or the object the method is called on)
 *   holds, as `result` says;
 * - `bind_result`: the variables given from `values` on take the columns of the rows `from` (or the object the method
 *   is called on) holds, in their order.
 *
 * A prepared statement is named by a literal given to `name` (pgsql), or else is the statement the call returns, that
 * the variables it is assigned to keep (see recordAssignment()). The values given to a statement the analysis can't
 * tell are stored under any name.
 *
 * @psalm-import-type Write from SqlStatement
 * @psalm-import-type Read from SqlStatement
 * @psalm-type Spec = array{
 *     0: 'query'|'prepare'|'execute'|'bind'|'insert'|'update'|'select'|'fetch'|'bind_result',
 *     sql?: int,
 *     params?: int,
 *     statement?: int,
 *     name?: int,
 *     key?: int,
 *     value?: int,
 *     values?: int,
 *     base?: int,
 *     table?: int,
 *     data?: int,
 *     from?: int,
 *     result?: 'result'|'rows'|'value'|'column'|'any_value'|'any_column'|'value_or_row'|'none',
 *     optional_first?: int,
 *     readonly?: true,
 * }
 * @psalm-type Value = array{
 *     holes: list<int>,
 *     placeholders: list<int|string|null>,
 *     columns: list<array{?string, ?string}>,
 * }
 * @internal
 */
final class DatabaseTaints
{
    public const STORE = 'database';

    private const ROWS_STORE = 'database rows';

    private const RESULTS = ['result', 'rows', 'value', 'column', 'any_value', 'any_column', 'value_or_row', 'none'];

    /** The conversion specifiers of sprintf() but %% */
    private const SPRINTF_SPECIFIERS = ['b', 'c', 'd', 'e', 'E', 'f', 'F', 'g', 'G', 'h', 'H', 'o', 's', 'u', 'x', 'X'];

    private const SPRINTF_MAX_WIDTH = 1000;

    /** How many literals the SQL of a call may be one of, for each to be parsed as a query of its own */
    private const MAX_SQL_LITERALS = 8;

    /** @var null|array<lowercase-string, list<Spec>> */
    private static ?array $map = null;

    /**
     * The operations a call of the function-like makes: those of its annotations, else those of
     * dictionaries/InternalDatabaseMap.php for a builtin
     *
     * @return list<Spec>
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public static function getSpecs(string $function_id, ?FunctionLikeStorage $storage): array
    {
        if ($storage !== null && $storage->database_calls !== []) {
            return $storage->database_calls;
        }

        if (self::$map === null) {
            /** @var array<lowercase-string, list<Spec>> */
            self::$map = require(dirname(__DIR__, 4) . '/dictionaries/InternalDatabaseMap.php');
        }

        return self::$map[strtolower($function_id)] ?? [];
    }

    /**
     * Adds the operations of the `@psalm-database-*` annotations (kind, what follows it) to the storage, and returns
     * what is wrong with them
     *
     * @param list<array{string, string}> $annotations
     * @return list<string>
     * @psalm-capabilities read-props|write-props
     */
    public static function addAnnotations(FunctionLikeStorage $storage, array $annotations): array
    {
        $invalid = [];
        foreach ($annotations as [$kind, $text]) {
            $error = self::addAnnotation($storage, $kind, $text);
            if ($error !== null) {
                $invalid[] = $error;
            }
        }

        return $invalid;
    }

    /**
     * Adds the operation of a `@psalm-database-$kind` annotation to the storage, or says what is wrong with it:
     * - `@psalm-database-query $sql [$params] [result] [readonly]`, `@psalm-database-prepare $sql`;
     * - `@psalm-database-execute [$params]` and `@psalm-database-bind $key $value` (a positional placeholder is
     *   numbered from 1) or `@psalm-database-bind ...$values`, for the statement the method is called on;
     * - `@psalm-database-insert $table $data`, `@psalm-database-update $table $data`, `@psalm-database-select $table`;
     * - `@psalm-database-fetch [$result] [result]`, from the object the method is called on if no parameter is named.
     *
     * `result` says what the call returns of the rows: `result` (the result itself, or a row), `rows` (a list of
     * rows), `value` (the first column of a row), `column` (a list of first columns), `none`.
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function addAnnotation(FunctionLikeStorage $storage, string $kind, string $text): ?string
    {
        $words = $text === '' ? [] : preg_split('/\s+/', $text);
        $params = [];
        $variadic = false;
        $result = null;
        $readonly = false;

        foreach ($words === false ? [] : $words as $word) {
            if ($word === '' || $word[0] === '*') {
                break;
            }

            if (str_starts_with($word, '...$')) {
                $variadic = true;
                $word = substr($word, 3);
            }

            if (str_starts_with($word, '$')) {
                $offset = $storage->getParamOffset(substr($word, 1));

                if ($offset === null) {
                    return '@psalm-database-' . $kind . ' names ' . $word . ', which is not a parameter';
                }

                $params[] = $offset;
            } elseif ($word === 'readonly' && $kind === 'query') {
                $readonly = true;
            } else {
                foreach (self::RESULTS as $known_result) {
                    if ($word === $known_result) {
                        $result = $known_result;
                    }
                }

                if ($result !== $word) {
                    break;
                }
            }
        }

        $first = $params[0] ?? null;
        $second = $params[1] ?? null;

        $spec = match ($kind) {
            'query' => $first === null
                ? null
                : ($second === null ? ['query', 'sql' => $first] : ['query', 'sql' => $first, 'params' => $second]),
            'prepare' => $first === null ? null : ['prepare', 'sql' => $first],
            'execute' => $first === null ? ['execute'] : ['execute', 'params' => $first],
            'bind' => match (true) {
                $variadic && $first !== null => ['bind', 'values' => $first],
                $first !== null && $second !== null => ['bind', 'key' => $first, 'value' => $second, 'base' => 1],
                default => null,
            },
            'insert' => $first === null || $second === null ? null : ['insert', 'table' => $first, 'data' => $second],
            'update' => $first === null || $second === null ? null : ['update', 'table' => $first, 'data' => $second],
            'select' => $first === null ? null : ['select', 'table' => $first],
            'fetch' => $first === null ? ['fetch'] : ['fetch', 'from' => $first],
            default => null,
        };

        if ($spec === null) {
            return '@psalm-database-' . $kind . ' is missing parameters';
        }

        if ($result !== null) {
            $spec['result'] = $result;
        }

        if ($readonly) {
            $spec['readonly'] = true;
        }

        $storage->database_calls[] = $spec;

        return null;
    }

    /**
     * Connects what the call stores to the database, and returns $return_type holding what it reads from it
     *
     * @param list<Spec> $specs
     * @param array<array-key, Arg> $args
     * @param ?Union $receiver_type the object the method is called on
     */
    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $specs,
        ?FunctionLikeStorage $storage,
        array $args,
        CodeLocation $call_location,
        Union $return_type,
        ?Union $receiver_type = null,
    ): Union {
        if ($specs === [] || self::isInAnnotatedBody($statements_analyzer)) {
            return $return_type;
        }

        $args_by_param = self::getArgsByParam($specs, $storage, $args);

        if ($args_by_param === null) {
            return $return_type;
        }

        foreach ($specs as $spec) {
            // pg_query($query) and pg_query($connection, $query)
            if (isset($spec['optional_first']) && count($args) < $spec['optional_first']) {
                // how many arguments an unpacked one gives isn't known, nor then whether the first one is left out
                if (array_filter($args, static fn(Arg $arg): bool => $arg->unpack) !== []) {
                    continue;
                }

                $spec = self::shiftOffsets($spec);
            }

            $return_type = match ($spec[0]) {
                'query', 'prepare' => self::taintQuery(
                    $statements_analyzer,
                    $graph,
                    $spec,
                    $args_by_param,
                    $call_location,
                    $return_type,
                ),
                'execute', 'bind' => self::taintStatementValues(
                    $statements_analyzer,
                    $graph,
                    $spec,
                    $args_by_param,
                    $call_location,
                    $return_type,
                    $receiver_type,
                ),
                'insert', 'update' => self::taintTableWrite(
                    $statements_analyzer,
                    $graph,
                    $spec,
                    $args_by_param,
                    $call_location,
                    $return_type,
                ),
                'select' => self::taintTableRead(
                    $statements_analyzer,
                    $graph,
                    $spec,
                    $args_by_param,
                    $call_location,
                    $return_type,
                ),
                'fetch' => self::taintFetch(
                    $statements_analyzer,
                    $graph,
                    $spec,
                    $args_by_param,
                    $call_location,
                    $return_type,
                    $receiver_type,
                ),
                'bind_result' => self::taintBoundResults(
                    $statements_analyzer,
                    $graph,
                    $spec,
                    $args_by_param,
                    $return_type,
                    $receiver_type,
                ),
            };
        }

        return $return_type;
    }

    /**
     * Whether the code is in the body of a function-like with annotations, or of a closure created there: they say what
     * it stores and reads, wherever its queries come from
     *
     * @psalm-capabilities read-props
     */
    private static function isInAnnotatedBody(StatementsAnalyzer $statements_analyzer): bool
    {
        $source = $statements_analyzer->getSource();

        while ($source instanceof FunctionLikeAnalyzer) {
            if ($source->getStorage()->database_calls !== []) {
                return true;
            }

            $source = $source instanceof ClosureAnalyzer ? $source->getSource() : null;

            if ($source instanceof StatementsAnalyzer) {
                $source = $source->getSource();
            }
        }

        return false;
    }

    /**
     * Records the prepared statements the value assigned holds for the node of the variable it is assigned to
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function recordAssignment(TaintFlowGraph $graph, Union $assigned_type, DataFlowNode $var_node): void
    {
        $statements = $graph->getDatabaseStatements($assigned_type->parent_nodes);

        if ($statements !== []) {
            $graph->addDatabaseStatements($var_node, $statements);
        }
    }

    /**
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     */
    private static function taintQuery(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
        CodeLocation $call_location,
        Union $return_type,
    ): Union {
        $sql_arg = isset($spec['sql']) ? ($args[$spec['sql']][0] ?? null) : null;

        if ($sql_arg === null) {
            return $return_type;
        }

        $holes = [];
        $sql = self::getText($statements_analyzer, $sql_arg->value, $holes);
        $parsed = SqlStatement::parse($sql, self::getNumberHoles($statements_analyzer, $holes));

        if ($parsed === null) {
            $parsed = self::parseEachLiteral($statements_analyzer, $sql_arg->value);

            if ($parsed !== null) {
                $holes = [];
            }
        }

        $statement = self::getStatementNode($statements_analyzer, $graph, $spec, $args, $call_location);

        self::addPlaceholderValues(
            $statements_analyzer,
            $graph,
            $args[$spec['params'] ?? -1] ?? [],
            false,
            $statement,
            $call_location,
        );

        if ($parsed === null) {
            // a query that can't be parsed can store and read anything: any column, and the rows of any table as a
            // `SELECT *` reads them
            $parsed = [
                'writes' => [[
                    'table' => null,
                    'column' => null,
                    'value' => [
                        'holes' => array_keys($holes),
                        'placeholders' => [null],
                        'columns' => [[null, null]],
                    ],
                ]],
                'reads' => [[
                    'keys' => [],
                    'any_key' => true,
                    'all_columns' => true,
                    'value' => ['holes' => [], 'placeholders' => [], 'columns' => [[null, null]]],
                ]],
            ];
        }

        // what the analysis can't parse only reads either
        foreach (isset($spec['readonly']) ? [] : $parsed['writes'] as $offset => $write) {
            $write_node = DataFlowNode::getForAssignment('database write #' . $offset, $call_location);

            if (!self::addPathsFromValue(
                $statements_analyzer,
                $graph,
                $write['value'],
                $holes,
                $statement,
                $write_node,
                $call_location,
            )) {
                continue;
            }

            self::addWrite($graph, $write['table'], $write['column'], $write_node);
        }

        $result = $spec['result'] ?? 'result';
        // a prepared statement is given values later, even if it selects nothing
        if ($result === 'none' || ($parsed['reads'] === [] && ($spec[0] !== 'prepare' || isset($spec['name'])))) {
            return $return_type;
        }

        // the rows of a statement named by a literal are given by the calls executing it
        $result_node = isset($spec['name'])
            ? self::getNamedStatementRows($statements_analyzer, $graph, $spec, $args)
            : DataFlowNode::getForAssignment('database result', $call_location);
        $graph->addNode($result_node);
        $row_node = $result_node;

        if ($result === 'rows') {
            $row_node = DataFlowNode::getForAssignment('database row', $call_location);
            $graph->addNode($row_node);
            $graph->addPath($row_node, $result_node, 'arrayvalue-assignment');
        }

        foreach ($parsed['reads'] as $offset => $read) {
            $read_node = DataFlowNode::getForAssignment('database column #' . $offset, $call_location);
            self::addPathsFromValue(
                $statements_analyzer,
                $graph,
                $read['value'],
                $holes,
                $statement,
                $read_node,
                $call_location,
            );

            if ($result === 'value' || $result === 'column' || $result === 'value_or_row') {
                if ($offset === 0) {
                    $graph->addPath($read_node, $result_node, $result === 'column' ? 'arrayvalue-assignment' : '=');
                }

                if ($result !== 'value_or_row') {
                    continue;
                }
            }

            foreach ($read['keys'] as $key) {
                // a node of its own for each key: there is one edge between two nodes
                $key_node = DataFlowNode::getForAssignment('database column #' . $offset . ' ' . $key, $call_location);
                $graph->addNode($key_node);
                $graph->addPath($read_node, $key_node, '=');
                $graph->addPath($key_node, $row_node, 'arrayvalue-assignment-' . self::getKey($key));
            }

            if ($read['all_columns']) {
                $tables = [];
                foreach ($read['value']['columns'] as [$table]) {
                    $tables[] = $table;
                }

                self::addAllColumns(
                    $graph,
                    $tables,
                    $read_node,
                    $row_node,
                    'database column #' . $offset,
                    $call_location,
                );
            }

            // after the columns by position: it replaces their edge, as any key holds them
            if ($read['any_key']) {
                $graph->addPath($read_node, $row_node, 'arrayvalue-assignment');
            }
        }

        if (isset($spec['name'])) {
            return $return_type;
        }

        if ($spec[0] === 'prepare') {
            $graph->addDatabaseStatements($result_node, [$statement->id => $statement]);
        }

        return $return_type->addParentNodes([$result_node->id => $result_node]);
    }

    /**
     * What `execute` and `bind` give to the placeholders of a prepared statement
     *
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     */
    private static function taintStatementValues(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
        CodeLocation $call_location,
        Union $return_type,
        ?Union $receiver_type,
    ): Union {
        $statements = self::getStatements($statements_analyzer, $graph, $spec, $args, $receiver_type);
        $values_node = DataFlowNode::getForAssignment('database parameters', $call_location);

        if ($spec[0] === 'execute' && isset($spec['name']) && ($spec['result'] ?? 'result') !== 'none') {
            $rows_node = self::getNamedStatementRows($statements_analyzer, $graph, $spec, $args);
            $return_type = $return_type->addParentNodes([$rows_node->id => $rows_node]);
        } elseif ($spec[0] === 'execute' && ($spec['result'] ?? 'none') !== 'none') {
            // a result apart from the statement, which holds the rows (`@psalm-database-execute $params result`)
            $fetch_spec = ['fetch', 'result' => $spec['result'] ?? 'result'];
            if (isset($spec['statement'])) {
                $fetch_spec['from'] = $spec['statement'];
            }

            $return_type = self::taintFetch(
                $statements_analyzer,
                $graph,
                $fetch_spec,
                $args,
                $call_location,
                $return_type,
                $receiver_type,
            );
        }

        $has_values = false;

        if ($spec[0] === 'execute') {
            $has_values = self::addPlaceholderValues(
                $statements_analyzer,
                $graph,
                $args[$spec['params'] ?? -1] ?? [],
                false,
                $values_node,
                $call_location,
            );
        } elseif (isset($spec['values'])) {
            // the values of the placeholders in their order (mysqli_stmt::bind_param()), and what is unpacked before
            $value_args = [];
            foreach ($args as $offset => $param_args) {
                foreach ($param_args as $index => $arg) {
                    if ($offset >= $spec['values'] || $arg->unpack) {
                        $value_args[$offset - $spec['values'] + $index] = $arg;
                    }
                }
            }

            $has_values = self::addPlaceholderValues(
                $statements_analyzer,
                $graph,
                $value_args,
                true,
                $values_node,
                $call_location,
            );
        } else {
            $key_arg = $args[$spec['key'] ?? -1][0] ?? null;
            $key_type = $key_arg === null ? null : $statements_analyzer->node_data->getType($key_arg->value);
            $key = null;

            if ($key_type !== null && $key_type->isSingleIntLiteral()) {
                $key = $key_type->getSingleIntLiteral()->value - ($spec['base'] ?? 0);
            } elseif ($key_type !== null && $key_type->isSingleStringLiteral()) {
                $key = ltrim($key_type->getSingleStringLiteral()->value, ':');
            }

            foreach ($args[$spec['value'] ?? -1] ?? [] as $value_arg) {
                $has_values = self::addPathsFromArg(
                    $statements_analyzer,
                    $graph,
                    $value_arg,
                    $values_node,
                    $key === null ? 'arrayvalue-assignment' : 'arrayvalue-assignment-\'' . $key . '\'',
                ) || $has_values;
            }
        }

        if (!$has_values) {
            return $return_type;
        }

        $graph->addNode($values_node);

        if ($statements === []) {
            // a statement the analysis doesn't know: its values can be stored anywhere
            $write_node = DataFlowNode::getForAssignment('database write', $call_location);
            $graph->addNode($write_node);
            $graph->addPath($values_node, $write_node, 'arrayvalue-fetch');
            self::addWrite($graph, null, null, $write_node);

            return $return_type;
        }

        foreach ($statements as $statement) {
            $graph->addPath($values_node, $statement, '=');
        }

        return $return_type;
    }

    /**
     * What `insert` and `update` store in the columns of a table
     *
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     */
    private static function taintTableWrite(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
        CodeLocation $call_location,
        Union $return_type,
    ): Union {
        $table = self::getTableName($statements_analyzer, $args[$spec['table'] ?? -1][0] ?? null);

        foreach ($args[$spec['data'] ?? -1] ?? [] as $data_arg) {
            $data_node = DataFlowNode::getForAssignment('database data', $call_location);

            // what is given to the parameter is each of the values unpacked
            $path = $data_arg->unpack ? 'arrayvalue-fetch' : '=';
            if (!self::addPathsFromArg($statements_analyzer, $graph, $data_arg, $data_node, $path)) {
                continue;
            }

            $data_type = $statements_analyzer->node_data->getType($data_arg->value);
            if ($data_arg->unpack) {
                $atomic = $data_type !== null && $data_type->isSingleAtomic() ? $data_type->getSingleAtomic() : null;
                $data_type = match (true) {
                    $atomic instanceof TKeyedArray => $atomic->getGenericValueType(),
                    $atomic instanceof TArray => $atomic->type_params[1],
                    default => null,
                };
            }

            self::addDataWrites(
                $graph,
                $table,
                $data_type,
                $data_node,
                $call_location,
                false,
            );
        }

        return $return_type;
    }

    /**
     * Stores the values of $node, an array of the type $type, in the columns of the table its keys name. Integer keys
     * name no column: what is under them is a row, which stores its values in the columns its own keys name, and a
     * value under them in a row (`[$id, $name]`) can be in any column.
     */
    private static function addDataWrites(
        TaintFlowGraph $graph,
        ?string $table,
        ?Union $type,
        DataFlowNode $node,
        CodeLocation $call_location,
        bool $is_row,
    ): void {
        $atomic = $type !== null && $type->isSingleAtomic() ? $type->getSingleAtomic() : null;

        if ($atomic instanceof TKeyedArray && $atomic->fallback_params === null) {
            foreach ($atomic->properties as $key => $value_type) {
                $path = 'arrayvalue-fetch-\'' . $key . '\'';

                if (!is_int($key) || $is_row) {
                    self::addColumnWrite($graph, $table, is_int($key) ? null : $key, $node, $path, $call_location);
                    continue;
                }

                $row_node = DataFlowNode::getForAssignment($node->label . ' row ' . $key, $call_location);
                $graph->addNode($row_node);
                $graph->addPath($node, $row_node, $path);
                self::addDataWrites($graph, $table, $value_type, $row_node, $call_location, true);
            }

            return;
        }

        // a list of rows
        if (!$is_row && ($atomic instanceof TKeyedArray || $atomic instanceof TArray)) {
            [$key_type, $value_type] = $atomic instanceof TKeyedArray
                ? [$atomic->getGenericKeyType(), $atomic->getGenericValueType()]
                : $atomic->type_params;

            if ($key_type->isInt()) {
                $row_node = DataFlowNode::getForAssignment($node->label . ' row', $call_location);
                $graph->addNode($row_node);
                $graph->addPath($node, $row_node, 'arrayvalue-fetch');
                self::addDataWrites($graph, $table, $value_type, $row_node, $call_location, true);

                return;
            }
        }

        self::addColumnWrite($graph, $table, null, $node, 'arrayvalue-fetch', $call_location);
    }

    /**
     * Stores what $path takes of $data in the column, or in any column of the table if it isn't known
     */
    private static function addColumnWrite(
        TaintFlowGraph $graph,
        ?string $table,
        ?string $column,
        DataFlowNode $data,
        string $path,
        CodeLocation $call_location,
    ): void {
        $write_node = DataFlowNode::getForAssignment(
            $data->label . ' write ' . ($column ?? '*'),
            $call_location,
        );
        $graph->addNode($write_node);
        $graph->addPath($data, $write_node, $path);
        self::addWrite($graph, $table, $column, $write_node);
    }

    /**
     * The rows of a table `select` gives (pg_select())
     *
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     */
    private static function taintTableRead(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
        CodeLocation $call_location,
        Union $return_type,
    ): Union {
        $table = self::getTableName($statements_analyzer, $args[$spec['table'] ?? -1][0] ?? null);

        $columns_node = DataFlowNode::getForAssignment('database columns', $call_location);
        $graph->addNode($columns_node);
        TaintStore::addRead($graph, self::STORE, [self::getName($table, null)], $columns_node, '=');

        $row_node = DataFlowNode::getForAssignment('database row', $call_location);
        $graph->addNode($row_node);
        self::addAllColumns($graph, [$table], $columns_node, $row_node, 'database columns', $call_location);

        $result_node = DataFlowNode::getForAssignment('database result', $call_location);
        $graph->addNode($result_node);
        // each row holds the columns under their names
        $graph->addPath($row_node, $result_node, 'arrayvalue-assignment');

        return $return_type->addParentNodes([$result_node->id => $result_node]);
    }

    /**
     * What a call returns of the rows the result it is given holds
     *
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     */
    private static function taintFetch(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
        CodeLocation $call_location,
        Union $return_type,
        ?Union $receiver_type,
    ): Union {
        $from_type = isset($spec['from'])
            ? self::getArgType($statements_analyzer, $args[$spec['from']][0] ?? null)
            : $receiver_type;

        if ($from_type === null || $from_type->parent_nodes === []) {
            return $return_type;
        }

        $result = $spec['result'] ?? 'result';
        $fetch_node = DataFlowNode::getForAssignment('database fetch', $call_location);
        $graph->addNode($fetch_node);

        [$path, $wrap] = match ($result) {
            // the first column of the next row: what its position names
            'value' => ['arrayvalue-fetch-\'0\'', null],
            'column' => ['arrayvalue-fetch-\'0\'', 'arrayvalue-assignment'],
            'any_value' => ['arrayvalue-fetch', null],
            'any_column' => ['arrayvalue-fetch', 'arrayvalue-assignment'],
            'rows' => ['=', 'arrayvalue-assignment'],
            default => ['=', null],
        };

        $return_node = $fetch_node;
        if ($wrap !== null) {
            $return_node = DataFlowNode::getForAssignment('database fetched', $call_location);
            $graph->addNode($return_node);
            $graph->addPath($fetch_node, $return_node, $wrap);
        }

        foreach ($from_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $fetch_node, $path);
        }

        $statements = $graph->getDatabaseStatements($from_type->parent_nodes);
        if ($statements !== []) {
            $graph->addDatabaseStatements($return_node, $statements);
        }

        return $return_type->addParentNodes([$return_node->id => $return_node]);
    }

    /**
     * The node of what the call of $function_id leaves in $arg, given to its by-reference parameter at $param_offset,
     * if it is a variable bound to a column (see taintBoundResults(), which connects it to the rows)
     */
    public static function getBoundResultNode(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        Arg $arg,
        int $param_offset,
    ): ?DataFlowNode {
        foreach (self::getSpecs($function_id, null) as $spec) {
            if ($spec[0] === 'bind_result' && $param_offset >= ($spec['values'] ?? 0)) {
                return DataFlowNode::getForAssignment(
                    'database bound result',
                    new CodeLocation($statements_analyzer, $arg->value),
                );
            }
        }

        return null;
    }

    /**
     * The columns the variables bound to the result of a statement take from its rows (mysqli_stmt::bind_result())
     *
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     */
    private static function taintBoundResults(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
        Union $return_type,
        ?Union $receiver_type,
    ): Union {
        $from_type = isset($spec['from'])
            ? self::getArgType($statements_analyzer, $args[$spec['from']][0] ?? null)
            : $receiver_type;

        foreach ($args as $offset => $param_args) {
            foreach ($param_args as $index => $arg) {
                $position = $offset - ($spec['values'] ?? 0) + $index;

                if ($position < 0) {
                    continue;
                }

                $location = new CodeLocation($statements_analyzer, $arg->value);
                $bound_node = DataFlowNode::getForAssignment('database bound result', $location);
                $graph->addNode($bound_node);

                $column_node = $bound_node;
                if ($arg->unpack && $position !== 0) {
                    // the variables unpacked after others take columns at positions their keys don't tell
                    $column_node = DataFlowNode::getForAssignment('database bound column', $location);
                    $graph->addNode($column_node);
                    $graph->addPath($column_node, $bound_node, 'arrayvalue-assignment');
                }

                $path = match (true) {
                    !$arg->unpack => 'arrayvalue-fetch-\'' . $position . '\'',
                    $position === 0 => '=',
                    default => 'arrayvalue-fetch',
                };

                foreach ($from_type->parent_nodes ?? [] as $parent_node) {
                    $graph->addPath($parent_node, $column_node, $path);
                }
            }
        }

        return $return_type;
    }

    /**
     * Stores what flows into $write in the column of the table, and in the rows of the table under the column's name
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function addWrite(TaintFlowGraph $graph, ?string $table, ?string $column, DataFlowNode $write): void
    {
        TaintStore::addWrite($graph, self::STORE, [self::getName($table, $column)], $write, '=');

        $rows = [self::getRowsName($table)];

        $path = 'arrayvalue-assignment' . ($column === null ? '' : '-' . self::getKey($column));
        TaintStore::addWrite($graph, self::ROWS_STORE, $rows, $write, $path);
    }

    /**
     * Makes the properties of the objects of the classes with a table (`@psalm-database-table`, see
     * ClassLikeStorage::$database_table) the columns of their names in that table: what is set on a property is stored
     * in the column, and what the queries and the other objects store in the column is what the property holds. These
     * are the instance properties the class declares or inherits and those of its `@property` tags.
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function addTableProperties(Codebase $codebase, TaintFlowGraph $graph): void
    {
        foreach ($codebase->classlike_storage_provider->getAll() as $class_storage) {
            if ($class_storage->database_table === null) {
                continue;
            }

            $columns = [];
            foreach ($class_storage->declaring_property_ids as $property_name => $declaring_class) {
                $property_storage = $codebase->classlike_storage_provider->has($declaring_class)
                    ? $codebase->classlike_storage_provider->get($declaring_class)->properties[$property_name] ?? null
                    : null;
                if ($property_storage !== null && !$property_storage->is_static) {
                    $columns[$property_name] = true;
                }
            }

            $tags = [...$class_storage->pseudo_property_get_types, ...$class_storage->pseudo_property_set_types];
            foreach ($tags as $property_name => $_) {
                $columns[substr($property_name, 1)] = true;
            }

            foreach ($columns as $column => $_) {
                $property_node = DataFlowNode::getForPropertyFetch($class_storage->name . '::$' . $column);
                $graph->addNode($property_node);
                self::addWrite($graph, $class_storage->database_table, (string) $column, $property_node);
                self::addRead($graph, $class_storage->database_table, (string) $column, $property_node);
            }
        }
    }

    /**
     * Makes what the column of the table holds flow into $read, as a query selecting it reads it
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function addRead(TaintFlowGraph $graph, ?string $table, ?string $column, DataFlowNode $read): void
    {
        TaintStore::addRead($graph, self::STORE, [self::getName($table, $column)], $read, '=');
    }

    /**
     * The key of a column in the rows, known but for its case: the rows name it as the table does, or as the query
     * writes it (MySQL), lowercase if it isn't quoted (PostgreSQL), ...
     *
     * @psalm-pure
     */
    private static function getKey(int|string $column): string
    {
        return is_int($column) ? '\'' . $column . '\'' : '\'' . strtolower($column) . '\'~';
    }

    /**
     * Adds the columns of the tables to $row, as `*` gives them: under their names, and at positions not known (any
     * integer key) what $columns holds, any column of the tables
     *
     * @param list<?string> $tables
     */
    private static function addAllColumns(
        TaintFlowGraph $graph,
        array $tables,
        DataFlowNode $columns,
        DataFlowNode $row,
        string $label,
        CodeLocation $call_location,
    ): void {
        $names = [];
        foreach ($tables as $table) {
            $names[] = self::getRowsName($table);
        }

        $named_node = DataFlowNode::getForAssignment($label . ' by name', $call_location);
        $graph->addNode($named_node);
        TaintStore::addRead($graph, self::ROWS_STORE, $names, $named_node, '=');
        $graph->addPath($named_node, $row, '=');

        $graph->addPath($columns, $row, 'arrayvalue-assignment-' . DataFlowGraph::INTEGER_KEY);
    }

    /**
     * Connects the parts of the query and the placeholders a value is made of, and what it copies, to $node
     *
     * @param Value $value
     * @param list<Expr> $holes
     * @return bool whether anything flows into $node
     */
    private static function addPathsFromValue(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $value,
        array $holes,
        ?DataFlowNode $statement,
        DataFlowNode $node,
        CodeLocation $call_location,
    ): bool {
        $has_parents = false;

        foreach ($value['holes'] as $hole) {
            $hole_type = isset($holes[$hole]) ? $statements_analyzer->node_data->getType($holes[$hole]) : null;
            foreach ($hole_type->parent_nodes ?? [] as $parent) {
                $graph->addPath($parent, $node, '=');
                $has_parents = true;
            }
        }

        if ($statement !== null) {
            foreach ($value['placeholders'] as $offset => $placeholder) {
                $placeholder_node = DataFlowNode::getForAssignment(
                    $node->label . ' placeholder #' . $offset,
                    $call_location,
                );
                $graph->addNode($placeholder_node);
                $graph->addPath(
                    $statement,
                    $placeholder_node,
                    $placeholder === null ? 'arrayvalue-fetch' : 'arrayvalue-fetch-\'' . $placeholder . '\'',
                );
                $graph->addPath($placeholder_node, $node, '=');
                $has_parents = true;
            }
        }

        $names = [];
        foreach ($value['columns'] as [$table, $column]) {
            $names[] = self::getName($table, $column);
        }

        if ($names !== []) {
            TaintStore::addRead($graph, self::STORE, $names, $node, '=');
            $has_parents = true;
        }

        if ($has_parents) {
            $graph->addNode($node);
        }

        return $has_parents;
    }

    /**
     * The node the values of the placeholders of the query go through: of the statement named by `name`, else of the
     * call
     *
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     */
    private static function getStatementNode(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
        CodeLocation $call_location,
    ): DataFlowNode {
        $name = self::getLiteralString($statements_analyzer, $args[$spec['name'] ?? -1][0] ?? null);
        if ($name !== null) {
            return self::getSharedNode($graph, 'statement ' . $name);
        }

        $node = DataFlowNode::getForAssignment('database statement', $call_location);
        $graph->addNode($node);

        return $node;
    }

    /**
     * The rows the statement named by a literal gives, or of all of them
     *
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     */
    private static function getNamedStatementRows(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
    ): DataFlowNode {
        $name = self::getLiteralString($statements_analyzer, $args[$spec['name'] ?? -1][0] ?? null) ?? '*';
        $node = self::getSharedNode($graph, 'rows of statement ' . $name);

        if ($name !== '*') {
            // a statement executed by a name the analysis doesn't know can be this one
            $graph->addPath($node, self::getSharedNode($graph, 'rows of statement *'), '=');
        }

        return $node;
    }

    /**
     * The node of what the calls naming a statement share, wherever they are
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function getSharedNode(TaintFlowGraph $graph, string $name): DataFlowNode
    {
        $node = DataFlowNode::getForPropertyFetch(self::STORE . ' ' . $name);
        $graph->addNode($node);
        $graph->addSharedState($node);

        return $node;
    }

    /**
     * The nodes of the prepared statements `execute` and `bind` give values to
     *
     * @param Spec $spec
     * @param array<int, list<Arg>> $args
     * @return array<string, DataFlowNode>
     */
    private static function getStatements(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $spec,
        array $args,
        ?Union $receiver_type,
    ): array {
        if (isset($spec['name'])) {
            $name = self::getLiteralString($statements_analyzer, $args[$spec['name']][0] ?? null);
            if ($name === null) {
                return [];
            }

            $node = self::getSharedNode($graph, 'statement ' . $name);

            return [$node->id => $node];
        }

        $statement_type = isset($spec['statement'])
            ? self::getArgType($statements_analyzer, $args[$spec['statement']][0] ?? null)
            : $receiver_type;

        return $statement_type === null ? [] : $graph->getDatabaseStatements($statement_type->parent_nodes);
    }

    /**
     * Connects the values of placeholders to $node, which holds them under the name or the position of each
     *
     * @param array<int, Arg> $args arrays of values, or with $are_values the values by the position of the placeholder
     * @return bool whether anything flows from the arguments
     */
    private static function addPlaceholderValues(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $args,
        bool $are_values,
        DataFlowNode $node,
        CodeLocation $call_location,
    ): bool {
        $has_values = false;

        foreach ($args as $position => $arg) {
            [$arg_path, $value_path] = match (true) {
                // values unpacked with or after other arguments are at positions not known, else at their keys
                $arg->unpack && $position !== 0 => ['arrayvalue-fetch', 'arrayvalue-assignment'],
                $are_values && !$arg->unpack => ['=', 'arrayvalue-assignment-\'' . $position . '\''],
                default => ['=', null],
            };

            $value_node = $value_path === null
                ? $node
                : DataFlowNode::getForAssignment('database parameter ' . $position, $call_location);

            if (self::addPathsFromArg($statements_analyzer, $graph, $arg, $value_node, $arg_path)) {
                $has_values = true;

                if ($value_path !== null) {
                    $graph->addPath($value_node, $node, $value_path);
                }
            }
        }

        return $has_values;
    }

    /**
     * @return bool whether anything flows from the argument
     */
    private static function addPathsFromArg(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        Arg $arg,
        DataFlowNode $node,
        string $path_type,
    ): bool {
        $parents = $statements_analyzer->node_data->getType($arg->value)->parent_nodes ?? [];

        foreach ($parents as $parent) {
            $graph->addPath($parent, $node, $path_type);
        }

        if ($parents !== []) {
            $graph->addNode($node);
        }

        return $parents !== [];
    }

    /**
     * The writes and reads of SQL that is one of a few literals (built by `.=` in a branch), when every literal is
     * parsed and they all read the same: the writes of each of them, and those reads. Null otherwise.
     *
     * @return array{writes: list<Write>, reads: list<Read>}|null
     * @psalm-capabilities read-props
     */
    private static function parseEachLiteral(StatementsAnalyzer $statements_analyzer, Expr $expr): ?array
    {
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type === null || count($type->getAtomicTypes()) > self::MAX_SQL_LITERALS) {
            return null;
        }

        $writes = [];
        $reads = null;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString) {
                return null;
            }

            $parsed = SqlStatement::parse($atomic_type->value);

            /** @psalm-suppress LooseEqualityComparison the same reads, compared by value */
            if ($parsed === null || ($reads !== null && $parsed['reads'] != $reads)) {
                return null;
            }

            $reads = $parsed['reads'];

            foreach ($parsed['writes'] as $write) {
                if (!in_array($write, $writes, false)) {
                    $writes[] = $write;
                }
            }
        }

        return ['writes' => $writes, 'reads' => $reads];
    }

    /**
     * The text of the SQL, where each part whose text the analysis doesn't know is a hole (see SqlStatement)
     *
     * @param list<Expr> $holes the parts that are holes, in their order
     */
    private static function getText(StatementsAnalyzer $statements_analyzer, Expr $expr, array &$holes): string
    {
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type !== null && $type->isSingleStringLiteral()) {
            return $type->getSingleStringLiteral()->value;
        }

        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof Concat) {
            return self::getText($statements_analyzer, $expr->left, $holes)
                . self::getText($statements_analyzer, $expr->right, $holes);
        }

        if ($expr instanceof InterpolatedString) {
            $text = '';
            foreach ($expr->parts as $part) {
                $text .= $part instanceof InterpolatedStringPart
                    ? $part->value
                    : self::getText($statements_analyzer, $part, $holes);
            }

            return $text;
        }

        if ($expr instanceof FuncCall && $expr->name instanceof Name && !$expr->isFirstClassCallable()
            && TaintStore::getCalledFunctionId($statements_analyzer, $expr->name) === 'sprintf'
        ) {
            $text = self::getSprintfText($statements_analyzer, $expr->getArgs(), $holes);
            if ($text !== null) {
                return $text;
            }
        }

        $holes[] = $expr;

        // what the analysis knows the part starts with, as for the keys of a store (a variable assigned
        // `'SELECT a FROM t WHERE b = ' . $b`, then concatenated with `' LIMIT 1'`)
        return TaintStore::getKnownStart($statements_analyzer, $expr)
            . SqlStatement::HOLE_MARKER . (count($holes) - 1) . SqlStatement::HOLE_MARKER;
    }

    /**
     * The text sprintf() gives with a literal format, or null if the analysis can't tell which parts of it come from
     * which argument, or what text a conversion of an argument whose text it doesn't know puts in
     *
     * A conversion of a literal is its text. A plain `%s` is the text of its argument, and a number conversion
     * (`%d`, `%05.2f`, ...) is a part whose text the analysis doesn't know.
     *
     * @param array<array-key, Arg> $args
     * @param list<Expr> $holes
     */
    private static function getSprintfText(StatementsAnalyzer $statements_analyzer, array $args, array &$holes): ?string
    {
        $args = array_values($args);
        foreach ($args as $arg) {
            if ($arg->unpack || $arg->name !== null) {
                return null;
            }
        }

        $format_type = isset($args[0]) ? $statements_analyzer->node_data->getType($args[0]->value) : null;
        if ($format_type === null || !$format_type->isSingleStringLiteral()) {
            return null;
        }

        $format = $format_type->getSingleStringLiteral()->value;
        // %[argnum$][flags][width][.precision]specifier, the flags being -, +, space, 0 and 'char in any order
        preg_match_all(
            '/%(?:([1-9][0-9]*)\$)?((?:[-+ 0]|\'.)*)(\*|[0-9]*)(\.(?:\*|[0-9]*))?(.)/s',
            $format,
            $conversions,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );

        $text = '';
        $offset = 0;
        $next = 1;
        foreach ($conversions as [[$conversion, $at], [$position], [$flags], [$width], [$precision], [$type]]) {
            $text .= substr($format, $offset, $at - $offset);
            $offset = $at + strlen($conversion);

            if ($type === '%') {
                $text .= '%';
                continue;
            }

            // `*` takes the width or the precision from an argument, and a large one would make a long text
            if ($width === '*' || $precision === '.*' || (int) $width > self::SPRINTF_MAX_WIDTH
                || (int) substr($precision, 1) > self::SPRINTF_MAX_WIDTH
                || !in_array($type, self::SPRINTF_SPECIFIERS, true)
            ) {
                return null;
            }

            $argument = $args[$position !== '' ? (int) $position : $next++] ?? null;
            if ($argument === null) {
                return null;
            }

            $argument_type = $statements_analyzer->node_data->getType($argument->value);
            $literal = $argument_type !== null && $argument_type->isSingleLiteral()
                ? self::getSprintfValue($type, $argument_type->getSingleLiteral()->value)
                : null;
            if ($literal !== null) {
                $text .= sprintf('%' . $flags . $width . $precision . $type, $literal);
            } elseif ($type === 's' && $flags === '' && $width === '' && $precision === '') {
                $text .= self::getText($statements_analyzer, $argument->value, $holes);
            } elseif ($type !== 'c' && $type !== 's' && strpos($flags, '\'') === false) {
                $holes[] = $argument->value;
                $text .= SqlStatement::HOLE_MARKER . (count($holes) - 1) . SqlStatement::HOLE_MARKER;
            } else {
                // a character, a string cut or padded, or padding of any character
                return null;
            }
        }

        return $text . substr($format, $offset);
    }

    /**
     * What a conversion of sprintf() formats for a literal, or null if it depends on the platform (`%d` of `INF`)
     *
     * @psalm-pure
     */
    private static function getSprintfValue(string $specifier, int|float|string $value): int|float|string|null
    {
        return match ($specifier) {
            'b', 'c', 'd', 'o', 'u', 'x', 'X' => LiteralCast::toInt($value),
            's' => LiteralCast::toString($value),
            default => $value,
        };
    }

    /**
     * The holes whose text is a number (an int, a float, a bool or null): they can't hold SQL
     *
     * @param list<Expr> $holes
     * @return list<int>
     * @psalm-capabilities read-props
     */
    private static function getNumberHoles(StatementsAnalyzer $statements_analyzer, array $holes): array
    {
        $number_holes = [];
        foreach ($holes as $offset => $hole) {
            $type = $statements_analyzer->node_data->getType($hole);
            if ($type === null) {
                continue;
            }

            foreach ($type->getAtomicTypes() as $atomic) {
                if (!$atomic instanceof TInt && !$atomic instanceof TFloat && !$atomic instanceof TBool
                    && !$atomic instanceof TNull
                ) {
                    continue 2;
                }
            }

            $number_holes[] = $offset;
        }

        return $number_holes;
    }

    /**
     * The name of the column in the store: exact, or the start of the names of the columns of the table, or of all
     *
     * @return array{bool, string}
     * @psalm-pure
     */
    private static function getName(?string $table, ?string $column): array
    {
        if ($table === null) {
            return [false, ''];
        }

        if ($column === null) {
            return [false, $table . '.'];
        }

        return [true, $table . '.' . strtolower($column)];
    }

    /**
     * The name of the rows of the table in their store: exact, or the start of the names of all tables
     *
     * @return array{bool, string}
     * @psalm-pure
     */
    private static function getRowsName(?string $table): array
    {
        return $table === null ? [false, ''] : [true, $table];
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getTableName(StatementsAnalyzer $statements_analyzer, ?Arg $arg): ?string
    {
        $name = self::getLiteralString($statements_analyzer, $arg);

        if ($name === null) {
            return null;
        }

        return self::normalizeTableName($name);
    }

    /**
     * The table $name names as the queries write it (`users`, `app.users`, `` `users` ``): without its schema and its
     * quotes, lowercase, as the database store names it
     *
     * @psalm-pure
     */
    public static function normalizeTableName(string $name): ?string
    {
        return SqlStatement::parse('SELECT x FROM ' . $name)['reads'][0]['value']['columns'][0][0] ?? null;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getLiteralString(StatementsAnalyzer $statements_analyzer, ?Arg $arg): ?string
    {
        $type = self::getArgType($statements_analyzer, $arg);

        return $type !== null && $type->isSingleStringLiteral() ? $type->getSingleStringLiteral()->value : null;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getArgType(StatementsAnalyzer $statements_analyzer, ?Arg $arg): ?Union
    {
        return $arg === null ? null : $statements_analyzer->node_data->getType($arg->value);
    }

    /**
     * The arguments given to each parameter, by offset, or null for a named argument when the parameters aren't known.
     * What an argument unpacked before the variadic parameter gives to each parameter isn't known: the arguments end
     * there, with it only if it goes on into the values of placeholders.
     *
     * @param list<Spec> $specs
     * @param array<array-key, Arg> $args
     * @return array<int, list<Arg>>|null
     * @psalm-capabilities read-props
     */
    private static function getArgsByParam(array $specs, ?FunctionLikeStorage $storage, array $args): ?array
    {
        $params = $storage->params ?? [];
        // where the variadic parameter of a builtin is, even if its parameters aren't known
        $values_offset = $specs[0]['values'] ?? null;

        $by_param = [];
        foreach (array_values($args) as $index => $arg) {
            $offset = ArgumentsAnalyzer::getParamOffsetOfArg($params, $arg, $index);

            if ($offset === null && $arg->name !== null) {
                return null;
            }

            $offset ??= $index;

            if ($arg->unpack
                && !(isset($params[$offset]) && $params[$offset]->is_variadic)
                && ($values_offset === null || $offset < $values_offset)
            ) {
                if ($values_offset !== null) {
                    $by_param[$offset][] = $arg;
                }

                return $by_param;
            }

            $by_param[$offset][] = $arg;
        }

        return $by_param;
    }

    /**
     * The spec of a call without its optional first argument
     *
     * @param Spec $spec
     * @return Spec
     * @psalm-pure
     */
    private static function shiftOffsets(array $spec): array
    {
        foreach (['sql', 'params', 'statement', 'name', 'key', 'value', 'values', 'table', 'data', 'from'] as $key) {
            $offset = $spec[$key] ?? null;
            if (is_int($offset)) {
                $spec[$key] = $offset - 1;
            }
        }

        return $spec;
    }
}
