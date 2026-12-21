<?php

declare(strict_types=1);

namespace Psalm\Internal\Diff;

use PhpParser;
use Psalm\Internal\Codebase\CodeUseGraph;

use function array_diff_assoc;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function max;
use function preg_match;
use function preg_quote;
use function spl_object_id;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class FileStatementsDiffer extends AstDiffer
{
    public const CHANGED_CONSTANT_PREFIX = 'const:';

    /** A class-like whose docblock, attributes, modifiers or parents changed */
    public const CHANGED_CLASS_PREFIX = 'class:';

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
        bool $declares_changed = false,
    ): array {
        // `declare(strict_types=1)` changes the analysis of every body of the file
        $declares_changed = $declares_changed
            || self::getDeclaresCode($a, $a_code) !== self::getDeclaresCode($b, $b_code);

        $changed_imports_regex = self::getChangedImportsRegex($a, $b);
        $changed_classlikes = self::getClassLikesWithChangedHeader(
            $a,
            $b,
            $a_code,
            $b_code,
            $namespace,
            $changed_imports_regex,
        );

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
                    $deletion_ranges[] = self::getRange($diff_elem->old);

                    $uses_changed_import = self::signatureMatches($diff_elem->old, $a_code, $changed_imports_regex);
                    $changed_ids = $uses_changed_import
                        ? self::getDeclaredIds($diff_elem->old, $namespace)
                        : self::getClassLikeMemberIds($diff_elem->old, $namespace);
                    $add_or_delete = [...$add_or_delete, ...$changed_ids];

                    if ($diff_elem->old instanceof PhpParser\Node\Stmt\Function_ && !$uses_changed_import) {
                        $keep[] = self::getFunctionId($diff_elem->old, $namespace);
                    }
                }

                if ($diff_elem->old instanceof PhpParser\Node\Stmt && $diff_elem->new instanceof PhpParser\Node\Stmt) {
                    $nested_diff = self::diffNestedStatements(
                        $diff_elem->old,
                        $diff_elem->new,
                        $a_code,
                        $b_code,
                        $namespace,
                        $declares_changed,
                        $changed_imports_regex,
                        $changed_classlikes,
                    );

                    $keep = [...$keep, ...$nested_diff[0]];
                    $keep_signature = [...$keep_signature, ...$nested_diff[1]];
                    $add_or_delete = [...$add_or_delete, ...$nested_diff[2]];
                    $diff_map = [...$diff_map, ...$nested_diff[3]];
                    $deletion_ranges = [...$deletion_ranges, ...$nested_diff[4]];
                }
            } elseif ($diff_elem->type === DiffElem::TYPE_KEEP_SIGNATURE) {
                if ($diff_elem->old instanceof PhpParser\Node\Stmt\Function_
                    && $diff_elem->new instanceof PhpParser\Node\Stmt\Function_
                ) {
                    if (self::signatureMatches($diff_elem->old, $a_code, $changed_imports_regex)) {
                        $add_or_delete[] = self::getFunctionId($diff_elem->old, $namespace);
                    } else {
                        $keep_signature[] = self::getFunctionId($diff_elem->old, $namespace);
                    }

                    // the body may declare constants, functions and classes
                    $add_or_delete = [
                        ...$add_or_delete,
                        ...self::getDeclaredIds($diff_elem->old->stmts, $namespace),
                        ...self::getDeclaredIds($diff_elem->new->stmts, $namespace),
                    ];

                    // the body is analysed again, and what the old one reported is not in the range of the new one
                    // if the body got shorter
                    $deletion_ranges[] = self::getRange($diff_elem->old);
                }
            } else {
                /** @var PhpParser\Node\Stmt */
                $stmt = $diff_elem->old ?? $diff_elem->new;

                $add_or_delete = [...$add_or_delete, ...self::getAddedOrDeletedIds($stmt, $namespace)];

                if ($diff_elem->type === DiffElem::TYPE_REMOVE
                    && !$stmt instanceof PhpParser\Node\Stmt\Namespace_
                    && !$stmt instanceof PhpParser\Node\Stmt\Use_
                    && !$stmt instanceof PhpParser\Node\Stmt\GroupUse
                ) {
                    $deletion_ranges[] = self::getRange($stmt);
                }
            }
        }

        foreach ($changed_classlikes as $class_name_lc => $_) {
            $add_or_delete[] = self::CHANGED_CLASS_PREFIX . $class_name_lc;
        }

        return [$keep, $keep_signature, $add_or_delete, $diff_map, $deletion_ranges];
    }

    /**
     * Calculate the diff of the statements of a namespace, a class, an interface or a trait that is in both files
     *
     * @param non-empty-string|null $changed_imports_regex
     * @param array<lowercase-string, true> $changed_classlikes
     * @return array{
     *      0: list<string>,
     *      1: list<string>,
     *      2: list<string>,
     *      3: list<array{int, int, int, int}>,
     *      4: list<array{int, int}>
     * }
     */
    private static function diffNestedStatements(
        PhpParser\Node\Stmt $a,
        PhpParser\Node\Stmt $b,
        string $a_code,
        string $b_code,
        string $namespace,
        bool $declares_changed,
        ?string $changed_imports_regex,
        array $changed_classlikes,
    ): array {
        if ($a instanceof PhpParser\Node\Stmt\Namespace_ && $b instanceof PhpParser\Node\Stmt\Namespace_) {
            return self::diff($a->stmts, $b->stmts, $a_code, $b_code, (string) $a->name, $declares_changed);
        }

        if (!($a instanceof PhpParser\Node\Stmt\Class_ && $b instanceof PhpParser\Node\Stmt\Class_)
            && !($a instanceof PhpParser\Node\Stmt\Interface_ && $b instanceof PhpParser\Node\Stmt\Interface_)
            && !($a instanceof PhpParser\Node\Stmt\Trait_ && $b instanceof PhpParser\Node\Stmt\Trait_)
        ) {
            return [[], [], [], [], []];
        }

        $class_name = ($namespace !== '' ? $namespace . '\\' : '') . (string) $a->name;
        [$keep, $keep_signature, $add_or_delete, $diff_map, $deletion_ranges] = ClassStatementsDiffer::diff(
            $class_name,
            $a->stmts,
            $b->stmts,
            $a_code,
            $b_code,
            $changed_imports_regex,
        );

        if ($declares_changed || isset($changed_classlikes[strtolower($class_name)])) {
            return [[], [], [...$keep, ...$keep_signature, ...$add_or_delete], $diff_map, $deletion_ranges];
        }

        return [$keep, $keep_signature, $add_or_delete, $diff_map, $deletion_ranges];
    }

    /**
     * @return list<string>
     */
    private static function getAddedOrDeletedIds(PhpParser\Node\Stmt $stmt, string $namespace): array
    {
        if (!$stmt instanceof PhpParser\Node\Stmt\Use_ && !$stmt instanceof PhpParser\Node\Stmt\GroupUse) {
            return self::getDeclaredIds($stmt, $namespace);
        }

        $ids = [];

        foreach ($stmt->uses as $use) {
            $ids[] = 'use:' . $use->getAlias()->name;
        }

        return $ids;
    }

    /**
     * A regex matching the code that uses a name whose import was added, removed or changed
     *
     * @param array<int, PhpParser\Node\Stmt> $a
     * @param array<int, PhpParser\Node\Stmt> $b
     * @return non-empty-string|null
     */
    private static function getChangedImportsRegex(array $a, array $b): ?string
    {
        $a_imports = self::getImports($a);
        $b_imports = self::getImports($b);
        $aliases = [];

        foreach (array_diff_assoc($a_imports, $b_imports) + array_diff_assoc($b_imports, $a_imports) as $key => $_) {
            $aliases[] = preg_quote(explode(' ', $key, 2)[1] ?? '', '/');
        }

        // not a variable, a member or a part of a qualified name
        return $aliases === []
            ? null
            : '/(?<![\\\\$\w\x80-\xff])(?:' . implode('|', $aliases) . ')(?![\w\x80-\xff])/i';
    }

    /**
     * @param array<int, PhpParser\Node\Stmt> $statements
     * @return array<string, string> the kind of the import and its alias => the name it imports
     */
    private static function getImports(array $statements): array
    {
        $imports = [];

        foreach ($statements as $statement) {
            if ($statement instanceof PhpParser\Node\Stmt\Use_) {
                $prefix = '';
            } elseif ($statement instanceof PhpParser\Node\Stmt\GroupUse) {
                $prefix = $statement->prefix->toString() . '\\';
            } else {
                continue;
            }

            foreach ($statement->uses as $use) {
                // the type is on the statement or on the item, the other one is TYPE_UNKNOWN (0)
                $key = ($statement->type | $use->type) . ' ' . $use->getAlias()->name;
                $imports[$key] = $prefix . $use->name->toString();
            }
        }

        return $imports;
    }

    /**
     * The class-likes in both $a and $b whose header changed or uses a name whose import changed
     *
     * @param array<int, PhpParser\Node\Stmt> $a
     * @param array<int, PhpParser\Node\Stmt> $b
     * @param non-empty-string|null $changed_imports_regex
     * @return array<lowercase-string, true>
     */
    private static function getClassLikesWithChangedHeader(
        array $a,
        array $b,
        string $a_code,
        string $b_code,
        string $namespace,
        ?string $changed_imports_regex,
    ): array {
        $a_headers = self::getClassHeaders($a, $a_code, $namespace);
        $changed = [];

        foreach (self::getClassHeaders($b, $b_code, $namespace) as $class_name_lc => $header) {
            if (isset($a_headers[$class_name_lc])
                && ($a_headers[$class_name_lc] !== $header
                    || ($changed_imports_regex !== null && preg_match($changed_imports_regex, $header) === 1))
            ) {
                $changed[$class_name_lc] = true;
            }
        }

        return $changed;
    }

    /**
     * @param array<int, PhpParser\Node\Stmt> $statements
     * @return array<lowercase-string, string>
     */
    private static function getClassHeaders(array $statements, string $code, string $namespace): array
    {
        $headers = [];

        foreach ($statements as $statement) {
            if ($statement instanceof PhpParser\Node\Stmt\Namespace_) {
                continue;
            }

            $class_likes = $statement instanceof PhpParser\Node\Stmt\ClassLike
                ? [$statement]
                : (new PhpParser\NodeFinder())->findInstanceOf($statement, PhpParser\Node\Stmt\ClassLike::class);

            foreach ($class_likes as $class_like) {
                if ($class_like->name !== null) {
                    $class_name = ($namespace !== '' ? $namespace . '\\' : '') . $class_like->name->toString();
                    $class_name_lc = strtolower($class_name);
                    // a class can be declared in each branch of a condition
                    $headers[$class_name_lc] = ($headers[$class_name_lc] ?? '')
                        . self::getClassHeader($class_like, $code);
                }
            }
        }

        return $headers;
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
     * The ids of the constants, functions and class members declared in $nodes, at any depth: a function in
     * `if (!function_exists(...))` is declared too, and so is a class in `if (!class_exists(...))`
     *
     * @param PhpParser\Node|array<PhpParser\Node> $nodes
     * @return list<string>
     */
    private static function getDeclaredIds(PhpParser\Node|array $nodes, string $namespace): array
    {
        $declared_ids = [];

        if ($nodes instanceof PhpParser\Node\Stmt\Namespace_) {
            $namespace = (string) $nodes->name;
        }

        $prefix = $namespace !== '' ? $namespace . '\\' : '';

        $declarations = (new PhpParser\NodeFinder())->find(
            $nodes,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\Const_
                || $node instanceof PhpParser\Node\Stmt\Function_
                || $node instanceof PhpParser\Node\Expr\FuncCall,
        );

        foreach ($declarations as $declaration) {
            if ($declaration instanceof PhpParser\Node\Stmt\Const_) {
                foreach ($declaration->consts as $const) {
                    $declared_ids[] = self::CHANGED_CONSTANT_PREFIX
                        . CodeUseGraph::constantMemberId($prefix . $const->name->name);
                }
            } elseif ($declaration instanceof PhpParser\Node\Stmt\Function_) {
                $declared_ids[] = self::getFunctionId($declaration, $namespace);
            } elseif ($declaration instanceof PhpParser\Node\Expr\FuncCall) {
                $const_name = self::getDefinedConstantName($declaration);

                if ($const_name !== null) {
                    $declared_ids[] = self::CHANGED_CONSTANT_PREFIX . CodeUseGraph::constantMemberId($const_name);
                }
            }
        }

        return array_values(array_unique([...$declared_ids, ...self::getClassLikeMemberIds($nodes, $namespace)]));
    }

    /**
     * The ids of the members of the named class-likes in $nodes, at any depth. A method that is not reported as
     * changed is not analysed again: these are reported whenever the issues of the class-like are deleted.
     *
     * @param PhpParser\Node|array<PhpParser\Node> $nodes
     * @return list<string>
     */
    private static function getClassLikeMemberIds(PhpParser\Node|array $nodes, string $namespace): array
    {
        $member_ids = [];
        $prefix = $namespace !== '' ? $namespace . '\\' : '';

        foreach ((new PhpParser\NodeFinder())->findInstanceOf(
            $nodes,
            PhpParser\Node\Stmt\ClassLike::class,
        ) as $class_like) {
            if ($class_like->name !== null) {
                $class_name = $prefix . (string) $class_like->name;

                foreach (ClassStatementsDiffer::getMemberIds($class_name, $class_like->stmts) as $member_id) {
                    $member_ids[] = $member_id;
                }
            }
        }

        return $member_ids;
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

    private static function getStatementCode(PhpParser\Node $node, string $code): string
    {
        [$start, $end] = self::getRange($node);

        return substr($code, $start, $end - $start + 1);
    }

    /**
     * @param array<int, PhpParser\Node\Stmt> $statements
     */
    private static function getDeclaresCode(array $statements, string $code): string
    {
        $declares = '';

        foreach ($statements as $statement) {
            if ($statement instanceof PhpParser\Node\Stmt\Declare_) {
                foreach ($statement->declares as $declare) {
                    $declares .= self::getStatementCode($declare, $code) . ';';
                }
            }
        }

        return $declares;
    }

    /**
     * The docblocks, attributes, modifiers, name and parents of a class-like
     */
    private static function getClassHeader(PhpParser\Node\Stmt\ClassLike $node, string $code): string
    {
        $start = (int) $node->getAttribute('startFilePos');
        $end = (int) $node->name?->getAttribute('endFilePos');

        if ($node instanceof PhpParser\Node\Stmt\Class_) {
            $parents = [$node->extends, ...$node->implements];
        } elseif ($node instanceof PhpParser\Node\Stmt\Interface_) {
            $parents = $node->extends;
        } elseif ($node instanceof PhpParser\Node\Stmt\Enum_) {
            $parents = [$node->scalarType, ...$node->implements];
        } else {
            $parents = [];
        }

        foreach ($parents as $parent) {
            if ($parent !== null) {
                $end = max($end, (int) $parent->getAttribute('endFilePos'));
            }
        }

        $docblocks = '';

        foreach ($node->getComments() as $comment) {
            if ($comment instanceof PhpParser\Comment\Doc) {
                $docblocks .= $comment->getText() . "\n";
            }
        }

        return $docblocks . substr($code, $start, $end - $start + 1);
    }
}
