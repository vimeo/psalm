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
use Psalm\IssueBuffer;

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

        if ($codebase->taint_flow_graph) {
            $codebase->taint_flow_graph = new TaintFlowGraph();
        }

        // workers only report what they found themselves
        IssueBuffer::clear();
        $codebase->config->clearIssueHandlerSuppressions();
        $codebase->analyzer->rememberInheritedData();
        $codebase->code_use_graph->clear();
        $codebase->use_referencing_locations = [];

        $file_reference_provider->setMethodDependencies([]);
        $file_reference_provider->setReferencesToMixedMemberNames([]);
        $file_reference_provider->setMethodParamUses([]);
    }
}
