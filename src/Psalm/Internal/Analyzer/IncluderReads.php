<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use PhpParser\Node\Expr\Include_;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\IncludeAnalyzer;
use Psalm\Internal\PhpVisitor\ReadVariablesVisitor;
use Psalm\Storage\FileStorage;
use WeakMap;

use function array_any;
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
     * The variables each file reads in the scopes it shares with other files, true for any variable
     *
     * @var ?WeakMap<FileStorage, array<string, true>|true>
     */
    private static ?WeakMap $read_variables = null;

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$read_variables = null;
    }

    /**
     * Whether a file running after this one may read the variable it leaves
     *
     * @param string $var_id with its `$`
     */
    public static function mayRead(Codebase $codebase, string $included_file_path, string $var_id): bool
    {
        $file_storage_provider = $codebase->file_storage_provider;
        $included_file_path_lc = strtolower($included_file_path);
        $checked_files = [$included_file_path_lc => true];

        foreach ($file_storage_provider->get($included_file_path)->required_by_file_paths as $includer_path) {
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
                    || self::fileMayRead($codebase, $file_storage_provider->get($file_path), $var_id)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function fileMayRead(Codebase $codebase, FileStorage $file_storage, string $var_id): bool
    {
        if ($file_storage->has_dynamic_global || isset($file_storage->global_variables[substr($var_id, 1)])) {
            return true;
        }

        if (self::$read_variables === null) {
            /** @var WeakMap<FileStorage, array<string, true>|true> */
            self::$read_variables = new WeakMap();
        }

        $read_variables = self::$read_variables[$file_storage] ??= self::getReadVariables($codebase, $file_storage);

        return $read_variables === true || isset($read_variables[$var_id]);
    }

    /**
     * @return array<string, true>|true
     */
    private static function getReadVariables(Codebase $codebase, FileStorage $file_storage): array|true
    {
        // its statements read nothing, and no function includes a file in its own scope
        if ($file_storage->only_includes === [] && $file_storage->required_file_paths === []) {
            return [];
        }

        try {
            $stmts = $codebase->getStatementsForFile($file_storage->file_path);
        } catch (PhpParser\Error) {
            return true;
        }

        $node_finder = new NodeFinder();
        $scopes = [$stmts];

        foreach ($node_finder->findInstanceOf($stmts, PhpParser\Node\FunctionLike::class) as $function_like) {
            $function_stmts = $function_like->getStmts() ?? [];

            if ($node_finder->findFirstInstanceOf($function_stmts, Include_::class) !== null) {
                $scopes[] = $function_stmts;
            }
        }

        $read_variables = [];

        foreach ($scopes as $scope_stmts) {
            $reads = ReadVariablesVisitor::collect($scope_stmts, false);

            if ($reads->reads_every_variable
                || array_any(
                    $reads->includes,
                    static fn(Include_ $include): bool => IncludeAnalyzer::getIncludedFilePath(
                        $include->expr,
                        null,
                        $file_storage->file_path,
                        $codebase->config,
                    ) === null,
                )
            ) {
                return true;
            }

            $read_variables += $reads->read_variables;
        }

        return $read_variables;
    }
}
