<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\FileProvider;

use function array_diff_key;
use function array_merge;
use function preg_match;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function substr_replace;

/**
 * @internal
 * @psalm-type Edits = array{
 *     array<string, FileManipulation[]>,
 *     array<string, array<int, FunctionDocblockManipulator>>,
 * }
 * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals|write-globals
 */
final class FileManipulationBuffer
{
    /** @var array<string, FileManipulation[]> */
    private static array $file_manipulations = [];

    /**
     * By file path, the FileManipulation::getKey() of the manipulations some analysis of their code refused
     *
     * @var array<string, array<string, true>>
     */
    private static array $vetoes = [];

    /** @var CodeMigration[] */
    private static array $code_migrations = [];

    /**
     * @param FileManipulation[] $file_manipulations
     * @psalm-capabilities read-globals|write-globals
     */
    public static function add(string $file_path, array $file_manipulations): void
    {
        \Psalm\Internal\UnitLog::$unit === null
            || \Psalm\Internal\UnitLog::add('edits', __FUNCTION__, \func_get_args());
        if ($file_manipulations === []) {
            return;
        }

        self::$file_manipulations[$file_path] ??= [];

        foreach ($file_manipulations as $file_manipulation) {
            $key = $file_manipulation->getKey();

            if (!isset(self::$vetoes[$file_path][$key])) {
                self::$file_manipulations[$file_path][$key] = $file_manipulation;
            }
        }
    }

    /**
     * Drops the manipulation, whichever analysis of its code adds it, before or after this one, in this process or
     * another: code analysed several times (a loop body, a trait method) is only changed when the change holds for
     * each analysis. The veto is keyed by the range the manipulation replaces, whichever fixer adds it.
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function veto(string $file_path, FileManipulation $file_manipulation): void
    {
        $key = $file_manipulation->getKey();

        self::$vetoes[$file_path][$key] = true;
        unset(self::$file_manipulations[$file_path][$key]);
    }

    /**
     * @return array<string, array<string, true>>
     * @psalm-capabilities read-globals
     */
    public static function getVetoes(): array
    {
        return self::$vetoes;
    }

    /**
     * @param array<string, array<string, true>> $vetoes
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addVetoes(array $vetoes): void
    {
        foreach ($vetoes as $file_path => $file_vetoes) {
            foreach ($file_vetoes as $key => $_) {
                self::$vetoes[$file_path][$key] = true;
                unset(self::$file_manipulations[$file_path][$key]);
            }
        }
    }

    /**
     * The edits made so far, for restoreEdits()
     *
     * @return Edits
     * @psalm-capabilities read-globals
     */
    public static function getEdits(): array
    {
        return [self::$file_manipulations, FunctionDocblockManipulator::getManipulators()];
    }

    /**
     * Drops the edits made since getEdits(), by an analysis whose issues are dropped. The vetoes stay.
     *
     * @param Edits $edits
     * @psalm-capabilities read-globals|write-globals
     */
    public static function restoreEdits(array $edits): void
    {
        [self::$file_manipulations, $function_manipulators] = $edits;

        foreach (self::$vetoes as $file_path => $file_vetoes) {
            if (isset(self::$file_manipulations[$file_path])) {
                self::$file_manipulations[$file_path] = array_diff_key(
                    self::$file_manipulations[$file_path],
                    $file_vetoes,
                );
            }
        }

        FunctionDocblockManipulator::setManipulators($function_manipulators);
    }

    /**
     * @param CodeMigration[] $code_migrations
     * @psalm-external-mutation-free
     */
    public static function addCodeMigrations(array $code_migrations): void
    {
        self::$code_migrations = array_merge(self::$code_migrations, $code_migrations);
    }

    /**
     * @return array{int, int}
     * @psalm-external-mutation-free
     */
    private static function getCodeOffsets(
        string $source_file_path,
        int $source_start,
        int $source_end,
    ): array {
        if (!isset(self::$file_manipulations[$source_file_path])) {
            return [0, 0];
        }

        $start_offset = 0;
        $middle_offset = 0;

        foreach (self::$file_manipulations[$source_file_path] as $fm) {
            $offset = strlen($fm->insertion_text) - $fm->end + $fm->start;

            if ($fm->end < $source_start) {
                $start_offset += $offset;
                $middle_offset += $offset;
            } elseif ($fm->start > $source_start
                && $fm->end < $source_end
            ) {
                $middle_offset += $offset;
            }
        }

        return [$start_offset, $middle_offset];
    }

    /**
     * Removes the code at $code_location, and the blank line before it if there is one
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals|write-globals
     */
    public static function removeCodeLocation(CodeLocation $code_location): void
    {
        $bounds = $code_location->getSnippetBounds();

        $file_contents = ProjectAnalyzer::getInstance()->getCodebase()->getFileContents($code_location->file_path);

        if ($bounds[0] >= 2
            && ($file_contents[$bounds[0] - 1] ?? null) === "\n"
            && ($file_contents[$bounds[0] - 2] ?? null) === "\n"
        ) {
            $bounds[0] -= 2;
        }

        self::add(
            $code_location->file_path,
            [
                new FileManipulation(
                    $bounds[0],
                    $bounds[1],
                    '',
                ),
            ],
        );
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals|write-globals
     */
    public static function addVarAnnotationToRemove(DocblockTypeLocation $code_location): void
    {
        $bounds = $code_location->getSelectionBounds();

        $project_analyzer = ProjectAnalyzer::getInstance();

        $codebase = $project_analyzer->getCodebase();

        $file_contents = $codebase->getFileContents($code_location->file_path);

        $comment_start = strrpos($file_contents, '/**', $bounds[0] - strlen($file_contents));

        if ($comment_start === false) {
            return;
        }

        $comment_end = strpos($file_contents, '*/', $bounds[1]);

        if ($comment_end === false) {
            return;
        }

        $comment_end += 2;

        $comment_text = substr($file_contents, $comment_start, $comment_end - $comment_start);

        $var_type_comment_start = $bounds[0] - $comment_start;
        $var_type_comment_end = $bounds[1] - $comment_start;

        $var_start = strrpos($comment_text, '@var', $var_type_comment_start - strlen($comment_text));
        $var_end = strpos($comment_text, "\n", $var_type_comment_end);

        if ($var_start && $var_end) {
            $var_start = strrpos($comment_text, "\n", $var_start - strlen($comment_text)) ?: $var_start;
            $comment_text = substr_replace($comment_text, '', $var_start, $var_end - $var_start);
            if (preg_match('@^/\*\*\n(\s*\*\s*\n)*\s*\*?\*/$@', $comment_text)) {
                $comment_text = '';
            }
        } else {
            $comment_text = '';
        }

        self::add(
            $code_location->file_path,
            [
                new FileManipulation(
                    $comment_start,
                    $comment_end,
                    $comment_text,
                    false,
                    $comment_text === '',
                ),
            ],
        );
    }

    /**
     * @return FileManipulation[]
     * @psalm-external-mutation-free
     */
    public static function getManipulationsForFile(string $file_path): array
    {
        return self::$file_manipulations[$file_path] ?? [];
    }

    /**
     * @return array<string, FileManipulation[]>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function getMigrationManipulations(FileProvider $file_provider): array
    {
        $code_migration_manipulations = [];

        foreach (self::$code_migrations as $code_migration) {
            [$start_offset, $middle_offset] = self::getCodeOffsets(
                $code_migration->source_file_path,
                $code_migration->source_start,
                $code_migration->source_end,
            );

            if (!isset($code_migration_manipulations[$code_migration->source_file_path])) {
                $code_migration_manipulations[$code_migration->source_file_path] = [];
            }

            if (!isset($code_migration_manipulations[$code_migration->destination_file_path])) {
                $code_migration_manipulations[$code_migration->destination_file_path] = [];
            }

            $delete_file_manipulation = new FileManipulation(
                $code_migration->source_start + $start_offset,
                $code_migration->source_end + $middle_offset,
                '',
            );

            $code_migration_manipulations[$code_migration->source_file_path][] = $delete_file_manipulation;

            [$destination_start_offset] = self::getCodeOffsets(
                $code_migration->destination_file_path,
                $code_migration->destination_start,
                $code_migration->destination_start,
            );

            $manipulation = new FileManipulation(
                $code_migration->destination_start + $destination_start_offset,
                $code_migration->destination_start + $destination_start_offset,
                "\n" . substr(
                    $file_provider->getContents($code_migration->source_file_path),
                    $delete_file_manipulation->start,
                    $delete_file_manipulation->end - $delete_file_manipulation->start,
                ) . "\n",
            );

            $code_migration_manipulations[$code_migration->destination_file_path][$manipulation->getKey()]
                = $manipulation;
        }

        return $code_migration_manipulations;
    }

    /**
     * @return array<string, FileManipulation[]>
     * @psalm-external-mutation-free
     */
    public static function getAll(): array
    {
        return self::$file_manipulations;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$file_manipulations = [];
        self::$vetoes = [];
        self::$code_migrations = [];
    }
}
