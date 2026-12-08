<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Closure;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Issue\CodeIssue;
use Psalm\IssueBuffer;
use Throwable;

use function array_diff;
use function array_keys;
use function array_values;

/**
 * An analysis besides the one of the code as written: of a call Psalm builds, or of code it analyses again.
 * The type coverage never counts it. Of what else it does, only what its caller asks to keep is kept.
 *
 * @internal
 */
final class SideAnalysis
{
    /** The issues are reported as those of the code, instead of being recorded */
    public const KEEP_ISSUES = 1;

    /** What is written to the node data stays: the caller reads it, or the analysis has its own node data */
    public const KEEP_NODE_DATA = 2;

    /** For a call PHP makes itself (`offsetGet()`, `__get()`): its issues and its types are those of the code */
    public const KEEP_ALL = self::KEEP_ISSUES | self::KEEP_NODE_DATA;

    /**
     * @param list{int, int} $mixed_counts
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly Analyzer $analyzer,
        private readonly string $file_path,
        private readonly array $mixed_counts,
    ) {
    }

    /**
     * Runs $analysis as a side analysis. Nothing it analyses counts in the type coverage, in any file. If it throws,
     * the recording level of the issues and the trials of the node data are afterwards what they were before.
     *
     * @template T
     * @param Closure(): T $analysis
     * @param int-mask-of<self::KEEP_*> $keep
     * @param list<string> $suppressed_issues the issue types the analysis doesn't report
     * @param array<int, CodeIssue>|null $issues
     * @param-out array<int, CodeIssue>|null $issues the issues recorded, without KEEP_ISSUES
     * @param bool $is_trial whether IssueBuffer::remove() leaves what the enclosing recording levels hold
     * @return T
     */
    public static function run(
        StatementsAnalyzer $statements_analyzer,
        Closure $analysis,
        int $keep = 0,
        array $suppressed_issues = [],
        ?array &$issues = null,
        bool $is_trial = false,
    ): mixed {
        $analyzer = $statements_analyzer->getCodebase()->analyzer;
        $node_data = $statements_analyzer->node_data;
        $recording_level = IssueBuffer::getRecordingLevel();
        $trial_depth = $node_data->getTrialDepth();

        if ($suppressed_issues !== []) {
            $suppressed_issues = array_values(
                array_diff($suppressed_issues, array_keys($statements_analyzer->getSuppressedIssues())),
            );
            $statements_analyzer->addSuppressedIssues($suppressed_issues);
        }

        if (($keep & self::KEEP_NODE_DATA) === 0) {
            $node_data->startTrial();
        }

        if (($keep & self::KEEP_ISSUES) === 0) {
            IssueBuffer::startRecording($is_trial);
        }

        $analyzer->startUncounted();

        try {
            $result = $analysis();
        } catch (Throwable $e) {
            // the levels and trials the exception left open inside are closed too
            while (IssueBuffer::getRecordingLevel() > $recording_level) {
                IssueBuffer::clearRecordingLevel();
                IssueBuffer::stopRecording();
            }

            while ($node_data->getTrialDepth() > $trial_depth) {
                $node_data->rollbackTrial();
            }

            throw $e;
        } finally {
            $analyzer->stopUncounted();
            $statements_analyzer->removeSuppressedIssues($suppressed_issues);
        }

        // as many levels and trials are closed as were started here: a level an analysis that returns left open (a
        // loop's `return false`) keeps one open, as it does outside a side analysis
        if (($keep & self::KEEP_ISSUES) === 0) {
            $issues = IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();
        }

        if (($keep & self::KEEP_NODE_DATA) === 0) {
            $node_data->rollbackTrial();
        }

        return $result;
    }

    /**
     * Starts a pass that another one may replace (a loop pass, the first part of a condition): what is analysed
     * from here on is not counted once supersede() is called
     */
    public static function startPass(StatementsAnalyzer $statements_analyzer): self
    {
        $analyzer = $statements_analyzer->getCodebase()->analyzer;
        $file_path = $statements_analyzer->getFilePath();

        return new self($analyzer, $file_path, $analyzer->getMixedCountsForFile($file_path));
    }

    /**
     * What was analysed since startPass() is analysed again: it is not counted
     */
    public function supersede(): void
    {
        $this->analyzer->setMixedCountsForFile($this->file_path, $this->mixed_counts);
    }
}
