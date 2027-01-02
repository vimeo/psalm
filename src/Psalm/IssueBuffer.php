<?php

declare(strict_types=1);

namespace Psalm;

use Closure;
use Psalm\CodeLocation\Raw;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\BaselineMatcher;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Deadline;
use Psalm\Internal\ExecutionEnvironment\BuildInfoCollector;
use Psalm\Internal\ExecutionEnvironment\GitInfoCollector;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\FileManipulation\UnusedSuppressionRemover;
use Psalm\Internal\Perf;
use Psalm\Internal\Perf\DumpWriter;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Testing\Witness;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\ConfigIssue;
use Psalm\Issue\MixedIssue;
use Psalm\Issue\TaintedInput;
use Psalm\Issue\UnusedBaselineEntry;
use Psalm\Issue\UnusedIssueHandlerSuppression;
use Psalm\Issue\UnusedPsalmSuppress;
use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeAddIssueEvent;
use Psalm\Report\ByIssueLevelAndTypeReport;
use Psalm\Report\CheckstyleReport;
use Psalm\Report\CodeClimateReport;
use Psalm\Report\CompactReport;
use Psalm\Report\ConsoleReport;
use Psalm\Report\CountReport;
use Psalm\Report\EmacsReport;
use Psalm\Report\GithubActionsReport;
use Psalm\Report\JsonReport;
use Psalm\Report\JsonSummaryReport;
use Psalm\Report\JunitReport;
use Psalm\Report\PhpStormReport;
use Psalm\Report\PylintReport;
use Psalm\Report\ReportOptions;
use Psalm\Report\SarifReport;
use Psalm\Report\SonarqubeReport;
use Psalm\Report\TableReport;
use Psalm\Report\TextReport;
use Psalm\Report\XmlReport;
use RuntimeException;
use UnexpectedValueException;
use WeakMap;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_search;
use function array_slice;
use function array_splice;
use function array_sum;
use function array_values;
use function count;
use function debug_print_backtrace;
use function dirname;
use function explode;
use function fclose;
use function fopen;
use function fwrite;
use function hash;
use function implode;
use function in_array;
use function intdiv;
use function is_dir;
use function is_int;
use function is_string;
use function ksort;
use function max;
use function memory_get_peak_usage;
use function microtime;
use function mkdir;
use function number_format;
use function ob_get_clean;
use function ob_start;
use function round;
use function sprintf;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function strlen;
use function usort;

use const ARRAY_FILTER_USE_KEY;
use const DEBUG_BACKTRACE_IGNORE_ARGS;
use const PHP_EOL;
use const PSALM_VERSION;
use const STDERR;
use const STDOUT;

/**
 * @api
 * @psalm-import-type Edits from FileManipulationBuffer
 */
final class IssueBuffer
{
    private const SUCCESS_MESSAGE = 'No errors found!';

    /**
     * The exit status of a run stopped at its deadline (--timeout), as GNU timeout(1) and PHPUnit use
     */
    private const TIMEOUT_EXIT_CODE = 124;

    /**
     * @var array<string, list<IssueData>>
     */
    private static array $issues_data = [];

    /**
     * The fixable issues addFixableIssue() counted, which getFixableIssues() adds to those of the issues
     *
     * @var array<string, int>
     */
    private static array $added_fixable_issue_counts = [];

    private static int $error_count = 0;

    /**
     * The file whose analysis found each issue, '' outside the analysis of a file
     *
     * @var array<string, string>
     */
    private static array $emitted = [];

    /** The file whose analysis adds the issues, which may be in others: those of a trait it uses, for instance */
    private static ?string $analyzed_file = null;

    private static int $recording_level = 0;

    /** @var array<int, array<int, CodeIssue>> */
    private static array $recorded_issues = [];

    /** @var array<int, bool> whether each recording level is the one of a trial analysis */
    private static array $trial_recording_levels = [];

    /** How many of the recording levels were started by startUnrepeatedRecording() */
    private static int $unrepeated_recording_count = 0;

    /**
     * The recorded issues that are fixable: bubbleUp() adds them as such
     *
     * @var ?WeakMap<CodeIssue, true>
     */
    private static ?WeakMap $recorded_fixable_issues = null;

    /**
     * The headline of each issue whose message explains a type mismatch, and its outline: kept out of CodeIssue, whose
     * subclasses are the plugins'
     *
     * @var ?WeakMap<CodeIssue, array{string, ?string}>
     */
    private static ?WeakMap $headlines = null;

    /**
     * The issues raised while collecting them, before the config or a suppression filters them, keyed by
     * getIssueLocationKey()
     *
     * @var list<array<string, true>>
     */
    private static array $raised_issue_keys = [];

    /**
     * @var array<string, array<int, int>>
     */
    private static array $unused_suppressions = [];

    /**
     * @var array<string, array<int, bool>>
     */
    private static array $used_suppressions = [];

    /**
     * The suppressions in vain Psalter removes, by file
     *
     * @var array<string, array<int, int>>
     */
    private static array $suppressions_to_remove = [];

    /** @var array<array-key,mixed> */
    private static array $server = [];

    /** The group of the issues being added, see setIssueGroup() */
    private static ?string $issue_group = null;

    /**
     * Gives what is said after the message of the issues being added, see setIssueNote()
     *
     * @var ?Closure(): string
     */
    private static ?Closure $issue_note = null;

    /**
     * The issue reported for each group, by issue type, group and message
     *
     * @var array<string, IssueData>
     */
    private static array $grouped_issues = [];

    /**
     * By file, the issues of a group that one at an earlier location is reported for. They go to the cache and
     * the worker merge, where an analysis that no longer adds that one (its file changed) reports one of them.
     *
     * @var array<string, list<IssueData>>
     */
    private static array $held_back_issues = [];

    /** How many issues accepts() was given, suppressed ones included */
    private static int $accepted_issue_count = 0;

    /**
     * While they are recorded, the files of the issues accepts() was given, suppressed ones included
     *
     * @var array<string, true>|null
     */
    private static ?array $accepted_issue_files = null;

    /** @var array<string, int<1, max>> */
    private static array $baselined_issue_counts = [];

    /**
     * This will add an issue to be emitted if it's not suppressed and return if it has been added
     *
     * @param string[]  $suppressed_issues
     */
    public static function accepts(CodeIssue $e, array $suppressed_issues = [], bool $is_fixable = false): bool
    {
        ++self::$accepted_issue_count;
        $e->group_key ??= self::$issue_group;
        if ($e->note === null && self::$issue_note !== null) {
            $e->note = (self::$issue_note)();
        }

        if (self::$accepted_issue_files !== null) {
            self::$accepted_issue_files[$e->getFilePath()] = true;
        }

        $raised_issue_keys = array_pop(self::$raised_issue_keys);

        if ($raised_issue_keys !== null) {
            $raised_issue_keys[self::getIssueLocationKey($e::getIssueType(), $e)] = true;
            self::$raised_issue_keys[] = $raised_issue_keys;
        }

        // only an issue psalter has a fix for can be fixable, whatever the caller says
        $is_fixable = $is_fixable && ProjectAnalyzer::canFixIssue($e);

        $config = Config::getInstance();

        if ($config->eventDispatcher->hasBeforeAddIssueHandlers()
            && $config->eventDispatcher->dispatchBeforeAddIssue(
                new BeforeAddIssueEvent($e, $is_fixable, ProjectAnalyzer::getInstance()->getCodebase()),
            ) === false
        ) {
            return false;
        }

        if ($is_fixable && self::$recording_level > 0) {
            self::$recorded_fixable_issues ??= new WeakMap();
            self::$recorded_fixable_issues[$e] = true;
        }

        $reporting_level = self::getUnsuppressedLevel($e, $suppressed_issues);

        return $reporting_level !== null && self::addAtLevel($e, $reporting_level, $is_fixable);
    }

    /**
     * Like accepts(), but also true for an issue recorded (in a loop) to be added once the recording ends: for a
     * caller whose analysis goes on differently once the issue is reported, which must not depend on the recording
     *
     * @param string[] $suppressed_issues
     */
    public static function acceptsOrRecords(CodeIssue $e, array $suppressed_issues = []): bool
    {
        $recorded_count = self::$recording_level > 0 ? count(self::$recorded_issues[self::$recording_level]) : null;

        // a plugin may report other issues while this one is checked (BeforeAddIssueEvent)
        return self::accepts($e, $suppressed_issues)
            || ($recorded_count !== null
                && in_array($e, array_slice(self::$recorded_issues[self::$recording_level], $recorded_count), true)
                && ProjectAnalyzer::getInstance()->show_issues
                && Config::getInstance()->getReportingLevelForIssue($e) === Config::REPORT_ERROR);
    }

    /**
     * Adds an issue of a stub file, unless the config or a plugin suppresses it: the files whose issues the config
     * reports don't include the stubs, which aren't analyzed (see Config::visitStubFiles())
     */
    public static function maybeAddStubIssue(CodeIssue $e): void
    {
        $event = new BeforeAddIssueEvent($e, false, ProjectAnalyzer::getInstance()->getCodebase());
        if (Config::getInstance()->eventDispatcher->dispatchBeforeAddIssue($event) === false) {
            return;
        }

        self::add($e);
    }

    /**
     * This will add an issue to be emitted if it's not suppressed
     *
     * @param string[]  $suppressed_issues
     */
    public static function maybeAdd(CodeIssue $e, array $suppressed_issues = [], bool $is_fixable = false): void
    {
        self::accepts($e, $suppressed_issues, $is_fixable);
    }

    /**
     * Tracks the `@psalm-suppress` tags of one docblock, by offset, until an issue uses them. A docblock that also
     * suppresses UnusedPsalmSuppress is left out, unless that is all it suppresses.
     *
     * @internal
     * @param array<int, string> $suppressed_issues
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function addUnusedDocblockSuppressions(
        Codebase $codebase,
        string $file_path,
        array $suppressed_issues,
    ): void {
        if (!$codebase->track_unused_suppressions
            || $suppressed_issues === []
            || (count($suppressed_issues) > 1
                && $codebase->config->suppressesIssueType($suppressed_issues, 'UnusedPsalmSuppress'))
        ) {
            return;
        }

        $tracks_taints = $codebase->config->trackTaintsInPath($file_path);

        foreach ($suppressed_issues as $offset => $issue_type) {
            // no suppression of an unsuppressible issue is used, also not in a file the taint analysis ignores
            $taint_analysis = $codebase->taint_flow_graph !== null
                && ($tracks_taints || !$codebase->config->isSuppressible($issue_type));
            self::addUnusedSuppression($file_path, $offset, $issue_type, $taint_analysis);
        }
    }

    /**
     * This is part of the findUnusedPsalmSuppress feature
     *
     * @psalm-external-mutation-free
     */
    public static function addUnusedSuppression(
        string $file_path,
        int $offset,
        string $issue_type,
        bool $taint_analysis,
    ): void {
        // Taint issues are only computed when running taint analysis, so outside
        // of it their suppressions can never be observed as used - don't report them.
        if (!$taint_analysis && str_starts_with($issue_type, 'Tainted')) {
            return;
        }

        // Suppressing TaintedInput stops taint tracking in the code it covers, so no issue is raised there for it to
        // be observed as used. Unless it can't stop it, because some taint issue is unsuppressible.
        if ($issue_type === 'TaintedInput' && Config::getInstance()->isSuppressible($issue_type)) {
            return;
        }

        if (isset(self::$used_suppressions[$file_path][$offset])) {
            return;
        }

        if (!isset(self::$unused_suppressions[$file_path])) {
            self::$unused_suppressions[$file_path] = [];
        }

        self::$unused_suppressions[$file_path][$offset] = $offset + strlen($issue_type) - 1;
    }

    /**
     * This will return false if an issue is ready to be added for emission. Reasons for not returning false include:
     * - The issue is suppressed in config
     * - We're in a recording state
     * - The issue is included in the list of issues to be suppressed in param
     *
     * @param string[] $suppressed_issues
     */
    public static function isSuppressed(CodeIssue $e, array $suppressed_issues = []): bool
    {
        return self::getUnsuppressedLevel($e, $suppressed_issues) === null;
    }

    /**
     * @param string[] $suppressed_issues
     * @return ?string the level to report the issue at, null for the reasons isSuppressed() gives
     */
    private static function getUnsuppressedLevel(CodeIssue $e, array $suppressed_issues): ?string
    {
        $config = Config::getInstance();

        $issue_type = self::getClassName($e);
        $file_path = $e->getFilePath();

        if (!$e instanceof ConfigIssue && !$config->reportIssueInFile($issue_type, $file_path)) {
            return null;
        }

        if (self::isCoveredBySuppression($e, $issue_type, $file_path, $suppressed_issues)) {
            return null;
        }

        $reporting_level = $config->getReportingLevelForIssue($e);

        if ($reporting_level === Config::REPORT_SUPPRESS || $e->code_location->getLineNumber() === -1) {
            return null;
        }

        if (self::$recording_level > 0) {
            self::$recorded_issues[self::$recording_level][] = $e;

            return null;
        }

        return $reporting_level;
    }

    /**
     * Whether one of $suppressed_issues suppresses the issue, whatever the file or the level the config reports it
     * for: the filter for the issues that are stored to be reported later, once the file is analysed.
     *
     * @internal
     * @param string[] $suppressed_issues
     */
    public static function isSuppressedInList(CodeIssue $e, array $suppressed_issues): bool
    {
        return self::isCoveredBySuppression($e, self::getClassName($e), $e->getFilePath(), $suppressed_issues);
    }

    /**
     * The name that suppresses the issue: a plugin's issue may report another one, see CodeIssue::getIssueType()
     *
     * @psalm-pure
     */
    private static function getClassName(CodeIssue $e): string
    {
        $fqcn_parts = explode('\\', $e::class);

        return array_pop($fqcn_parts);
    }

    /**
     * @param string[] $suppressed_issues
     */
    private static function isCoveredBySuppression(
        CodeIssue $e,
        string $issue_type,
        string $file_path,
        array $suppressed_issues,
    ): bool {
        if ($suppressed_issues === []) {
            return false;
        }

        $config = Config::getInstance();

        if (!$config->isSuppressible($e)) {
            // only the suppressions Psalm adds around the code it analyses itself apply (see Config::isSuppressible())
            $suppressed_issues = array_filter($suppressed_issues, is_string(...), ARRAY_FILTER_USE_KEY);
        }

        if (self::useSuppression($issue_type, $file_path, $suppressed_issues)) {
            return true;
        }

        $parent_issue_type = Config::getParentIssueType($issue_type);

        return ($parent_issue_type !== null
                && self::useSuppression($parent_issue_type, $file_path, $suppressed_issues))
            || (!$config->disable_suppress_all && self::useSuppression('all', $file_path, $suppressed_issues));
    }

    /**
     * Whether $suppressed_issues has $name, which is then marked as used
     *
     * @param string[] $suppressed_issues
     * @psalm-capabilities read-globals|write-globals
     */
    private static function useSuppression(string $name, string $file_path, array $suppressed_issues): bool
    {
        $position = array_search($name, $suppressed_issues, true);

        if ($position === false) {
            return false;
        }

        if (is_int($position)) {
            self::$used_suppressions[$file_path][$position] = true;
        }

        return true;
    }

    /**
     * Add an issue to be emitted. This method should normally not be used! Use IssueBuffer::maybeAdd instead.
     *
     * @psalm-internal Psalm\IssueBuffer
     * @psalm-internal Psalm\Type\Reconciler::getValueForKey
     * @throws  CodeException
     */
    public static function add(CodeIssue $e, bool $is_fixable = false): bool
    {
        // no setting is about a witness, which addIssueData() keeps out of the reported issues
        $level = $e instanceof Witness ? Config::REPORT_INFO : Config::getInstance()->getReportingLevelForIssue($e);

        return self::addAtLevel($e, $level, $is_fixable);
    }

    /**
     * @throws  CodeException
     */
    private static function addAtLevel(CodeIssue $e, string $reporting_level, bool $is_fixable): bool
    {
        if ($reporting_level === Config::REPORT_SUPPRESS || !ProjectAnalyzer::getInstance()->show_issues) {
            return false;
        }

        $config = Config::getInstance();
        $issue_type = self::getClassName($e);

        if ($config->debug_emitted_issues) {
            ob_start();
            debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            $trace = ob_get_clean();
            fwrite(STDERR, "\nEmitting {$e->getShortLocation()} $issue_type {$e->message}\n$trace\n");
        }

        $is_error = $reporting_level !== Config::REPORT_INFO;

        if ($is_error && $config->throw_exception) {
            FileAnalyzer::clearCache();

            $message = $e instanceof TaintedInput
                ? $e->getJourneyMessage()
                : ($e instanceof MixedIssue
                    ? $e->getMixedOriginMessage()
                    : $e->message);

            throw new CodeException(
                $issue_type
                    . ' - ' . $e->getShortLocationWithPrevious()
                    . ':' . $e->code_location->getColumn()
                    . ' - ' . $message
                    . ($e->note === null ? '' : ' (' . $e->note . ')'),
            );
        }

        $emitted_key = self::getEmittedKey(
            $issue_type,
            $e->code_location->file_name,
            $e->code_location->getLineNumber(),
            $e->code_location->getColumn(),
            $e->dupe_key ?? $e->message,
        );
        $severity = $is_error ? IssueData::SEVERITY_ERROR : IssueData::SEVERITY_INFO;

        if (str_starts_with($issue_type, 'Tainted') || !self::alreadyEmitted($emitted_key)) {
            if (self::addIssueData($e->getFilePath(), self::toIssueData($e, $severity, $is_fixable)) && $is_error) {
                ++self::$error_count;
            }
        } elseif (self::isOfEarlierFile($emitted_key, self::$analyzed_file)) {
            self::replaceIssueData($e->getFilePath(), self::toIssueData($e, $severity, $is_fixable));
        }

        return $is_error;
    }

    /**
     * What tells an issue from the others, for alreadyEmitted()
     *
     * @psalm-pure
     */
    private static function getEmittedKey(
        string $issue_type,
        string $file_name,
        int $line,
        int $column,
        string $message,
    ): string {
        return $issue_type . '-' . $file_name . ':' . $line . ':' . $column . ' ' . $message;
    }

    /**
     * The analyses of several files may find an issue, as one of a trait they use, with other messages or traces: the
     * one of the first file is reported, whichever order they are analysed in.
     *
     * @psalm-capabilities read-globals|write-globals
     */
    private static function isOfEarlierFile(string $emitted_key, ?string $analyzed_file): bool
    {
        $sham = hash('xxh3', $emitted_key);
        $reported_file = self::$emitted[$sham] ?? '';

        if ($analyzed_file === null || $reported_file === '' || strcmp($analyzed_file, $reported_file) >= 0) {
            return false;
        }

        self::$emitted[$sham] = $analyzed_file;

        return true;
    }

    /**
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    private static function replaceIssueData(string $file_path, IssueData $issue): void
    {
        // one of a group is reported at its earliest location
        if ($issue->group_key !== null) {
            return;
        }

        foreach (self::$issues_data[$file_path] ?? [] as $position => $reported) {
            if ($reported->line_from === $issue->line_from
                && $reported->column_from === $issue->column_from
                && $reported->type === $issue->type
                && ($reported->dupe_key ?? $reported->message) === ($issue->dupe_key ?? $issue->message)
            ) {
                self::$issues_data[$file_path][$position] = $issue;

                return;
            }
        }
    }

    /**
     * @internal
     * @param ?string $file_path null once no file is analysed any more
     * @psalm-capabilities write-globals
     */
    public static function setAnalyzedFile(?string $file_path): void
    {
        self::$analyzed_file = $file_path;
    }

    /**
     * Sets the message of the issue without the lines that follow it to explain a type mismatch, and that headline
     * with the entries of the value's array shape left out, when those lines name each one that fails
     *
     * @internal
     */
    public static function setHeadline(CodeIssue $issue, string $headline, ?string $headline_outline): void
    {
        self::$headlines ??= new WeakMap();
        self::$headlines[$issue] = [$headline, $headline_outline];
    }

    /**
     * @param IssueData::SEVERITY_* $severity
     */
    private static function toIssueData(CodeIssue $e, string $severity, bool $is_fixable): IssueData
    {
        $issue_data = $e->toIssueData($severity);
        $issue_data->is_fixable = $is_fixable;
        $issue_data->analyzed_file = self::$analyzed_file;
        [$issue_data->headline, $issue_data->headline_outline] = self::$headlines[$e] ?? [null, null];

        return $issue_data;
    }

    /**
     * @return bool whether the issue adds to the issues: not one held back for its group, or one that replaces the
     *              issue reported for its group
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    private static function addIssueData(string $file_path, IssueData $issue): bool
    {
        if ($issue->group_key === null) {
            self::$issues_data[$file_path][] = $issue;

            return true;
        }

        if ($issue->group_key === Witness::class) {
            self::$held_back_issues[$file_path][] = $issue;

            return false;
        }

        $group = $issue->type . ' ' . $issue->group_key . ' ' . $issue->message;
        $reported = self::$grouped_issues[$group] ?? null;

        if ($reported !== null
            && [$issue->file_path, $issue->line_from, $issue->column_from]
                >= [$reported->file_path, $reported->line_from, $reported->column_from]
        ) {
            self::$held_back_issues[$file_path][] = $issue;

            return false;
        }

        self::$grouped_issues[$group] = $issue;
        self::$issues_data[$file_path][] = $issue;

        if ($reported === null) {
            return true;
        }

        $position = array_search($reported, self::$issues_data[$reported->file_path], true);

        if ($position !== false) {
            array_splice(self::$issues_data[$reported->file_path], $position, 1);

            if (self::$issues_data[$reported->file_path] === []) {
                unset(self::$issues_data[$reported->file_path]);
            }
        }

        self::$held_back_issues[$reported->file_path][] = $reported;

        return false;
    }

    /**
     * Puts the issues added until the next call in a group that is reported once, at its issue with the earliest
     * location (by file path, line and column), whichever order the files are analysed in
     *
     * @internal
     * @return ?string the group before, to restore
     * @psalm-capabilities read-globals|write-globals
     */
    public static function setIssueGroup(?string $group_key): ?string
    {
        $previous_group_key = self::$issue_group;
        self::$issue_group = $group_key;

        return $previous_group_key;
    }

    /**
     * Has the issues added until the next call say where what they are about comes from, such as the type a library
     * declares, after their message. The note is only made for an issue that is added.
     *
     * @internal
     * @param ?Closure(): string $note
     * @return ?Closure(): string the note before, to restore
     * @psalm-capabilities read-globals|write-globals
     */
    public static function setIssueNote(?Closure $note): ?Closure
    {
        $previous_note = self::$issue_note;
        self::$issue_note = $note;

        return $previous_note;
    }

    /**
     * @internal
     * @psalm-capabilities read-globals
     */
    public static function getAcceptedIssueCount(): int
    {
        return self::$accepted_issue_count;
    }

    /**
     * Starts recording the files of the issues accepts() is given, suppressed ones included
     *
     * @internal
     * @psalm-capabilities write-globals
     */
    public static function recordAcceptedIssueFiles(): void
    {
        self::$accepted_issue_files = [];
    }

    /**
     * @internal
     * @return array<string, true>|null null when they aren't recorded
     * @psalm-capabilities read-globals
     */
    public static function getAcceptedIssueFiles(): ?array
    {
        return self::$accepted_issue_files;
    }

    /**
     * Adds the files a worker recorded
     *
     * @internal
     * @param array<string, true> $file_paths
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addAcceptedIssueFiles(array $file_paths): void
    {
        if (self::$accepted_issue_files !== null) {
            self::$accepted_issue_files += $file_paths;
        }
    }

    /**
     * Stops recording the files of the issues accepts() is given, and returns them
     *
     * @internal
     * @return array<string, true>
     * @psalm-capabilities read-globals|write-globals
     */
    public static function stopRecordingAcceptedIssueFiles(): array
    {
        $file_paths = self::$accepted_issue_files ?? [];
        self::$accepted_issue_files = null;

        return $file_paths;
    }

    /**
     * @psalm-external-mutation-free
     */
    private static function removeRecordedIssue(
        string $file_path,
        string $issue_type,
        int $file_offset,
        bool $enclosing_levels,
    ): void {
        // a loop around the one being analysed may have recorded the issue, as in the header of a nested foreach
        $lowest_level = $enclosing_levels ? 1 : self::$recording_level;

        for ($level = self::$recording_level; $level >= $lowest_level; --$level) {
            $filtered_issues = [];

            foreach (self::$recorded_issues[$level] as $issue) {
                // an included file is analysed while the loops of its includer record
                if ($issue::getIssueType() !== $issue_type
                    || $issue->getFilePath() !== $file_path
                    || $issue->code_location->getSelectionBounds()[0] !== $file_offset
                ) {
                    $filtered_issues[] = $issue;
                }
            }

            self::$recorded_issues[$level] = $filtered_issues;

            /** @psalm-suppress ImpureStaticProperty the trial levels are only read */
            if (self::$trial_recording_levels[$level] ?? false) {
                break;
            }
        }
    }

    /**
     * This will try to remove an issue that has been added for emission
     *
     * @param bool $enclosing_levels whether to also remove the issue from what the enclosing recording levels hold,
     *                               up to the one of a trial analysis
     * @psalm-capabilities read-props|write-refs|read-globals|write-globals
     */
    public static function remove(
        string $file_path,
        string $issue_type,
        int $file_offset,
        bool $enclosing_levels = true,
    ): void {
        if (self::$recording_level > 0) {
            self::removeRecordedIssue($file_path, $issue_type, $file_offset, $enclosing_levels);
        }

        if (!isset(self::$issues_data[$file_path])) {
            return;
        }

        $filtered_issues = [];

        foreach (self::$issues_data[$file_path] as $issue) {
            // the analysis of another file, whose class uses the same trait, found its own
            if ($issue->type !== $issue_type
                || $issue->from !== $file_offset
                || $issue->analyzed_file !== self::$analyzed_file
            ) {
                $filtered_issues[] = $issue;

                continue;
            }

            // the next analysis of the same code, for another class, may add it again
            unset(self::$emitted[hash('xxh3', self::getEmittedKey(
                $issue->type,
                $issue->file_name,
                $issue->line_from,
                $issue->column_from,
                $issue->dupe_key ?? $issue->message,
            ))]);
        }

        if ($filtered_issues === []) {
            unset(self::$issues_data[$file_path]);
        } else {
            self::$issues_data[$file_path] = $filtered_issues;
        }
    }

    /**
     * Counts a fixable issue that is not added with $is_fixable
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addFixableIssue(string $issue_type): void
    {
        self::addFixableIssues([$issue_type => 1]);
    }

    /**
     * @return array<string, list<IssueData>>
     * @psalm-external-mutation-free
     */
    public static function getIssuesData(): array
    {
        return self::$issues_data;
    }

    /**
     * @return list<IssueData>
     * @psalm-external-mutation-free
     */
    public static function getIssuesDataForFile(string $file_path): array
    {
        return self::$issues_data[$file_path] ?? [];
    }

    /**
     * The issues, and those held back for their group: for the cache and the worker merge
     *
     * @internal
     * @return array<string, list<IssueData>>
     * @psalm-capabilities read-props|read-globals
     */
    public static function getAllIssuesData(): array
    {
        $issues_data = self::$issues_data;

        foreach (self::$held_back_issues as $file_path => $file_issues) {
            $issues_data[$file_path] = [...$issues_data[$file_path] ?? [], ...$file_issues];
        }

        return $issues_data;
    }

    /**
     * How many issues the baseline covered in the last finish(), by issue type, sorted by type
     *
     * @internal
     * @return array<string, int<1, max>>
     * @psalm-capabilities read-globals
     */
    public static function getBaselinedIssueCounts(): array
    {
        return self::$baselined_issue_counts;
    }

    /**
     * @return array<string, int> how many issues Psalter can fix, info issues included, by issue type and sorted by it
     * @psalm-capabilities read-props|read-globals
     */
    public static function getFixableIssues(): array
    {
        $counts = self::countFixableIssues(self::$issues_data, true);

        foreach (self::$added_fixable_issue_counts as $issue_type => $count) {
            $counts[$issue_type] = ($counts[$issue_type] ?? 0) + $count;
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @param array<string, array<int, IssueData>> $issues_data
     * @return array<string, int>
     * @psalm-mutation-free
     */
    private static function countFixableIssues(array $issues_data, bool $with_info): array
    {
        $counts = [];

        foreach ($issues_data as $file_issues) {
            foreach ($file_issues as $issue_data) {
                if ($issue_data->is_fixable
                    && ($with_info || $issue_data->severity !== IssueData::SEVERITY_INFO)
                ) {
                    $counts[$issue_data->type] = ($counts[$issue_data->type] ?? 0) + 1;
                }
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @param array<string, int> $fixable_issue_counts
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addFixableIssues(array $fixable_issue_counts): void
    {
        foreach ($fixable_issue_counts as $issue_type => $count) {
            self::$added_fixable_issue_counts[$issue_type]
                = (self::$added_fixable_issue_counts[$issue_type] ?? 0) + $count;
        }
    }

    /**
     * @internal
     * @return array<string, int> what addFixableIssue() counted, for the worker merge
     * @psalm-capabilities read-globals
     */
    public static function getAddedFixableIssues(): array
    {
        return self::$added_fixable_issue_counts;
    }

    /**
     * @return array<string, array<int, int>>
     * @psalm-external-mutation-free
     */
    public static function getUnusedSuppressions(): array
    {
        return self::$unused_suppressions;
    }

    /**
     * @return array<string, array<int, bool>>
     * @psalm-external-mutation-free
     */
    public static function getUsedSuppressions(): array
    {
        return self::$used_suppressions;
    }

    /**
     * @return array<int, int> the offset of each issue name Psalter removes from the file => that of its last character
     * @psalm-capabilities read-globals
     */
    public static function getSuppressionsToRemove(string $file_path): array
    {
        return self::$suppressions_to_remove[$file_path] ?? [];
    }

    /**
     * @param array<string, array<int, int>> $unused_suppressions
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addUnusedSuppressions(array $unused_suppressions): void
    {
        foreach ($unused_suppressions as $file => $offsets) {
            if (!isset(self::$unused_suppressions[$file])) {
                self::$unused_suppressions[$file] = $offsets;
            } else {
                self::$unused_suppressions[$file] += $offsets;
            }
        }
    }

    /**
     * Forgets the suppressions used since getUsedSuppressions() returned these
     *
     * @internal
     * @param array<string, array<int, bool>> $used_suppressions
     * @psalm-capabilities write-globals
     */
    public static function restoreUsedSuppressions(array $used_suppressions): void
    {
        self::$used_suppressions = $used_suppressions;
    }

    /**
     * @param array<string, array<int, bool>> $used_suppressions
     * @psalm-external-mutation-free
     */
    public static function addUsedSuppressions(array $used_suppressions): void
    {
        foreach ($used_suppressions as $file => $offsets) {
            if (!isset(self::$used_suppressions[$file])) {
                self::$used_suppressions[$file] = $offsets;
            } else {
                self::$used_suppressions[$file] += $offsets;
            }
        }
    }

    public static function processUnusedSuppressions(FileProvider $file_provider): void
    {
        $config = Config::getInstance();

        foreach (self::$unused_suppressions as $file_path => $offsets) {
            $offsets = array_diff_key($offsets, self::$used_suppressions[$file_path] ?? []);

            if ($offsets === [] || !$config->isInProjectDirs($file_path)) {
                continue;
            }

            $file_contents = $file_provider->getContents($file_path);

            $codebase = ProjectAnalyzer::getInstance()->getCodebase();

            if ($codebase->shouldFixIssueType('UnusedPsalmSuppress', $file_path, [])) {
                self::$suppressions_to_remove[$file_path] = $offsets;

                FileManipulationBuffer::add(
                    $file_path,
                    UnusedSuppressionRemover::getManipulations($file_contents, $offsets),
                );

                continue;
            }

            foreach ($offsets as $start => $end) {
                self::add(
                    new UnusedPsalmSuppress(
                        'This suppression is never used',
                        new Raw(
                            $file_contents,
                            $file_path,
                            $config->shortenFileName($file_path),
                            $start,
                            $end,
                        ),
                    ),
                );
            }
        }
    }

    /**
     * The baseline entries that more issues were expected for than were found
     *
     * @param array<string,array<string,array{o:int, s:array<int, string>}>> $issue_baseline what is left of the
     *                                                                                      baseline after the issues
     *                                                                                      consumed it
     * @return array<string, list<IssueData>> the issues under the file names of the baseline
     * @psalm-pure
     */
    public static function getUnusedBaselineEntries(array $issue_baseline): array
    {
        $issues = [];

        foreach ($issue_baseline as $file_path => $baseline_issues) {
            foreach ($baseline_issues as $issue_name => $issue) {
                if ($issue['o'] !== 0) {
                    $issues[$file_path][] = self::getIssueDataWithoutLocation(
                        UnusedBaselineEntry::getIssueType(),
                        UnusedBaselineEntry::SHORTCODE,
                        UnusedBaselineEntry::ERROR_LEVEL,
                        sprintf(
                            'Baseline for issue "%s" has %d extra %s.',
                            $issue_name,
                            $issue['o'],
                            $issue['o'] === 1 ? 'entry' : 'entries',
                        ),
                        $file_path,
                    );
                }
            }
        }

        return $issues;
    }

    /**
     * The `issueHandlers` suppressions of psalm.xml that no issue of a full run used
     *
     * @return list<IssueData>
     * @psalm-mutation-free
     */
    public static function getUnusedIssueHandlerSuppressions(Config $config): array
    {
        $issues = [];

        foreach ($config->getIssueHandlers() as $type => $handler) {
            foreach ($handler->getFilters() as $filter) {
                if ($filter->suppressions > 0 || $filter->getErrorLevel() !== Config::REPORT_SUPPRESS) {
                    continue;
                }

                $selectors = $filter->getSelectors();

                if ($selectors !== []) {
                    $selected = str_replace($config->base_dir, '', implode(', ', $selectors));
                } elseif ($filter->hasMissingPaths()) {
                    $selected = 'paths that do not exist';
                } else {
                    $selected = 'an errorLevel without paths or references';
                }

                $issues[] = self::getIssueDataWithoutLocation(
                    UnusedIssueHandlerSuppression::getIssueType(),
                    UnusedIssueHandlerSuppression::SHORTCODE,
                    UnusedIssueHandlerSuppression::ERROR_LEVEL,
                    sprintf('Suppressed issue type "%s" for %s was not thrown.', $type, $selected),
                    $config->source_filename ?? '',
                );
            }
        }

        return $issues;
    }

    /**
     * @param int<0, max> $shortcode
     * @psalm-pure
     */
    private static function getIssueDataWithoutLocation(
        string $issue_type,
        int $shortcode,
        int $error_level,
        string $message,
        string $file_name,
    ): IssueData {
        return new IssueData(
            IssueData::SEVERITY_ERROR,
            0,
            0,
            $issue_type,
            $message,
            $file_name,
            '',
            '',
            '',
            0,
            0,
            0,
            0,
            0,
            0,
            $shortcode,
            $error_level,
        );
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function getErrorCount(): int
    {
        return self::$error_count;
    }

    /**
     * @param array<string, list<IssueData>> $issues_data
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public static function addIssues(array $issues_data): void
    {
        foreach ($issues_data as $file_path => $file_issues) {
            foreach ($file_issues as $issue) {
                $emitted_key = self::getEmittedKey(
                    $issue->type,
                    $issue->file_name,
                    $issue->line_from,
                    $issue->column_from,
                    $issue->dupe_key ?? $issue->message,
                );

                if (!self::isEmitted($emitted_key, $issue->analyzed_file)) {
                    self::addIssueData($file_path, $issue);
                } elseif (self::isOfEarlierFile($emitted_key, $issue->analyzed_file)) {
                    self::replaceIssueData($file_path, $issue);
                }
            }
        }
    }

    /**
     * Marks an issue that was already added as fixable, for a fix that is only known after the analysis, such as a
     * parameter type inferred from the calls of its method. It is done before the issues are cached.
     *
     * @internal
     */
    public static function markIssueFixable(string $issue_type, ?CodeLocation $location): void
    {
        if ($location === null) {
            return;
        }

        [$from, $to] = $location->getSelectionBounds();

        foreach (self::$issues_data[$location->file_path] ?? [] as $issue_data) {
            if ($issue_data->type === $issue_type && $issue_data->from === $from && $issue_data->to === $to) {
                $issue_data->is_fixable = true;
            }
        }
    }

    /**
     * @param  array<string,array<string,array{o:int, s:array<int, string>}>>  $issue_baseline
     */
    public static function finish(
        ProjectAnalyzer $project_analyzer,
        bool $is_full,
        float $start_time,
        bool $add_stats = false,
        array $issue_baseline = [],
    ): void {
        $report_options = $project_analyzer->stdout_report_options;

        if (!$report_options) {
            throw new UnexpectedValueException('Cannot finish without stdout report options');
        }

        $codebase = $project_analyzer->getCodebase();

        // a run stopped at its deadline (--timeout) only knows the files it analysed
        $stopped = Deadline::hasStopped();
        $is_complete = $is_full && !$stopped;
        // the statistics read the storage of every file, which the files a stopped scan didn't reach don't have
        $add_stats = $add_stats && !$stopped;

        foreach ($codebase->config->config_issues as $issue) {
            self::maybeAdd($issue);
        }

        if ($project_analyzer->test_run !== null) {
            self::$issues_data = self::getAllIssuesData();
        }

        $issues_data = [];

        if (self::$issues_data) {
            if (in_array(
                $report_options->format,
                [Report::TYPE_CONSOLE, Report::TYPE_PHP_STORM],
                true,
            )) {
                echo "\n";
            }

            ksort(self::$issues_data);

            foreach (self::$issues_data as $file_path => $file_issues) {
                usort(
                    $file_issues,
                    // the message too, so that a baseline entry for one of several issues at a location
                    // covers the same one whatever order the workers sent them in
                    static fn(IssueData $d1, IssueData $d2): int =>
                        [$d1->file_path, $d1->line_from, $d1->column_from, $d1->type, $d1->message]
                        <=>
                        [$d2->file_path, $d2->line_from, $d2->column_from, $d2->type, $d2->message],
                );
                self::$issues_data[$file_path] = $file_issues;
            }

            // a copy for the issues added below, but its IssueData objects are the buffer's, so the baseline
            // changes their severity there too; the issue cache is already written (Analyzer::analyzeFiles())
            $issues_data = self::$issues_data;
        }

        self::$baselined_issue_counts = [];

        if ($issue_baseline !== []) {
            $issues_data = self::applyBaseline($codebase, $issues_data, $issue_baseline, !$stopped);
        }

        if ($codebase->config->find_unused_issue_handler_suppression && $is_complete && !$codebase->diff_run) {
            foreach (self::getUnusedIssueHandlerSuppressions($codebase->config) as $issue_data) {
                $issues_data['config'][] = $issue_data;
            }
        }

        if ($project_analyzer->test_run !== null) {
            $issues_data = self::$issues_data = $project_analyzer->test_run->check($issues_data);
        }

        Perf\Collector::step('output');

        // The report is written to the terminal, not into a web page, so it goes to STDOUT rather than through echo.
        $type_coverage = $codebase->analyzer->getTotalTypeCoverage($codebase);
        self::writeReport(
            self::getReport($issues_data, $report_options, $type_coverage),
            STDOUT,
        );

        $error_count = 0;
        $info_count = 0;

        foreach ($issues_data as $file_issues) {
            foreach ($file_issues as $issue_data) {
                if ($issue_data->severity === IssueData::SEVERITY_ERROR) {
                    ++$error_count;
                } else {
                    ++$info_count;
                }
            }
        }

        Perf\Collector::step('plugins.after_analysis');

        if ($codebase->config->eventDispatcher->after_analysis) {
            $source_control_info = null;

            try {
                $source_control_info = (new GitInfoCollector())->collect();
            } catch (RuntimeException) {
                // do nothing
            }

            $build_info = (new BuildInfoCollector(self::$server))->collect($source_control_info);

            $event = new AfterAnalysisEvent(
                $codebase,
                $issues_data,
                $build_info,
                $source_control_info,
            );

            $codebase->config->eventDispatcher->dispatchAfterAnalysis($event);
        }

        Perf\Collector::step('report_files');

        self::writeReportFiles($issues_data, $project_analyzer->generated_report_options, $type_coverage);

        Perf\Collector::step('summary');

        $prints_to_console = in_array(
            $report_options->format,
            [Report::TYPE_CONSOLE, Report::TYPE_PHP_STORM, Report::TYPE_GITHUB_ACTIONS],
            true,
        );
        $prints_alter_summary = $prints_to_console && $codebase->alter_code && !$error_count;
        $printed_peak_bytes = null;

        if ($prints_alter_summary) {
            $printed_peak_bytes = self::printAlterSummary(
                $codebase->analyzer->getChangedFilesCount(),
                $project_analyzer->dry_run,
                $report_options->use_color,
                $start_time,
            );
        } elseif ($report_options->agent_output) {
            self::printAgentFooter($issues_data, $report_options, $error_count, $info_count);

            // no timing, memory or type coverage: the explicitly requested statistics print as in the console report
            if ($start_time && $add_stats) {
                echo self::statsBlock($codebase);
            }

            self::printUnusedIssueHandlerNotice($codebase, $is_full);
        } elseif ($prints_to_console) {
            self::printConsoleSummary($report_options, $error_count, $info_count, $stopped);

            if ($start_time) {
                $printed_peak_bytes = self::printTiming($start_time);

                echo self::getTypeInferenceLine($codebase, $stopped);

                if ($add_stats) {
                    echo self::statsBlock($codebase);
                }
            }

            self::printUnusedIssueHandlerNotice($codebase, $is_full);
        } elseif ($start_time) {
            // the report is the output of the other formats: the statistics go to stderr, as plain text
            $printed_peak_bytes = memory_get_peak_usage();

            $project_analyzer->progress->write(
                self::timingLine($start_time, $printed_peak_bytes)
                . self::getTypeInferenceLine($codebase, $stopped)
                . ($add_stats ? self::statsBlock($codebase) : ''),
            );
        }

        if ($stopped) {
            // after the report, so that it ends with it
            $summary = Deadline::getSummary($codebase->config) . "\n";

            if ($prints_to_console || $report_options->agent_output) {
                echo $summary;
            } else {
                fwrite(STDERR, $summary);
            }
        }

        Perf\Collector::step('cache.write');

        if ($is_complete && $start_time) {
            $project_analyzer->finish($start_time, PSALM_VERSION);
        }

        // Persist the custom taint name->bit mapping on every run that populated the cache (not just full
        // runs), so cached taint sinks/sources keep matching after the analysis is reused from cache.
        if (!$stopped) {
            $project_analyzer->persistCustomTaints();
            $project_analyzer->project_cache_provider?->collectGarbage($start_time);
        }

        $min_type_coverage = $codebase->config->min_type_coverage;

        // a run of specific files doesn't measure the type coverage of the whole project
        $type_coverage_message = $is_complete && $min_type_coverage !== null
            ? self::getTypeCoverageBelowMinimumMessage($type_coverage, $min_type_coverage)
            : null;

        if ($type_coverage_message !== null) {
            fwrite(STDERR, $type_coverage_message . PHP_EOL);
        }

        // after everything that takes time, so that the report stage and the totals cover the whole run
        $performance = Perf\Collector::finish($error_count, $info_count, $printed_peak_bytes);
        if ($performance !== null) {
            DumpWriter::emit(
                $performance,
                $project_analyzer,
                $start_time > 0 && !$prints_alter_summary,
                !$prints_to_console && !$report_options->agent_output,
            );
        }

        // whatever it found: its result is incomplete
        if ($stopped) {
            exit(self::TIMEOUT_EXIT_CODE);
        }

        $project_analyzer->test_run?->finish($error_count, $type_coverage_message);

        // a taint analysis run in GitHub Actions that writes a SARIF report exits successfully, so that a following
        // step can upload the report; every other combination exits with an error when issues were found or the
        // type coverage is below the minimum
        if (($error_count || $type_coverage_message !== null)
            && !($codebase->taint_flow_graph
                && self::hasSarifReport($project_analyzer->generated_report_options)
                && isset($_SERVER['GITHUB_WORKFLOW']))
        ) {
            exit(2);
        }

        // like Rector, a dry run that would change files exits with an error so it can gate CI
        if ($codebase->alter_code
            && $project_analyzer->dry_run
            && $codebase->analyzer->getChangedFilesCount() > 0
        ) {
            exit(2);
        }
    }

    /**
     * Makes the issues the baseline covers info issues, and adds one for each of its entries that covers none, unless
     * the run stopped at its deadline: the files it didn't analyse may have those issues
     *
     * @param array<string, list<IssueData>> $issues_data
     * @param array<string,array<string,array{o:int, s:array<int, string>}>> $issue_baseline
     * @return array<string, list<IssueData>>
     */
    private static function applyBaseline(
        Codebase $codebase,
        array $issues_data,
        array $issue_baseline,
        bool $reports_unused_entries,
    ): array {
        $baselined_issue_counts = [];

        foreach ($issues_data as $file_issues) {
            foreach ($file_issues as $issue_data) {
                if (BaselineMatcher::consume(
                    $codebase->config,
                    $issue_baseline,
                    $issue_data->file_name,
                    $issue_data->type,
                    $issue_data->selected_text,
                )) {
                    $issue_data->severity = IssueData::SEVERITY_INFO;
                    $baselined_issue_counts[$issue_data->type]
                        = ($baselined_issue_counts[$issue_data->type] ?? 0) + 1;
                }
            }
        }

        ksort($baselined_issue_counts);
        self::$baselined_issue_counts = $baselined_issue_counts;

        if (!$codebase->config->find_unused_baseline_entry || !$reports_unused_entries) {
            return $issues_data;
        }

        // a run of some files can't tell whether these issues are gone
        if (!$codebase->analyzer->analyzed_data_consolidated) {
            foreach ($issue_baseline as $file_path => $_) {
                foreach (ClassLikes::CONSOLIDATED_DATA_ISSUES as $issue_class) {
                    unset($issue_baseline[$file_path][$issue_class::getIssueType()]);
                }
            }
        }

        foreach (self::getUnusedBaselineEntries($issue_baseline) as $file_path => $file_issues) {
            $issues_data[$file_path] = [...$issues_data[$file_path] ?? [], ...$file_issues];
        }

        return $issues_data;
    }

    private static function printConsoleSummary(
        ReportOptions $report_options,
        int $error_count,
        int $info_count,
        bool $stopped,
    ): void {
        $separator = str_repeat('-', 30) . "\n";
        $use_color = $report_options->use_color;
        $show_info = $report_options->show_info;
        $show_suggestions = $report_options->show_suggestions;

        echo $separator;

        if ($error_count) {
            echo ($use_color ? "\e[0;31m" . $error_count . " errors\e[0m" : $error_count . ' errors') . ' found' . "\n";
        } elseif (!$stopped) {
            self::printResultBlock(self::SUCCESS_MESSAGE, $use_color);
        }

        if ($info_count && ($show_info || $show_suggestions)) {
            echo $separator . $info_count . ' other issues found.' . "\n";

            if (!$show_info) {
                echo 'You can display them with '
                    . self::highlightOption('--show-info=true', $use_color) . "\n";
            }
        }

        $fixable_issue_counts = $show_suggestions ? self::getFixableIssues() : [];

        if ($fixable_issue_counts !== []) {
            $command = '--alter --issues=' . implode(',', array_keys($fixable_issue_counts)) . ' --dry-run';

            echo $separator
                . 'Psalm can automatically fix ' . array_sum($fixable_issue_counts)
                . ($show_info ? ' issues' : ' of these issues') . ".\n"
                . 'Run Psalm again with ' . "\n"
                . self::highlightOption($command, $use_color) . "\n"
                . 'to see what it can fix.' . "\n";
        }

        echo $separator . "\n";
    }

    /**
     * @psalm-pure
     */
    private static function highlightOption(string $option, bool $use_color): string
    {
        return $use_color ? "\e[30;48;5;195m" . $option . "\e[0m" : $option;
    }

    /**
     * The type coverage of the files is only gathered at the end of a run that wasn't stopped at its deadline
     */
    private static function getTypeInferenceLine(Codebase $codebase, bool $stopped): string
    {
        return $stopped ? '' : $codebase->analyzer->getTypeInferenceSummary($codebase) . "\n";
    }

    private static function statsBlock(Codebase $codebase): string
    {
        return '-----------------' . "\n" . $codebase->analyzer->getNonMixedStats() . "\n";
    }

    private static function printUnusedIssueHandlerNotice(Codebase $codebase, bool $is_full): void
    {
        if ($codebase->config->find_unused_issue_handler_suppression && (!$is_full || $codebase->diff_run)) {
            fwrite(
                STDERR,
                PHP_EOL . 'To whom it may concern: Psalm cannot detect unused issue handler suppressions when'
                . PHP_EOL . 'analyzing individual files and folders or running in diff mode. Run on the full'
                . PHP_EOL . 'project with diff mode off to enable unused issue handler detection.' . PHP_EOL,
            );
        }
    }

    /**
     * What the console and compact reports end with for an AI coding agent: the result line, the fixable line
     * and the docs line, each at most once
     *
     * @param array<string, array<int, IssueData>> $issues_data
     */
    private static function printAgentFooter(
        array $issues_data,
        ReportOptions $report_options,
        int $error_count,
        int $info_count,
    ): void {
        $show_info = $report_options->show_info;
        $printed_count = $error_count + ($show_info ? $info_count : 0);

        $result = $printed_count . ($printed_count === 1 ? ' issue' : ' issues');

        if (!$show_info && $info_count > 0) {
            $result .= ', ' . $info_count . ($info_count === 1 ? ' info issue' : ' info issues')
                . ' hidden (--show-info=true shows them)';
        }

        echo $result . "\n";

        // the issues the report marks with [*], not the fixable counts, which also cover the hidden ones
        $fixable_issue_counts = $report_options->show_suggestions
            ? self::countFixableIssues($issues_data, $show_info)
            : [];

        if ($fixable_issue_counts !== []) {
            echo '[*] ' . array_sum($fixable_issue_counts) . ' fixable with --alter --issues='
                . implode(',', array_keys($fixable_issue_counts)) . ' (add --dry-run to preview)' . "\n";
        }

        if ($printed_count > 0) {
            echo 'Explain an issue: psalm --explain=<IssueType>' . "\n";
        }
    }

    /**
     * @param array<ReportOptions> $generated_report_options
     * @psalm-mutation-free
     */
    public static function hasSarifReport(array $generated_report_options): bool
    {
        return array_any(
            $generated_report_options,
            static fn(ReportOptions $report_options): bool => $report_options->format === Report::TYPE_SARIF,
        );
    }

    /**
     * @internal
     * @param array{int, int} $type_coverage the counts of mixed and of non-mixed expressions
     * @psalm-pure
     */
    public static function getTypeCoverageBelowMinimumMessage(array $type_coverage, float $min_type_coverage): ?string
    {
        [$mixed_count, $nonmixed_count] = $type_coverage;
        $total = $mixed_count + $nonmixed_count;

        // without expressions there is no type that Psalm couldn't infer
        if ($total === 0) {
            return null;
        }

        // in hundredths of a percent, the coverage rounded down, so that a coverage below the minimum never prints
        // as reaching it; the minimum has at most two decimals
        $coverage = intdiv(10_000 * $nonmixed_count, $total);
        $minimum = (int) round($min_type_coverage * 100.0);

        if ($coverage >= $minimum) {
            return null;
        }

        return sprintf(
            'Type coverage %s%% is below the minimum of %s%%',
            number_format($coverage / 100, 2),
            number_format($minimum / 100, 2),
        );
    }

    private static function printAlterSummary(
        int $changed_files_count,
        bool $dry_run,
        bool $use_color,
        float $start_time,
    ): ?int {
        if ($changed_files_count === 0) {
            $message = 'No changes';
        } else {
            $message = $changed_files_count . ($changed_files_count === 1 ? ' file ' : ' files ')
                . ($dry_run ? 'would be changed (dry run)' : 'changed');
        }

        echo str_repeat('-', 30) . "\n";
        self::printResultBlock($message, $use_color);
        echo str_repeat('-', 30) . "\n\n";

        return $start_time ? self::printTiming($start_time) : null;
    }

    /**
     * @return int the memory peak it printed
     */
    private static function printTiming(float $start_time): int
    {
        $peak_bytes = memory_get_peak_usage();

        echo self::timingLine($start_time, $peak_bytes);

        return $peak_bytes;
    }

    private static function timingLine(float $start_time, int $peak_bytes): string
    {
        return 'Checks took ' . number_format(microtime(true) - $start_time, 2) . ' seconds'
            . ' and used ' . number_format($peak_bytes / (1_024 * 1_024), 3) . 'MB of memory' . "\n";
    }

    public static function printSuccessMessage(ProjectAnalyzer $project_analyzer): void
    {
        if (!$project_analyzer->stdout_report_options) {
            throw new UnexpectedValueException('Cannot print success message without stdout report options');
        }

        self::printResultBlock(self::SUCCESS_MESSAGE, $project_analyzer->stdout_report_options->use_color);
    }

    private static function printResultBlock(string $message, bool $use_color): void
    {
        // color block will contain at least this amount of characters
        $blockSize = max(30, strlen($message) + 14);

        // message with prepended and appended whitespace to be same as $blockSize
        $leftPadding = intdiv($blockSize - strlen($message), 2);
        $messageWithPadding = str_repeat(' ', $leftPadding) . $message
            . str_repeat(' ', $blockSize - strlen($message) - $leftPadding);

        if ($use_color) {
            // top and bottom sides of the color block
            $paddingTop = str_repeat(' ', $blockSize);
            $paddingBottom = $paddingTop;

            // background color, 42 = green
            $background = "42";

            // foreground/text color, 30 = black
            $foreground = "30";

            // text style, 1 = bold
            $style = "2";

            echo "\e[{$background};{$style}m{$paddingTop}\e[0m" . "\n";
            echo "\e[{$background};{$foreground};{$style}m{$messageWithPadding}\e[0m" . "\n";
            echo "\e[{$background};{$style}m{$paddingBottom}\e[0m" . "\n";
        } else {
            echo "\n";
            echo "$messageWithPadding\n";
            echo "\n";
        }
    }

    /**
     * @param array<string, array<int, IssueData>> $issues_data
     * @param array{int, int} $mixed_counts
     */
    public static function getOutput(
        array $issues_data,
        ReportOptions $report_options,
        array $mixed_counts = [0, 0],
    ): string {
        return self::getReport($issues_data, $report_options, $mixed_counts)->create();
    }

    /**
     * @param array<string, array<int, IssueData>> $issues_data
     * @param array<ReportOptions> $generated_report_options
     * @param array{int, int} $mixed_counts
     */
    private static function writeReportFiles(
        array $issues_data,
        array $generated_report_options,
        array $mixed_counts,
    ): void {
        foreach ($generated_report_options as $report_options) {
            if (!$report_options->output_path) {
                throw new UnexpectedValueException('Output path should not be null here');
            }

            $folder = dirname($report_options->output_path);
            if (!is_dir($folder) && !mkdir($folder, 0777, true) && !is_dir($folder)) {
                throw new RuntimeException(sprintf('Directory "%s" was not created', $folder));
            }
            $report_file = fopen($report_options->output_path, 'wb');
            if ($report_file === false) {
                // fopen() warned about it, as file_put_contents() did
                continue;
            }
            self::writeReport(self::getReport($issues_data, $report_options, $mixed_counts), $report_file);
            fclose($report_file);
        }
    }

    /**
     * @param resource $stream
     */
    private static function writeReport(Report $report, $stream): void
    {
        // PHP doesn't buffer the writes, and a report can have a part per issue
        $buffer = '';
        foreach ($report->createParts() as $part) {
            $buffer .= $part;
            if (strlen($buffer) >= 65_536) {
                fwrite($stream, $buffer);
                $buffer = '';
            }
        }

        fwrite($stream, $buffer);
    }

    /**
     * @param array<string, array<int, IssueData>> $issues_data
     * @param array{int, int} $mixed_counts
     */
    private static function getReport(
        array $issues_data,
        ReportOptions $report_options,
        array $mixed_counts,
    ): Report {
        $total_expression_count = $mixed_counts[0] + $mixed_counts[1];
        $mixed_expression_count = $mixed_counts[0];

        $normalized_data = $issues_data === [] ? [] : array_merge(...array_values($issues_data));

        $report_class = match ($report_options->format) {
            Report::TYPE_COMPACT => CompactReport::class,
            Report::TYPE_EMACS => EmacsReport::class,
            Report::TYPE_TABLE => TableReport::class,
            Report::TYPE_TEXT => TextReport::class,
            Report::TYPE_JSON => JsonReport::class,
            Report::TYPE_BY_ISSUE_LEVEL => ByIssueLevelAndTypeReport::class,
            Report::TYPE_JSON_SUMMARY => JsonSummaryReport::class,
            Report::TYPE_SONARQUBE => SonarqubeReport::class,
            Report::TYPE_PYLINT => PylintReport::class,
            Report::TYPE_CHECKSTYLE => CheckstyleReport::class,
            Report::TYPE_XML => XmlReport::class,
            Report::TYPE_JUNIT => JunitReport::class,
            Report::TYPE_CONSOLE => ConsoleReport::class,
            Report::TYPE_GITHUB_ACTIONS => GithubActionsReport::class,
            Report::TYPE_PHP_STORM => PhpStormReport::class,
            Report::TYPE_SARIF => SarifReport::class,
            Report::TYPE_CODECLIMATE => CodeClimateReport::class,
            Report::TYPE_COUNT => CountReport::class,
        };

        return new $report_class(
            $normalized_data,
            self::getFixableIssues(),
            $report_options,
            $mixed_expression_count,
            $total_expression_count,
        );
    }

    /**
     * @psalm-capabilities read-globals|write-globals
     */
    public static function alreadyEmitted(string $message): bool
    {
        return self::isEmitted($message, self::$analyzed_file);
    }

    /**
     * @psalm-capabilities read-globals|write-globals
     */
    private static function isEmitted(string $message, ?string $analyzed_file): bool
    {
        $sham = hash('xxh3', $message);

        if (isset(self::$emitted[$sham])) {
            return true;
        }

        self::$emitted[$sham] = $analyzed_file ?? '';

        return false;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$issues_data = [];
        self::$grouped_issues = [];
        self::$held_back_issues = [];
        self::$emitted = [];
        self::$added_fixable_issue_counts = [];
        self::$error_count = 0;
        self::endRecordings();
        self::$unused_suppressions = [];
        self::$used_suppressions = [];
        self::$suppressions_to_remove = [];
    }

    /**
     * @return array<string, list<IssueData>>
     * @psalm-external-mutation-free
     */
    public static function clear(): array
    {
        $current_data = self::$issues_data;
        self::$issues_data = [];
        self::$grouped_issues = [];
        self::$held_back_issues = [];
        self::$emitted = [];

        return $current_data;
    }

    /**
     * Forgets all that the analysis of a file adds
     *
     * @internal
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public static function clearResults(): void
    {
        self::clear();
        self::$added_fixable_issue_counts = [];
        self::$unused_suppressions = [];
        self::$used_suppressions = [];
    }

    /**
     * Ends the recordings and collections that an analysis which crashed left open
     *
     * @internal
     * @psalm-capabilities write-globals
     */
    public static function endRecordings(): void
    {
        self::$recording_level = 0;
        self::$recorded_issues = [];
        self::$trial_recording_levels = [];
        self::$unrepeated_recording_count = 0;
        self::$raised_issue_keys = [];
    }

    /**
     * Return whether or not we're in a recording state regarding startRecording/stopRecording status
     *
     * @psalm-external-mutation-free
     */
    public static function isRecording(): bool
    {
        return self::$recording_level > 0;
    }

    /**
     * Increase the recording level in order to start recording issues instead of adding them while in a loop
     *
     * @param bool $is_trial whether what is analysed until stopRecording() may not hold for the code: remove() then
     *                       leaves what the enclosing levels recorded
     * @psalm-external-mutation-free
     */
    public static function startRecording(bool $is_trial = false): void
    {
        ++self::$recording_level;
        self::$recorded_issues[self::$recording_level] = [];
        self::$trial_recording_levels[self::$recording_level] = $is_trial;
    }

    /**
     * Decrease the recording level after leaving a loop
     *
     * @see startRecording
     * @psalm-external-mutation-free
     */
    public static function stopRecording(): void
    {
        if (self::$recording_level === 0) {
            throw new UnexpectedValueException('Cannot stop recording - already at base level');
        }

        --self::$recording_level;
    }

    /**
     * Like startRecording(), for an analysis whose issues and edits are dropped: ended by stopDiscardedRecording()
     *
     * @internal
     * @param bool $is_trial see startRecording()
     * @return Edits the edits made before, for stopDiscardedRecording()
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public static function startDiscardedRecording(bool $is_trial = false): array
    {
        self::startRecording($is_trial);

        return FileManipulationBuffer::getEdits();
    }

    /**
     * @internal
     * @param Edits $edits_before
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public static function stopDiscardedRecording(array $edits_before): void
    {
        self::clearRecordingLevel();
        self::stopRecording();
        FileManipulationBuffer::restoreEdits($edits_before);
    }

    /**
     * Like startRecording(), for code that is not analysed again with what this analysis makes of the types: ended by
     * stopUnrepeatedRecording()
     *
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public static function startUnrepeatedRecording(): void
    {
        self::startRecording();
        ++self::$unrepeated_recording_count;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|read-globals|write-globals
     */
    public static function stopUnrepeatedRecording(): void
    {
        self::stopRecording();
        --self::$unrepeated_recording_count;
    }

    /**
     * Whether the code being analysed is analysed again, as in a loop, with what this analysis makes of the types
     *
     * @psalm-capabilities read-globals
     */
    public static function isRecordingRepeatedAnalysis(): bool
    {
        return self::$recording_level > self::$unrepeated_recording_count;
    }

    /**
     * This will return the recorded issues for the current recording level
     *
     * @return array<int, CodeIssue>
     * @psalm-external-mutation-free
     */
    public static function clearRecordingLevel(): array
    {
        if (self::$recording_level === 0) {
            throw new UnexpectedValueException('Not currently recording');
        }

        $recorded_issues = self::$recorded_issues[self::$recording_level];

        self::$recorded_issues[self::$recording_level] = [];

        return $recorded_issues;
    }

    /**
     * Start collecting the issues raised, whether they are reported or not
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function startCollectingRaisedIssues(): void
    {
        self::$raised_issue_keys[] = [];
    }

    /**
     * @return array<string, true> the getIssueLocationKey() of the issues raised since startCollectingRaisedIssues(),
     *                             which an enclosing collection gets too
     * @psalm-capabilities read-globals|write-globals
     */
    public static function stopCollectingRaisedIssues(): array
    {
        $raised_issue_keys = array_pop(self::$raised_issue_keys);

        if ($raised_issue_keys === null) {
            throw new UnexpectedValueException('Not currently collecting raised issues');
        }

        $enclosing_raised_issue_keys = array_pop(self::$raised_issue_keys);

        if ($enclosing_raised_issue_keys !== null) {
            self::$raised_issue_keys[] = $enclosing_raised_issue_keys + $raised_issue_keys;
        }

        return $raised_issue_keys;
    }

    /**
     * @psalm-mutation-free
     */
    public static function getIssueLocationKey(string $issue_type, CodeIssue $e): string
    {
        [$from, $to] = $e->code_location->getSelectionBounds();

        return $issue_type . ':' . $e->getFilePath() . ':' . $from . '-' . $to;
    }

    /**
     * This will try to add issues that has been retrieved through clearRecordingLevel or record them at a lower level
     */
    public static function bubbleUp(CodeIssue $e): void
    {
        if (self::$recording_level === 0) {
            self::add($e, isset(self::$recorded_fixable_issues[$e]));

            return;
        }

        self::$recorded_issues[self::$recording_level][] = $e;
    }

    /**
     * @internal
     * @param array<array-key,mixed> $server
     * @psalm-external-mutation-free
     */
    final public static function captureServer(array $server): void
    {
        self::$server = $server;
    }
}
