<?php

declare(strict_types=1);

namespace Psalm\Internal\Testing;

use PhpParser\Error;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Trait_;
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
use UnexpectedValueException;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_shift;
use function array_values;
use function count;
use function dirname;
use function file_exists;
use function fopen;
use function fwrite;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function is_link;
use function json_decode;
use function ksort;
use function levenshtein;
use function preg_match;
use function preg_match_all;
use function realpath;
use function sort;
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

    private const IN_TRAIT = 'Only a run of --test without paths checks what a trait expects';

    /** The ids of the CWE weaknesses an issue type flags, the most specific first, as the receipts of Psalm 7 have them */
    private const CWE_IDS = [
        'NullArrayAccess' => [476],
        'NullFunctionCall' => [476],
        'NullPropertyAssignment' => [476],
        'NullPropertyFetch' => [476],
        'NullReference' => [476],
        'PossiblyNullArrayAccess' => [476],
        'PossiblyNullFunctionCall' => [476],
        'PossiblyNullPropertyAssignment' => [476],
        'PossiblyNullPropertyFetch' => [476],
        'PossiblyNullReference' => [476],
        'TaintedCallable' => [470],
        'TaintedCookie' => [384],
        'TaintedEval' => [95, 94],
        'TaintedExtract' => [621],
        'TaintedFile' => [22, 73],
        'TaintedHeader' => [644],
        'TaintedHtml' => [79],
        'TaintedInclude' => [98],
        'TaintedLdap' => [90],
        'TaintedSSRF' => [918],
        'TaintedShell' => [78],
        'TaintedSleep' => [400],
        'TaintedSql' => [89],
        'TaintedSystemSecret' => [200],
        'TaintedTextWithQuotes' => [79],
        'TaintedUnserialize' => [502],
        'TaintedUserSecret' => [200],
        'TaintedXpath' => [643],
    ];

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

    /** @var array<string, string> the project files in support/ */
    private array $support = [];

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
        $codebase->scanner->record_file_hashes = true;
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

        $directory = dirname((string) $this->codebase->config->source_filename) . DIRECTORY_SEPARATOR;
        $directories = [];
        $fixtures = $this->getProjectFilesIn($directory . 'fixtures', $project_files, $directories);
        $this->support = $this->getProjectFilesIn($directory . 'support', $project_files, $directories);

        foreach ($this->selection as $path) {
            if (!isset($fixtures[$path]) && !isset($this->support[$path]) && !self::isInAny($path, $directories)) {
                CliUtils::rejectUsage(
                    '--test only takes paths in fixtures/ and support/ next to the config, not ' . $path,
                );
            }

            if (is_dir($path)) {
                // check() reports the links that the config doesn't include
                $files = $this->getProjectFilesIn($path, $project_files)
                    + $this->getFiles($path, is_analyzed: false, follows_links: false);

                if ($files === [] && $this->getFiles($path, is_analyzed: false) === []) {
                    CliUtils::rejectUsage('There is no PHP file in ' . $path);
                }
            } else {
                $files = [$path => $path];
            }

            foreach ($files as $file) {
                // Psalm hides the issues of a <file> that <ignoreFiles> names too
                if (!isset($project_files[$file]) || $this->codebase->config->mustBeIgnored($file)) {
                    CliUtils::rejectUsage('--test cannot check ' . $file . ': it is not in <projectFiles>');
                }
            }

            $this->selected += $files;
        }

        $this->left_out = array_diff_key($fixtures, $this->support, $this->selected);
        // the issues that a suppression is for may need the whole project
        $this->codebase->track_unused_suppressions = false;

        return array_diff_key($project_files, $this->left_out);
    }

    /**
     * @param array<string, string> $project_files
     * @param array<string, true> $directories gets the real paths of the directory and of those its links lead to
     * @return array<string, string> with those that a link in the directory leads to
     */
    private function getProjectFilesIn(string $directory, array $project_files, array &$directories = []): array
    {
        $real_paths = [];
        $files = $this->getFiles($directory, is_analyzed: false, seen: $real_paths);
        $directories += $real_paths;

        // <projectFiles> may name a file with another extension
        return array_intersect_key($project_files, $files)
            + array_filter($project_files, static fn(string $file): bool => self::isInAny($file, $real_paths));
    }

    /**
     * @param array<string, true> $directories
     * @psalm-pure
     */
    private static function isInAny(string $path, array $directories): bool
    {
        foreach ($directories as $directory => $_) {
            if (str_starts_with($path . DIRECTORY_SEPARATOR, $directory . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Makes the issues the markers expect info issues, and adds one for each expectation not met
     *
     * @param array<string, array<int, IssueData>> $issues_data IssueBuffer::getAllIssuesData(), sorted
     * @return array<string, list<IssueData>>
     */
    public function check(array $issues_data): array
    {
        foreach (array_diff_key($issues_data, $this->left_out) as $path => $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->type !== Witness::class) {
                    $this->issues[] = self::toReceiptArray($issue);
                    $this->result[$path][] = $issue;
                } elseif ($issue->message === '') {
                    $this->analyzed[$path] = true;
                } elseif ($issue->message === Witness::SKIPPED) {
                    $message = 'Psalm did not analyze the code from here on, because of an error before it';
                    $this->report(new UncheckedTest($message, $this->getLocation($path, $issue->from, $issue->to)));
                } else {
                    /** @var Seen $seen */
                    $seen = json_decode($issue->message, true);
                    $this->calls[$path][$issue->from][] = $seen;
                }
            }
        }

        $config_path = (string) $this->codebase->config->source_filename;
        $directory = dirname($config_path) . DIRECTORY_SEPARATOR;
        $fixtures = $this->selection === null ? $this->getFiles($directory . 'fixtures') : $this->selected;

        // the links in a selected directory
        foreach ($this->selection ?? [] as $path) {
            $fixtures += is_dir($path) ? $this->getFiles($path) : [];
        }

        // unless a link that is reported may lead to one
        if ($fixtures === [] && $this->is_complete) {
            $message = 'There is no PHP file in fixtures/ next to the config';
            $this->report(new UncheckedTest($message, $this->getLocation($config_path)));
        }

        // the autoloader or an include leads to them
        foreach (array_intersect_key($this->left_out, $this->codebase->scanner->getScannedFiles()) as $path) {
            $message = 'A checked file uses this one, which Psalm did not analyze: select it too';
            $this->report(new UncheckedTest($message, $this->getLocation($path)));
        }

        $files = $fixtures + $this->getFiles($directory . 'support') + $this->analyzed + $this->calls;

        foreach (array_keys($files) as $path) {
            // a worker may have seen other contents than this process
            $this->codebase->file_provider->forgetContents($path);
            $contents = $this->codebase->file_provider->getContents($path);
            $has_errors = false;
            $parse_errors = [];
            $stmts = StatementsProvider::parseStatements(
                $contents,
                $this->codebase->analysis_php_version_id,
                $has_errors,
                parse_errors: $parse_errors,
            );
            // a fixture that is not selected may use them too, for which they are not analyzed
            $traits = $this->selection === null ? [] : (new NodeFinder())->findInstanceOf($stmts, Trait_::class);
            $this->checkMarkers($path, $contents, $traits);
            $this->checkCalls($path, $stmts, $parse_errors, $traits);

            if (!isset($this->analyzed[$path]) || $this->codebase->scanner->changedSinceScan($path)) {
                $message = 'Psalm did not analyze all of this file, or it changed since';
                $this->report(new UncheckedTest($message, $this->getLocation($path)));
            }
        }

        ksort($this->result);

        return $this->result;
    }

    /**
     * The fields of the JSON report, and those that only the one of Psalm 7 has
     *
     * @return array<array-key, mixed>
     */
    private static function toReceiptArray(IssueData $issue): array
    {
        $fields = (array) $issue;
        unset($fields['dupe_key']);
        $fields['is_security'] = $issue->taint_trace !== null; // only a TaintedInput has one
        $fields['cwe_ids'] = self::CWE_IDS[$issue->type] ?? [];

        return $fields;
    }

    /**
     * Ends the run. The receipt is written last: a run that doesn't get here leaves none.
     */
    public function finish(int $error_count): never
    {
        $exit_code = !$this->is_complete ? 255 : ($error_count > 0 ? 2 : 0);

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
                'failed_policy' => null, // only issues fail a run of Psalm 6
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
     * The files in the directory, and those the analysis reached behind its links to other directories: it only does if
     * the config includes them. Reports each link that leads to a file it didn't reach, or nowhere.
     *
     * @param bool $is_analyzed false before the analysis: returns the files behind all links, and reports nothing
     * @param array<string, true> $seen gets the real paths of the directory and of those its links lead to
     * @return array<string, string>
     */
    private function getFiles(
        string $directory,
        bool $is_analyzed = true,
        bool $follows_links = true,
        array &$seen = [],
    ): array {
        $extensions = $this->codebase->config->getFileExtensions();
        $files = [];
        $directories = is_dir($directory) ? [$directory] : [];

        while ($directories !== []) {
            // of several links to a directory, the first one is reported
            sort($directories);
            $path = array_shift($directories);
            $real_path = (string) realpath($path);

            if (isset($seen[$real_path])) {
                continue;
            }

            $seen[$real_path] = true;
            $links = [];

            try {
                $found = $this->codebase->file_provider->getFilesInDir(
                    $path,
                    $extensions,
                    static function (string $entry) use (&$links): bool {
                        $is_listed = !is_link($entry) || (file_exists($entry) && !is_dir($entry));

                        if (!$is_listed) {
                            $links[] = $entry;
                        }

                        return $is_listed;
                    },
                );
            } catch (UnexpectedValueException) {
                if ($is_analyzed) {
                    $message = 'Psalm could not read all of this directory: check its permissions';
                    $this->report(new UncheckedTest($message, $this->getLocation($path)));
                }

                continue;
            }

            sort($found);

            foreach ($found as $file) {
                if ($is_analyzed
                    && $path !== $directory
                    && !isset($files[$file])
                    && !isset($this->analyzed[$file])
                ) {
                    $message = 'Psalm did not analyze ' . $this->codebase->config->shortenFileName($file)
                        . ' behind this link. Include it in <projectFiles>';
                    $this->report(new UncheckedTest($message, $this->getLocation($path)));
                    continue 2;
                }

                $files[$file] = $file;
            }

            foreach ($links as $link) {
                if (file_exists($link)) {
                    $directories = $follows_links ? [...$directories, $link] : $directories;
                } elseif ($is_analyzed) {
                    $message = 'The target of this link does not exist';
                    $this->report(new UncheckedTest($message, $this->getLocation($link)));
                }
            }
        }

        return $files;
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

                if (!preg_match($marker, $token->text, $list) || !isset($list[1])) {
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
     * @param array<Trait_> $traits
     */
    private function checkMarkers(string $path, string $contents, array $traits): void
    {
        $markers = self::getMarkers($contents);
        $issues = $this->result[$path] ?? [];
        $matches = self::matchMarkers($markers, $issues);

        foreach ($traits as $trait) {
            foreach ($markers as $i => ['line' => $line, 'comment' => $comment]) {
                if ($line >= $trait->getStartLine() && $line <= $trait->getEndLine()) {
                    $end = $comment->pos + strlen($comment->text) - 1;
                    $this->report(new UncheckedTest(self::IN_TRAIT, $this->getLocation($path, $comment->pos, $end)));
                    unset($markers[$i]);
                }
            }
        }

        foreach ($matches as $j => $i) {
            $issues[$j]->severity = IssueData::SEVERITY_INFO;
            unset($markers[$i]);
        }

        foreach ($markers as $marker) {
            ['type' => $type, 'text' => $text, 'line' => $line, 'comment' => $comment] = $marker;
            $end = $comment->pos + strlen($comment->text) - 1;

            if ($line !== 0 && $this->needsAllFiles($path, $type, $marker['first_line'], $line)) {
                // or each run of one fixture would fail
                if (isset($this->selected[$path]) || !isset($this->support[$path])) {
                    $message = 'Only a run of --test without paths can check this error: ' . $type;
                    $this->report(new UncheckedTest($message, $this->getLocation($path, $comment->pos, $end)));
                }

                continue;
            }

            $message = $line === 0
                ? 'Expected `error: IssueType "text"`, or a list of such items, on or before a line of code'
                : 'Line ' . $line . ' has no (other) error: ' . $type . ($text === null ? '' : ' "' . $text . '"');
            $this->report(new ErrorCommentMismatch($message, $this->getLocation($path, $comment->pos, $end)));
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
                    $location = $param->location;

                    if ($location !== null
                        && $location->file_path === $path
                        && $location->getLineNumber() >= $first_line
                        && $location->getLineNumber() <= $line
                    ) {
                        return true;
                    }
                }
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
     */
    public static function matchMarkers(array $markers, array $issues): array
    {
        $matches = [];
        // a marker with a text comes before one that takes any issue of its type
        uasort(
            $markers,
            /**
             * @param Marker $a
             * @param Marker $b
             */
            static fn(array $a, array $b): int => ($a['text'] === null) <=> ($b['text'] === null),
        );

        foreach ($markers as $i => $_) {
            $tried = [];
            $matches = self::match($i, $markers, $issues, $matches, $tried) ?? $matches;
        }

        return $matches;
    }

    /**
     * @param array<int, Marker> $markers
     * @param list<IssueData> $issues
     * @param array<int, int> $matches the marker that has each issue
     * @param array<int, true> $tried
     * @return ?array<int, int> the matches with one for the marker, if it can have an issue
     */
    private static function match(int $i, array $markers, array $issues, array $matches, array &$tried): ?array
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
                $other_matches = isset($matches[$j])
                    ? self::match($matches[$j], $markers, $issues, $matches, $tried)
                    : $matches;

                if ($other_matches !== null) {
                    $other_matches[$j] = $i;

                    return $other_matches;
                }
            }
        }

        return null;
    }

    /**
     * @param array<Stmt> $stmts
     * @param array<Error> $parse_errors
     * @param array<Trait_> $traits
     */
    private function checkCalls(string $path, array $stmts, array $parse_errors, array $traits): void
    {
        $calls = $this->calls[$path] ?? [];
        // the calls in the source too: the analysis doesn't see those in dead code
        $ends = [];

        foreach ($parse_errors as $error) {
            // the config or a plugin may hide the ParseError, and the parser drops what it can't read
            if (!$this->isReported($error, $path)) {
                $message = 'Psalm could not parse all of this file: ' . $error->getMessage();
                $this->report(new UncheckedTest($message, $this->getLocation($path)));
                break;
            }
        }

        foreach ((new NodeFinder())->findInstanceOf($stmts, FuncCall::class) as $call) {
            /** @var ?Name $name an unqualified name in a namespace is only resolved if it is imported */
            $name = $call->name->getAttribute('resolvedName') ?? $call->name->getAttribute('namespacedName');
            if (strtolower((string) $name) === Witness::FUNCTION_ID) {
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

            if ($message === null || $seen === []) {
                foreach ($traits as $trait) {
                    if ($from >= $trait->getStartFilePos() && $from <= $trait->getEndFilePos()) {
                        $message = self::IN_TRAIT;
                        $seen = [];
                    }
                }
            }

            if ($message !== null) {
                $location = $this->getLocation($path, $from, $ends[$from] ?? $from);
                $this->report($seen === []
                    ? new UncheckedTest($message, $location)
                    : new AssertTypeMismatch($message, $location));
            }
        }
    }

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

    private function getLocation(string $path, int $from = 0, int $to = 0): Raw
    {
        if (!is_file($path)) {
            // the location reads its file, and a link to a directory or to nothing has no contents
            $this->codebase->file_provider->addTemporaryFileChanges($path, '');
        }

        $contents = $this->codebase->file_provider->getContents($path);

        return new Raw($contents, $path, $this->codebase->config->shortenFileName($path), $from, $to);
    }

    private function report(AssertTypeMismatch|ErrorCommentMismatch|UncheckedTest $issue): void
    {
        $this->result[$issue->getFilePath()][] = $issue->toIssueData(IssueData::SEVERITY_ERROR);
        $this->is_complete = $this->is_complete && !$issue instanceof UncheckedTest;
    }
}
