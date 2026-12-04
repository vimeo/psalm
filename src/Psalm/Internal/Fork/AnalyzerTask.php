<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Crash\CrashContext;
use Throwable;

/**
 * @internal
 * @implements Task<int, null, ReferenceBatch>
 */
final class AnalyzerTask implements Task
{
    private const FILES_PER_FLUSH = 8;

    private static int $files_since_flush = 0;

    public static function resetReferenceFlush(): void
    {
        self::$files_since_flush = 0;
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     * @psalm-mutation-free
     */
    public function __construct(private string $file)
    {
    }
    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): int
    {
        $pa = ProjectAnalyzer::getInstance();

        try {
            $result = Analyzer::analysisWorker($pa->getConfig(), $pa->progress, $this->file);

            if (++self::$files_since_flush === self::FILES_PER_FLUSH) {
                $provider = $pa->getCodebase()->file_reference_provider;
                foreach (ReferenceBatch::collect($provider) as $batch) {
                    $channel->send($batch);
                    $channel->receive($cancellation);
                }

                $provider->setMethodDependencies([]);
                $provider->setMethodParamUses([]);
                self::resetReferenceFlush();
            }

            return $result;
        } catch (Throwable $e) {
            throw CrashContext::forParent($e);
        }
    }
}
