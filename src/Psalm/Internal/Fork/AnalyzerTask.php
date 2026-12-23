<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Crash\CrashContext;
use Psalm\Internal\Deadline;
use Psalm\IssueBuffer;
use Throwable;

use function array_slice;
use function count;

/**
 * @internal
 * @implements Task<array{int, array<string, list<IssueData>>}, void, void>
 */
final class AnalyzerTask implements Task
{
    /**
     * The issues of each file this worker has sent with its tasks
     *
     * @var array<string, int>
     */
    private static array $sent_issue_counts = [];

    /**
     * @psalm-suppress PossiblyUnusedMethod
     * @psalm-mutation-free
     */
    public function __construct(private string $file)
    {
    }

    /**
     * @return array{int, array<string, list<IssueData>>} the number of issues of the file, and, when the run has a
     *         deadline, the issues found in it since its last task: a worker killed at the deadline sends no final
     *         result
     */
    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): array
    {
        $pa = ProjectAnalyzer::getInstance();

        try {
            $issue_count = Analyzer::analysisWorker($pa->getConfig(), $pa->progress, $this->file);
        } catch (Throwable $e) {
            throw CrashContext::forParent($e);
        }

        if (Deadline::getRemainingSeconds() === null) {
            return [$issue_count, []];
        }

        $file_issues = IssueBuffer::getIssuesDataForFile($this->file);
        $sent = self::$sent_issue_counts[$this->file] ?? 0;
        self::$sent_issue_counts[$this->file] = count($file_issues);

        if ($sent === count($file_issues)) {
            return [$issue_count, []];
        }

        return [$issue_count, [$this->file => array_slice($file_issues, $sent)]];
    }
}
