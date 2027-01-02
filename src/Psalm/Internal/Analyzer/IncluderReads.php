<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\IncludeAnalyzer;
use Psalm\Internal\PhpVisitor\ReadVariablesVisitor;
use Psalm\Internal\PhpVisitor\Reflector\ExpressionScanner;
use Psalm\Storage\FileStorage;
use WeakMap;

use function spl_object_id;
use function strtolower;
use function substr;

/**
 * What the files running in the same scope as an included file read there: those including it, directly or not, and the
 * other files these include
 *
 * A scope has the variables it reads, true for any, how many times it may run each file it includes (2 in a loop), and
 * those it doesn't only include with `include_once` or `require_once`.
 *
 * @psalm-type Scope = array{
 *     reads: array<string, true>|true,
 *     includes: array<string, int>,
 *     without_once: array<string, true>,
 * }
 * @internal
 */
final class IncluderReads
{
    /**
     * The scopes of each file that other files may share: the one of its top-level code, then those of the
     * function-likes including files
     *
     * @var ?WeakMap<FileStorage, non-empty-list<Scope>>
     */
    private static ?WeakMap $scopes = null;

    /**
     * What `mayRead()` answered by variable, for each included file: it is analysed again in each file including it
     *
     * @var ?WeakMap<FileStorage, array<string, bool>>
     */
    private static ?WeakMap $answers = null;

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$scopes = null;
        self::$answers = null;
    }

    /**
     * Whether code running after an included file may read the variable it leaves
     *
     * @param string $var_id with its `$`
     */
    public static function mayRead(Codebase $codebase, string $included_file_path, string $var_id): bool
    {
        if (self::$answers === null) {
            /** @var WeakMap<FileStorage, array<string, bool>> */
            self::$answers = new WeakMap();
        }

        $included_file_storage = $codebase->file_storage_provider->get($included_file_path);
        $answers = self::$answers[$included_file_storage] ?? [];

        if (!isset($answers[$var_id])) {
            $answers[$var_id] = self::findRead($codebase, $included_file_storage, $var_id);
            self::$answers[$included_file_storage] = $answers;
        }

        return $answers[$var_id];
    }

    private static function findRead(Codebase $codebase, FileStorage $included_file_storage, string $var_id): bool
    {
        $file_storage_provider = $codebase->file_storage_provider;
        $included_file_path_lc = strtolower($included_file_storage->file_path);
        $checked_files = [$included_file_path_lc => true];
        $is_included_without_once = false;
        $is_reached_again = false;

        foreach ($included_file_storage->required_by_file_paths as $includer_path) {
            if (!$file_storage_provider->has($includer_path)) {
                continue;
            }

            $files = $file_storage_provider->get($includer_path)->required_file_paths;

            // a file that only uses the classes of this one
            if (!isset($files[$included_file_path_lc])) {
                continue;
            }

            foreach ([strtolower($includer_path) => $includer_path] + $files as $file_path_lc => $file_path) {
                if (isset($checked_files[$file_path_lc])) {
                    continue;
                }

                $checked_files[$file_path_lc] = true;

                if (!$file_storage_provider->has($file_path)) {
                    return true;
                }

                $file_storage = $file_storage_provider->get($file_path);

                if ($file_storage->has_dynamic_global
                    || isset($file_storage->global_variables[substr($var_id, 1)])
                ) {
                    return true;
                }

                foreach (self::getScopes($codebase, $file_storage) as $i => $scope) {
                    $runs = null;

                    foreach ($scope['includes'] as $path => $path_runs) {
                        $path_lc = strtolower($path);

                        if ($path_lc === $included_file_path_lc) {
                            $is_included_without_once = $is_included_without_once
                                || isset($scope['without_once'][$path]);
                        } elseif (!isset(
                            $file_storage_provider->get($path)->required_file_paths[$included_file_path_lc],
                        )) {
                            continue;
                        }

                        $runs = ($runs ?? 0) + $path_runs;
                    }

                    // a function-like that doesn't include the file has other variables
                    if (($i === 0 || $runs !== null) && self::reads($scope['reads'], $var_id)) {
                        return true;
                    }

                    $is_reached_again = $is_reached_again || ($runs !== null && $runs > 1);
                }
            }
        }

        // the file may read what it left the time before
        return $is_reached_again
            && $is_included_without_once
            && self::reads(self::getScopes($codebase, $included_file_storage)[0]['reads'], $var_id);
    }

    /**
     * @param array<string, true>|true $reads
     * @psalm-pure
     */
    private static function reads(array|true $reads, string $var_id): bool
    {
        return $reads === true || isset($reads[$var_id]);
    }

    /**
     * @return non-empty-list<Scope>
     */
    private static function getScopes(Codebase $codebase, FileStorage $file_storage): array
    {
        if (self::$scopes === null) {
            /** @var WeakMap<FileStorage, non-empty-list<Scope>> */
            self::$scopes = new WeakMap();
        }

        return self::$scopes[$file_storage] ??= self::findScopes($codebase, $file_storage);
    }

    /**
     * @return non-empty-list<Scope>
     */
    private static function findScopes(Codebase $codebase, FileStorage $file_storage): array
    {
        // it only declares functions and classes, which include no known file
        if ($file_storage->only_includes === [] && $file_storage->required_file_paths === []) {
            return [['reads' => [], 'includes' => [], 'without_once' => []]];
        }

        try {
            $stmts = $codebase->getStatementsForFile($file_storage->file_path);
        } catch (PhpParser\Error) {
            return [['reads' => true, 'includes' => [], 'without_once' => []]];
        }

        $node_finder = new NodeFinder();
        $includes_in_loops = [];

        foreach ($node_finder->find($stmts, self::isLoop(...)) as $loop) {
            foreach ($node_finder->findInstanceOf([$loop], Include_::class) as $include) {
                $includes_in_loops[spl_object_id($include)] = true;
            }
        }

        $scopes = [self::getScope($codebase, $file_storage, $stmts, $includes_in_loops)];

        foreach ($node_finder->findInstanceOf($stmts, PhpParser\Node\FunctionLike::class) as $function_like) {
            $function_stmts = $function_like->getStmts() ?? [];

            if ($node_finder->findFirstInstanceOf($function_stmts, Include_::class) !== null) {
                $scopes[] = self::getScope($codebase, $file_storage, $function_stmts, $includes_in_loops);
            }
        }

        return $scopes;
    }

    /**
     * @psalm-pure
     */
    private static function isLoop(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Stmt\Foreach_
            || $node instanceof PhpParser\Node\Stmt\For_
            || $node instanceof PhpParser\Node\Stmt\While_
            || $node instanceof PhpParser\Node\Stmt\Do_;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param array<int, true> $includes_in_loops by object id
     * @return Scope
     */
    private static function getScope(
        Codebase $codebase,
        FileStorage $file_storage,
        array $stmts,
        array $includes_in_loops,
    ): array {
        $variables = ReadVariablesVisitor::collect($stmts);
        $reads = $variables->reads_every_variable ? true : $variables->read_variables;
        $includes = [];
        $without_once = [];

        foreach ($variables->includes as $include) {
            $is_once = $include->type === Include_::TYPE_INCLUDE_ONCE || $include->type === Include_::TYPE_REQUIRE_ONCE;

            foreach (ExpressionScanner::getIncludablePathExprs($include->expr) as $path_expr) {
                $file_path = IncludeAnalyzer::getIncludedFilePath(
                    $path_expr,
                    null,
                    $file_storage->file_path,
                    $codebase->config,
                );

                if ($file_path === null || !$codebase->file_storage_provider->has($file_path)) {
                    $reads = true;

                    continue;
                }

                $includes[$file_path] = ($includes[$file_path] ?? 0)
                    + (!$is_once && isset($includes_in_loops[spl_object_id($include)]) ? 2 : 1);

                if (!$is_once) {
                    $without_once[$file_path] = true;
                }
            }
        }

        return ['reads' => $reads, 'includes' => $includes, 'without_once' => $without_once];
    }
}
