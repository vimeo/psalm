<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\Scanner;
use Psalm\Internal\Perf;
use Psalm\IssueBuffer;

use const PHP_EOL;

/**
 * @internal
 * @psalm-import-type PoolData from Scanner
 * @implements Task<PoolData, void, void>
 */
final class ShutdownScannerTask implements Task
{
    /**
     * @return PoolData
     */
    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): mixed
    {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $project_analyzer->progress->debug('Collecting data from forked scanner process' . PHP_EOL);

        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();
        $statements_provider = $codebase->statements_provider;
        $perf = Perf\Collector::workerData();

        return [
            'classlikes_data' => InitScannerTask::classLikesDataSinceFork($codebase->classlikes),
            'scanner_data' => InitScannerTask::scannerDataSinceFork($codebase->scanner),
            'issues' => IssueBuffer::getIssuesData(),
            'changed_members' => $statements_provider->getChangedMembers(),
            'unchanged_signature_members' => $statements_provider->getUnchangedSignatureMembers(),
            'diff_map' => $statements_provider->getDiffMap(),
            'deletion_ranges' => $statements_provider->getDeletionRanges(),
            'errors' => $statements_provider->getErrors(),
            'classlike_storage' => $codebase->classlike_storage_provider->getAll(),
            'file_storage' => $codebase->file_storage_provider->getAll(),
            'taint_data' => $codebase->taint_flow_graph,
            'global_constants' => InitScannerTask::withoutInherited('constants', $codebase->getAllStubbedConstants()),
            'unresolved_global_constants' => InitScannerTask::withoutInherited(
                'unresolved_constants',
                $codebase->getAllUnresolvedGlobalConstants(),
            ),
            'deprecated_global_constants' => InitScannerTask::withoutInherited(
                'deprecated_constants',
                $codebase->getAllDeprecatedGlobalConstants(),
            ),
            'global_functions' => InitScannerTask::withoutInherited(
                'functions',
                $codebase->functions->getAllStubbedFunctions(),
            ),
        ] + ($perf !== null ? ['perf' => $perf] : []);
    }
}
