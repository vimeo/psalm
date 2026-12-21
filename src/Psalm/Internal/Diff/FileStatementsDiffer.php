<?php

declare(strict_types=1);

namespace Psalm\Internal\Diff;

use PhpParser;
use Psalm\Internal\Codebase\CodeUseGraph;

use function array_filter;
use function array_unique;
use function array_values;
use function end;
use function is_array;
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
        $a_declarations = self::getDeclarationStatementMap($a);
        $b_declarations = self::getDeclarationStatementMap($b);

        [$trace, $x, $y, $bc] = self::calculateTrace(
            static function (
                PhpParser\Node\Stmt $a,
                PhpParser\Node\Stmt $b,
                string $a_code,
                string $b_code,
                bool &$body_change = false,
            ) use (
                &$diff_map,
                $a_declarations,
                $b_declarations,
            ): bool {
                if ($a::class !== $b::class) {
                    return false;
                }

                if (isset($a_declarations[spl_object_id($a)])
                    && isset($b_declarations[spl_object_id($b)])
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
                        || isset($a_declarations[spl_object_id($diff_elem->old)]))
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

                    // the body may declare constants, functions and classes
                    foreach ([
                        ...self::getDeclaredIds($diff_elem->old->stmts, $namespace),
                        ...self::getDeclaredIds($diff_elem->new->stmts, $namespace),
                    ] as $declared_id) {
                        $add_or_delete[] = $declared_id;
                    }

                    // the body is analysed again, and what the old one reported is not in the range of the new one
                    // if the body got shorter
                    $deletion_ranges[] = self::getDeletionRange($diff_elem->old);
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_REMOVE) {
                if ($diff_elem->old instanceof PhpParser\Node\Stmt) {
                    foreach (self::getDeclaredIds($diff_elem->old, $namespace) as $declared_id) {
                        $add_or_delete[] = $declared_id;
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
                    $deletion_ranges[] = self::getDeletionRange($diff_elem->old);
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_ADD) {
                if ($diff_elem->new instanceof PhpParser\Node\Stmt) {
                    foreach (self::getDeclaredIds($diff_elem->new, $namespace) as $declared_id) {
                        $add_or_delete[] = $declared_id;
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
    private static function getDeclarationStatementMap(array $statements): array
    {
        $declarations = [];

        foreach ($statements as $statement) {
            if (self::isDeclarationStatement($statement)) {
                $declarations[spl_object_id($statement)] = true;
            }
        }

        return $declarations;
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
     * The ids of the constants, functions and class members declared in $nodes, at any depth: a function in
     * `if (!function_exists(...))` is declared too, and so is a class in `if (!class_exists(...))`
     *
     * @param PhpParser\Node|array<PhpParser\Node> $nodes
     * @return list<string>
     */
    private static function getDeclaredIds(PhpParser\Node|array $nodes, string $namespace): array
    {
        $declared_ids = [];

        $node_finder = new PhpParser\NodeFinder();
        if ($nodes instanceof PhpParser\Node\Stmt\Namespace_) {
            $namespace = (string) $nodes->name;
        }

        $prefix = $namespace !== '' ? $namespace . '\\' : '';

        foreach ($node_finder->findInstanceOf($nodes, PhpParser\Node\Stmt\Const_::class) as $const_stmt) {
            foreach ($const_stmt->consts as $const) {
                $declared_ids[] = self::CHANGED_CONSTANT_PREFIX
                    . CodeUseGraph::constantMemberId($prefix . $const->name->name);
            }
        }

        foreach ($node_finder->findInstanceOf($nodes, PhpParser\Node\Expr\FuncCall::class) as $call) {
            $const_name = self::getDefinedConstantName($call);

            if ($const_name !== null) {
                $declared_ids[] = self::CHANGED_CONSTANT_PREFIX . CodeUseGraph::constantMemberId($const_name);
            }
        }

        foreach ($node_finder->findInstanceOf($nodes, PhpParser\Node\Stmt\Function_::class) as $function) {
            $declared_ids[] = self::getFunctionId($function, $namespace);
        }

        // a class-like that is itself a statement of the file or of a namespace is diffed by name, only those
        // declared inside another statement need their members here
        $statements = $nodes instanceof PhpParser\Node\Stmt\Namespace_ ? $nodes->stmts : $nodes;

        if (is_array($statements)) {
            if ($nodes instanceof PhpParser\Node\Stmt\Namespace_) {
                $statements = array_filter(
                    $statements,
                    static fn(PhpParser\Node $stmt): bool => !$stmt instanceof PhpParser\Node\Stmt\ClassLike,
                );
            }
        } else {
            $statements = $statements instanceof PhpParser\Node\Stmt\ClassLike ? [] : [$statements];
        }

        foreach ($node_finder->findInstanceOf($statements, PhpParser\Node\Stmt\ClassLike::class) as $class_like) {
            if ($class_like->name === null) {
                continue;
            }

            foreach (ClassStatementsDiffer::getMemberIds(
                $prefix . (string) $class_like->name,
                $class_like->stmts,
            ) as $member_id) {
                $declared_ids[] = $member_id;
            }
        }

        return array_values(array_unique($declared_ids));
    }

    private static function isDeclarationStatement(PhpParser\Node\Stmt $stmt): bool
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

        return (new PhpParser\NodeFinder())->findFirst(
            $stmt,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\Function_
                || ($node instanceof PhpParser\Node\Stmt\ClassLike && $node->name !== null)
                || ($node instanceof PhpParser\Node\Expr\FuncCall && self::getDefinedConstantName($node) !== null),
        ) !== null;
    }

    /**
     * @psalm-capabilities read-props
     */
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
