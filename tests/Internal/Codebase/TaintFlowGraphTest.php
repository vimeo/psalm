<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Tests\TestCase;
use Psalm\Type\TaintKind;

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
