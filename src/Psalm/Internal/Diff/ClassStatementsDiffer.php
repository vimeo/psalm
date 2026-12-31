<?php

declare(strict_types=1);

namespace Psalm\Internal\Diff;

use PhpParser;
use UnexpectedValueException;

use function array_push;
use function count;
use function is_string;
use function rtrim;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class ClassStatementsDiffer extends AstDiffer
{
    /**
     * Calculate diff (edit script) from $a to $b.
     *
     * @param array<int, PhpParser\Node\Stmt> $a
     * @param array<int, PhpParser\Node\Stmt> $b
     * @param non-empty-string|null $changed_imports_regex
     * @return array{
     *      0: list<string>,
     *      1: list<string>,
     *      2: list<string>,
     *      3: array<int, array{int, int, int, int}>,
     *      4: list<array{int, int}>
     * }
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function diff(
        string $name,
        array $a,
        array $b,
        string $a_code,
        string $b_code,
        ?string $changed_imports_regex = null,
    ): array {
        [$trace, $x, $y, $bc] = self::calculateTrace(self::isSameMember(...), $a, $b, $a_code, $b_code);

        $keep = [];
        $keep_signature = [];
        $add_or_delete = [];
        $diff_map = [];
        $deletion_ranges = [];

        foreach (self::extractDiff($trace, $x, $y, $a, $b, $bc) as $diff_elem) {
            /** @var PhpParser\Node\Stmt|null */
            $old = $diff_elem->old;
            /** @var PhpParser\Node\Stmt|null */
            $new = $diff_elem->new;
            /** @var PhpParser\Node\Stmt */
            $stmt = $old ?? $new;
            $is_unchanged = $diff_elem->type === DiffElem::TYPE_KEEP;
            $member_ids = self::getMemberIds($name, [$stmt]);

            if ($old === null || $new === null || self::signatureMatches($old, $a_code, $changed_imports_regex)) {
                array_push($add_or_delete, ...$member_ids);
            } elseif ($is_unchanged && !self::codeMatches($old, $a_code, $changed_imports_regex)) {
                array_push($keep, ...$member_ids);
            } else {
                // the body changed, or uses a name whose import changed: only some uses of a class name
                // reference the import (see Codebase::addReferenceToUseAlias())
                array_push($keep_signature, ...$member_ids);
            }

            if ($old !== null && $new !== null && $is_unchanged) {
                $diff_map[] = self::getShift($old, $new);
            } elseif ($old !== null && ($new === null || $old instanceof PhpParser\Node\Stmt\ClassMethod)) {
                // if the body of a method changed, it is analysed again, and what the old one reported is not in the
                // range of the new one if the body got shorter
                $deletion_ranges[] = self::getRange($old);
            }
        }

        return [$keep, $keep_signature, $add_or_delete, $diff_map, $deletion_ranges];
    }

    /**
     * @param array<int, PhpParser\Node\Stmt> $stmts
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public static function getMemberIds(string $name, array $stmts): array
    {
        $member_ids = [];
        $name_lc = strtolower($name);

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
                $method_name = strtolower((string) $stmt->name);
                $member_ids[] = $name_lc . '::' . $method_name;
                if ($method_name === '__construct') {
                    foreach ($stmt->getParams() as $param) {
                        if (!$param->isPromoted() || !$param->var instanceof PhpParser\Node\Expr\Variable) {
                            continue;
                        }
                        if (!is_string($param->var->name)) {
                            throw new UnexpectedValueException('Not expecting param name to be non-string');
                        }
                        $member_ids[] = $name_lc . '::$' . $param->var->name;
                    }
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Property) {
                foreach ($stmt->props as $prop) {
                    $member_ids[] = $name_lc . '::$' . $prop->name->name;
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\ClassConst) {
                foreach ($stmt->consts as $const) {
                    $member_ids[] = $name_lc . '::' . $const->name->name;
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\EnumCase) {
                $member_ids[] = $name_lc . '::' . $stmt->name->name;
            } elseif ($stmt instanceof PhpParser\Node\Stmt\TraitUse) {
                foreach ($stmt->traits as $trait) {
                    $member_ids[] = $name_lc . '&' . strtolower((string) $trait->getAttribute('resolvedName'));
                }
            }
        }

        return $member_ids;
    }

    /**
     * Whether two statements of a class or file are the same member with the same signature, and whether its body
     * changed. The body of a method or a function starts at the brace: an edit of the whitespace before its first
     * statement moves its code, but not its signature. The body of a property is its default value.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function isSameMember(
        PhpParser\Node\Stmt $a,
        PhpParser\Node\Stmt $b,
        string $a_code,
        string $b_code,
        bool &$body_change = false,
    ): bool {
        if ($a::class !== $b::class || self::getSignature($a, $a_code) !== self::getSignature($b, $b_code)) {
            return false;
        }

        $a_start = self::getStart($a);
        $b_start = self::getStart($b);

        $body_change = substr($a_code, $a_start, (int) $a->getAttribute('endFilePos') - $a_start)
            !== substr($b_code, $b_start, (int) $b->getAttribute('endFilePos') - $b_start);

        return true;
    }

    /**
     * The range of an unchanged member in the old code, and the offset and the line by which it moves in the new
     *
     * @return array{int, int, int, int}
     * @psalm-pure
     */
    public static function getShift(PhpParser\Node\Stmt $old, PhpParser\Node\Stmt $new): array
    {
        $start = self::getStart($old);

        return [
            $start,
            (int) $old->getAttribute('endFilePos'),
            self::getStart($new) - $start,
            $new->getLine() - $old->getLine(),
        ];
    }

    /**
     * The code of a statement, without the body of a method or a function or the default value of a property
     *
     * @psalm-capabilities read-props
     */
    private static function getSignature(PhpParser\Node\Stmt $stmt, string $code): string
    {
        $start = self::getStart($stmt);
        $end = (int) $stmt->getAttribute('endFilePos');

        if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod || $stmt instanceof PhpParser\Node\Stmt\Function_) {
            if (isset($stmt->stmts[0])) {
                $end = self::getStart($stmt->stmts[0]);
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Property
            && count($stmt->props) === 1
            // a hook can change the type that is read or written
            && $stmt->hooks === []
        ) {
            $end = (int) $stmt->props[0]->name->getAttribute('endFilePos') + 1;
        }

        return rtrim(substr($code, $start, $end - $start));
    }

    /**
     * The start of the first comment of a statement, or of the statement without one
     *
     * @psalm-pure
     */
    private static function getStart(PhpParser\Node\Stmt $stmt): int
    {
        $comments = $stmt->getComments();

        return $comments !== [] ? $comments[0]->getStartFilePos() : (int) $stmt->getAttribute('startFilePos');
    }
}
