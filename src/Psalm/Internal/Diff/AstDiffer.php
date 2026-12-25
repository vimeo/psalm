<?php

declare(strict_types=1);

namespace Psalm\Internal\Diff;

use Closure;
use Exception;
use PhpParser\Node;
use PhpParser\Node\Stmt;

use function array_reverse;
use function count;
use function preg_match;
use function substr;

/**
 * Borrows from https://github.com/nikic/PHP-Parser/blob/master/lib/PhpParser/Internal/Differ.php
 *
 * Implements the Myers diff algorithm.
 *
 * Myers, Eugene W. "An O (ND) difference algorithm and its variations."
 * Algorithmica 1.1 (1986): 251-266.
 *
 * Its own methods are pure, but its subclasses read the statements they diff through mutable
 * php-parser nodes, so it is not marked pure.
 *
 * @internal
 * @psalm-mutable
 */
abstract class AstDiffer
{
    /**
     * @param Closure[_](Stmt, Stmt, string, string, bool &$body_change=): bool $is_equal
     * @param array<int, Stmt> $a
     * @param array<int, Stmt> $b
     * @return array{0:non-empty-list<array<int, int>>, 1: int, 2: int, 3: array<int, bool>}
     * @psalm-pure
     */
    protected static function calculateTrace(
        Closure $is_equal,
        array $a,
        array $b,
        string $a_code,
        string $b_code,
    ): array {
        $n = count($a);
        $m = count($b);
        $max = $n + $m;
        /** @var array<int, int> $v */
        $v = [1 => 0];
        $bc = [];
        $trace = [];
        for ($d = 0; $d <= $max; ++$d) {
            $trace[] = $v;
            for ($k = -$d; $k <= $d; $k += 2) {
                if ($k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1])) {
                    $x = $v[$k + 1];
                } else {
                    $x = $v[$k - 1] + 1;
                }

                $y = $x - $k;

                $body_change = false;

                while ($x < $n && $y < $m && ($is_equal)($a[$x], $b[$y], $a_code, $b_code, $body_change)) {
                    $bc[$x] = $body_change;
                    ++$x;
                    ++$y;

                    $body_change = false;
                }

                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    return [$trace, $x, $y, $bc];
                }
            }
        }
        throw new Exception('Should not happen');
    }

    /**
     * @param array<int, array<int, int>> $trace
     * @param array<int, Stmt|string> $a
     * @param array<int, Stmt|string> $b
     * @param array<int, bool> $bc whether the body of each kept element of $a changed
     * @return list<DiffElem>
     * @psalm-pure
     */
    public static function extractDiff(array $trace, int $x, int $y, array $a, array $b, array $bc = []): array
    {
        $result = [];
        for ($d = count($trace) - 1; $d >= 0; --$d) {
            $v = $trace[$d];
            $k = $x - $y;

            if ($k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1])) {
                $prevK = $k + 1;
            } else {
                $prevK = $k - 1;
            }

            $prevX = $v[$prevK];
            $prevY = $prevX - $prevK;

            while ($x > $prevX && $y > $prevY) {
                $result[] = new DiffElem(
                    $bc[$x - 1] ?? false ? DiffElem::TYPE_KEEP_SIGNATURE : DiffElem::TYPE_KEEP,
                    $a[$x - 1],
                    $b[$y - 1],
                );
                --$x;
                --$y;
            }

            if ($d === 0) {
                break;
            }

            while ($x > $prevX) {
                $result[] = new DiffElem(DiffElem::TYPE_REMOVE, $a[$x - 1], null);
                --$x;
            }

            while ($y > $prevY) {
                $result[] = new DiffElem(DiffElem::TYPE_ADD, null, $b[$y - 1]);
                --$y;
            }
        }

        return array_reverse($result);
    }

    /**
     * Whether the code of a statement matches a regex: the docblock and the signature of a method or a function, and
     * the whole code of another statement
     *
     * @param non-empty-string|null $regex
     * @psalm-pure
     */
    protected static function signatureMatches(Node\Stmt $node, string $code, ?string $regex): bool
    {
        if ($regex === null) {
            return false;
        }

        [$start, $end] = self::getRange($node);

        $first_stmt = $node instanceof Node\FunctionLike ? $node->getStmts()[0] ?? null : null;

        if ($first_stmt !== null) {
            $end = self::getRange($first_stmt)[0] - 1;
        }

        return preg_match($regex, substr($code, $start, $end - $start + 1)) === 1;
    }

    /**
     * Whether the code of a statement, its docblock included, matches a regex
     *
     * @param non-empty-string|null $regex
     * @psalm-pure
     */
    protected static function codeMatches(Node\Stmt $node, string $code, ?string $regex): bool
    {
        return $regex !== null && preg_match($regex, self::getStatementCode($node, $code)) === 1;
    }

    /**
     * The code of a node, its docblock included
     *
     * @psalm-pure
     */
    protected static function getStatementCode(Node $node, string $code): string
    {
        [$start, $end] = self::getRange($node);

        return substr($code, $start, $end - $start + 1);
    }

    /**
     * The start of the docblock of a node, or of the node without one, and its end
     *
     * @return array{int, int}
     * @psalm-pure
     */
    protected static function getRange(Node $node): array
    {
        return [
            $node->getDocComment()?->getStartFilePos() ?? (int) $node->getAttribute('startFilePos'),
            (int) $node->getAttribute('endFilePos'),
        ];
    }
}
