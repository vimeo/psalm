<?php

declare(strict_types=1);

namespace Psalm\Internal\Testing;

use PhpParser\Error;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use PhpToken;
use Psalm\CodeLocation\Raw;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Cli\TestExitGuard;
use Psalm\Internal\CliUtils;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Json\Json;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Issue\AssertTypeMismatch;
use Psalm\Issue\ErrorCommentMismatch;
use Psalm\Issue\UncheckedTest;
use Psalm\Issue\UnusedParam;
use Psalm\Issue\UnusedPsalmSuppress;
use Psalm\Storage\ClassLikeStorage;

use function array_column;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function fopen;
use function fwrite;
use function implode;
use function in_array;
use function is_dir;
use function json_decode;
use function ksort;
use function levenshtein;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function realpath;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strrchr;
use function strtolower;
use function substr;
use function trim;
use function uasort;

use const DIRECTORY_SEPARATOR;
use const PHP_EOL;
use const PREG_SET_ORDER;
use const PSALM_VERSION;
use const STDERR;
use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_INLINE_HTML;

/**
 * A `--test` run: checks the `// error:` markers and the assertType() calls of the analyzed files, and of all files in
 * fixtures/ and support/ next to the config, against the issues and the witnesses of the analysis
 *
 * @internal
 * @psalm-type Marker = array{type: string, text: ?string, first_line: int, line: int, comment: PhpToken}
 * @psalm-type Seen = array{line: int, expected: ?string, actual: ?string, mismatch: ?string, suggested_type: ?string}
 */
final class TestRun
{
    /** An item of a marker: its text ends at the quote that a comma or the end follows */
    private const ITEM = '\s*([A-Za-z_]\w*)(?:\s+"((?:(?!"\s*(?:,|$)).)+)")?\s*';

    /** An item with a type that starts with a capital letter, as those of all issues do */
    private const LIKELY_ITEM = '\s*[A-Z]\w*(?:\s+"(?:(?!"\s*(?:,|\*/|$)).)+")?\s*';

    /**
     * A word, maybe a position or a condition (`@-2`, `+1`, `(PHP 8)`), maybe a separator, and nothing but items
     */
    private const ATTEMPT = '~^(?://+|#+|/\*[*\s]*)\s*@?(\w++)'
        . '\s*(?:[@+][^\s:]*|-?\d+|\([^)]*\)|\[[^]]*\])?'
        . '\s*([:;=]?)(' . self::LIKELY_ITEM . '(?:,' . self::LIKELY_ITEM . ')*)(?:\*/)?$~s';

    /** @var list<array<array-key, mixed>> every issue of the run, for the receipt */
    private array $issues = [];

    /** @var array<string, true> the files analyzed to their end */
    private array $analyzed = [];

    /** @var array<string, array<int, non-empty-list<Seen>>> the analyzed calls, by file and offset */
    private array $calls = [];

    /** @var array<string, list<IssueData>> what the run reports */
    private array $result = [];

    private bool $is_complete = true;

    /** @var array<string, string> the files of the selection */
    private array $selected = [];

    /** @var array<string, string> the project files in fixtures/ that are not selected */
    private array $left_out = [];

    /**
     * @param ?list<string> $selection the real paths of the files and directories to check, null for all
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly ?string $receipt_path,
        private readonly ?array $selection,
    ) {
        Witness::register($codebase);
    }

    /**
     * Ends the process if the selection holds a file that a run without paths doesn't check
     *
     * @param array<string, string> $project_files
     * @return ?array<string, string> the project files without the fixtures that are not selected, null for all
     */
    public function selectFiles(array $project_files): ?array
    {
        if ($this->selection === null) {
            return null;
        }

        $directory = dirname((string) $this->codebase->config->source_filename);
        $fixtures = $this->getProjectFilesIn($directory . '/fixtures', $project_files);
        $support = $this->getProjectFilesIn($directory . '/support', $project_files);

        foreach ($this->selection as $path) {
            if (!isset($fixtures[$path])
                && !isset($support[$path])
                && !self::isInDirectory($path, realpath($directory . '/fixtures'))
                && !self::isInDirectory($path, realpath($directory . '/support'))
            ) {
                CliUtils::rejectUsage(
                    '--test only takes paths in fixtures/ and support/ next to the config, not ' . $path,
                );
            }

            $files = is_dir($path)
                ? [...$this->getFiles($path), ...$this->getProjectFilesIn($path, $project_files)]
                : [$path];

            if ($files === []) {
                CliUtils::rejectUsage('There is no PHP file in ' . $path);
            }

            foreach ($files as $file) {
                // Psalm hides the issues of a <file> that <ignoreFiles> names too
                if (!isset($project_files[$file]) || $this->codebase->config->mustBeIgnored($file)) {
                    CliUtils::rejectUsage('--test cannot check ' . $file . ': it is not in <projectFiles>');
                }

                $this->selected[$file] = $file;
            }
        }

        $this->left_out = array_diff_key($fixtures, $support, $this->selected);
        // the issues that a suppression is for may need the whole project
        $this->codebase->track_unused_suppressions = false;

        return array_diff_key($project_files, $this->left_out);
    }

    /**
     * @param array<string, string> $project_files
     * @return array<string, string> with those that a link in the directory points to
     */
    private function getProjectFilesIn(string $directory, array $project_files): array
    {
        $real_path = realpath($directory);

        return array_filter($project_files, static fn(string $file): bool => self::isInDirectory($file, $real_path))
            + array_intersect_key($project_files, array_fill_keys($this->getFiles($directory), true));
    }

    /**
     * @psalm-pure
     */
    private static function isInDirectory(string $path, string|false $directory): bool
    {
        return $directory !== false && str_starts_with($path . DIRECTORY_SEPARATOR, $directory . DIRECTORY_SEPARATOR);
    }

    /**
     * Makes the issues the markers expect info issues, and adds one for each expectation not met
     *
     * @param array<string, list<IssueData>> $issues_data IssueBuffer::getAllIssuesData(), sorted
     * @return array<string, list<IssueData>>
     */
    public function check(array $issues_data): array
    {
        foreach (array_diff_key($issues_data, $this->left_out) as $path => $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->group_key !== Witness::class) {
                    $this->issues[] = $issue->toReportArray();
                    $this->result[$path][] = $issue;
                } elseif ($issue->message === '') {
                    $this->analyzed[$path] = true;
                } else {
                    /** @var Seen $seen */
                    $seen = json_decode($issue->message, true);
                    $this->calls[$path][$issue->from][] = $seen;
                }
            }
        }

        $config_path = (string) $this->codebase->config->source_filename;
        $fixtures = $this->selection === null
            ? $this->getFiles(dirname($config_path) . '/fixtures')
            : array_keys($this->selected);
        $files = [...$fixtures, ...$this->getFiles(dirname($config_path) . '/support'), ...array_keys($this->analyzed)];

        if ($fixtures === []) {
            $this->report(UncheckedTest::class, 'There is no PHP file in fixtures/ next to the config', $config_path);
        }

        // the autoloader or an include leads to them
        foreach (array_intersect_key($this->left_out, $this->codebase->scanner->getScannedFiles()) as $path) {
            $message = 'A checked file uses this one, which Psalm did not analyze: select it too';
            $this->report(UncheckedTest::class, $message, $path);
        }

        $this->checkTraits();

        foreach (array_unique([...$files, ...array_keys($this->calls)]) as $path) {
            // a worker may have seen other contents than this process
            $this->codebase->file_provider->forgetContents($path);
            $contents = $this->codebase->file_provider->getContents($path);
            $this->checkMarkers($path, $contents);
            $this->checkCalls($path, $contents);

            if (!isset($this->analyzed[$path]) || $this->codebase->scanner->changedSinceScan($path)) {
                $message = 'Psalm did not analyze all of this file, or it changed since';
                $this->report(UncheckedTest::class, $message, $path);
            }
        }

        ksort($this->result);

        return $this->result;
    }

    /**
     * Ends the run. The receipt is written last: a run that doesn't get here leaves none.
     */
    public function finish(int $error_count, ?string $failed_policy): never
    {
        $exit_code = !$this->is_complete ? 255 : ($error_count > 0 || $failed_policy !== null ? 2 : 0);

        if ($this->receipt_path !== null) {
            $receipt = Json::encode([
                'version' => 1,
                'psalm' => PSALM_VERSION,
                'exit_code' => $exit_code,
                'plugins' => array_column($this->codebase->config->getPluginClasses(), 'class'),
                'plugin_files' => (object) $this->codebase->config->getPluginFiles(),
                'file_plugins' => (object) $this->codebase->config->getFilePlugins(),
                'analyzed' => array_keys($this->analyzed),
                'calls' => (object) $this->calls,
                'issues' => $this->issues,
                'failed_policy' => $failed_policy,
                'selection' => $this->selection,
            ]);

            // not over a file that another option of this run has written
            $file = @fopen($this->receipt_path, 'x');

            if ($file === false || fwrite($file, $receipt) !== strlen($receipt)) {
                fwrite(STDERR, 'Could not write ' . $this->receipt_path . PHP_EOL);
                $exit_code = 255;
            }
        }

        TestExitGuard::setExitStatus($exit_code);
        exit($exit_code);
    }

    /**
     * @return list<string>
     */
    private function getFiles(string $directory): array
    {
        $extensions = $this->codebase->config->getFileExtensions();

        return is_dir($directory) ? $this->codebase->file_provider->getFilesInDir($directory, $extensions) : [];
    }

    /**
     * @return list<Marker> on line 0 those that are malformed or that no code follows
     */
    public static function getMarkers(string $contents): array
    {
        $markers = [];
        $next_line = 0;
        // where the docblocks of the next line of code start, or that line
        $docblock_line = 0;

        foreach (array_reverse(PhpToken::tokenize($contents)) as $token) {
            if ($token->is([T_COMMENT, T_DOC_COMMENT]) && self::isAttempt($token->text)) {
                $marker = '~^(?://|#)\s*error:(' . self::ITEM . '(?:,' . self::ITEM . ')*)$~s';

                if (!preg_match($marker, $token->text, $list)) {
                    $markers[] = ['type' => '', 'text' => null, 'first_line' => 0, 'line' => 0, 'comment' => $token];
                    continue;
                }

                // a comment alone on its line is about the next line of code and its docblock
                $before = (string) strrchr("\n" . substr($contents, 0, $token->pos), "\n");
                $lines = trim($before) === ''
                    ? ['first_line' => $docblock_line, 'line' => $next_line]
                    : ['first_line' => $token->line, 'line' => $token->line];

                preg_match_all('/' . self::ITEM . '(?:,|$)/s', $list[1], $items, PREG_SET_ORDER);

                foreach (array_reverse($items) as $item) {
                    $item = ['type' => $item[1] ?? '', 'text' => $item[2] ?? null];
                    $markers[] = $item + $lines + ['comment' => $token];
                }
            } elseif ($token->id === T_DOC_COMMENT) {
                $docblock_line = $token->line;
            } elseif (!$token->isIgnorable() && $token->id !== T_INLINE_HTML) {
                $next_line = $docblock_line = $token->line;
            }
        }

        return array_reverse($markers);
    }

    /**
     * Whether a comment is meant as a marker, valid or not
     *
     * @psalm-pure
     */
    private static function isAttempt(string $comment): bool
    {
        if (preg_match('~^(?://|#|/\*+)\s*error:~i', $comment)) {
            return true;
        }

        if (!preg_match(self::ATTEMPT, $comment, $attempt)) {
            return false;
        }

        [, $word, $separator, $items] = $attempt;
        $lower = strtolower($word);

        // `Error Handling` is a heading, `Error InvalidArgument` and `Error Trace, InvalidArgument` are not
        if ($separator === '' && $word !== $lower
            && preg_match('/^\s*(?![A-Z]\w*[a-z]\w*[A-Z])\w+\s*$/', $items)
        ) {
            return false;
        }

        // `err = ENOENT` assigns a constant, `err = InvalidArgument` doesn't
        if (($separator === '=' || $separator === ';') && $lower !== 'error'
            && !preg_match('/^[^"]*[A-Z]\w*[a-z]\w*[A-Z]/', $items)
        ) {
            return false;
        }

        $typos = levenshtein($lower, 'error');

        // other words are two letters off too: `errno`, `mirror`, `arrow`, `prior`
        return $typos <= 1 || ($typos === 2 && $lower !== 'errno' && ($lower[0] === 'e' || $lower[0] === 'r'));
    }

    /**
     * A trait is only analyzed for the classes that use it, some of which may be in a fixture that is not selected
     */
    private function checkTraits(): void
    {
        $traits = [];

        foreach ($this->selected as $path) {
            foreach ($this->getClassLikes($path) as $storage) {
                if ($storage->is_trait && $storage->location?->file_path === $path) {
                    $traits[strtolower($storage->name)] = $storage->location;
                }
            }
        }

        $short_names = array_map(
            static fn(string $name): string => preg_quote((string) preg_replace('/^.*\\\\/', '', $name), '/'),
            array_keys($traits),
        );

        foreach ($traits === [] ? [] : $this->left_out as $path) {
            $contents = $this->codebase->file_provider->getContents($path);

            // parsing them all takes long, and an alias needs the name too
            if (!preg_match('/' . implode('|', $short_names) . '/i', $contents)) {
                continue;
            }

            $errors = [];
            $stmts = StatementsProvider::parseFile(
                $contents,
                $this->codebase->analysis_php_version_id,
                $this->codebase->scanner->isStubFile($path),
                $errors,
            );

            foreach ((new NodeFinder())->findInstanceOf($stmts, TraitUse::class) as $use) {
                foreach ($use->traits as $name) {
                    $name = strtolower((string) $name->getAttribute('resolvedName'));

                    if (isset($traits[$name])) {
                        $user = $this->codebase->config->shortenFileName($path);
                        $message = 'Psalm did not analyze this trait for its use in ' . $user . ': select it too';
                        [$from, $to] = $traits[$name]->getSelectionBounds();
                        $this->report(UncheckedTest::class, $message, $traits[$name]->file_path, $from, $to);
                        unset($traits[$name]);
                    }
                }
            }
        }
    }

    private function checkMarkers(string $path, string $contents): void
    {
        $markers = self::getMarkers($contents);
        $issues = $this->result[$path] ?? [];

        foreach (self::matchMarkers($markers, $issues) as $j => $i) {
            $issues[$j]->severity = IssueData::SEVERITY_INFO;
            unset($markers[$i]);
        }

        foreach ($markers as $marker) {
            ['type' => $type, 'text' => $text, 'line' => $line, 'comment' => $comment] = $marker;
            $end = $comment->pos + strlen($comment->text) - 1;

            if ($line !== 0 && $this->needsAllFiles($path, $type, $marker['first_line'], $line)) {
                if (isset($this->selected[$path])) {
                    $message = 'Only a run of --test without paths can check this error: ' . $type;
                    $this->report(UncheckedTest::class, $message, $path, $comment->pos, $end);
                }

                continue;
            }

            if ($line !== 0 && $this->isInTraitOfSupport($path, $line)) {
                continue;
            }

            $message = $line === 0
                ? 'Expected `error: IssueType "text"`, or a list of such items, on or before a line of code'
                : 'Line ' . $line . ' has no (other) error: ' . $type . ($text === null ? '' : ' "' . $text . '"');
            $this->report(ErrorCommentMismatch::class, $message, $path, $comment->pos, $end);
        }
    }

    /**
     * Whether this is an issue that Psalm only reports once it knows all files, which a run of a selection doesn't
     */
    private function needsAllFiles(string $path, string $issue_type, int $first_line, int $line): bool
    {
        $issue_class = 'Psalm\\Issue\\' . $issue_type;

        if ($this->selection === null
            || !in_array($issue_class, [...ClassLikes::CONSOLIDATED_DATA_ISSUES, UnusedPsalmSuppress::class], true)
        ) {
            return false;
        }

        if ($issue_class !== UnusedParam::class) {
            return true;
        }

        // the analysis of a function or a private method reports its own
        foreach ($this->getClassLikes($path) as $storage) {
            foreach ($storage->methods as $method) {
                $is_private = $method->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE;

                foreach ($is_private ? [] : $method->params as $param) {
                    if ($param->location?->file_path === $path
                        && $param->location->getLineNumber() >= $first_line
                        && $param->location->getLineNumber() <= $line
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether what a line expects may depend on a class in a fixture that is not selected: it uses the trait
     */
    private function isInTraitOfSupport(string $path, int $line): bool
    {
        if ($this->selection === null || isset($this->selected[$path])) {
            return false;
        }

        foreach ($this->getClassLikes($path) as $storage) {
            if ($storage->is_trait
                && $storage->stmt_location?->file_path === $path
                && $storage->stmt_location->getLineNumber() <= $line
                && $storage->stmt_location->getEndLineNumber() >= $line
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ClassLikeStorage>
     */
    private function getClassLikes(string $path): array
    {
        $provider = $this->codebase->file_storage_provider;
        $names = $provider->has($path) ? $provider->get($path)->classlikes_in_file : [];

        return array_values(array_filter(array_map($this->codebase->classlikes->getStorageFor(...), $names)));
    }

    /**
     * Gives as many markers as possible an error of their own
     *
     * @param list<Marker> $markers
     * @param list<IssueData> $issues
     * @return array<int, int> the marker of each issue that has one
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function matchMarkers(array $markers, array $issues): array
    {
        $matches = [];
        // a marker with a text comes before one that takes any issue of its type
        uasort($markers, static fn(array $a, array $b): int => ($a['text'] === null) <=> ($b['text'] === null));

        foreach ($markers as $i => $_) {
            $tried = [];
            self::match($i, $markers, $issues, $matches, $tried);
        }

        return $matches;
    }

    /**
     * @param array<int, Marker> $markers
     * @param list<IssueData> $issues
     * @param array<int, int> $matches the marker that has each issue
     * @param array<int, true> $tried
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function match(int $i, array $markers, array $issues, array &$matches, array &$tried): bool
    {
        ['type' => $type, 'text' => $text, 'first_line' => $first_line, 'line' => $line] = $markers[$i];

        foreach ($issues as $j => $issue) {
            if (!isset($tried[$j])
                && $issue->severity === IssueData::SEVERITY_ERROR
                && $issue->line_from >= $first_line
                && $issue->line_from <= $line
                && $issue->type === $type
                && $type !== 'ParseError' // the parser may have dropped an assertType() call
                && ($text === null || str_contains($issue->message, $text))
            ) {
                $tried[$j] = true;

                // the marker that has the issue may take another one
                if (!isset($matches[$j]) || self::match($matches[$j], $markers, $issues, $matches, $tried)) {
                    $matches[$j] = $i;

                    return true;
                }
            }
        }

        return false;
    }

    private function checkCalls(string $path, string $contents): void
    {
        $calls = $this->calls[$path] ?? [];
        // the calls in the source too: the analysis doesn't see those in dead code
        $parse_errors = [];
        $stmts = StatementsProvider::parseFile(
            $contents,
            $this->codebase->analysis_php_version_id,
            $this->codebase->scanner->isStubFile($path),
            $parse_errors,
        );
        $ends = [];

        foreach ($parse_errors as $error) {
            // the config or a plugin may hide the ParseError, and the parser drops what it can't read
            if (!$this->isReported($error, $path)) {
                $message = 'Psalm could not parse all of this file: ' . $error->getMessage();
                $this->report(UncheckedTest::class, $message, $path);
                break;
            }
        }

        foreach ((new NodeFinder())->findInstanceOf($stmts, FuncCall::class) as $call) {
            // an unqualified name in a namespace is only resolved if it is imported
            $name = $call->name->getAttribute('resolvedName') ?? $call->name->getAttribute('namespacedName');
            if (strtolower((string) $name) === Witness::FUNCTION_ID
                && !$this->isInTraitOfSupport($path, $call->getStartLine())
            ) {
                $ends[$call->getStartFilePos()] = $call->getEndFilePos();
            }
        }

        foreach ($calls + $ends as $from => $_) {
            $seen = $calls[$from] ?? [];
            $message = match (count($seen)) {
                0 => 'Psalm did not analyze this assertType() call',
                1 => $seen[0]['mismatch'],
                default => 'Analyzed with different types, ' . implode(' and ', array_column($seen, 'actual')),
            };

            if ($message !== null) {
                $issue = $seen === [] ? UncheckedTest::class : AssertTypeMismatch::class;
                $this->report($issue, $message, $path, $from, $ends[$from] ?? $from);
            }
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    private function isReported(Error $error, string $path): bool
    {
        foreach ($this->result[$path] ?? [] as $issue) {
            if ($issue->type === 'ParseError'
                && $issue->severity === IssueData::SEVERITY_ERROR
                && $issue->from === ($error->getAttributes()['startFilePos'] ?? null)
                && $issue->message === $error->getMessage()
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param class-string<AssertTypeMismatch|ErrorCommentMismatch|UncheckedTest> $issue
     */
    private function report(string $issue, string $message, string $path, int $from = 0, int $to = 0): void
    {
        $contents = $this->codebase->file_provider->getContents($path);
        $location = new Raw($contents, $path, $this->codebase->config->shortenFileName($path), $from, $to);
        $this->result[$path][] = (new $issue($message, $location))->toIssueData(IssueData::SEVERITY_ERROR);
        $this->is_complete = $this->is_complete && $issue !== UncheckedTest::class;
    }
}
