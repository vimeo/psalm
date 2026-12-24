<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use function array_key_exists;
use function array_key_last;
use function array_merge;
use function array_search;
use function array_slice;
use function count;
use function ctype_digit;
use function explode;
use function in_array;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * What an SQL query writes into the database and reads from it, by table and column: the values an INSERT, REPLACE or
 * UPDATE stores in each column, and the columns of the rows a SELECT gives. A value is made of the parts of the query
 * the analysis doesn't know the text of (holes, numbered in the order they appear in the text, where the text has
 * HOLE_MARKER, the number and HOLE_MARKER again), of its placeholders (`?`, numbered from 0, `:name`, `{name}` and
 * `{name:Type}` (ClickHouse), named without `:`, `{`, the type and `}`, and `$1`, numbered from 0), and of the columns
 * it copies.
 *
 * A table or column the query doesn't name (`INSERT INTO t VALUES (...)`, `SELECT *`, a name with a hole) is null:
 * any of them. Tables, and the columns of values, are lowercase; the column of a write and the keys of a read are
 * named as written. A query parse() doesn't model gives null, as does a statement ending with a hole whose text can be
 * SQL (more assignments, ON DUPLICATE KEY UPDATE, ON CONFLICT, RETURNING, a UNION, another statement) and a comment
 * with a hole (which can end it).
 *
 * The keys of a read are those of the rows fetched it is under: its name and its position, or any key. A read of
 * `all_columns` (`*`, `t.*`) gives each column of the tables of its value under the column's name.
 *
 * @psalm-type Column = array{?string, ?string}
 * @psalm-type Value = array{holes: list<int>, placeholders: list<int|string>, columns: list<Column>}
 * @psalm-type Write = array{table: ?string, column: ?string, value: Value}
 * @psalm-type Read = array{keys: list<int|string>, any_key: bool, all_columns: bool, value: Value}
 * @psalm-type Token = array{string, string, list<int>, bool}
 * @psalm-capabilities read-props|write-this-props|write-refs
 * @internal
 */
final class SqlStatement
{
    public const HOLE_MARKER = "\x00";

    /** The words that can't be the alias of a table or of a selected expression */
    private const KEYWORDS = [
        'all', 'and', 'as', 'asc', 'between', 'by', 'case', 'cross', 'desc', 'distinct', 'else', 'end', 'except',
        'exists', 'for', 'from', 'full', 'group', 'having', 'in', 'inner', 'intersect', 'into', 'is', 'join', 'left',
        'like', 'limit', 'natural', 'not', 'null', 'offset', 'on', 'or', 'order', 'outer', 'returning', 'right',
        'select',
        'set', 'straight_join', 'then', 'union', 'using', 'values', 'when', 'where', 'window', 'with', 'lock', 'fetch',
        'ilike', 'regexp', 'rlike', 'escape', 'collate', 'div', 'mod', 'xor', 'true', 'false', 'unknown',
        'interval', 'binary', 'over', 'partition', 'default',
    ];

    /** The words that end the list of the tables of a SELECT or an UPDATE */
    private const FROM_ENDS = [
        'where', 'group', 'having', 'order', 'limit', 'offset', 'union', 'intersect', 'except', 'for', 'lock',
        'window', 'fetch', 'returning', 'set', 'into', 'procedure',
        // ClickHouse
        'prewhere', 'settings', 'format',
    ];

    /** The words before a table that is joined */
    private const JOINS = [
        'join', 'inner', 'left', 'right', 'full', 'outer', 'cross', 'natural', 'straight_join', 'lateral',
    ];

    /** The words that end the assignments of a SET clause */
    private const ASSIGNMENTS_ENDS = ['where', 'from', 'order', 'limit', 'returning', 'on'];

    /** The words after a table that aren't its alias: index hints (MySQL), FINAL and SAMPLE (ClickHouse) */
    private const TABLE_MODIFIERS = ['lateral', 'force', 'ignore', 'use', 'final', 'sample'];

    private int $position = 0;

    /** Whether the statement ends with the data of an INSERT ... FORMAT (ClickHouse), which can't hold SQL */
    private bool $ends_with_data = false;

    /**
     * @param list<Token> $tokens
     */
    private function __construct(private readonly array $tokens)
    {
    }

    /**
     * The writes and reads of the statements of $sql, or null if a statement isn't one parse() models
     *
     * @param list<int> $number_holes the holes whose text is a number (of an int, a float, a bool or null), which can't
     *                                hold SQL
     * @return array{writes: list<Write>, reads: list<Read>}|null
     * @psalm-pure
     */
    public static function parse(string $sql, array $number_holes = []): ?array
    {
        $tokens = self::tokenize($sql, $number_holes);

        if ($tokens === null) {
            return null;
        }

        $writes = [];
        $reads = [];
        $statement = [];

        foreach ([...$tokens, [';', ';', [], false]] as $token) {
            if ($token[0] !== ';') {
                $statement[] = $token;
                continue;
            }

            if ($statement === []) {
                continue;
            }

            // what the analysis doesn't know the text of at the end of a statement can go on with it: more
            // assignments, ON DUPLICATE KEY UPDATE, ON CONFLICT, RETURNING, a UNION or another statement
            $ends_with_hole = $statement[array_key_last($statement)][0] === 'hole';

            $parser = new self($statement);
            $result = $parser->parseStatement();
            $statement = [];

            if ($result === null || ($ends_with_hole && !$parser->ends_with_data)) {
                return null;
            }

            $writes = array_merge($writes, $result['writes']);
            // what a query gives is what its last statement selects
            if ($result['reads'] !== []) {
                $reads = $result['reads'];
            }
        }

        return ['writes' => $writes, 'reads' => $reads];
    }

    /**
     * @return array{writes: list<Write>, reads: list<Read>}|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function parseStatement(): ?array
    {
        $first = $this->peekWord();

        if ($first === 'select' || ($this->peek() === '(' && $this->isSelectAhead())) {
            $reads = self::parseSelect($this->tokens);

            return $reads === null ? null : ['writes' => [], 'reads' => $reads];
        }

        if ($first === 'insert' || $first === 'replace') {
            return $this->parseInsert();
        }

        if ($first === 'update') {
            return $this->parseUpdate();
        }

        if ($first === 'alter') {
            return $this->parseAlter();
        }

        // what can't store values (DELETE, DDL, transactions, ...): a hole or a placeholder isn't written anywhere
        if (in_array($first, [
            'delete', 'truncate', 'create', 'drop', 'begin', 'start', 'commit', 'rollback', 'savepoint',
            'release', 'set', 'lock', 'unlock', 'use', 'show', 'describe', 'desc', 'explain', 'analyze', 'vacuum',
            'pragma', 'grant', 'revoke', 'optimize', 'flush', 'kill',
            // ClickHouse, SQLite
            'attach', 'detach',
        ], true)) {
            $this->takeUntil(['returning']);

            // but the rows a statement gives back with RETURNING aren't modelled
            return $this->peek() !== null ? null : ['writes' => [], 'reads' => []];
        }

        return null;
    }

    /**
     * @return array{writes: list<Write>, reads: list<Read>}|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function parseInsert(): ?array
    {
        $this->position++;
        $this->skipModifiers(['low_priority', 'delayed', 'high_priority', 'ignore', 'or']);
        $this->skipWord(['into']);
        $table = $this->parseTableName();

        if ($table === false) {
            return null;
        }

        $tables = $table === null ? [null] : [$table => $table];
        // the names of the table in ON CONFLICT and ON DUPLICATE KEY UPDATE, `excluded` being the row to insert
        $updated_tables = ['excluded' => $table] + $tables;

        // PostgreSQL
        $alias = $this->takeAlias();
        if ($alias !== null) {
            $updated_tables[$alias] = $table;
        }

        $columns = null;

        if ($this->peek() === '(' && !$this->isSelectAhead()) {
            $columns = [];
            foreach (self::splitList($this->takeParenthesized()) as $column_tokens) {
                $column = self::getColumnName($column_tokens);

                if ($column === false) {
                    return null;
                }

                $columns[] = $column;
            }
        }

        $writes = $this->parseInsertedValues($table, $columns);

        if ($writes === null) {
            return null;
        }

        // the inserted row (MySQL), whose columns can have names of their own
        $alias = $this->takeAlias();
        if ($alias !== null) {
            $updated_tables[$alias] = $table;
            if ($this->peek() === '(') {
                $this->takeParenthesized();
            }
        }

        // ON DUPLICATE KEY UPDATE (MySQL), ON CONFLICT ... DO UPDATE SET (PostgreSQL, SQLite)
        if ($this->peekWord() === 'on') {
            $this->takeUntil(['update', 'returning']);

            if ($this->skipWord(['update'])) {
                $this->skipWord(['set']);
                $assignments = self::getAssignments(
                    $this->takeUntil(self::ASSIGNMENTS_ENDS),
                    $updated_tables,
                    $table,
                );

                if ($assignments === null) {
                    return null;
                }

                $writes = [...$writes, ...$assignments];
                // the condition of the update
                $this->takeUntil(['returning']);
            }
        }

        $reads = $this->parseReturning($tables);

        return $reads === null ? null : ['writes' => $writes, 'reads' => $reads];
    }

    /**
     * What an INSERT stores, from VALUES, SET, SELECT, DEFAULT VALUES or FORMAT
     *
     * @param list<?string>|null $columns
     * @return list<Write>|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function parseInsertedValues(?string $table, ?array $columns): ?array
    {
        if ($this->skipWord(['values', 'value'])) {
            if ($this->peek() === 'hole') {
                // the rows in a part the analysis doesn't know the text of (`VALUES ` . implode(',', $rows)): each of
                // its parts can be in any of the columns, up to ON DUPLICATE KEY UPDATE / ON CONFLICT and RETURNING
                return self::getInsertedData($table, $columns, $this->takeUntil(['as', 'on', 'returning']));
            }

            $writes = [];

            while ($this->peek() === '(') {
                $values = [];
                $several_from = null;
                foreach (self::splitList($this->takeParenthesized()) as $offset => $value_tokens) {
                    $value = self::getValue($value_tokens, [$table]);
                    $values[] = $value;
                    if ($several_from === null && $value['holes'] !== []) {
                        $several_from = $offset;
                    }
                }

                $writes = [...$writes, ...self::getInsertedRow($table, $columns, $values, $several_from)];

                if ($this->peek() !== ',') {
                    break;
                }

                $this->position++;
            }

            return $writes;
        }

        if ($this->skipWord(['set'])) {
            return self::getAssignments($this->takeUntil(self::ASSIGNMENTS_ENDS), [$table], $table);
        }

        if ($this->peekWord() === 'select' || $this->peek() === '(') {
            // INSERT ... SELECT copies the columns it selects
            $start = $this->position;
            $this->takeUntil(['on', 'returning']);
            // the ON of a join
            while ($this->peekWord() === 'on' && !in_array($this->peekWord(1), ['duplicate', 'conflict'], true)) {
                $this->position++;
                $this->takeUntil(['on', 'returning']);
            }

            $reads = self::parseSelect(array_slice($this->tokens, $start, $this->position - $start));

            if ($reads === null) {
                return null;
            }

            $values = [];
            $several_from = null;
            foreach ($reads as $offset => $read) {
                $values[] = $read['value'];
                if ($several_from === null && $read['all_columns']) {
                    $several_from = $offset;
                }
            }

            return self::getInsertedRow($table, $columns, $values, $several_from);
        }

        if ($this->peekWord() === 'default') {
            $this->position += 2;

            return [];
        }

        if ($this->skipWord(['format'])) {
            // INSERT INTO t (a, b) FORMAT JSONEachRow ... (ClickHouse): the parts of the data (up to the end: nothing
            // follows it) the analysis doesn't know can be in any of the columns, and the data names no column of a
            // table. A name of the format the analysis doesn't know the text of can hold the data.
            $data = array_slice($this->tokens, $this->position);
            $this->position = count($this->tokens);
            $this->ends_with_data = true;

            return self::getInsertedData($table, $columns, $data);
        }

        return null;
    }

    /**
     * The writes of the values of a row, in order. When there are fewer than the columns, the value at $several_from
     * (`*`, `implode(',', $values)`) is several of them: it and the next ones can be in any column from there.
     *
     * @param list<?string>|null $columns
     * @param list<Value> $values
     * @return list<Write>
     * @psalm-pure
     */
    private static function getInsertedRow(?string $table, ?array $columns, array $values, ?int $several_from): array
    {
        $columns ??= [];
        if (count($values) >= count($columns)) {
            $several_from = null;
        }

        // a part of the names the analysis doesn't know the text of is several columns, which shift the next ones
        $unknown = array_search(null, $columns, true);
        if ($unknown !== false && count($values) > count($columns)) {
            $columns = array_slice($columns, 0, $unknown);
        }

        $writes = [];

        foreach ($values as $offset => $value) {
            $value_columns = $several_from === null || $offset < $several_from
                ? [$columns[$offset] ?? null]
                : array_slice($columns, $offset);

            foreach ($value_columns as $column) {
                $writes[] = ['table' => $table, 'column' => $column, 'value' => $value];
            }
        }

        return $writes;
    }

    /**
     * The writes of data that isn't parsed, whose parts can be in any of the columns
     *
     * @param list<?string>|null $columns
     * @param list<Token> $data
     * @return list<Write>
     * @psalm-pure
     */
    private static function getInsertedData(?string $table, ?array $columns, array $data): array
    {
        $value = self::getValue($data, []);
        $value['columns'] = [];
        $writes = [];

        foreach ($columns ?? [null] as $column) {
            $writes[] = ['table' => $table, 'column' => $column, 'value' => $value];
        }

        return $writes;
    }

    /**
     * The columns of RETURNING, which ends the statement
     *
     * @param array<array-key, ?string> $tables
     * @return list<Read>|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function parseReturning(array $tables): ?array
    {
        if ($this->skipWord(['returning'])) {
            return self::getReads(array_slice($this->tokens, $this->position), $tables);
        }

        return $this->peek() === null ? [] : null;
    }

    /**
     * @return array{writes: list<Write>, reads: list<Read>}|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function parseUpdate(): ?array
    {
        $this->position++;
        $this->skipModifiers(['low_priority', 'ignore', 'only', 'or']);
        $tables = $this->parseFrom(['set']);

        if ($tables === null || !$this->skipWord(['set'])) {
            return null;
        }

        $distinct_tables = self::getAllTablesColumns($tables, null);
        $default_table = count($distinct_tables) === 1 ? $distinct_tables[0][0] : null;
        $assignments = $this->takeUntil(self::ASSIGNMENTS_ENDS);

        // PostgreSQL, SQLite, SQL Server, where the table updated can be an alias of this clause
        if ($this->skipWord(['from'])) {
            $from_tables = $this->parseFrom();

            if ($from_tables === null) {
                return null;
            }

            if ($default_table !== null && array_key_exists($default_table, $from_tables)) {
                $default_table = $from_tables[$default_table];
            }

            $tables = $from_tables + $tables;
        }

        $writes = self::getAssignments($assignments, $tables, $default_table);

        if ($writes === null) {
            return null;
        }

        // WHERE, ORDER BY, LIMIT
        $this->takeUntil(['returning']);
        $reads = $this->parseReturning($tables);

        return $reads === null ? null : ['writes' => $writes, 'reads' => $reads];
    }

    /**
     * `ALTER TABLE t [ON CLUSTER c] UPDATE a = ... WHERE ...` (ClickHouse) stores as an UPDATE does, in each of the
     * commands separated by commas; the other commands and ALTERs are DDL, which stores nothing. A part the analysis
     * doesn't know the text of, outside of the values of the UPDATEs, can hold an UPDATE: the query can't be parsed.
     *
     * @return array{writes: list<Write>, reads: list<Read>}|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function parseAlter(): ?array
    {
        $this->position++;

        if (!$this->skipWord(['table'])) {
            return self::containsHole(array_slice($this->tokens, $this->position))
                ? null
                : ['writes' => [], 'reads' => []];
        }

        $table = $this->parseTableName();

        if ($table === false) {
            return null;
        }

        if ($this->peekWord() === 'on') {
            $cluster = $this->tokens[$this->position + 2] ?? null;
            if ($this->peekWord(1) !== 'cluster'
                || $cluster === null
                || !in_array($cluster[0], ['word', 'ident', 'string'], true)
                || $cluster[2] !== []
                || ($this->tokens[$this->position + 3][3] ?? false)
            ) {
                return null;
            }

            $this->position += 3;
        }

        // a name ending with a part the analysis doesn't know the text of can hold the commands
        if ($table === null && $this->peek() === null) {
            return null;
        }

        $tables = $table === null ? [null] : [$table => $table];
        $writes = [];

        while (true) {
            if ($this->skipWord(['update'])) {
                $assignments = self::getAssignments($this->takeUntil(self::ASSIGNMENTS_ENDS), $tables, $table);

                // ClickHouse requires WHERE: without it, the end of the last value holds it, and maybe more commands
                if ($assignments === null || $this->peekWord() !== 'where') {
                    return null;
                }

                $writes = [...$writes, ...$assignments];
            }

            // the rest of the command, up to the comma before the next one
            if (self::containsHole($this->takeUntil([',']))) {
                return null;
            }

            if ($this->peek() === null) {
                return ['writes' => $writes, 'reads' => []];
            }

            // the comma
            $this->position++;
        }
    }

    /**
     * Whether the tokens contain a part the analysis doesn't know the text of, but a number, which can hold SQL
     *
     * @param list<Token> $tokens
     * @psalm-pure
     */
    private static function containsHole(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($token[0] === 'hole') {
                return true;
            }
        }

        return false;
    }

    /**
     * What the assignments of a SET clause store
     *
     * @param list<Token> $assignments
     * @param array<array-key, ?string> $tables the tables, by alias, the columns can be of
     * @return list<Write>|null
     * @psalm-pure
     */
    private static function getAssignments(array $assignments, array $tables, ?string $default_table): ?array
    {
        $writes = [];

        foreach (self::splitList($assignments) as $assignment) {
            $parser = new self($assignment);
            $target = $parser->takeUntil(['=']);
            $column = self::getColumnName($target);

            if ($column === false || $parser->peek() === null) {
                return null;
            }

            [$qualifier] = self::scanName($target, 0);

            // `$prefix . 'users.name'`
            if ($qualifier !== null && self::isHole($target[0] ?? $qualifier)) {
                $qualifier = ['hole', '', [], false];
            }

            $writes[] = [
                'table' => $qualifier === null ? $default_table : self::resolveTable($qualifier, $tables),
                'column' => $column,
                'value' => self::getValue(array_slice($assignment, count($target) + 1), $tables),
            ];
        }

        return $writes;
    }

    /**
     * The columns a SELECT (or several joined by UNION) gives, in order
     *
     * @param list<Token> $tokens
     * @return list<Read>|null
     * @psalm-pure
     */
    private static function parseSelect(array $tokens): ?array
    {
        while (self::isParenthesized($tokens)) {
            $tokens = array_slice($tokens, 1, -1);
        }

        $parser = new self($tokens);
        $reads = null;

        while (true) {
            $part = $parser->takeUntil(['union', 'intersect', 'except']);
            $part_reads = self::isParenthesized($part) ? self::parseSelect($part) : self::parseSimpleSelect($part);

            if ($part_reads === null || ($reads !== null && count($part_reads) !== count($reads))) {
                return null;
            }

            if ($reads === null) {
                $reads = $part_reads;
            } else {
                // the columns of the other parts are under the names of those of the first, by position
                foreach ($reads as $offset => $read) {
                    if (!isset($part_reads[$offset])) {
                        return null;
                    }

                    $part_value = $part_reads[$offset]['value'];
                    $reads[$offset] = [
                        'keys' => $read['keys'],
                        'any_key' => $read['any_key'] || $read['all_columns'],
                        'all_columns' => false,
                        'value' => [
                            'holes' => [...$read['value']['holes'], ...$part_value['holes']],
                            'placeholders' => [
                                ...$read['value']['placeholders'],
                                ...$part_value['placeholders'],
                            ],
                            'columns' => [...$read['value']['columns'], ...$part_value['columns']],
                        ],
                    ];
                }
            }

            if ($parser->peek() === null) {
                return $reads;
            }

            $parser->position++;
            $parser->skipWord(['all', 'distinct']);
        }
    }

    /**
     * @param list<Token> $tokens
     * @return list<Read>|null
     * @psalm-pure
     */
    private static function parseSimpleSelect(array $tokens): ?array
    {
        $parser = new self($tokens);

        if (!$parser->skipWord(['select'])) {
            return null;
        }

        while ($parser->skipWord(['distinct', 'all', 'distinctrow', 'high_priority', 'straight_join', 'sql_no_cache',
            'sql_cache', 'sql_calc_found_rows', 'sql_small_result', 'sql_big_result', 'sql_buffer_result'])
        ) {
            // DISTINCT ON (...) (PostgreSQL)
            if ($parser->peekWord() === 'on' && $parser->peek(1) === '(') {
                $parser->position++;
                $parser->takeParenthesized();
            }
        }

        // TOP n, TOP (n) PERCENT, TOP n WITH TIES (SQL Server)
        if ($parser->peekWord() === 'top'
            && in_array($parser->peek(1), ['(', 'number', 'placeholder', 'hole', 'number_hole'], true)
        ) {
            $parser->position++;
            if ($parser->peek() === '(') {
                $parser->takeParenthesized();
            } else {
                $parser->position++;
            }

            $parser->skipWord(['percent']);
            if ($parser->skipWord(['with'])) {
                $parser->skipWord(['ties']);
            }
        }

        $items = $parser->takeUntil(['from', 'into', 'where', 'group', 'having', 'order', 'limit', 'window']);
        $tables = $parser->skipWord(['from']) ? $parser->parseFrom() : [];

        return $tables === null ? null : self::getReads($items, $tables);
    }

    /**
     * What each of the selected items gives
     *
     * @param list<Token> $items
     * @param array<array-key, ?string> $tables
     * @return list<Read>|null
     * @psalm-pure
     */
    private static function getReads(array $items, array $tables): ?array
    {
        $reads = [];
        $after_star = false;

        foreach (self::splitList($items) as $offset => $item) {
            $read = self::getRead($item, $tables, $after_star ? null : $offset);

            if ($read === null) {
                return null;
            }

            $after_star = $after_star || $read['all_columns'];
            $reads[] = $read;
        }

        return $reads;
    }

    /**
     * What a selected item gives, under its name and its position
     *
     * @param list<Token> $item
     * @param array<array-key, ?string> $tables
     * @return Read|null
     * @psalm-pure
     */
    private static function getRead(array $item, array $tables, ?int $position): ?array
    {
        if ($item === []) {
            return null;
        }

        $alias = null;
        $count = count($item);

        // `expression AS alias`, `expression alias`
        if ($count >= 2) {
            $last = $item[$count - 1];
            $before = $item[$count - 2];

            if (self::getIdentifier($last) !== null) {
                if (self::getWord($before) === 'as') {
                    $alias = $last;
                    $item = array_slice($item, 0, -2);
                } elseif (!in_array(self::getWord($last), self::KEYWORDS, true)
                    && in_array($before[0], [')', 'word', 'ident', 'string', 'number'], true)
                    && !($last[0] === 'word' && in_array(self::getWord($before), self::KEYWORDS, true))
                ) {
                    $alias = $last;
                    $item = array_slice($item, 0, -1);
                }
            }
        }

        $value = self::getValue($item, $tables);
        $name = self::getColumnName($item);
        [$qualifier, $start, $end] = self::scanName($item, 0);
        $all_columns = false;

        // `*`, `t.*` and a part the analysis doesn't know the text of, which can name any columns
        if ($name === null || ($end === count($item) && $item[$start][0] === '*')) {
            if ($qualifier === null) {
                $value['columns'] = self::getAllTablesColumns($tables, null);
            }

            $all_columns = $alias === null;
        }

        if ($all_columns) {
            return ['keys' => [], 'any_key' => false, 'all_columns' => true, 'value' => $value];
        }

        if ($alias !== null) {
            $name = self::getColumnName([$alias]);
        }

        $keys = [];
        if ($name !== false && $name !== null) {
            $keys[] = $name;
        }

        if ($position !== null) {
            $keys[] = $position;
        }

        return [
            'keys' => $keys,
            // the name PDO gives an expression without an alias is its text, which isn't modelled
            'any_key' => $name === false || $name === null,
            'all_columns' => false,
            'value' => $value,
        ];
    }

    /**
     * The tables of a FROM clause (or of the start of an UPDATE), by alias and by name, up to what ends it
     *
     * @param list<string> $ends
     * @return array<array-key, ?string>|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function parseFrom(array $ends = self::FROM_ENDS): ?array
    {
        $tables = [];
        $expects_table = true;

        while ($this->peek() !== null) {
            if ($this->peek() === ',') {
                $this->position++;
                $expects_table = true;
                continue;
            }

            if ($this->skipWord(self::JOINS)) {
                $expects_table = true;
                continue;
            }

            // a table can be named `settings`, `format` or `lock`
            if (!$expects_table && in_array($this->peekWord(), $ends, true)) {
                break;
            }

            $expects_table = false;

            if ($this->skipWord(['on', 'using'])) {
                // the condition of the join: up to the next table
                $this->takeUntil([',', ...self::JOINS, ...$ends]);
                continue;
            }

            if ($this->peek() === '(') {
                // a derived table: what it selects isn't followed, so its columns can be any
                $closing = self::getClosingParenthesis($this->tokens, $this->position);

                if ($closing === null) {
                    return null;
                }

                $table = null;
                $this->position = $closing + 1;
            } else {
                $table = $this->parseTableName();

                if ($table === false) {
                    return null;
                }

                if ($table !== null) {
                    $tables[$table] = $table;
                }
            }

            $has_as = $this->skipWord(['as']);
            $alias = $this->tokens[$this->position] ?? null;
            $alias_name = $alias === null ? null : self::getIdentifier($alias);

            if ($alias_name !== null
                && !in_array(self::getWord($alias), self::KEYWORDS, true)
                && ($has_as || !in_array(self::getWord($alias), $ends, true))
                && !in_array(self::getWord($alias), self::TABLE_MODIFIERS, true)
            ) {
                $tables[strtolower($alias_name)] = $table;
                $this->position++;
            } elseif ($table === null) {
                $tables[] = null;
            }

            if (!$this->skipTableModifiers()) {
                return null;
            }
        }

        return $tables;
    }

    /**
     * Skips what can follow a table and its alias, and returns false if it can't be parsed
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function skipTableModifiers(): bool
    {
        // FINAL, SAMPLE 1/10 OFFSET 1/2 (ClickHouse)
        $this->skipWord(['final']);

        if ($this->skipWord(['sample'])) {
            while (in_array($this->peek(), ['number', '/'], true) || $this->peekWord() === 'offset') {
                $this->position++;
            }
        }

        // index hints (MySQL): USE INDEX (...), FORCE INDEX FOR ORDER BY (...)
        while ($this->skipWord(['use', 'force', 'ignore'])) {
            $this->takeUntil(['(']);

            if ($this->peek() === null) {
                return false;
            }

            $this->takeParenthesized();
        }

        return true;
    }

    /**
     * The name of a table (without its schema), null when the query doesn't say which, and false if what follows isn't
     * a name
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function parseTableName(): string|null|false
    {
        $token = $this->tokens[$this->position] ?? null;

        if ($token === null) {
            return false;
        }

        if (self::isHole($token)) {
            $this->position++;
            // `$prefix . 'users'`
            while (self::isNamePart($this->tokens[$this->position] ?? null)) {
                $this->position++;
            }

            return null;
        }

        $name = self::getIdentifier($token);

        if ($name === null || in_array(self::getWord($token), ['select', 'values', 'set'], true)) {
            return false;
        }

        $this->position++;
        $holes = $token[2] !== [];

        // schema.table
        while ($this->peek() === '.') {
            $next = $this->tokens[$this->position + 1] ?? null;

            if ($next === null) {
                return false;
            }

            $name = self::getIdentifier($next);

            if ($name === null && !self::isHole($next)) {
                return false;
            }

            $this->position += 2;
            $holes = $holes || $next[2] !== [];
        }

        // `'users_' . $suffix`
        while (self::isNamePart($this->tokens[$this->position] ?? null)) {
            $holes = true;
            $this->position++;
        }

        return $holes || $name === null ? null : strtolower($name);
    }

    /**
     * The holes, placeholders and columns of the expression
     *
     * @param list<Token> $tokens
     * @param array<array-key, ?string> $tables the tables, by alias, a column without a table can be of
     * @return Value
     * @psalm-pure
     */
    private static function getValue(array $tokens, array $tables): array
    {
        $holes = [];
        $placeholders = [];
        $columns = [];
        $has_subquery = false;
        $name_end = 0;

        foreach ($tokens as $offset => $token) {
            foreach ($token[2] as $hole) {
                $holes[] = $hole;
            }

            if ($token[0] === 'placeholder') {
                $placeholders[] = self::getPlaceholder($token[1]);
                continue;
            }

            $word = self::getWord($token);
            $has_subquery = $has_subquery || $word === 'select';

            $before = $tokens[$offset - 1] ?? null;

            // the rest of a name, the type of a cast (`x::text`, `CAST(x AS text)`) and an alias
            if ($offset < $name_end
                || (!self::isHole($token) && self::getIdentifier($token) === null)
                || ($before !== null
                    && ($before[0] === '.' || $before[0] === ':' || self::getWord($before) === 'as'))
            ) {
                continue;
            }

            [$qualifier, $start, $name_end] = self::scanName($tokens, $offset);
            $is_whole = $name_end === $start + 1;

            // a function, and a part the analysis doesn't know the text of, which is a value
            if (($tokens[$name_end][0] ?? '') === '(' || ($is_whole && $qualifier === null && self::isHole($token))) {
                continue;
            }

            $column = self::getIdentifier($tokens[$start] ?? $token);

            // `title_$language`, `$prefix . 'title'`
            if (!$is_whole || ($tokens[$start][2] ?? []) !== [] || ($tokens[$start][0] ?? '') === '*') {
                $column = null;
            } elseif ($column === null) {
                continue;
            } else {
                $column = strtolower($column);
            }

            if ($qualifier !== null) {
                $columns[] = [self::resolveTable($qualifier, $tables), $column];
            } elseif ($word === null
                || (!in_array($word, self::KEYWORDS, true) && !self::isFunctionLikeKeyword($word))
            ) {
                $columns = [...$columns, ...self::getAllTablesColumns($tables, $column)];
            }
        }

        // what a subquery selects isn't followed: any column
        return [
            'holes' => $holes,
            'placeholders' => $placeholders,
            'columns' => $has_subquery ? [[null, null]] : $columns,
        ];
    }

    /**
     * @param array<array-key, ?string> $tables
     * @return list<Column>
     * @psalm-pure
     */
    private static function getAllTablesColumns(array $tables, ?string $column): array
    {
        $columns = [];
        $seen = [];

        foreach ($tables as $table) {
            if (isset($seen[(string) $table])) {
                continue;
            }

            $seen[(string) $table] = true;
            $columns[] = [$table, $column];
        }

        return $columns === [] ? [[null, $column]] : $columns;
    }

    /**
     * Words of expressions that name no column
     *
     * @psalm-pure
     */
    private static function isFunctionLikeKeyword(string $word): bool
    {
        return in_array(strtolower($word), [
            'current_date', 'current_time', 'current_timestamp', 'current_user', 'localtime', 'localtimestamp',
            'session_user', 'now', 'sysdate', 'utc_timestamp', 'utc_date', 'utc_time',
        ], true);
    }

    /**
     * @psalm-pure
     */
    private static function getPlaceholder(string $text): int|string
    {
        // {name:Type}
        if (str_starts_with($text, '{')) {
            return explode(':', substr($text, 1, -1), 2)[0];
        }

        $name = substr($text, 1);

        return match ($text[0] ?? '') {
            // numbered by tokenize()
            '?' => (int) $name,
            '$' => (int) $name - 1,
            default => $name,
        };
    }

    /**
     * The table a qualifier names, by its alias or its name, null when the query doesn't say which
     *
     * @param Token $qualifier
     * @param array<array-key, ?string> $tables
     * @psalm-pure
     */
    private static function resolveTable(array $qualifier, array $tables): ?string
    {
        $name = self::getIdentifier($qualifier);

        if ($name === null || $qualifier[2] !== []) {
            return null;
        }

        $name = strtolower($name);

        return array_key_exists($name, $tables) ? $tables[$name] : $name;
    }

    /**
     * The name (`c`, `t.c`, `s.t.c`) at the offset: the token naming its table, where the column starts, and where the
     * name ends. The table is a hole when the query doesn't say which.
     *
     * @param list<Token> $tokens
     * @return array{?Token, int, int}
     * @psalm-pure
     */
    private static function scanName(array $tokens, int $offset): array
    {
        $qualifier = null;
        $end = $offset + 1;

        while (isset($tokens[$offset])
            && (self::isHole($tokens[$offset]) || self::getIdentifier($tokens[$offset]) !== null)
        ) {
            while (self::isNamePart($tokens[$end] ?? null)) {
                $end++;
            }

            if (($tokens[$end][0] ?? '') !== '.' || !isset($tokens[$end + 1])) {
                break;
            }

            $qualifier = match (true) {
                $end === $offset + 1 => $tokens[$offset],
                // `$prefix . 'users.name'`
                $end === $offset + 2 && self::isHole($tokens[$offset]) => $tokens[$offset + 1] ?? $tokens[$offset],
                default => ['hole', '', [], false],
            };
            $offset = $end + 1;
            $end = $offset + 1;
        }

        return [$qualifier, $offset, $end];
    }

    /**
     * The name of a column (`c`, `t.c`), null when the query doesn't say which, and false for anything else
     *
     * @param list<Token> $tokens
     * @psalm-pure
     */
    private static function getColumnName(array $tokens): string|null|false
    {
        [, $start, $end] = self::scanName($tokens, 0);

        if ($end !== count($tokens) || !isset($tokens[$start])) {
            return false;
        }

        $first = $tokens[$start];
        $name = self::getIdentifier($first);

        if ($name === null && $first[0] !== 'hole') {
            return false;
        }

        return $end === $start + 1 && $first[2] === [] ? $name : null;
    }

    /**
     * Whether the token is a part the analysis doesn't know the text of
     *
     * @param Token $token
     * @psalm-pure
     */
    private static function isHole(array $token): bool
    {
        return $token[0] === 'hole' || $token[0] === 'number_hole';
    }

    /**
     * Whether the token goes on with the name before it (`users_` . $suffix)
     *
     * @param Token|null $token
     * @psalm-pure
     */
    private static function isNamePart(?array $token): bool
    {
        return $token !== null && $token[3]
            && (self::isHole($token) || self::getIdentifier($token) !== null)
            && !in_array(self::getWord($token), self::KEYWORDS, true);
    }

    /**
     * @param Token|null $token
     * @psalm-pure
     */
    private static function getWord(?array $token): ?string
    {
        return $token !== null && $token[0] === 'word' ? strtolower($token[1]) : null;
    }

    /**
     * The name a word or a quoted identifier gives
     *
     * @param Token $token
     * @psalm-pure
     */
    private static function getIdentifier(array $token): ?string
    {
        return $token[0] === 'word' || $token[0] === 'ident' ? self::unquote($token[1]) : null;
    }

    /**
     * @psalm-pure
     */
    private static function unquote(string $name): string
    {
        if ($name !== '' && in_array($name[0], ['`', '"', '['], true)) {
            return substr($name, 1, -1);
        }

        return $name;
    }

    /**
     * The type of the token $ahead of the current position
     *
     * @psalm-capabilities read-props
     */
    private function peek(int $ahead = 0): ?string
    {
        return $this->tokens[$this->position + $ahead][0] ?? null;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function peekWord(int $ahead = 0): ?string
    {
        return self::getWord($this->tokens[$this->position + $ahead] ?? null);
    }

    /**
     * Moves after the word at the current position if it is one of these
     *
     * @param list<string> $words
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function skipWord(array $words): bool
    {
        if (!in_array($this->peekWord(), $words, true)) {
            return false;
        }

        $this->position++;

        return true;
    }

    /**
     * @param list<string> $modifiers
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function skipModifiers(array $modifiers): void
    {
        while ($this->skipWord($modifiers)) {
            // INSERT OR REPLACE / OR IGNORE (SQLite)
            $this->skipWord(['replace', 'ignore', 'rollback', 'abort', 'fail']);
        }
    }

    /**
     * The name after AS, lowercase
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function takeAlias(): ?string
    {
        if (!$this->skipWord(['as']) || !isset($this->tokens[$this->position])) {
            return null;
        }

        $alias = self::getIdentifier($this->tokens[$this->position]);
        $this->position++;

        return $alias === null ? null : strtolower($alias);
    }

    /**
     * @psalm-capabilities read-props
     */
    private function isSelectAhead(): bool
    {
        $ahead = 0;

        while ($this->peek($ahead) === '(') {
            $ahead++;
        }

        return in_array($this->peekWord($ahead), ['select', 'with'], true);
    }

    /**
     * The tokens inside the parentheses that start at the current position, after which it moves
     *
     * @return list<Token>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function takeParenthesized(): array
    {
        $start = $this->position + 1;
        $closing = self::getClosingParenthesis($this->tokens, $this->position) ?? count($this->tokens);
        $this->position = $closing + 1;

        return array_slice($this->tokens, $start, $closing - $start);
    }

    /**
     * The tokens from the current position up to one of the words or of the punctuation outside parentheses and
     * brackets, where it moves
     *
     * @param list<string> $ends
     * @return list<Token>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function takeUntil(array $ends): array
    {
        $depth = 0;
        $start = $this->position;

        while (($type = $this->peek()) !== null) {
            if ($depth === 0 && in_array($this->peekWord() ?? $type, $ends, true)) {
                // but the name of a column (`t.format`) and IS DISTINCT FROM
                $before = $this->tokens[$this->position - 1] ?? null;
                if ($type !== 'word' || $before === null || ($before[0] !== '.'
                    && (self::getWord($before) !== 'distinct' || $this->peekWord() !== 'from'))
                ) {
                    break;
                }
            }

            if ($type === '(' || $type === '[') {
                $depth++;
            } elseif ($type === ')' || $type === ']') {
                $depth--;
            }

            $this->position++;
        }

        return array_slice($this->tokens, $start, $this->position - $start);
    }

    /**
     * Whether the tokens are in the same parentheses
     *
     * @param list<Token> $tokens
     * @psalm-pure
     */
    private static function isParenthesized(array $tokens): bool
    {
        return isset($tokens[0]) && $tokens[0][0] === '('
            && self::getClosingParenthesis($tokens, 0) === count($tokens) - 1;
    }

    /**
     * @param list<Token> $tokens
     * @psalm-pure
     */
    private static function getClosingParenthesis(array $tokens, int $opening): ?int
    {
        $depth = 0;
        $count = count($tokens);

        for ($offset = $opening; $offset < $count; $offset++) {
            if ($tokens[$offset][0] === '(') {
                $depth++;
            } elseif ($tokens[$offset][0] === ')') {
                $depth--;

                if ($depth === 0) {
                    return $offset;
                }
            }
        }

        return null;
    }

    /**
     * The items of a list separated by commas outside parentheses and brackets
     *
     * @param list<Token> $tokens
     * @return list<list<Token>>
     * @psalm-pure
     */
    private static function splitList(array $tokens): array
    {
        if ($tokens === []) {
            return [];
        }

        $parser = new self($tokens);
        $items = [$parser->takeUntil([','])];

        while ($parser->peek() !== null) {
            $parser->position++;
            $items[] = $parser->takeUntil([',']);
        }

        return $items;
    }

    /**
     * The tokens of the text: [type, text, the holes it contains, whether it follows the previous one without a space];
     * the types are `word`, `ident` (a quoted identifier), `string`, `number`, `placeholder` (`?` being followed by its
     * number), `hole`, `number_hole` (whose text is a number), and the character of any other punctuation. Null if the
     * text doesn't end a string or a comment it starts.
     *
     * @param list<int> $number_holes
     * @return list<Token>|null
     * @psalm-pure
     */
    private static function tokenize(string $sql, array $number_holes): ?array
    {
        $tokens = [];
        $length = strlen($sql);
        $offset = 0;
        $placeholder_count = 0;
        $glued = false;

        while ($offset < $length) {
            $char = $sql[$offset];

            if ($char === ' ' || $char === "\t" || $char === "\n" || $char === "\r" || $char === "\f") {
                $offset++;
                $glued = false;
                continue;
            }

            // comments
            // a part the analysis doesn't know the text of in a comment can end it, and the query can go on with it
            if (($char === '-' && ($sql[$offset + 1] ?? '') === '-') || $char === '#') {
                $end = strpos($sql, "\n", $offset);
                $end = $end === false ? $length : $end + 1;
                if (str_contains(substr($sql, $offset, $end - $offset), self::HOLE_MARKER)) {
                    return null;
                }
                $offset = $end;
                $glued = false;
                continue;
            }

            if ($char === '/' && ($sql[$offset + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $offset + 2);
                if ($end === false || str_contains(substr($sql, $offset, $end - $offset), self::HOLE_MARKER)) {
                    return null;
                }
                $offset = $end + 2;
                $glued = false;
                continue;
            }

            if ($char === '?' && !in_array($sql[$offset + 1] ?? '', ['|', '&', '?'], true)) {
                $tokens[] = ['placeholder', '?' . $placeholder_count++, [], $glued];
                $offset++;
                $glued = true;
                continue;
            }

            if ($char === self::HOLE_MARKER) {
                $end = strpos($sql, self::HOLE_MARKER, $offset + 1);
                if ($end === false) {
                    return null;
                }
                $text = substr($sql, $offset, $end + 1 - $offset);
                $type = in_array((int) substr($text, 1), $number_holes, true) ? 'number_hole' : 'hole';
            } elseif ($char === '\'' || $char === '"' || $char === '`') {
                $text = self::readQuoted($sql, $offset);
                if ($text === null) {
                    return null;
                }
                // "..." is a string in MySQL: what it holds is its value, as for '...'
                $type = $char === '\'' || ($char === '"' && self::getHoles($text) !== []) ? 'string' : 'ident';
            } elseif ($char === '['
                && ($text = self::matchAt('/\G\[[A-Za-z_][A-Za-z0-9_ ]*\]/', $sql, $offset)) !== null
            ) {
                $type = 'ident';
            } elseif (($text = self::matchAt('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $sql, $offset))
                !== null
            ) {
                $type = 'word';
                $end = $offset + strlen($text);
                // N'...', E'...', X'...', B'...', _utf8'...'
                if (($sql[$end] ?? '') === '\'' && preg_match('/^(?:[nexb]|_\w+)$/i', $text)) {
                    $offset = $end;
                    $text = self::readQuoted($sql, $offset);
                    if ($text === null) {
                        return null;
                    }
                    $type = 'string';
                }
            } elseif (($text = self::matchAt(
                '/\G(?:0x[0-9A-Fa-f]+|[0-9]+(?:\.[0-9]*)?(?:[eE][-+]?[0-9]+)?|\.[0-9]+)/',
                $sql,
                $offset,
            )) !== null) {
                $type = 'number';
            } elseif ($char === ':' && ($sql[$offset + 1] ?? '') !== ':' && ($offset === 0 || $sql[$offset - 1] !== ':')
                && ($text = self::matchAt('/\G:[A-Za-z_][A-Za-z0-9_]*/', $sql, $offset)) !== null
            ) {
                $type = 'placeholder';
            } elseif ($char === '{'
                && ($text = self::matchAt('/\G\{[A-Za-z_][A-Za-z0-9_]*(?::[^{}]*)?\}/', $sql, $offset)) !== null
            ) {
                // {name} and {name:Type} (ClickHouse)
                $type = 'placeholder';
            } elseif ($char === '$' && ($text = self::matchAt('/\G\$[1-9][0-9]*/', $sql, $offset)) !== null) {
                $type = 'placeholder';
            } elseif ($char === '$' && ($delimiter = self::matchAt('/\G\$[A-Za-z_]*\$/', $sql, $offset)) !== null) {
                // a dollar-quoted string (PostgreSQL)
                $end = strpos($sql, $delimiter, $offset + strlen($delimiter));
                if ($end === false) {
                    return null;
                }
                $type = 'string';
                $text = substr($sql, $offset, $end + strlen($delimiter) - $offset);
            } else {
                $type = $char;
                $text = $char;
            }

            $tokens[] = [$type, $text, self::getHoles($text), $glued];
            $offset += strlen($text);
            $glued = true;
        }

        return $tokens;
    }

    /**
     * What the pattern, which starts with `\G`, matches at the offset
     *
     * @param non-empty-string $pattern
     * @psalm-pure
     */
    private static function matchAt(string $pattern, string $sql, int $offset): ?string
    {
        return preg_match($pattern, $sql, $matches, 0, $offset) === 1 ? $matches[0] ?? null : null;
    }

    /**
     * The text of the quoted string or identifier starting at $offset, with its quotes
     *
     * @psalm-pure
     */
    private static function readQuoted(string $sql, int $offset): ?string
    {
        $length = strlen($sql);
        $quote = $sql[$offset] ?? '';
        $position = $offset + 1;

        while ($position < $length) {
            $char = $sql[$position];

            if ($char === '\\' && $quote !== '`') {
                $position += 2;
                continue;
            }

            if ($char === $quote) {
                if (($sql[$position + 1] ?? '') === $quote) {
                    $position += 2;
                    continue;
                }

                return substr($sql, $offset, $position + 1 - $offset);
            }

            $position++;
        }

        return null;
    }

    /**
     * @return list<int>
     * @psalm-pure
     */
    private static function getHoles(string $text): array
    {
        $holes = [];
        $offset = 0;

        while (($start = strpos($text, self::HOLE_MARKER, $offset)) !== false) {
            $end = strpos($text, self::HOLE_MARKER, $start + 1);

            if ($end === false) {
                break;
            }

            $number = substr($text, $start + 1, $end - $start - 1);
            if (ctype_digit($number)) {
                $holes[] = (int) $number;
            }

            $offset = $end + 1;
        }

        return $holes;
    }
}
