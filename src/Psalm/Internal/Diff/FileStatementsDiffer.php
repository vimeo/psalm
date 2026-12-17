<?php

declare(strict_types=1);

namespace Psalm\Internal\Diff;

use PhpParser;
use PhpParser\NodeFinder;

use function end;
use function ltrim;
use function max;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class FileStatementsDiffer extends AstDiffer
{
    /**
     * The prefix of a global constant (a `const` or define()) in the changed members: a function is there by its
     * lowercase id
     */
    public const CHANGED_CONSTANT_PREFIX = 'const:';

    /** In the changed members, any global constant of the file: a define() whose name is not a literal changed */
    public const ANY_CHANGED_CONSTANT = self::CHANGED_CONSTANT_PREFIX . '*';

    /**
     * Calculate diff (edit script) from $a to $b.
     *
     * @param array<int, PhpParser\Node\Stmt> $a
     * @param array<int, PhpParser\Node\Stmt> $b
     * @return array{
     *      0: list<string>,
     *      1: list<string>,
     *      2: list<string>,
     *      3: list<array{int, int, int, int}>,
     *      4: list<array{int, int}>
     * }
     */
    public static function diff(
        array $a,
        array $b,
        string $a_code,
        string $b_code,
        string $namespace = '',
    ): array {
        $is_equal = static function (
            PhpParser\Node\Stmt $a,
            PhpParser\Node\Stmt $b,
            string $a_code,
            string $b_code,
            bool &$body_change = false,
        ): bool {
            if ($a::class !== $b::class) {
                return false;
            }

            if ($a instanceof PhpParser\Node\Stmt\Function_ && $b instanceof PhpParser\Node\Stmt\Function_) {
                return self::isSameFunction($a, $b, $a_code, $b_code, $body_change);
            }

            if ($a instanceof PhpParser\Node\Stmt\Const_ && $b instanceof PhpParser\Node\Stmt\Const_) {
                return self::getText($a, $a_code) === self::getText($b, $b_code);
            }

            if (($a instanceof PhpParser\Node\Stmt\Namespace_ && $b instanceof PhpParser\Node\Stmt\Namespace_)
                || ($a instanceof PhpParser\Node\Stmt\Class_ && $b instanceof PhpParser\Node\Stmt\Class_)
                || ($a instanceof PhpParser\Node\Stmt\Interface_ && $b instanceof PhpParser\Node\Stmt\Interface_)
                || ($a instanceof PhpParser\Node\Stmt\Trait_ && $b instanceof PhpParser\Node\Stmt\Trait_)
            ) {
                return (string)$a->name === (string)$b->name;
            }

            if (($a instanceof PhpParser\Node\Stmt\Use_
                    && $b instanceof PhpParser\Node\Stmt\Use_)
                || ($a instanceof PhpParser\Node\Stmt\GroupUse
                    && $b instanceof PhpParser\Node\Stmt\GroupUse)
            ) {
                $a_start = (int)$a->getAttribute('startFilePos');
                $a_end = (int)$a->getAttribute('endFilePos');

                $b_start = (int)$b->getAttribute('startFilePos');
                $b_end = (int)$b->getAttribute('endFilePos');

                $a_size = $a_end - $a_start;
                $b_size = $b_end - $b_start;

                if (substr($a_code, $a_start, $a_size) === substr($b_code, $b_start, $b_size)) {
                    return true;
                }
            }

            return false;
        };

        // a function or a constant only matches one of its own kind: matching them with the class-likes and `use`
        // statements around them would take the place of a class-like in the longest common subsequence, which
        // makes the class-like removed and added
        $diff = [];

        foreach ([false, true] as $declarations) {
            $a_group = self::getStatementsOfKind($a, $declarations);
            $b_group = self::getStatementsOfKind($b, $declarations);

            if ($a_group === [] && $b_group === []) {
                continue;
            }

            [$trace, $x, $y, $bc] = self::calculateTrace($is_equal, $a_group, $b_group, $a_code, $b_code);

            $diff = [...$diff, ...self::extractDiff($trace, $x, $y, $a_group, $b_group, $bc)];
        }

        $keep = [];
        $keep_signature = [];
        $add_or_delete = [];
        $diff_map = [];
        $deletion_ranges = [];

        foreach ($diff as $diff_elem) {
            if ($diff_elem->type === DiffElem::TYPE_KEEP) {
                if ($diff_elem->old instanceof PhpParser\Node\Stmt\Namespace_
                        && $diff_elem->new instanceof PhpParser\Node\Stmt\Namespace_
                ) {
                    $namespace_keep = self::diff(
                        $diff_elem->old->stmts,
                        $diff_elem->new->stmts,
                        $a_code,
                        $b_code,
                        (string) $diff_elem->old->name,
                    );

                    $keep = [...$keep, ...$namespace_keep[0]];
                    $keep_signature = [...$keep_signature, ...$namespace_keep[1]];
                    $add_or_delete = [...$add_or_delete, ...$namespace_keep[2]];
                    $diff_map = [...$diff_map, ...$namespace_keep[3]];
                    $deletion_ranges = [...$deletion_ranges, ...$namespace_keep[4]];
                } elseif (($diff_elem->old instanceof PhpParser\Node\Stmt\Class_
                        && $diff_elem->new instanceof PhpParser\Node\Stmt\Class_)
                    || ($diff_elem->old instanceof PhpParser\Node\Stmt\Interface_
                        && $diff_elem->new instanceof PhpParser\Node\Stmt\Interface_)
                    || ($diff_elem->old instanceof PhpParser\Node\Stmt\Trait_
                        && $diff_elem->new instanceof PhpParser\Node\Stmt\Trait_)
                ) {
                    $class_keep = ClassStatementsDiffer::diff(
                        ($namespace !== '' ? $namespace . '\\' : '') . (string) $diff_elem->old->name,
                        $diff_elem->old->stmts,
                        $diff_elem->new->stmts,
                        $a_code,
                        $b_code,
                    );

                    if (self::getClassHeader($diff_elem->old, $a_code)
                        === self::getClassHeader($diff_elem->new, $b_code)
                    ) {
                        $keep = [...$keep, ...$class_keep[0]];
                    } else {
                        $add_or_delete = [...$add_or_delete, ...$class_keep[0]];
                    }
                    $keep_signature = [...$keep_signature, ...$class_keep[1]];
                    $add_or_delete = [...$add_or_delete, ...$class_keep[2]];
                    $diff_map = [...$diff_map, ...$class_keep[3]];
                    $deletion_ranges = [...$deletion_ranges, ...$class_keep[4]];
                } elseif ($diff_elem->old instanceof PhpParser\Node\Stmt\Function_
                    || $diff_elem->old instanceof PhpParser\Node\Stmt\Const_
                ) {
                    // analysed again, as a function or a constant always is
                    $deletion_ranges[] = self::getRange($diff_elem->old);
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_KEEP_SIGNATURE) {
                // a function whose body changed
                if ($diff_elem->old instanceof PhpParser\Node) {
                    $deletion_ranges[] = self::getRange($diff_elem->old);
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_REMOVE) {
                if ($diff_elem->old instanceof PhpParser\Node\Stmt\Use_
                    || $diff_elem->old instanceof PhpParser\Node\Stmt\GroupUse
                ) {
                    foreach ($diff_elem->old->uses as $use) {
                        if ($use->alias) {
                            $add_or_delete[] = 'use:' . (string) $use->alias;
                        } else {
                            $name_parts = $use->name->getParts();
                            $add_or_delete[] = 'use:' . end($name_parts);
                        }
                    }
                } elseif ($diff_elem->old instanceof PhpParser\Node) {
                    self::addDeclarations($diff_elem->old, $namespace, $add_or_delete);

                    if (!$diff_elem->old instanceof PhpParser\Node\Stmt\Namespace_) {
                        $deletion_ranges[] = self::getRange($diff_elem->old);
                    }
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_ADD) {
                if ($diff_elem->new instanceof PhpParser\Node\Stmt\Use_
                    || $diff_elem->new instanceof PhpParser\Node\Stmt\GroupUse
                ) {
                    foreach ($diff_elem->new->uses as $use) {
                        if ($use->alias) {
                            $add_or_delete[] = 'use:' . (string) $use->alias;
                        } else {
                            $name_parts = $use->name->getParts();
                            $add_or_delete[] = 'use:' . end($name_parts);
                        }
                    }
                } elseif ($diff_elem->new instanceof PhpParser\Node) {
                    self::addDeclarations($diff_elem->new, $namespace, $add_or_delete);
                }
            }
        }

        return [$keep, $keep_signature, $add_or_delete, $diff_map, $deletion_ranges];
    }

    /**
     * @param array<int, PhpParser\Node\Stmt> $stmts
     * @return list<PhpParser\Node\Stmt>
     * @psalm-pure
     */
    private static function getStatementsOfKind(array $stmts, bool $declarations): array
    {
        $result = [];

        foreach ($stmts as $stmt) {
            if (($stmt instanceof PhpParser\Node\Stmt\Function_ || $stmt instanceof PhpParser\Node\Stmt\Const_)
                === $declarations
            ) {
                $result[] = $stmt;
            }
        }

        return $result;
    }

    /**
     * Whether two declarations of a function have the same signature, the docblock included: a function is analysed
     * again whenever its file is, but the code calling it only when its signature changes. A function body that
     * declares a function or a constant changes those too.
     */
    private static function isSameFunction(
        PhpParser\Node\Stmt\Function_ $a,
        PhpParser\Node\Stmt\Function_ $b,
        string $a_code,
        string $b_code,
        bool &$body_change,
    ): bool {
        if (strtolower((string) $a->name) !== strtolower((string) $b->name)) {
            return false;
        }

        if (self::getText($a, $a_code) === self::getText($b, $b_code)) {
            return true;
        }

        [$a_start] = self::getRange($a);
        [$b_start] = self::getRange($b);
        $a_body_start = self::getBodyStart($a);
        $b_body_start = self::getBodyStart($b);

        if (substr($a_code, $a_start, $a_body_start - $a_start) !== substr($b_code, $b_start, $b_body_start - $b_start)
            || self::declaresAnything($a->stmts)
            || self::declaresAnything($b->stmts)
        ) {
            return false;
        }

        $body_change = true;

        return true;
    }

    /**
     * Where the statements of a function start, after its signature
     */
    private static function getBodyStart(PhpParser\Node\Stmt\Function_ $function): int
    {
        $first_stmt = $function->stmts[0] ?? null;

        if ($first_stmt === null) {
            return (int) $function->getAttribute('endFilePos');
        }

        $comments = $first_stmt->getComments();

        return $comments ? $comments[0]->getStartFilePos() : (int) $first_stmt->getAttribute('startFilePos');
    }

    /**
     * @param array<PhpParser\Node> $nodes
     */
    private static function declaresAnything(array $nodes): bool
    {
        return (new NodeFinder())->findFirst($nodes, self::isDeclaration(...)) !== null;
    }

    private static function isDeclaration(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Stmt\Function_
            || $node instanceof PhpParser\Node\Stmt\Const_
            || ($node instanceof PhpParser\Node\Expr\FuncCall
                && $node->name instanceof PhpParser\Node\Name
                && $node->name->toLowerString() === 'define');
    }

    /**
     * Adds the functions and global constants a statement added or removed declares to the changed members
     *
     * @param list<string> $changed_members
     */
    private static function addDeclarations(PhpParser\Node $node, string $namespace, array &$changed_members): void
    {
        if ($node instanceof PhpParser\Node\Stmt\Namespace_) {
            foreach ($node->stmts as $stmt) {
                self::addDeclarations($stmt, (string) $node->name, $changed_members);
            }

            return;
        }

        $prefix = $namespace !== '' ? $namespace . '\\' : '';

        foreach ((new NodeFinder())->find([$node], self::isDeclaration(...)) as $declaration) {
            if ($declaration instanceof PhpParser\Node\Stmt\Function_) {
                $changed_members[] = strtolower($prefix . $declaration->name->name);
            } elseif ($declaration instanceof PhpParser\Node\Stmt\Const_) {
                foreach ($declaration->consts as $const) {
                    $changed_members[] = self::CHANGED_CONSTANT_PREFIX . $prefix . $const->name->name;
                }
            } elseif ($declaration instanceof PhpParser\Node\Expr\FuncCall) {
                $name_arg = $declaration->isFirstClassCallable() ? null : $declaration->getArgs()[0] ?? null;

                $changed_members[] = $name_arg !== null
                    && $name_arg->name === null
                    && $name_arg->value instanceof PhpParser\Node\Scalar\String_
                    ? self::CHANGED_CONSTANT_PREFIX . ltrim($name_arg->value->value, '\\')
                    : self::ANY_CHANGED_CONSTANT;
            }
        }
    }

    /**
     * The code of a statement, its docblock and attributes included
     */
    private static function getText(PhpParser\Node\Stmt $node, string $code): string
    {
        [$start, $end] = self::getRange($node);

        return substr($code, $start, $end - $start + 1);
    }

    /**
     * @return array{int, int}
     */
    private static function getRange(PhpParser\Node $node): array
    {
        $doc = $node->getDocComment();

        return [
            $doc ? $doc->getStartFilePos() : (int) $node->getAttribute('startFilePos'),
            (int) $node->getAttribute('endFilePos'),
        ];
    }

    /**
     * The docblock, attributes, modifiers, name and parents of a class-like
     */
    private static function getClassHeader(PhpParser\Node\Stmt\ClassLike $node, string $code): string
    {
        $start = (int) $node->getAttribute('startFilePos');
        $end = (int) $node->name?->getAttribute('endFilePos');

        if ($node instanceof PhpParser\Node\Stmt\Class_) {
            $parents = [$node->extends, ...$node->implements];
        } elseif ($node instanceof PhpParser\Node\Stmt\Interface_) {
            $parents = $node->extends;
        } else {
            $parents = [];
        }

        foreach ($parents as $parent) {
            if ($parent !== null) {
                $end = max($end, (int) $parent->getAttribute('endFilePos'));
            }
        }

        return $node->getDocComment()?->getText() . "\n" . substr($code, $start, $end - $start + 1);
    }
}
