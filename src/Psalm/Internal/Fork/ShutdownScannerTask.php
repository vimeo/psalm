<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\Populator;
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

        $codebase = $project_analyzer->getCodebase();
        $statements_provider = $codebase->statements_provider;
        $class_storages = $codebase->classlike_storage_provider->getAll();
        $file_storages = $codebase->file_storage_provider->getAll();
        Populator::shareEqualTypes($class_storages, $file_storages);

        $perf = Perf\Collector::workerData();

        return [
            'classlikes_data' => $codebase->classlikes->getThreadData(),
            'scanner_data' => $codebase->scanner->getThreadData(),
            'issues' => IssueBuffer::getIssuesData(),
            'issue_handlers' => $codebase->config->getIssueHandlerSuppressions(),
            'accepted_issue_files' => IssueBuffer::getAcceptedIssueFiles() ?? [],
            'changed_members' => $statements_provider->getChangedMembers(),
            'unchanged_signature_members' => $statements_provider->getUnchangedSignatureMembers(),
            'diff_map' => $statements_provider->getDiffMap(),
            'deletion_ranges' => $statements_provider->getDeletionRanges(),
            'errors' => $statements_provider->getErrors(),
            'classlike_storage' => $class_storages,
            'duplicate_classlikes' => $codebase->classlike_storage_provider->getDuplicates(),
            'file_storage' => $file_storages,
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
