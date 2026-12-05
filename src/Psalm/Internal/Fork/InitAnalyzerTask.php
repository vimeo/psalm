<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Perf;

/**
 * @internal
 * @implements Task<null, void, void>
 */
final class InitAnalyzerTask implements Task
{
    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): mixed
    {
        Perf\Collector::workerStart('analysis');
        self::reset(ProjectAnalyzer::getInstance()->getCodebase());

        return null;
    }

    public static function reset(Codebase $codebase): void
    {
        $file_reference_provider = $codebase->file_reference_provider;

        if ($codebase->analyzer->track_issue_handler_suppressions) {
            $codebase->config->clearIssueHandlerSuppressions();
            $codebase->analyzer->file_issue_handler_uses = [];
        }

        if ($codebase->taint_flow_graph) {
            $codebase->taint_flow_graph = new TaintFlowGraph();
        }

        // workers only report the references they found themselves
        $codebase->code_use_graph->clear();
        $codebase->use_referencing_locations = [];

        $file_reference_provider->setMethodDependencies([]);
        $file_reference_provider->setReferencesToMixedMemberNames([]);
        $file_reference_provider->setMethodParamUses([]);
    }
}
