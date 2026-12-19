<?php

declare(strict_types=1);

namespace Psalm\Internal\Diff;

use PhpParser;
use Psalm\Internal\Codebase\CodeUseGraph;

use function array_unique;
use function array_values;
use function end;
use function max;
use function preg_match;
use function spl_object_id;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class FileStatementsDiffer extends AstDiffer
{
    public const CHANGED_CONSTANT_PREFIX = 'const:';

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
        $diff_map = [];
        $a_constant_declarations = self::getConstantDeclarationMap($a);
        $b_constant_declarations = self::getConstantDeclarationMap($b);

        [$trace, $x, $y, $bc] = self::calculateTrace(
            static function (
                PhpParser\Node\Stmt $a,
                PhpParser\Node\Stmt $b,
                string $a_code,
                string $b_code,
                bool &$body_change = false,
            ) use (
                &$diff_map,
                $a_constant_declarations,
                $b_constant_declarations,
            ): bool {
                if ($a::class !== $b::class) {
                    return false;
                }

                if (isset($a_constant_declarations[spl_object_id($a)])
                    && isset($b_constant_declarations[spl_object_id($b)])
                ) {
                    return self::getStatementCode($a, $a_code) === self::getStatementCode($b, $b_code);
                }

                if ($a instanceof PhpParser\Node\Stmt\Function_) {
                    return ClassStatementsDiffer::isSameMember($a, $b, $a_code, $b_code, $body_change, $diff_map);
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
            },
            $a,
            $b,
            $a_code,
            $b_code,
        );

        $diff = self::extractDiff($trace, $x, $y, $a, $b, $bc);

        $keep = [];
        $keep_signature = [];
        $add_or_delete = [];
        $deletion_ranges = [];

        foreach ($diff as $diff_elem) {
            if ($diff_elem->type === DiffElem::TYPE_KEEP) {
                if ($diff_elem->old instanceof PhpParser\Node\Stmt
                    && ($diff_elem->old instanceof PhpParser\Node\Stmt\Function_
                        || isset($a_constant_declarations[spl_object_id($diff_elem->old)]))
                ) {
                    $deletion_ranges[] = self::getDeletionRange($diff_elem->old);
                }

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
                } elseif ($diff_elem->old instanceof PhpParser\Node\Stmt\Function_) {
                    $keep[] = self::getFunctionId($diff_elem->old, $namespace);
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_KEEP_SIGNATURE) {
                if ($diff_elem->old instanceof PhpParser\Node\Stmt\Function_
                    && $diff_elem->new instanceof PhpParser\Node\Stmt\Function_
                ) {
                    $keep_signature[] = self::getFunctionId($diff_elem->old, $namespace);

                    // the body may define other constants
                    foreach ([
                        ...self::getConstantIds($diff_elem->old, $namespace),
                        ...self::getConstantIds($diff_elem->new, $namespace),
                    ] as $constant_id) {
                        $add_or_delete[] = $constant_id;
                    }

                    // the body is analysed again, and what the old one reported is not in the range of the new one
                    // if the body got shorter
                    $deletion_ranges[] = self::getDeletionRange($diff_elem->old);
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_REMOVE) {
                if ($diff_elem->old instanceof PhpParser\Node\Stmt) {
                    foreach (self::getConstantIds($diff_elem->old, $namespace) as $constant_id) {
                        $add_or_delete[] = $constant_id;
                    }
                }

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
                } elseif ($diff_elem->old instanceof PhpParser\Node
                    && !$diff_elem->old instanceof PhpParser\Node\Stmt\Namespace_
                ) {
                    if ($diff_elem->old instanceof PhpParser\Node\Stmt\Function_) {
                        $add_or_delete[] = self::getFunctionId($diff_elem->old, $namespace);
                    }

                    $deletion_ranges[] = self::getDeletionRange($diff_elem->old);
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_ADD) {
                if ($diff_elem->new instanceof PhpParser\Node\Stmt) {
                    foreach (self::getConstantIds($diff_elem->new, $namespace) as $constant_id) {
                        $add_or_delete[] = $constant_id;
                    }
                }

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
                } elseif ($diff_elem->new instanceof PhpParser\Node\Stmt\Function_) {
                    $add_or_delete[] = self::getFunctionId($diff_elem->new, $namespace);
                }
            }
        }

        return [$keep, $keep_signature, $add_or_delete, $diff_map, $deletion_ranges];
    }

    /**
     * @return lowercase-string
     * @psalm-capabilities read-props
     */
    private static function getFunctionId(PhpParser\Node\Stmt\Function_ $node, string $namespace): string
    {
        return strtolower(($namespace !== '' ? $namespace . '\\' : '') . (string) $node->name);
    }

    /**
     * @param array<int, PhpParser\Node\Stmt> $statements
     * @return array<int, true>
     */
    private static function getConstantDeclarationMap(array $statements): array
    {
        $constant_declarations = [];

        foreach ($statements as $statement) {
            if (self::isConstantDeclarationStatement($statement)) {
                $constant_declarations[spl_object_id($statement)] = true;
            }
        }

        return $constant_declarations;
    }

    /**
     * @return array{int, int}
     */
    private static function getDeletionRange(PhpParser\Node $node): array
    {
        if ($doc = $node->getDocComment()) {
            $start = $doc->getStartFilePos();
        } else {
            $start = (int)$node->getAttribute('startFilePos');
        }

        return [
            $start,
            (int)$node->getAttribute('endFilePos'),
        ];
    }

    /**
     * @return list<string>
     */
    private static function getConstantIds(PhpParser\Node\Stmt $stmt, string $namespace): array
    {
        $constant_ids = [];

        $node_finder = new PhpParser\NodeFinder();
        $const_namespace = $stmt instanceof PhpParser\Node\Stmt\Namespace_
            ? (string) $stmt->name
            : $namespace;

        foreach ($node_finder->findInstanceOf($stmt, PhpParser\Node\Stmt\Const_::class) as $const_stmt) {
            foreach ($const_stmt->consts as $const) {
                $constant_ids[] = self::CHANGED_CONSTANT_PREFIX . CodeUseGraph::constantMemberId(
                    ($const_namespace !== '' ? $const_namespace . '\\' : '') . $const->name->name,
                );
            }
        }

        foreach ($node_finder->findInstanceOf($stmt, PhpParser\Node\Expr\FuncCall::class) as $call) {
            $const_name = self::getDefinedConstantName($call);

            if ($const_name !== null) {
                $constant_ids[] = self::CHANGED_CONSTANT_PREFIX . CodeUseGraph::constantMemberId($const_name);
            }
        }

        return array_values(array_unique($constant_ids));
    }

    private static function isConstantDeclarationStatement(PhpParser\Node\Stmt $stmt): bool
    {
        if ($stmt instanceof PhpParser\Node\Stmt\Const_) {
            return true;
        }

        if ($stmt instanceof PhpParser\Node\Stmt\Namespace_
            || $stmt instanceof PhpParser\Node\Stmt\ClassLike
            || $stmt instanceof PhpParser\Node\FunctionLike
        ) {
            return false;
        }

        return self::hasDefineCall($stmt);
    }

    private static function hasDefineCall(PhpParser\Node\Stmt $stmt): bool
    {
        $node_finder = new PhpParser\NodeFinder();
        foreach ($node_finder->findInstanceOf($stmt, PhpParser\Node\Expr\FuncCall::class) as $call) {
            if (self::getDefinedConstantName($call) !== null) {
                return true;
            }
        }

        return false;
    }

    private static function getDefinedConstantName(PhpParser\Node\Expr\FuncCall $call): ?string
    {
        if (!$call->name instanceof PhpParser\Node\Name
            || $call->name->toLowerString() !== 'define'
        ) {
            return null;
        }

        $name_arg = null;
        foreach ($call->getArgs() as $i => $arg) {
            if (($i === 0 && $arg->name === null)
                || ($arg->name !== null && (string) $arg->name === 'constant_name')
            ) {
                $name_arg = $arg;
                break;
            }
        }

        $name_value = $name_arg?->value;

        if (!$name_value instanceof PhpParser\Node\Scalar\String_) {
            return null;
        }

        $const_name = $name_value->value;

        // the same names ConstFetchAnalyzer::getConstName() tracks
        if (preg_match(
            '/^\\\\?[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*$/D',
            $const_name,
        ) !== 1) {
            return null;
        }

        return $const_name;
    }

    private static function getStatementCode(PhpParser\Node\Stmt $node, string $code): string
    {
        $start = $node->getDocComment()?->getStartFilePos() ?? (int) $node->getAttribute('startFilePos');

        return substr($code, $start, (int) $node->getAttribute('endFilePos') - $start + 1);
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
