<?php

declare(strict_types=1);

namespace Psalm\Internal\Diff;

use function array_pop;
use function count;
use function explode;
use function min;
use function strlen;
use function strspn;

/**
 * Borrows from https://github.com/nikic/PHP-Parser/blob/master/lib/PhpParser/Internal/Differ.php
 *
 * Implements the Myers diff algorithm.
 *
 * Myers, Eugene W. "An O (ND) difference algorithm and its variations."
 * Algorithmica 1.1 (1986): 251-266.
 *
 * @internal
 * @psalm-immutable
 */
final class FileDiffer
{
    /**
     * The time and memory of the diff grow with the square of the lines it removes and adds
     */
    private const MAX_EDITED_LINES = 500;

    /**
     * @param list<string>    $a
     * @param list<string>    $b
     * @return array{0:non-empty-list<array<int, int>>, 1: int, 2: int}|null
     * @psalm-pure
     */
    private static function calculateTrace(
        array $a,
        array $b,
    ): ?array {
        $n = count($a);
        $m = count($b);
        $max = min($n + $m, self::MAX_EDITED_LINES);
        /** @var array<int, int> $v */
        $v = [1 => 0];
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

                while ($x < $n && $y < $m && $a[$x] === $b[$y]) {
                    ++$x;
                    ++$y;
                }

                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    return [$trace, $x, $y];
                }
            }
        }

        return null;
    }

    /**
     * The changed ranges, as [start in $a_code, end in $a_code, start in $b_code, end in $b_code, lines added so far],
     * or null if more than MAX_EDITED_LINES lines were removed or added
     *
     * @return list<array{int, int, int, int, int}>|null
     * @psalm-pure
     */
    public static function getDiff(string $a_code, string $b_code): ?array
    {
        $a = explode("\n", $a_code);
        $b = explode("\n", $b_code);
        $path = self::calculateTrace($a, $b);

        if ($path === null) {
            return null;
        }

        [$trace, $x, $y] = $path;

        $a_offset = 0;
        $b_offset = 0;
        $line_diff = 0;
        $last_type = null;
        $a_start = 0;
        $b_start = 0;
        $changes = [];

        foreach (self::coalesceReplacements(AstDiffer::extractDiff($trace, $x, $y, $a, $b)) as $diff_elem) {
            $type = $diff_elem->type;
            /** @var string|null $diff_elem->old */
            $old = $diff_elem->old === null ? '' : $diff_elem->old . "\n";
            /** @var string|null $diff_elem->new */
            $new = $diff_elem->new === null ? '' : $diff_elem->new . "\n";

            if ($type !== DiffElem::TYPE_KEEP) {
                if ($type === DiffElem::TYPE_REMOVE) {
                    --$line_diff;
                } elseif ($type === DiffElem::TYPE_ADD) {
                    ++$line_diff;
                }

                $same_length = strspn($old ^ $new, "\0");

                if ($type === $last_type && $same_length === 0) {
                    // the last change goes on with this line
                    array_pop($changes);
                } else {
                    $a_start = $a_offset + $same_length;
                    $b_start = $b_offset + $same_length;
                }

                $changes[] = [
                    $a_start,
                    $a_offset + strlen($old),
                    $b_start,
                    $b_offset + strlen($new),
                    $line_diff,
                ];
            }

            $a_offset += strlen($old);
            $b_offset += strlen($new);
            $last_type = $type;
        }

        return $changes;
    }

    /**
     * Coalesce equal-length sequences of remove+add into a replace operation.
     *
     * @param DiffElem[] $diff
     * @return list<DiffElem>
     * @psalm-pure
     */
    private static function coalesceReplacements(array $diff): array
    {
        $newDiff = [];
        $c = count($diff);
        for ($i = 0; $i < $c; ++$i) {
            $diffType = $diff[$i]->type;
            if ($diffType !== DiffElem::TYPE_REMOVE) {
                $newDiff[] = $diff[$i];
                continue;
            }

            $j = $i;
            while ($j < $c && $diff[$j]->type === DiffElem::TYPE_REMOVE) {
                ++$j;
            }

            $k = $j;
            while ($k < $c && $diff[$k]->type === DiffElem::TYPE_ADD) {
                ++$k;
            }

            if ($j - $i === $k - $j) {
                $len = $j - $i;
                for ($n = 0; $n < $len; ++$n) {
                    $newDiff[] = new DiffElem(
                        DiffElem::TYPE_REPLACE,
                        $diff[$i + $n]->old,
                        $diff[$j + $n]->new,
                    );
                }
            } else {
                for (; $i < $k; ++$i) {
                    $newDiff[] = $diff[$i];
                }
            }

            $i = $k - 1;
        }

        return $newDiff;
    }
}
