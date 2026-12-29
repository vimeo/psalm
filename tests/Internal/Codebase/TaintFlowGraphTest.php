<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Tests\TestCase;
use Psalm\Type\TaintKind;
use ReflectionMethod;

use function array_diff;
use function array_slice;
use function file;
use function implode;
use function preg_match_all;

final class TaintFlowGraphTest extends TestCase
{
    #[DataProvider('providerGraphs')]
    public function testFindsWhatAnotherGraphDoesNotHave(
        int $source_taints,
        int $sink_taints,
        int $removed_taints,
        ?string $expected,
    ): void {
        $known = self::getGraph(
            TaintKind::INPUT_HTML | TaintKind::INPUT_SQL,
            TaintKind::INPUT_HTML,
            TaintKind::INPUT_SQL,
        );

        $this->assertSame(
            $expected,
            self::getGraph($source_taints, $sink_taints, $removed_taints)->findUnknownIn($known),
        );
    }

    /**
     * @return iterable<string, array{int, int, int, ?string}>
     * @psalm-pure
     */
    public static function providerGraphs(): iterable
    {
        $html = TaintKind::INPUT_HTML;
        $sql = TaintKind::INPUT_SQL;

        yield 'the same' => [$html | $sql, $html, $sql, null];
        yield 'fewer taints' => [$html, $html, $html | $sql, null];
        yield 'other taints of a source' => [TaintKind::INPUT_SHELL, $html, $sql, '$GLOBALS[\'from\']'];
        yield 'other taints of a sink' => [$html, $sql, $sql, '$GLOBALS[\'to\']'];
        yield 'taints a path no longer removes' => [$html, $html, 0, '$GLOBALS[\'from\'] -> $GLOBALS[\'to\']'];
    }

    /**
     * @param Closure(TaintFlowGraph): void $known
     * @param Closure(TaintFlowGraph): void $added
     */
    #[DataProvider('providerChanges')]
    public function testFindsWhatIsAddedToTheSameFlow(Closure $known, Closure $added, string $expected): void
    {
        $html = TaintKind::INPUT_HTML;
        $known_graph = self::getGraph($html, $html, 0);
        $known($known_graph);
        $graph = self::getGraph($html, $html, 0);
        $added($graph);

        $this->assertSame($expected, $graph->findUnknownIn($known_graph));

        $known_graph->addGraph($graph);

        $this->assertNull($graph->findUnknownIn($known_graph));
    }

    /**
     * @return iterable<string, array{Closure(TaintFlowGraph): void, Closure(TaintFlowGraph): void, string}>
     * @psalm-capabilities read-props
     */
    public static function providerChanges(): iterable
    {
        $from = DataFlowNode::getForGlobalVariable('from');
        $to = DataFlowNode::getForGlobalVariable('to');
        $flow = $from->id . ' -> ' . $to->id;

        yield 'path of another type' => [
            static fn(TaintFlowGraph $graph) => $graph->addPath($from, $to, "arrayvalue-assignment-'a'"),
            static fn(TaintFlowGraph $graph) => $graph->addPath($from, $to, "arrayvalue-assignment-'b'"),
            $flow,
        ];
        yield 'taints a path gives back' => [
            static fn(TaintFlowGraph $graph) => $graph->addPath($from, $to, 'arg'),
            static fn(TaintFlowGraph $graph) => $graph->addPath($from, $to, 'arg', 0, 0, 0, TaintKind::INPUT_HTML),
            $flow,
        ];
        yield 'message of a sink' => [
            static fn(TaintFlowGraph $graph) => $graph->addSinkMessage($to->id, TaintKind::INPUT_HTML, 'a'),
            static fn(TaintFlowGraph $graph) => $graph->addSinkMessage($to->id, TaintKind::INPUT_HTML, 'b'),
            $to->id,
        ];
        yield 'type of a path into a comparison' => [
            static fn(TaintFlowGraph $graph) => $graph->addTimingComparison(
                [$to, [$from->id => ['arrayvalue-fetch']]],
                [$from, []],
            ),
            static fn(TaintFlowGraph $graph) => $graph->addTimingComparison(
                [$to, [$from->id => ['arg']]],
                [$from, []],
            ),
            $flow,
        ];
        yield 'method printing on the command line' => [
            static fn(TaintFlowGraph $graph) => $graph->addCliOutputPath($from->id, $to->id, 'a::run'),
            static fn(TaintFlowGraph $graph) => $graph->addCliOutputPath($from->id, $to->id, 'b::run'),
            $flow,
        ];
    }

    /**
     * A property that addGraph() merges without findUnknownIn() comparing it would hide what a graph lacks
     */
    public function testComparesAllThatAddingAGraphMerges(): void
    {
        $merged = [
            ...self::getPropertiesOfOtherGraph('addGraph'),
            ...self::getPropertiesOfOtherGraph('addTimingComparisonsOf'),
        ];

        $this->assertContains('comparison_paths', $merged);
        $this->assertSame([], array_diff($merged, self::getPropertiesOfOtherGraph('findUnknownIn')));
    }

    /**
     * @return list<string>
     */
    private static function getPropertiesOfOtherGraph(string $method_name): array
    {
        $method = new ReflectionMethod(TaintFlowGraph::class, $method_name);
        $start = (int) $method->getStartLine();
        $lines = array_slice((array) file((string) $method->getFileName()), $start, (int) $method->getEndLine() - $start);
        preg_match_all('/\$other->(\w+)\b(?!\()/', implode('', $lines), $matches);

        return $matches[1];
    }

    public function testPathsGivingAllOfTheValueAreTheSame(): void
    {
        $known_graph = self::getGraph(TaintKind::INPUT_HTML, TaintKind::INPUT_HTML, 0);
        $from = DataFlowNode::getForGlobalVariable('from');
        $to = DataFlowNode::getForGlobalVariable('to');
        $known_graph->addPath($from, $to, 'param-out');
        $graph = new TaintFlowGraph();
        $graph->addPath($from, $to, '=');

        $this->assertNull($graph->findUnknownIn($known_graph));
    }

    private static function getGraph(int $source_taints, int $sink_taints, int $removed_taints): TaintFlowGraph
    {
        $graph = new TaintFlowGraph();
        $source = DataFlowNode::getForGlobalVariable('from')->setTaints($source_taints);
        $sink = DataFlowNode::getForGlobalVariable('to')->setTaints($sink_taints);
        $graph->addSource($source);
        $graph->addSink($sink);
        $graph->addPath($source, $sink, 'arg', 0, $removed_taints);

        return $graph;
    }
}
