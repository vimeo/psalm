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
 * @internal
 */
final class IncluderReads
{
    /**
     * The scopes of each file that other files may share: the one of its top-level code, then those of the
     * function-likes including files
     *
     * @var ?WeakMap<FileStorage, non-empty-list<array{
     *     reads: array<string, true>|true,
     *     includes: array<string, bool>,
     * }>> the variables each scope reads, true for any, and the files it includes, with whether it does so repeatedly
     */
    private static ?WeakMap $scopes = null;

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$scopes = null;
    }

    /**
     * Whether code running after an included file may read the variable it leaves
     *
     * @param string $var_id with its `$`
     */
    public static function mayRead(Codebase $codebase, string $included_file_path, string $var_id): bool
    {
        $file_storage_provider = $codebase->file_storage_provider;
        $included_file_path_lc = strtolower($included_file_path);
        $included_file_storage = $file_storage_provider->get($included_file_path);
        $checked_files = [$included_file_path_lc => true];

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

                if (!$file_storage_provider->has($file_path)
                    || self::fileMayRead(
                        $codebase,
                        $file_storage_provider->get($file_path),
                        $included_file_storage,
                        $var_id,
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function fileMayRead(
        Codebase $codebase,
        FileStorage $file_storage,
        FileStorage $included_file_storage,
        string $var_id,
    ): bool {
        if ($file_storage->has_dynamic_global || isset($file_storage->global_variables[substr($var_id, 1)])) {
            return true;
        }

        foreach (self::getScopes($codebase, $file_storage) as $i => ['reads' => $reads, 'includes' => $includes]) {
            $includes_file = false;

            foreach ($includes as $file_path => $is_repeated) {
                if (!self::leadsTo($codebase, $file_path, $included_file_storage)) {
                    continue;
                }

                $includes_file = true;

                // the file may read what it left the time before
                if ($is_repeated
                    && self::reads(self::getScopes($codebase, $included_file_storage)[0]['reads'], $var_id)
                ) {
                    return true;
                }
            }

            // a function-like that doesn't include the file has other variables
            if (($i === 0 || $includes_file) && self::reads($reads, $var_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, true>|true $reads
     * @psalm-pure
     */
    private static function reads(array|true $reads, string $var_id): bool
    {
        return $reads === true || isset($reads[$var_id]);
    }

    private static function leadsTo(Codebase $codebase, string $file_path, FileStorage $included_file_storage): bool
    {
        $included_file_path_lc = strtolower($included_file_storage->file_path);

        return strtolower($file_path) === $included_file_path_lc
            || isset($codebase->file_storage_provider->get($file_path)->required_file_paths[$included_file_path_lc]);
    }

    /**
     * @return non-empty-list<array{reads: array<string, true>|true, includes: array<string, bool>}>
     */
    private static function getScopes(Codebase $codebase, FileStorage $file_storage): array
    {
        if (self::$scopes === null) {
            /**
             * @var WeakMap<FileStorage, non-empty-list<array{
             *     reads: array<string, true>|true,
             *     includes: array<string, bool>,
             * }>>
             */
            self::$scopes = new WeakMap();
        }

        return self::$scopes[$file_storage] ??= self::findScopes($codebase, $file_storage);
    }

    /**
     * @return non-empty-list<array{reads: array<string, true>|true, includes: array<string, bool>}>
     */
    private static function findScopes(Codebase $codebase, FileStorage $file_storage): array
    {
        // it only declares functions and classes, which include no known file
        if ($file_storage->only_includes === [] && $file_storage->required_file_paths === []) {
            return [['reads' => [], 'includes' => []]];
        }

        try {
            $stmts = $codebase->getStatementsForFile($file_storage->file_path);
        } catch (PhpParser\Error) {
            return [['reads' => true, 'includes' => []]];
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
     * @return array{reads: array<string, true>|true, includes: array<string, bool>}
     */
    private static function getScope(
        Codebase $codebase,
        FileStorage $file_storage,
        array $stmts,
        array $includes_in_loops,
    ): array {
        $variables = ReadVariablesVisitor::collect($stmts, false);
        $reads = $variables->reads_every_variable ? true : $variables->read_variables;
        $includes = [];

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

                $includes[$file_path] = !$is_once
                    && (isset($includes[$file_path]) || isset($includes_in_loops[spl_object_id($include)]))
                    || ($includes[$file_path] ?? false);
            }
        }

        return ['reads' => $reads, 'includes' => $includes];
    }
}
