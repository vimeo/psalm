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
use Psalm\Internal\Incremental\ResultCache;
use Psalm\IssueBuffer;
use Throwable;

use function array_slice;
use function count;

/**
 * @internal
 * @psalm-import-type FileResult from ResultCache
 * @implements Task<array{int, array<string, list<IssueData>>, string, ?FileResult}, void, void>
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
     * @psalm-mutation-free
     */
    public function __construct(private readonly string $file)
    {
    }

    /**
     * @return array{int, array<string, list<IssueData>>, string, ?FileResult} the number of issues of the file, and,
     *         when the run has a deadline, the issues of every file found since the last task: a worker killed at the
     *         deadline sends no final result. Then the path of the file and, with `--diff`, its result.
     */
    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): array
    {
        $pa = ProjectAnalyzer::getInstance();
        $result_cache = $pa->getCodebase()->analyzer->result_cache;
        $result = null;

        try {
            if ($result_cache !== null) {
                $result = $result_cache->analyzeFile($pa->progress, $this->file);
                $issue_count = $result['severity'];
            } else {
                $issue_count = Analyzer::analysisWorker($pa->getConfig(), $pa->progress, $this->file);
            }
        } catch (Throwable $e) {
            throw CrashContext::forParent($e);
        }

        // the result of the file has its issues
        if ($result !== null || Deadline::getRemainingSeconds() === null) {
            return [$issue_count, [], $this->file, $result];
        }

        // the analysis of a file also finds issues of others, as those of a trait it uses
        $new_issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_path => $file_issues) {
            $sent = self::$sent_issue_counts[$file_path] ?? 0;

            if ($sent < count($file_issues)) {
                self::$sent_issue_counts[$file_path] = count($file_issues);
                $new_issues[$file_path] = array_slice($file_issues, $sent);
            }
        }

        return [$issue_count, $new_issues, $this->file, null];
    }
}
