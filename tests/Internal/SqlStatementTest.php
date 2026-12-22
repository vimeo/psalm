<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Codebase\SqlStatement;

use function array_map;
use function implode;
use function str_replace;

/**
 * @psalm-import-type Value from SqlStatement
 */
final class SqlStatementTest extends TestCase
{
    /**
     * The query, where `%n%` is the hole n, and what it writes (`W table.column <- value`) and reads
     * (`R [keys] <- value`, `all` for all the columns under their names), a value being made of holes (`h`),
     * placeholders (`p`) and columns (`c`), and the holes that are numbers
     *
     * @return iterable<string, array{0: string, 1: string, 2?: list<int>}>
     * @psalm-pure
     */
    public static function providerQueries(): iterable
    {
        yield 'a column' => [
            'SELECT name FROM users LIMIT 1',
            'R [name,0] <- h[] p[] c[users.name]',
        ];
        yield 'aliases of tables and columns' => [
            'SELECT u.name AS n, o.total FROM users u JOIN orders AS o ON o.user_id = u.id WHERE u.id = ?',
            'R [n,0] <- h[] p[] c[users.name]; R [total,1] <- h[] p[] c[orders.total]',
        ];
        yield 'the alias of a derived table, whose columns are any' => [
            'SELECT x.a, x.* FROM (SELECT a FROM t) AS x',
            'R [a,0] <- h[] p[] c[?.a]; R [all] <- h[] p[] c[?.*]',
        ];
        yield 'the alias of a table the query doesn\'t name' => [
            'SELECT u.name FROM %0% u WHERE u.id = 1',
            'R [name,0] <- h[] p[] c[?.name]',
        ];
        yield 'a table and a column after a schema' => [
            'SELECT db.users.name FROM db.users',
            'R [name,0] <- h[] p[] c[users.name]',
        ];
        yield 'tables named as a clause of ClickHouse' => [
            'SELECT s.value, f.id FROM format f JOIN settings s ON s.id = f.id WHERE f.id = 1',
            'R [value,0] <- h[] p[] c[settings.value]; R [id,1] <- h[] p[] c[format.id]',
        ];
        yield 'a join on a column named as a clause' => [
            'SELECT s.v FROM t JOIN f ON f.format = t.format JOIN other s ON s.id = f.id',
            'R [v,0] <- h[] p[] c[other.v]',
        ];
        yield 'a table named as a word that is no alias' => [
            'SELECT l.name FROM lock l WHERE 1',
            'R [name,0] <- h[] p[] c[lock.name]',
        ];
        yield 'a table aliased as a clause' => [
            'SELECT settings.v FROM user_settings AS settings',
            'R [v,0] <- h[] p[] c[user_settings.v]',
        ];
        yield 'a column named as a function without parentheses' => [
            'SELECT user FROM sessions',
            'R [user,0] <- h[] p[] c[sessions.user]',
        ];
        yield 'the index hints of a table' => [
            'SELECT a FROM t USE INDEX FOR ORDER BY (i) JOIN b ON b.x = t.y ORDER BY a',
            'R [a,0] <- h[] p[] c[t.a,b.a]',
        ];
        yield 'all columns, each under its name' => [
            'SELECT * FROM users WHERE id = :id',
            'R [all] <- h[] p[] c[users.*]',
        ];
        yield 'all columns of a table' => [
            'SELECT u.*, o.total FROM users u JOIN orders o ON o.user_id = u.id',
            'R [all] <- h[] p[] c[users.*]; R [total] <- h[] p[] c[orders.total]',
        ];
        yield 'columns the query doesn\'t name, which are any' => [
            'SELECT id, %0%, name FROM users',
            'R [id,0] <- h[] p[] c[users.id]; R [all] <- h[0] p[] c[users.*]; R [name] <- h[] p[] c[users.name]',
        ];
        yield 'a column of a table the query doesn\'t name' => [
            'SELECT u.%0% FROM users u JOIN x ON 1',
            'R [all] <- h[0] p[] c[users.*]',
        ];
        yield 'a quoted column the query doesn\'t name' => [
            'SELECT `%0%` FROM users',
            'R [all] <- h[0] p[] c[users.*]',
        ];
        yield 'a column whose name ends with a hole' => [
            'SELECT title_%0% FROM pages',
            'R [all] <- h[0] p[] c[pages.*]',
        ];
        yield 'a column whose name ends with a hole, in an expression' => [
            'SELECT MAX(title_%0%) AS title FROM pages',
            'R [title,0] <- h[0] p[] c[pages.*]',
        ];
        yield 'a column of a table named by a hole' => [
            'SELECT %0%.name FROM users',
            'R [name,0] <- h[0] p[] c[?.name]',
        ];
        yield 'a column of a table whose name starts with a hole' => [
            'SELECT %0%users.name, MAX(%1%users.age) AS age FROM %2%users WHERE 1',
            'R [name,0] <- h[0] p[] c[users.name]; R [age,1] <- h[1] p[] c[users.age]',
        ];
        yield 'a column of a table whose name ends with a hole' => [
            'SELECT users_%0%.name FROM users_%1% WHERE 1',
            'R [name,0] <- h[0] p[] c[?.name]',
        ];
        yield 'all columns of a table whose name starts with a hole' => [
            'SELECT %0%users.* FROM %1%users WHERE 1',
            'R [all] <- h[0] p[] c[users.*]',
        ];
        yield 'a column whose name starts with a hole, of one of the tables' => [
            'SELECT u.%0%name AS n FROM users u JOIN orders o ON o.id = u.id',
            'R [n,0] <- h[0] p[] c[users.*]',
        ];
        yield 'a column of a table with a hole inside its name' => [
            'SELECT users_%0%_old.name FROM users_%1%_old WHERE 1',
            'R [name,0] <- h[0] p[] c[?.name]',
        ];
        yield 'all columns of a table with a hole inside its name' => [
            'SELECT users_%0%_old.* FROM users_%1%_old WHERE 1',
            'R [all] <- h[0] p[] c[?.*]',
        ];
        yield 'a modifier the analysis doesn\'t know the text of' => [
            'SELECT %0% name FROM users',
            'R [0,any] <- h[0] p[] c[users.name]',
        ];
        yield 'an alias before a hole' => [
            'SELECT u.name AS n%0% FROM users u',
            'R [0,any] <- h[0] p[] c[users.name]',
        ];
        yield 'a column the query doesn\'t name, with an alias' => [
            'SELECT %0% AS label FROM users',
            'R [label,0] <- h[0] p[] c[users.*]',
        ];
        yield 'an alias with a hole, which can be any name' => [
            'SELECT name AS `x%0%` FROM users',
            'R [0,any] <- h[] p[] c[users.name]',
        ];
        yield 'all columns of the parts of a UNION, under the names of the first part\'s' => [
            'SELECT * FROM t1 UNION SELECT * FROM t2',
            'R [any] <- h[] p[] c[t1.*,t2.*]',
        ];
        yield 'names as written' => [
            'SELECT userName, u.Bio AS "Text" FROM users u',
            'R [userName,0] <- h[] p[] c[users.username]; R [Text,1] <- h[] p[] c[users.bio]',
        ];
        yield 'the column of a write as written' => [
            'UPDATE users SET userName = ?',
            'W users.userName <- h[] p[0] c[]',
        ];
        yield 'an expression, whose name is its text' => [
            'SELECT COUNT(*), MAX(age) oldest FROM `users`',
            'R [0,any] <- h[] p[] c[]; R [oldest,1] <- h[] p[] c[users.age]',
        ];
        yield 'the type of a cast' => [
            'SELECT x::text FROM t',
            'R [0,any] <- h[] p[] c[t.x]',
        ];
        yield 'positional placeholders' => [
            'INSERT INTO users (name, email) VALUES (?, ?)',
            'W users.name <- h[] p[0] c[]; W users.email <- h[] p[1] c[]',
        ];
        yield 'the placeholders of an array, which is one value' => [
            'INSERT INTO t (a, b, c) VALUES ([?, ?], ARRAY[?, ?], ?)',
            'W t.a <- h[] p[0,1] c[]; W t.b <- h[] p[2,3] c[t.array]; W t.c <- h[] p[4] c[]',
        ];
        yield 'values in a part the analysis doesn\'t know the text of, which can be several columns' => [
            'INSERT INTO t (a, b, c) VALUES (?, %0%)',
            'W t.a <- h[] p[0] c[]; W t.b <- h[0] p[] c[]; W t.c <- h[0] p[] c[]',
        ];
        yield 'values in a string, which can be several columns' => [
            'INSERT INTO t (a, b) VALUES (\'%0%\')',
            'W t.a <- h[0] p[] c[]; W t.b <- h[0] p[] c[]',
        ];
        yield 'names of columns in a part the analysis doesn\'t know the text of, which can be several' => [
            'INSERT INTO t (a, %0%, b) VALUES (?, ?, ?, ?)',
            'W t.a <- h[] p[0] c[]; W t.* <- h[] p[1] c[]; W t.* <- h[] p[2] c[]; W t.* <- h[] p[3] c[]',
        ];
        yield 'named placeholders and a hole in a string' => [
            'INSERT INTO users (name, email) VALUES (:name, :email), (\'x\', \'%0%\')',
            'W users.name <- h[] p[name] c[]; W users.email <- h[] p[email] c[]; '
                . 'W users.name <- h[] p[] c[]; W users.email <- h[0] p[] c[]',
        ];
        yield 'the data after FORMAT, which can be in any of the columns' => [
            'INSERT INTO t (a, b) FORMAT JSONEachRow {"a": %0%}',
            'W t.a <- h[0] p[] c[]; W t.b <- h[0] p[] c[]',
        ];
        yield 'a name of the format the analysis doesn\'t know the text of, which can hold the data' => [
            'INSERT INTO t (a, b) FORMAT %0%',
            'W t.a <- h[0] p[] c[]; W t.b <- h[0] p[] c[]',
        ];
        yield 'INSERT SET' => [
            'INSERT INTO users SET name = ?, bio = CONCAT(?, bio)',
            'W users.name <- h[] p[0] c[]; W users.bio <- h[] p[1] c[users.bio]',
        ];
        yield 'INSERT SELECT, which copies columns' => [
            'INSERT INTO archive (name) SELECT name FROM users WHERE id = ?',
            'W archive.name <- h[] p[] c[users.name]',
        ];
        yield 'INSERT SELECT with several joins' => [
            'INSERT INTO a (x) SELECT p.name FROM users u JOIN orders o ON o.u = ? JOIN products p ON p.id = o.p ON DUPLICATE KEY UPDATE x = ?',
            'W a.x <- h[] p[] c[products.name]; W a.x <- h[] p[1] c[]',
        ];
        yield 'INSERT SELECT of all columns, which can be several' => [
            'INSERT INTO t (a, b) SELECT * FROM u',
            'W t.a <- h[] p[] c[u.*]; W t.b <- h[] p[] c[u.*]',
        ];
        yield 'ON CONFLICT and RETURNING' => [
            'INSERT INTO t (a) VALUES ($1) ON CONFLICT (a) DO UPDATE SET b = excluded.a, c = $2 RETURNING id, a',
            'W t.a <- h[] p[0] c[]; W t.b <- h[] p[] c[t.a]; W t.c <- h[] p[1] c[]; '
                . 'R [id,0] <- h[] p[] c[t.id]; R [a,1] <- h[] p[] c[t.a]',
        ];
        yield 'the alias of the table of an INSERT' => [
            'INSERT INTO t AS x (a) VALUES (?) ON CONFLICT (a) DO UPDATE SET b = x.a',
            'W t.a <- h[] p[0] c[]; W t.b <- h[] p[] c[t.a]',
        ];
        yield 'RETURNING a column after all of them, at a position not known' => [
            'INSERT INTO t (a) VALUES (1) RETURNING *, id',
            'W t.a <- h[] p[] c[]; R [all] <- h[] p[] c[t.*]; R [id] <- h[] p[] c[t.id]',
        ];
        yield 'ON DUPLICATE KEY UPDATE' => [
            'INSERT INTO t (a, b) VALUES (?, ?) ON DUPLICATE KEY UPDATE b = VALUES(b)',
            'W t.a <- h[] p[0] c[]; W t.b <- h[] p[1] c[]; W t.b <- h[] p[] c[t.b]',
        ];
        yield 'ON DUPLICATE KEY UPDATE with an alias of the inserted row' => [
            'INSERT INTO t (a) VALUES (?) AS new ON DUPLICATE KEY UPDATE b = new.a',
            'W t.a <- h[] p[0] c[]; W t.b <- h[] p[] c[t.a]',
        ];
        yield 'ON DUPLICATE KEY UPDATE with an alias of rows the analysis doesn\'t know the text of' => [
            'INSERT INTO t (a) VALUES %0% AS new ON DUPLICATE KEY UPDATE b = new.a',
            'W t.a <- h[0] p[] c[]; W t.b <- h[] p[] c[t.a]',
        ];
        yield 'ON DUPLICATE KEY UPDATE with names for the columns of the inserted row' => [
            'INSERT INTO t (a, b) VALUES %0% AS new(m, n) ON DUPLICATE KEY UPDATE a = new.m',
            'W t.a <- h[0] p[] c[]; W t.b <- h[0] p[] c[]; W t.a <- h[] p[] c[t.m]',
        ];
        yield 'the rows in a part the analysis doesn\'t know the text of ending the statement, which can go on with it' => [
            'INSERT INTO t (a, b) VALUES %0%',
            'null',
        ];
        yield 'the rows in a part the analysis doesn\'t know the text of, then ON DUPLICATE KEY UPDATE' => [
            'INSERT INTO t (a) VALUES %0% ON DUPLICATE KEY UPDATE b = %1%, c = 1',
            'W t.a <- h[0] p[] c[]; W t.b <- h[1] p[] c[]; W t.c <- h[] p[] c[]',
        ];
        yield 'no columns named' => [
            'INSERT INTO users VALUES (?, ?)',
            'W users.* <- h[] p[0] c[]; W users.* <- h[] p[1] c[]',
        ];
        yield 'UPDATE' => [
            'UPDATE users SET name = ?, updated = NOW() WHERE id = ?',
            'W users.name <- h[] p[0] c[]; W users.updated <- h[] p[] c[]',
        ];
        yield 'UPDATE FROM' => [
            'UPDATE users SET name = o.title, bio = ? FROM orders o WHERE o.id = ?',
            'W users.name <- h[] p[] c[orders.title]; W users.bio <- h[] p[0] c[]',
        ];
        yield 'UPDATE of an alias of FROM' => [
            'UPDATE u SET u.name = ?, bio = ? FROM users u WHERE u.id = ?',
            'W users.name <- h[] p[0] c[]; W users.bio <- h[] p[1] c[]',
        ];
        yield 'UPDATE with a join on columns named as clauses' => [
            'UPDATE a JOIN b ON b.format = a.offset AND b.settings = ? SET a.x = ?',
            'W a.x <- h[] p[1] c[]',
        ];
        yield 'UPDATE of a column of a table whose name starts with a hole' => [
            'UPDATE %0%users SET %1%users.name = ? WHERE 1',
            'W ?.name <- h[] p[0] c[]',
        ];
        yield 'UPDATE of tables named or aliased as clauses' => [
            'UPDATE user_settings AS settings JOIN %0%group format ON 1 SET settings.value = ?',
            'W user_settings.value <- h[] p[0] c[]',
        ];
        yield 'IS DISTINCT FROM, which starts no clause' => [
            'UPDATE t SET changed = name IS DISTINCT FROM ?, bio = ? WHERE id = 1',
            'W t.changed <- h[] p[0] c[t.name]; W t.bio <- h[] p[1] c[]',
        ];
        yield 'placeholders of a join before SET' => [
            'UPDATE users u JOIN x ON x.k = ? SET u.name = ? WHERE u.id = ?',
            'W users.name <- h[] p[1] c[]',
        ];
        yield 'a table the query doesn\'t name' => [
            'UPDATE %0% SET name = ?',
            'W ?.name <- h[] p[0] c[]',
        ];
        yield 'a table whose name ends with a hole' => [
            'SELECT name FROM users_%0% WHERE id = 1',
            'R [name,0] <- h[] p[] c[?.name]',
        ];
        yield 'a hole ending a statement, which can go on with it' => [
            'SELECT name FROM users_%0%',
            'null',
        ];
        yield 'a hole ending a statement before another, which can go on with it' => [
            'UPDATE t SET a = %0%; SELECT b FROM t',
            'null',
        ];
        yield 'a hole followed by known text, which is a value' => [
            'UPDATE t SET a = %0% WHERE id = %1% LIMIT 1',
            'W t.a <- h[0] p[] c[]',
        ];
        yield 'a hole of a number ending a statement, which can\'t go on with it' => [
            'UPDATE t SET a = %0% WHERE id = %1%',
            'W t.a <- h[0] p[] c[]',
            [1],
        ];
        yield 'a hole in a comment, which can end it' => [
            'UPDATE t SET a = 1 /* %0% */ WHERE id = 1',
            'null',
        ];
        yield 'a hole in a line comment, which can end it' => [
            "UPDATE t SET a = 1 -- %0%\nWHERE id = 1",
            'null',
        ];
        yield 'UNION' => [
            'SELECT a FROM t1 UNION SELECT b FROM t2',
            'R [a,0] <- h[] p[] c[t1.a,t2.b]',
        ];
        yield 'a UNION in parentheses' => [
            '(SELECT a FROM t1 UNION SELECT b FROM t2) EXCEPT SELECT c FROM t3',
            'R [a,0] <- h[] p[] c[t1.a,t2.b,t3.c]',
        ];
        yield 'TOP (SQL Server)' => [
            'SELECT TOP (?) PERCENT WITH TIES name, ? AS x FROM users',
            'R [name,0] <- h[] p[] c[users.name]; R [x,1] <- h[] p[1] c[]',
        ];
        yield 'a column named top' => [
            'SELECT top, a FROM css',
            'R [top,0] <- h[] p[] c[css.top]; R [a,1] <- h[] p[] c[css.a]',
        ];
        yield 'a subquery, whose columns are any' => [
            'SELECT (SELECT name FROM t2) AS n FROM t1',
            'R [n,0] <- h[] p[] c[?.*]',
        ];
        yield 'DELETE, which stores nothing' => [
            'DELETE FROM users WHERE id = ?',
            '',
        ];
        yield 'ALTER TABLE ... UPDATE (ClickHouse), which stores as an UPDATE does' => [
            'ALTER TABLE t ON CLUSTER main UPDATE a = b, c = ? IN PARTITION 1 WHERE d = ?; INSERT INTO x (y) VALUES (?)',
            'W t.a <- h[] p[] c[t.b]; W t.c <- h[] p[0] c[]; W x.y <- h[] p[2] c[]',
        ];
        yield 'ALTER TABLE and a part the analysis doesn\'t know the text of, which can be an UPDATE' => [
            'ALTER TABLE t %0%',
            'null',
        ];
        yield 'ALTER TABLE ending with a name the analysis doesn\'t know the text of, which can be an UPDATE' => [
            'ALTER TABLE %0%',
            'null',
        ];
        yield 'the commands of an ALTER TABLE, each UPDATE storing' => [
            'ALTER TABLE t DELETE WHERE x = 1, UPDATE a = %0% WHERE y IN (1, 2), UPDATE b = %1% WHERE 1',
            'W t.a <- h[0] p[] c[]; W t.b <- h[1] p[] c[]',
        ];
        yield 'ALTER TABLE and a part the analysis doesn\'t know the text of after a command, which can be an UPDATE' => [
            'ALTER TABLE t DELETE WHERE x = 1, %0%',
            'null',
        ];
        yield 'ALTER TABLE and a part the analysis doesn\'t know the text of in a WHERE, which can end it' => [
            'ALTER TABLE t UPDATE a = 1 WHERE x = %0%',
            'null',
        ];
        yield 'ALTER TABLE and a number in a WHERE, which can\'t end it' => [
            'ALTER TABLE t UPDATE a = %0% WHERE x = %1%',
            'W t.a <- h[0] p[] c[]',
            [1],
        ];
        yield 'another ALTER and a number, which can\'t be a command' => [
            'ALTER USER u SETTINGS max_threads = %0%',
            '',
            [0],
        ];
        yield 'ALTER TABLE ... UPDATE without WHERE, which the last value then holds' => [
            'ALTER TABLE t UPDATE a = %0%',
            'null',
        ];
        yield 'ALTER TABLE and a hole in a string of a WHERE, which can\'t end it' => [
            'ALTER TABLE t UPDATE a = 1 WHERE x = \'%0%\'',
            'W t.a <- h[] p[] c[]',
        ];
        yield 'ALTER TABLE ON CLUSTER and a part the analysis doesn\'t know the text of' => [
            'ALTER TABLE t ON CLUSTER %0% UPDATE a = 1 WHERE 1',
            'null',
        ];
        yield 'ALTER TABLE ON CLUSTER and a part the analysis doesn\'t know the text of glued to the name' => [
            'ALTER TABLE t ON CLUSTER main%0% UPDATE a = 1 WHERE 1',
            'null',
        ];
        yield 'another ALTER and a part the analysis doesn\'t know the text of' => [
            'ALTER %0%',
            'null',
        ];
        yield 'the other ALTERs, ATTACH and DETACH, which store nothing' => [
            'ALTER TABLE t DELETE WHERE a = ?; ALTER TABLE t ADD COLUMN b String DEFAULT ?; DETACH TABLE t; ATTACH TABLE t',
            '',
        ];
        yield 'two statements' => [
            'INSERT INTO a (x) VALUES (?); SELECT y FROM b',
            'W a.x <- h[] p[0] c[]; R [y,0] <- h[] p[] c[b.y]',
        ];
        yield 'a WITH clause, which isn\'t modelled' => [
            'WITH x AS (SELECT 1) SELECT * FROM x',
            'null',
        ];
        yield 'an unterminated string' => [
            'SELECT \'a FROM t',
            'null',
        ];
        yield 'the clauses of ClickHouse after the tables' => [
            'SELECT name FROM t AS x FINAL SAMPLE 1/10 OFFSET 1/2 PREWHERE x.id = ? WHERE x.b = 1 SETTINGS max_threads = 1',
            'R [name,0] <- h[] p[] c[t.name]',
        ];
        yield 'FORMAT ending the tables of a SELECT' => [
            'SELECT name FROM t FORMAT JSON',
            'R [name,0] <- h[] p[] c[t.name]',
        ];
        yield 'the placeholders of ClickHouse' => [
            'INSERT INTO t (a, b) VALUES ({a:Nullable(String)}, {b})',
            'W t.a <- h[] p[a] c[]; W t.b <- h[] p[b] c[]',
        ];
    }

    /**
     * @param list<int> $number_holes
     */
    #[DataProvider('providerQueries')]
    public function testWhatAQueryWritesAndReads(string $sql, string $expected, array $number_holes = []): void
    {
        $parsed = SqlStatement::parse(str_replace('%', SqlStatement::HOLE_MARKER, $sql), $number_holes);

        if ($parsed === null) {
            $this->assertSame($expected, 'null');

            return;
        }

        $parts = [];
        foreach ($parsed['writes'] as $write) {
            $parts[] = 'W ' . ($write['table'] ?? '?') . '.' . ($write['column'] ?? '*') . ' <- '
                . self::formatValue($write['value']);
        }

        foreach ($parsed['reads'] as $read) {
            $keys = $read['keys'];
            if ($read['any_key']) {
                $keys[] = 'any';
            }

            if ($read['all_columns']) {
                $keys[] = 'all';
            }

            $parts[] = 'R [' . implode(',', $keys) . '] <- ' . self::formatValue($read['value']);
        }

        $this->assertSame($expected, implode('; ', $parts));
    }

    /**
     * @param Value $value
     * @psalm-pure
     */
    private static function formatValue(array $value): string
    {
        return 'h[' . implode(',', $value['holes']) . ']'
            . ' p[' . implode(',', $value['placeholders']) . ']'
            . ' c[' . implode(',', array_map(
                static fn(array $column): string => ($column[0] ?? '?') . '.' . ($column[1] ?? '*'),
                $value['columns'],
            )) . ']';
    }
}
