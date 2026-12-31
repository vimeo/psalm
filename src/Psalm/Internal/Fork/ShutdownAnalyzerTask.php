<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Internal\FileManipulation\PropertyDocblockManipulator;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\Perf;
use Psalm\IssueBuffer;

/**
 * @internal
 * @psalm-import-type WorkerData from Analyzer
 * @implements Task<WorkerData, void, void>
 */
final class ShutdownAnalyzerTask implements Task
{
    /**
     * @return WorkerData
     */
    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): mixed
    {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $project_analyzer->progress->debug('Gathering data for forked process'."\n");

        return self::collect($project_analyzer->getCodebase());
    }

    /**
     * @return WorkerData
     */
    public static function collect(Codebase $codebase): array
    {
        $analyzer                = $codebase->analyzer;
        $file_reference_provider = $codebase->file_reference_provider;

        $perf = Perf\Collector::workerData();

        // @codingStandardsIgnoreStart
        return [
            'issues'                                     => IssueBuffer::getAllIssuesData(),
            'fixable_issue_counts'                       => IssueBuffer::getAddedFixableIssues(),
            'method_dependencies'                        => $file_reference_provider->getAllMethodDependencies(),
            'method_param_uses'                          => $file_reference_provider->getAllMethodParamUses(),
            'mixed_member_names'                         => $analyzer->getMixedMemberNames(),
            'file_manipulations'                         => FileManipulationBuffer::getAll(),
            'file_manipulation_vetoes'                   => FileManipulationBuffer::getVetoes(),
            'mixed_counts'                               => $analyzer->getMixedCounts(),
            'analyzed_methods'                           => $analyzer->getNewAnalyzedMethods(),
            'removed_analyzed_methods'                   => $analyzer->getRemovedAnalyzedMethods(),
            'file_maps'                                  => $analyzer->getChangedFileMaps(),
            'possible_method_param_types'                => $analyzer->getPossibleMethodParamTypes(),
            'code_use_data'                              => $codebase->code_use_graph,
            'use_referencing_locations'                  => $codebase->use_referencing_locations,
            'taint_data'                                 => $codebase->taint_flow_graph,
            'unused_suppressions'                        => $codebase->track_unused_suppressions ? IssueBuffer::getUnusedSuppressions() : [],
            'used_suppressions'                          => $codebase->track_unused_suppressions ? IssueBuffer::getUsedSuppressions() : [],
            'function_docblock_manipulators'             => FunctionDocblockManipulator::getManipulators(),
            'property_docblock_manipulators'             => PropertyDocblockManipulator::getManipulators(),
            'property_writes'                            => PropertyWrites::getAll(),
            'mutable_classes'                            => $codebase->analyzer->mutable_classes,
            'used_traits'                                => $analyzer->used_traits,
            'issue_handlers'                             => $codebase->config->getIssueHandlerSuppressions(),
            'plugin_data'                                => $codebase->config->eventDispatcher->getWorkerData(),
        ] + ($perf !== null ? ['perf' => $perf] : []);
        // @codingStandardsIgnoreEnd
    }
}
