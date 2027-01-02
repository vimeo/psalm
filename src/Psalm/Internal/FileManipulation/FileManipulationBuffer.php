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
use function strspn;
use function substr;
use function substr_replace;
use function trim;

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

    /**
     * The files the parser could not read entirely, by path
     *
     * @var array<string, true>
     */
    private static array $files_with_parse_error = [];

    /** @var CodeMigration[] */
    private static array $code_migrations = [];

    /**
     * @param FileManipulation[] $file_manipulations
     * @psalm-capabilities read-globals|write-globals
     */
    public static function add(string $file_path, array $file_manipulations): void
    {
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
     * Keeps Psalter from changing the file: the parser drops the code it can't read, so the other issues of the file
     * may be wrong.
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addFileWithParseError(string $file_path): void
    {
        self::$files_with_parse_error[$file_path] = true;
    }

    /**
     * @psalm-capabilities read-globals
     */
    public static function hasParseError(string $file_path): bool
    {
        return isset(self::$files_with_parse_error[$file_path]);
    }

    /**
     * @return array<string, true>
     * @psalm-capabilities read-globals
     */
    public static function getFilesWithParseError(): array
    {
        return self::$files_with_parse_error;
    }

    /**
     * @param array<string, true> $file_paths
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addFilesWithParseError(array $file_paths): void
    {
        self::$files_with_parse_error += $file_paths;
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
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addCodeMigrations(array $code_migrations): void
    {
        self::$code_migrations = array_merge(self::$code_migrations, $code_migrations);
    }

    /**
     * @return array{int, int}
     * @psalm-capabilities read-props|read-globals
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

        // the length of the type does not count the "\r" of its lines
        for ($i = $var_type_comment_start; $i < $var_type_comment_end; ++$i) {
            if ($comment_text[$i] === "\r") {
                ++$var_type_comment_end;
            }
        }

        if (!preg_match(
            '/@(?:psalm-)?var[\s*]*$/D',
            substr($comment_text, 0, $var_type_comment_start),
            $matches,
        )) {
            return;
        }

        $var_start = $var_type_comment_start - strlen($matches[0]);
        $line_start = strrpos($comment_text, "\n", $var_start - strlen($comment_text));
        $line_end = strpos($comment_text, "\n", $var_type_comment_end);

        if ($line_end !== false) {
            $annotation_start = $line_start === false ? $var_start : $line_start;
            $annotation_end = $line_end;
            $next_characters = "\n";

            if ($line_start === false && $comment_text[$line_end - 1] === "\r") {
                --$annotation_end;
                $next_characters = "\r\n";
            }
        } else {
            // the closing of the docblock stays where the line started
            $annotation_start = $line_start === false
                ? $var_start
                : $line_start + 1 + strspn($comment_text, " \t", $line_start + 1);
            $annotation_end = strlen($comment_text) - 2;
            $next_characters = '*/';
        }

        // the docblock without the annotations already removed from it
        $new_comment_text = self::$file_manipulations[$code_location->file_path][$comment_start . ':' . $comment_end]
            ->insertion_text ?? $comment_text;

        $annotation = substr($comment_text, $annotation_start, $annotation_end - $annotation_start);
        $annotation_start = strpos($new_comment_text, $annotation . $next_characters);

        // another analysis of the code removed it
        if ($annotation_start === false) {
            return;
        }

        $new_comment_text = substr_replace($new_comment_text, '', $annotation_start, strlen($annotation));

        if (trim($new_comment_text, "/* \t\r\n") === '') {
            $new_comment_text = '';
        }

        self::add(
            $code_location->file_path,
            [
                new FileManipulation(
                    $comment_start,
                    $comment_end,
                    $new_comment_text,
                    false,
                    $new_comment_text === '',
                ),
            ],
        );
    }

    /**
     * @return FileManipulation[]
     * @psalm-capabilities read-globals
     */
    public static function getManipulationsForFile(string $file_path): array
    {
        return self::$file_manipulations[$file_path] ?? [];
    }

    /**
     * @return array<string, FileManipulation[]>
     * @psalm-capabilities read-props|write-props|read-globals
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

            $code_migration_manipulations[$code_migration->source_file_path] ??= [];

            $code_migration_manipulations[$code_migration->destination_file_path] ??= [];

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
     * @psalm-capabilities read-globals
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
        self::$files_with_parse_error = [];
        self::$code_migrations = [];
    }
}
