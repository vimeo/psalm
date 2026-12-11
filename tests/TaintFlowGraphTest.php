<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Psalm\CodeLocation;
use Psalm\CodeLocation\Raw;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\Path;
use Psalm\IssueBuffer;
use Psalm\Storage\FunctionStorage;
use Psalm\Type\TaintKind;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;

use function array_diff;
use function array_keys;
use function array_reverse;
use function hrtime;
use function in_array;
use function json_encode;
use function ksort;
use function memory_get_usage;
use function range;
use function serialize;
use function sort;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function substr_count;
use function unserialize;
use function var_export;

use const JSON_THROW_ON_ERROR;

/**
 * Regression test for non-deterministic taint issue generation in
 * multi-threaded mode.
 *
 * When analysis is forked, each worker builds its own partial taint flow graph
 * and the main process merges them (TaintFlowGraph::addGraph) in fork
 * completion order, which is non-deterministic. The same data-flow node can be
 * produced by more than one worker carrying a different CodeLocation, so a
 * "keep whatever arrived first" merge made the reported taint issues depend on
 * which worker happened to finish first - issues (and their traces) would shift
 * between otherwise identical runs and break the baseline.
 *
 * Rather than relying on real thread races (which can't be reproduced reliably
 * in a unit test), this test runs the real analyzer to build a separate partial
 * graph per file - exactly what each worker produces - then merges those
 * partials in different orders and asserts the resolved taint issues are
 * identical regardless of merge order.
 */
final class TaintFlowGraphTest extends TestCase
{
    /**
     * Analyzes each file into its own partial taint graph (as a worker would),
     * merges them in the given order, resolves and returns a stable, fully
     * descriptive fingerprint of every taint issue produced.
     *
     * @param array<string, string> $files
     * @return list<string>
     */
    private function analyzeWithMergeOrder(array $files, bool $reverse_merge_order): array
    {
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();

        $codebase = $this->project_analyzer->getCodebase();

        // Collect every taint issue instead of throwing on the first one.
        $codebase->config->throw_exception = false;

        $paths = [];
        foreach ($files as $name => $contents) {
            $path = self::$src_dir_path . $name;
            $this->file_provider->registerFile($path, $contents);
            $codebase->scanner->addFileToShallowScan($path);
            $paths[$path] = $path;
        }

        $codebase->addFilesToAnalyze($paths);
        $codebase->scanFiles();
        $this->project_analyzer->getConfig()->visitStubFiles($codebase);

        // Build one partial graph per file, mirroring per-worker analysis.
        $partials = [];
        foreach ($paths as $path) {
            $partial = new TaintFlowGraph();
            $codebase->taint_flow_graph = $partial;

            $file_analyzer = new FileAnalyzer(
                $this->project_analyzer,
                $path,
                $codebase->config->shortenFileName($path),
            );
            $file_analyzer->analyze(new Context());

            $partials[] = $partial;
        }

        if ($reverse_merge_order) {
            $partials = array_reverse($partials);
        }

        // Merge the partials and resolve, exactly as the main process does.
        $merged = new TaintFlowGraph();
        foreach ($partials as $partial) {
            $merged->addGraph($partial);
        }
        $codebase->taint_flow_graph = $merged;
        $merged->connectSinksAndSources($codebase->progress);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if (!str_starts_with($issue->type, 'Tainted')) {
                    continue;
                }
                // Everything a baseline / report cares about, plus the trace.
                $issues[] = json_encode([
                    $issue->type,
                    $issue->file_name,
                    $issue->line_from,
                    $issue->column_from,
                    $issue->selected_text,
                    $issue->taint_trace,
                ], JSON_THROW_ON_ERROR);
            }
        }
        sort($issues);

        return $issues;
    }

    public function testTaintIssuesAreDeterministicAcrossMergeOrder(): void
    {
        // A taint-source helper that is *shared* between two files. The source
        // node for H::src() is created independently while analyzing each
        // caller, and the two CodeLocations it receives differ - this is what
        // used to make the merge order observable.
        $files = [
            'Source.php' => '<?php
                namespace App;
                class Tainter {
                    /** @psalm-taint-source html */
                    public function src(): string { return ""; }
                }',
            'Sink.php' => '<?php
                namespace App;
                class Sink {
                    /** @psalm-taint-sink html $s */
                    public function consume(string $s): void {}
                }',
            'Consumer.php' => '<?php
                namespace App;
                function consumer(): void {
                    (new Sink())->consume((new Tainter())->src());
                }',
            'Consumer2.php' => '<?php
                namespace App;
                function consumer2(): void {
                    echo (new Tainter())->src();
                }',
        ];

        $forward = $this->analyzeWithMergeOrder($files, false);
        $reverse = $this->analyzeWithMergeOrder($files, true);

        $this->assertNotEmpty($forward, 'Expected the scenario to produce taint issues');
        $this->assertSame(
            $forward,
            $reverse,
            'Taint issues must not depend on the order partial graphs are merged in',
        );
    }

    /**
     * The comparisons of the files are merged with their graphs, also those with an operand nothing flows into
     */
    public function testTimingComparisonsAreMerged(): void
    {
        $files = [
            'hashes.php' => '<?php
                final class Hashes {
                    public static function sign(string $data): string { return hash_hmac("sha256", $data, "key"); }
                    public static function checksum(string $data): string { return md5($data); }
                }',
            'compared.php' => '<?php
                if (Hashes::sign("a") === phpversion()) {}
                if (md5((string) $_GET["a"]) === phpversion()) {}
                if (phpversion() === md5("a")) {}
                if (Hashes::checksum("a") === (string) $_GET["a"]) {}',
        ];

        $forward = $this->analyzeWithMergeOrder($files, false);

        $this->assertCount(3, $forward);
        $this->assertSame($forward, $this->analyzeWithMergeOrder($files, true));
    }

    /**
     * A forked worker's graph reaches the main process serialized (see TaintFlowGraph::__serialize()). The graph
     * merged from it must be the same as the one merged from the worker's own object, and its nodes must not share
     * objects in the serialized string: PHP's unserialize() is slow to resolve a reference to one.
     */
    public function testGraphMergedAfterSerializationIsTheSame(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $location = new Raw(str_repeat('$a = 1;', 10), $file_path, 'somefile.php', 0, 4);

        $graph = new TaintFlowGraph();
        $previous = null;
        foreach (range(1, 12_000) as $i) {
            $node = DataFlowNode::getForAssignment('$var' . $i, $location);
            $graph->addNode($node);
            if ($previous !== null) {
                $graph->addPath($previous, $node, '=');
            }
            $previous = $node;
        }
        $graph->addSink(DataFlowNode::getForAssignment('$sink', $location));
        $graph->addSource(DataFlowNode::getForAssignment('$source', $location));

        $serialized = serialize($graph);
        $this->assertSame(0, substr_count($serialized, ';r:') + substr_count($serialized, '{r:'));

        $expected = new TaintFlowGraph();
        $expected->addGraph($graph);

        /** @var TaintFlowGraph $unserialized */
        $unserialized = unserialize($serialized);
        $actual = new TaintFlowGraph();
        $actual->addGraph($unserialized);

        $this->assertEquals($expected, $actual);
    }

    /**
     * A forked worker's graph reaches the main process serialized: hundreds of thousands of nodes on a large code
     * base. Each id must be written once, however many nodes, sources and paths refer to it, and the locations of
     * the nodes as their fields, not as CodeLocation objects (see TaintFlowGraph::__serialize()).
     */
    public function testSerializedGraphWritesEachIdOnceAndNoLocationObject(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $location = new Raw(str_repeat('$a = 1;', 10), $file_path, 'somefile.php', 0, 4);

        $graph = new TaintFlowGraph();
        $nodes = [];
        foreach (range(1, 10) as $i) {
            $nodes[] = DataFlowNode::getForAssignment('$var' . $i, $location);
        }
        foreach ($nodes as $i => $node) {
            $graph->addNode($node);
            if ($i > 0) {
                $graph->addPath($nodes[$i - 1], $node, '=');
            }
        }
        $graph->addSource($nodes[0]->setTaints(TaintKind::INPUT_HTML));
        $graph->addSink($nodes[9]);

        $serialized = serialize($graph);

        foreach ($nodes as $node) {
            $this->assertSame(1, substr_count($serialized, $node->id), $node->id);
        }
        // the graph is the only object written
        $this->assertSame(1, substr_count($serialized, 'O:'));

        /** @var TaintFlowGraph $unserialized */
        $unserialized = unserialize($serialized);
        $this->assertEquals($graph, $unserialized);
    }

    /**
     * A path is immutable: the edges of a graph with the same type, length and taints share one, before and after
     * the graph is serialized.
     */
    public function testEdgesWithTheSameFieldsShareTheirPath(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $location = new Raw('$a = 1;', $file_path, 'somefile.php', 0, 4);

        $graph = new TaintFlowGraph();
        $a = DataFlowNode::getForAssignment('$a', $location);
        $b = DataFlowNode::getForAssignment('$b', $location);
        $c = DataFlowNode::getForAssignment('$c', $location);
        $graph->addPath($a, $b, '=', TaintKind::INPUT_HTML);
        $graph->addPath($b, $c, '=', TaintKind::INPUT_HTML);
        $graph->addPath($a, $c, '=');

        /** @var TaintFlowGraph $unserialized */
        $unserialized = unserialize(serialize($graph));

        foreach ([$graph, $unserialized] as $read) {
            /** @var array<string, array<string, Path>> $edges */
            $edges = (new ReflectionProperty(DataFlowGraph::class, 'forward_edges'))->getValue($read);
            $this->assertSame($edges[$a->id][$b->id], $edges[$b->id][$c->id]);
            $this->assertNotSame($edges[$a->id][$b->id], $edges[$a->id][$c->id]);
        }
    }

    /**
     * A source or sink with the row of the node of its id is written once, so after a round trip it must still have
     * that row, and one with another row (here, with taints) must keep its own.
     */
    public function testNodesSharedWithSourcesSinksAndSentNodesStayShared(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $location = new Raw('$a = 1;', $file_path, 'somefile.php', 0, 4);

        $graph = new TaintFlowGraph();
        $source = DataFlowNode::getForAssignment('$source', $location);
        $graph->addNode($source);
        $graph->addSource($source);
        $sink = DataFlowNode::getForAssignment('$sink', $location);
        $graph->addSink($sink);
        $sent = DataFlowNode::getForAssignment('$sent', $location);
        $graph->addNode($sent);
        $graph->addGenerator($sent, $sent);
        // A source with the id of a node, but not that node
        $graph->addNode(DataFlowNode::getForAssignment('$other', $location));
        $other_source = DataFlowNode::getForAssignment('$other', $location)->setTaints(TaintKind::INPUT_HTML);
        $graph->addSource($other_source);

        $serialized = serialize($graph);
        $this->assertSame(1, substr_count($serialized, $other_source->id));

        /** @var TaintFlowGraph $unserialized */
        $unserialized = unserialize($serialized);
        $this->assertEquals($graph, $unserialized);

        $read = fn(string $property): array => (array) (fn(): mixed => $this->$property)->call($unserialized);
        $nodes = $read('nodes');

        $this->assertSame($nodes[$source->id], $read('sources')[$source->id]);
        $this->assertSame($nodes[$sink->id], $read('sinks')[$sink->id]);
        $this->assertEquals($sent, $read('generator_sent_nodes')[$sent->id]);
        $this->assertNotSame($nodes[$other_source->id], $read('sources')[$other_source->id]);
    }

    /**
     * Two files can add the same path between two nodes, changing taints differently: a flow takes either, so
     * the taint one of them keeps reaches the sink, whichever graph is merged first.
     */
    public function testPathAddedTwiceKeepsTheTaintsEitherKeeps(): void
    {
        foreach ([false, true] as $reverse_merge_order) {
            $this->assertSame(
                ['TaintedHtml'],
                $this->resolveMergedPaths(
                    [['=', TaintKind::INPUT_HTML], ['=', 0]],
                    'arg',
                    $reverse_merge_order,
                ),
            );
        }
    }

    /**
     * Two files can add paths of different types between the same nodes: a flow takes either. The source is
     * assigned to another key than the one the sink fetches: the fetch ignores it past a plain path, but not
     * past an assignment to any key, whichever graph is merged first.
     */
    public function testPathsOfDifferentTypesBetweenTheSameNodesAreBothTaken(): void
    {
        foreach ([false, true] as $reverse_merge_order) {
            $this->assertSame(
                ['TaintedHtml'],
                $this->resolveMergedPaths(
                    [['=', 0], ['arrayvalue-assignment', 0]],
                    'arrayvalue-fetch-\'key\'',
                    $reverse_merge_order,
                ),
            );
        }
    }

    /**
     * Which generators a send is linked to must not depend on the order the workers' graphs are merged in, which
     * sets the order of a node's edges. linkGeneratorSends() reaches a node here with 17 call stacks, one over
     * TaintFlowGraph::GENERATOR_SEND_STACKS, and which of them it replaces with "any call matches" decides whether
     * `other`, the generator that isn't sent to, is linked too.
     */
    public function testGeneratorSendLinksAreDeterministicAcrossMergeOrder(): void
    {
        $lines = $this->getGeneratorSendLinkLines(false);

        // the 17 generators sent to are on the lines 2 to 18, the one that isn't on the line 19
        $this->assertSame([], array_diff(range(2, 18), $lines));
        $this->assertSame($lines, $this->getGeneratorSendLinkLines(true));
    }

    /**
     * Resolves a tainted send that reaches 17 generators, 16 of them through calls of a relay function, with a sink
     * on what is sent to each. One more generator, `other`, is reachable only where linkGeneratorSends() matches any
     * call. Merges the workers' graphs in reverse order when $reverse_merge_order is true.
     *
     * @return list<int> the lines of the sinks reached, one per linked generator
     */
    private function getGeneratorSendLinkLines(bool $reverse_merge_order): array
    {
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $file_contents = "<?php\n" . str_repeat("echo \$x;\n", 20);
        $this->addFile($file_path, $file_contents);
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $storage = new FunctionStorage();
        $node = static fn(string $id, ?string $key = null): DataFlowNode
            => DataFlowNode::getForMethodReturn($id, $storage, specialization_key: $key);

        $shared = DataFlowNode::getForGlobalVariable('shared');
        $relays = 16;
        $order = range(0, $relays);

        if ($reverse_merge_order) {
            $order = array_reverse($order);
        }

        // the node every call of the shared function is reached from: its edges are added by each worker
        $graph = new TaintFlowGraph();

        foreach ($order as $i) {
            $worker = new TaintFlowGraph();
            $call = $node('root#1', "R$i");
            $worker->addNode($shared);
            $worker->addNode($call);
            $worker->addPath($shared, $call, '=');
            $graph->addGraph($worker);
        }

        $edge = static function (DataFlowNode $from, DataFlowNode $to) use ($graph): void {
            $graph->addNode($from);
            $graph->addNode($to);
            $graph->addPath($from, $to, '=');
        };

        // the sink of the generator with the index $index is on the line $index + 2 of the file
        $sink_for = static function (
            int $index,
            DataFlowNode $sent,
        ) use (
            $graph,
            $edge,
            $file_path,
            $file_contents,
        ): void {
            $start = 6 + $index * 9;
            $sink = DataFlowNode::getForTaint(
                "sink $index",
                new Raw($file_contents, $file_path, 'somefile.php', $start, $start + 4),
                TaintKind::INPUT_HTML,
            );
            $graph->addSink($sink);
            $edge($sent, $sink);
        };

        // 16 relays and 1 direct call of the shared function, each with the generator it is given
        for ($i = 0; $i <= $relays; $i++) {
            $direct = $i === $relays;
            $edge(
                $direct ? $node('pass1', 'H') : $node('relay', "A$i"),
                $node('root#1', "R$i"),
            );
            $generator = $node("gen$i");
            $sent = $node("gen$i sent");
            $graph->addNode($sent);
            $graph->addGenerator($generator, $sent);
            $sink_for($i, $sent);
            $edge($generator, $direct ? $node('pass1#1', 'H') : $node('relay#1', "A$i"));
        }

        // the relays are called through another shared function, called with the generator that isn't sent to
        $edge($node('pass1', 'I'), $node('relay'));
        $edge($node('pass1#1'), $node('pass1'));
        $edge($node('pass2', 'K'), $node('pass1#1', 'I'));
        $edge($node('pass2#1'), $node('pass2'));
        $edge($node('relay#1'), $node('pass2#1', 'K'));

        $other = $node('other');
        $other_sent = $node('other sent');
        $graph->addNode($other_sent);
        $graph->addGenerator($other, $other_sent);
        $sink_for($relays + 1, $other_sent);
        $edge($other, $node('pass2#1', 'L'));

        $send = DataFlowNode::getForTaint(
            'send',
            new Raw($file_contents, $file_path, 'somefile.php', 0, 4),
            TaintKind::INPUT_HTML,
        );
        $graph->addSource($send);
        $root = $node('root#1');
        $graph->addGeneratorSend($send, [$root->id => $root]);

        $codebase->taint_flow_graph = $graph;
        $graph->connectSinksAndSources($codebase->progress);

        $lines = [];

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->type === 'TaintedHtml') {
                    $lines[$issue->line_from] = true;
                }
            }
        }

        ksort($lines);

        return array_keys($lines);
    }

    /**
     * Resolves the merge of partial graphs, each with the source assigned to the array key 'other' of an
     * array, a path of the given type and removed taints from that array to a variable, and a path of type
     * $sink_path_type from the variable to a sink, and returns the types of the issues reported.
     *
     * @param non-empty-list<array{string, int}> $paths
     * @return list<string>
     */
    private function resolveMergedPaths(array $paths, string $sink_path_type, bool $reverse_merge_order): array
    {
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php echo $x;');
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();
        $location = new Raw('<?php echo $x;', $file_path, 'somefile.php', 6, 14);

        $partials = [];

        foreach ($paths as [$path_type, $removed_taints]) {
            $partial = new TaintFlowGraph();
            $source = DataFlowNode::getForTaint('source', $location, TaintKind::INPUT_HTML);
            $array = DataFlowNode::getForAssignment('array', $location);
            $variable = DataFlowNode::getForAssignment('$x', $location);
            $sink = DataFlowNode::getForTaint('sink', $location, TaintKind::INPUT_HTML);

            $partial->addSource($source);
            $partial->addNode($array);
            $partial->addNode($variable);
            $partial->addSink($sink);
            $partial->addPath($source, $array, 'arrayvalue-assignment-\'other\'');
            $partial->addPath($array, $variable, $path_type, 0, $removed_taints);
            $partial->addPath($variable, $sink, $sink_path_type);

            $partials[] = $partial;
        }

        if ($reverse_merge_order) {
            $partials = array_reverse($partials);
        }

        $merged = new TaintFlowGraph();

        foreach ($partials as $partial) {
            $merged->addGraph($partial);
        }

        $codebase->taint_flow_graph = $merged;
        $merged->connectSinksAndSources($codebase->progress);

        $issue_types = [];

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issue_types[] = $issue->type;
            }
        }

        return $issue_types;
    }

    /**
     * linkGeneratorSends() walks back from what a send reaches, looking for generators. It only walks the nodes a
     * generator's return node or what a generator receives flows into: from any other node it can't find one.
     */
    public function testGeneratorSendWalkSkipsNodesNoGeneratorFlowsInto(): void
    {
        $storage = new FunctionStorage();
        $node = static fn(string $id, ?string $key = null): DataFlowNode
            => DataFlowNode::getForMethodReturn($id, $storage, specialization_key: $key);

        $graph = new TaintFlowGraph();
        $edge = static function (DataFlowNode $from, DataFlowNode $to) use ($graph): void {
            $graph->addNode($from);
            $graph->addNode($to);
            $graph->addPath($from, $to, '=');
        };

        $generator = $node('gen');
        $received = $node('gen received');
        $graph->addNode($received);
        $graph->addGenerator($generator, $received);

        // the generator, and what it receives, flow into $target; so does data no generator flows into
        $edge($generator, $node('target'));
        $edge($received, $node('relay'));
        $edge($node('data'), $node('more data'));
        $edge($node('more data'), $node('target'));
        $edge($node('callee'), $node('callee', 'call'));
        $edge($node('callee', 'call'), $node('target'));

        /** @var array<string, array<string, true>> $reverse */
        $reverse = (new ReflectionMethod(TaintFlowGraph::class, 'getReverseEdges'))->invoke($graph);
        /** @var array<string, true> $reaching */
        $reaching = (new ReflectionMethod(TaintFlowGraph::class, 'getNodesReachingGeneratorSentNodes'))
            ->invoke($graph, $reverse);

        $ids = array_keys($reaching);
        sort($ids);
        $this->assertSame(['gen', 'gen received', 'relay', 'target'], $ids);
    }

    /**
     * A forked worker's graph reaches the main process serialized, with hundreds of thousands of paths on a large
     * codebase. Unserializing an object without __unserialize() also builds a table of its properties
     * (https://github.com/php/php-src/issues/10126), which takes more memory than the path itself.
     */
    public function testUnserializedPathsHaveNoPropertyTable(): void
    {
        $paths = [];
        foreach (range(1, 10_000) as $i) {
            $paths[] = new Path('arg', $i, TaintKind::INPUT_HTML);
        }

        $serialized = serialize($paths);
        unset($paths);

        $before = memory_get_usage();
        /** @var list<Path> $paths */
        $paths = unserialize($serialized);
        $bytes_per_path = (memory_get_usage() - $before) / 10_000;

        // ~590 bytes a path with a property table, ~210 without
        $this->assertLessThan(400, $bytes_per_path);
        $this->assertSame(TaintKind::INPUT_HTML, $paths[0]->added_taints);
        $this->assertSame(10_000, $paths[9_999]->length);
    }

    /**
     * A location is kept for the whole run, so a property table built while reading its compact state would stay
     * with it (https://github.com/php/php-src/issues/10126).
     */
    public function testCompactStateLeavesNoPropertyTable(): void
    {
        $locations = [];
        foreach (range(1, 10_000) as $_) {
            $locations[] = CodeLocation::fromCompactState('/a/b.php', 'b.php', 10, 100, 120, []);
        }

        $before = memory_get_usage();
        foreach ($locations as $location) {
            /** @psalm-suppress UnusedMethodCall only the memory the call leaves behind is of interest */
            $location->getCompactState();
        }
        $bytes_per_location = (memory_get_usage() - $before) / 10_000;

        // ~1336 bytes a location with a property table, 0 without
        $this->assertLessThan(100, $bytes_per_location);
    }

    public function testCompactStateReturnsTheStateItWasMadeFrom(): void
    {
        // Private, protected and public properties: their keys in (array) $this differ
        $state = [
            'end_line_number' => 12,
            'text' => 'foo',
            'docblock_start' => 90,
            'docblock_line_number' => 8,
        ];

        $location = CodeLocation::fromCompactState('/a/b.php', 'b.php', 10, 100, 120, $state);
        $this->assertSame($state, $location->getCompactState());

        $state = ['class' => Raw::class] + $state;
        $location = CodeLocation::fromCompactState('/a/b.php', 'b.php', 10, 100, 120, $state);
        $this->assertSame($state, $location->getCompactState());
    }

    /**
     * Every property but the file, raw offsets, raw line number and previous location goes in the compact state, in
     * the order of the declarations, once it differs from its value in a location made of those alone.
     */
    public function testCompactStateHoldsEveryOtherProperty(): void
    {
        $kept = ['file_path', 'file_name', 'raw_line_number', 'raw_file_start', 'raw_file_end', 'previous_location'];

        /** @var array<class-string<CodeLocation>, true> $classes */
        $classes = (new ReflectionClassConstant(CodeLocation::class, 'COMPACT_CLASSES'))->getValue();

        foreach ($classes as $class => $_) {
            $location = CodeLocation::fromCompactState(
                '/a/b.php',
                'b.php',
                10,
                100,
                120,
                $class === CodeLocation::class ? [] : ['class' => $class],
            );
            $expected = $class === CodeLocation::class ? [] : ['class' => $class];
            $this->assertSame($expected, $location->getCompactState());

            // The private properties of CodeLocation, then those a subclass declares
            $properties = (new ReflectionClass(CodeLocation::class))->getProperties();
            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== CodeLocation::class) {
                    $properties[] = $property;
                }
            }

            foreach ($properties as $index => $property) {
                $name = $property->getName();
                if ($property->isStatic() || in_array($name, $kept, true)) {
                    continue;
                }

                $type = $property->getType();
                $this->assertInstanceOf(ReflectionNamedType::class, $type);
                $value = match ($type->getName()) {
                    'int' => 1_000 + $index,
                    'bool' => true,
                    'string' => 'value of ' . $name,
                };
                $property->setValue($location, $value);
                $expected[$name] = $value;

                $state = $location->getCompactState();
                $this->assertSame($expected, $state);
                $this->assertSame(
                    (array) $location,
                    (array) CodeLocation::fromCompactState('/a/b.php', 'b.php', 10, 100, 120, $state),
                );
            }
        }
    }

    /**
     * A sink the body of a specialized function adds taints for is reported through each call to it (see
     * TaintFlowResolution::addEntrySink()). Here those flows all have the same origins, so all but the first are
     * dropped as already reported, and finding that out mustn't rebuild the trace of each, through the whole body,
     * for each of its taints: a trace for each call and taint took seconds to tens of seconds.
     */
    public function testFlowsReportedThroughManyCallsAreDroppedWithoutRebuildingTheirTraces(): void
    {
        $calls = 1_000;
        // the trace reported is longer, below Xdebug's default max nesting level of getPredecessorPath()
        $steps = 300;

        $body = '';
        for ($i = 1; $i <= $steps; $i++) {
            $body .= "    \$x$i = \$x" . ($i - 1) . " . '';\n";
        }

        $code = "<?php\n"
            . "/** @psalm-taint-source input */\n"
            . "function source(string \$s): string { return \$s; }\n"
            . "/** @psalm-taint-sink input \$s */\n"
            . "function sink(string \$s): void {}\n"
            . "/** @psalm-taint-specialize */\n"
            . "function f(string \$p): void {\n"
            . "    \$x0 = source(\$p);\n"
            . $body
            . "    sink(\$x$steps);\n"
            . "}\n"
            . "\$c = (string) \$_GET['c'];\n"
            . str_repeat("f(\$c);\n", $calls);
        // the parameter of sink()
        $sink_line = 5;

        IssueBuffer::clear();
        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $path = self::$src_dir_path . 'somefile.php';
        $this->file_provider->registerFile($path, $code);
        $codebase->addFilesToAnalyze([$path => $path]);
        $codebase->scanFiles();
        $this->project_analyzer->getConfig()->visitStubFiles($codebase);

        $graph = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph;
        (new FileAnalyzer($this->project_analyzer, $path, $codebase->config->shortenFileName($path)))
            ->analyze(new Context());

        $start = hrtime(true);
        $graph->connectSinksAndSources($codebase->progress);
        $nanoseconds = hrtime(true) - $start;

        $html_lines = [];
        $taint_issues = 0;

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->type === 'TaintedHtml') {
                    $html_lines[] = $issue->line_from;
                }

                if (str_starts_with($issue->type, 'Tainted')) {
                    $taint_issues++;
                }
            }
        }

        // the flows of the source's taints and of those the calls keep, whatever the number of calls
        $this->assertSame([$sink_line, $sink_line], $html_lines);
        $this->assertSame(2 * 21, $taint_issues);
        $this->assertLessThan(2_000_000_000, $nanoseconds);
    }

    public function testNestedTaintTrackingVerifiesIncomingPathsSourcesAndBoundaries(): void
    {
        $file_a = self::$src_dir_path . 'file_a.php';
        $file_b = self::$src_dir_path . 'file_b.php';
        $loc_a = new Raw('$a = [];', $file_a, 'file_a.php', 0, 4);
        $loc_b = new Raw('$b = [];', $file_b, 'file_b.php', 0, 4);

        $graph = new TaintFlowGraph();
        $tainted = DataFlowNode::getForAssignment('$tainted', $loc_a);
        $prior_target = DataFlowNode::getForAssignment('$prior', $loc_a);
        $prior_leaf = DataFlowNode::getForAssignment('prior_leaf', $loc_a);
        $prior_leaf_downstream = DataFlowNode::getForAssignment('$prior_leaf_down', $loc_a);
        $u1 = DataFlowNode::getForAssignment('array1', $loc_a);
        $tracked = DataFlowNode::getForAssignment('$tracked', $loc_a);
        $overwritten = DataFlowNode::getForAssignment('$overwritten', $loc_a);
        $empty_key_target = DataFlowNode::getForAssignment('$empty_key', $loc_a);
        $degenerate_key_target = DataFlowNode::getForAssignment('$degenerate_key', $loc_a);
        $int_wildcard_target = DataFlowNode::getForAssignment('$int_wildcard', $loc_a);
        $added_taint_target = DataFlowNode::getForAssignment('$added_taint', $loc_a);
        $restored_taint_target = DataFlowNode::getForAssignment('$restored_taint', $loc_a);
        $cycle_a = DataFlowNode::getForAssignment('$cycle_a', $loc_a);
        $cycle_b = DataFlowNode::getForAssignment('$cycle_b', $loc_a);
        $downstream = DataFlowNode::getForAssignment('$downstream', $loc_a);
        $source_before = DataFlowNode::getForAssignment('$src_before', $loc_a);
        $after_source_before = DataFlowNode::getForAssignment('$after_before', $loc_a);
        $u2 = DataFlowNode::getForAssignment('array2', $loc_b);
        $empty_window_target = DataFlowNode::getForAssignment('$empty_window', $loc_a);
        $u3 = DataFlowNode::getForAssignment('array3', $loc_a);
        $global = DataFlowNode::getForGlobalVariable('$g');
        $after_global = DataFlowNode::getForAssignment('$after_global', $loc_a);

        foreach ([
            $tainted,
            $prior_target,
            $prior_leaf,
            $prior_leaf_downstream,
            $u1,
            $tracked,
            $overwritten,
            $empty_key_target,
            $degenerate_key_target,
            $int_wildcard_target,
            $added_taint_target,
            $restored_taint_target,
            $cycle_a,
            $cycle_b,
            $downstream,
            $source_before,
            $after_source_before,
            $u2,
            $empty_window_target,
            $u3,
            $global,
            $after_global,
        ] as $node) {
            $graph->addNode($node);
        }

        // 1. Untracked incoming '=' recorded before markNestedTaintNode() poisons both non-leaf and leaf targets
        $graph->addPath($tainted, $prior_target, '=');
        $graph->addPath($tainted, $prior_leaf, '=');
        $graph->markNestedTaintNode($prior_leaf);
        $graph->addPath($prior_leaf, $prior_leaf_downstream, '=');
        $this->assertFalse($graph->isNestedTaintNode($prior_leaf->id));
        $this->assertFalse($graph->isNestedTaintNode($prior_leaf_downstream->id));

        $graph->markNestedTaintNode($u1);
        $graph->addPath($u1, $prior_target, '=');
        $this->assertFalse($graph->isNestedTaintNode($prior_target->id));

        // 2. Clean propagation via '=', 'arrayvalue-overwrite-*', literal-key item assignment (incl. ''), and cycles
        $graph->addPath($u1, $tracked, '=');
        $graph->addPath($tracked, $overwritten, "arrayvalue-overwrite-'k'");
        $graph->addPath($tainted, $overwritten, "arrayvalue-assignment-'k'");
        $graph->addPath($u1, $empty_key_target, '=');
        $graph->addPath($tainted, $empty_key_target, "arrayvalue-assignment-''");
        $graph->addPath($u1, $cycle_a, '=');
        $graph->addPath($cycle_a, $cycle_b, '=');
        $graph->addPath($cycle_b, $cycle_a, '=');
        $this->assertTrue($graph->isNestedTaintNode($u1->id));
        $this->assertTrue($graph->isNestedTaintNode($tracked->id));
        $this->assertTrue($graph->isNestedTaintNode($overwritten->id));
        $this->assertTrue($graph->isNestedTaintNode($empty_key_target->id));
        $this->assertTrue($graph->isNestedTaintNode($cycle_a->id));
        $this->assertTrue($graph->isNestedTaintNode($cycle_b->id));

        // Degenerate quote, integer wildcard, added_taints, and restored_taints must all reject
        $graph->addPath($u1, $degenerate_key_target, '=');
        $graph->addPath($tainted, $degenerate_key_target, "arrayvalue-assignment-'");
        $this->assertFalse($graph->isNestedTaintNode($degenerate_key_target->id));

        $graph->addPath($u1, $int_wildcard_target, '=');
        $graph->addPath($tainted, $int_wildcard_target, 'arrayvalue-assignment-#');
        $this->assertFalse($graph->isNestedTaintNode($int_wildcard_target->id));

        $graph->addPath($u1, $added_taint_target, '=', TaintKind::INPUT_HTML);
        $this->assertFalse($graph->isNestedTaintNode($added_taint_target->id));

        $graph->addPath($u1, $restored_taint_target, '=', 0, 0, 0, TaintKind::INPUT_HTML);
        $this->assertFalse($graph->isNestedTaintNode($restored_taint_target->id));

        // Poisoning one node in a cycle must reject every node reachable from it in the cycle
        $graph->addPath($tainted, $cycle_b, '=');
        $this->assertFalse($graph->isNestedTaintNode($cycle_a->id));
        $this->assertFalse($graph->isNestedTaintNode($cycle_b->id));

        // Locationless nodes (e.g. globals) never propagate nested taint tracking, even to downstream located nodes
        $graph->addPath($u1, $global, '=');
        $graph->addPath($global, $after_global, '=');
        $this->assertFalse($graph->isNestedTaintNode($global->id));
        $this->assertFalse($graph->isNestedTaintNode($after_global->id));

        // 3. Source invalidation works both before and after addPath()
        $graph->addSource($source_before);
        $graph->addPath($u1, $source_before, '=');
        $graph->addPath($source_before, $after_source_before, '=');
        $this->assertFalse($graph->isNestedTaintNode($source_before->id));
        $this->assertFalse($graph->isNestedTaintNode($after_source_before->id));

        $graph->addSource($tracked);
        $graph->addPath($tracked, $downstream, '=');
        $this->assertFalse($graph->isNestedTaintNode($tracked->id));
        $this->assertFalse($graph->isNestedTaintNode($overwritten->id));
        $this->assertFalse($graph->isNestedTaintNode($downstream->id));

        // 4. Emptying $nested_taint_nodes and switching files preserves invalidations and prior paths
        $graph->unmarkNestedTaintNode($u1);
        $graph->addPath($tainted, $empty_window_target, '=');
        $graph->markNestedTaintNode($u2);
        $graph->addPath($u2, $empty_window_target, '=');
        $this->assertTrue($graph->isNestedTaintNode($u2->id));
        $this->assertFalse($graph->isNestedTaintNode($empty_window_target->id));

        // Re-marking an explicitly invalidated node stays rejected
        $graph->markNestedTaintNode($u1);
        $this->assertFalse($graph->isNestedTaintNode($u1->id));

        // 5. A '=' back-edge onto a marked leaf permanently invalidates it even if re-marked later
        $graph->markNestedTaintNode($u3);
        $graph->addPath($tainted, $u3, '=');
        $this->assertFalse($graph->isNestedTaintNode($u3->id));
        $graph->markNestedTaintNode($u3);
        $this->assertFalse($graph->isNestedTaintNode($u3->id));
    }

    public function testNestedTaintTrackingScopesLifecycleAndSecurityInvariants(): void
    {
        $read_prop = static fn(TaintFlowGraph $g, string $prop): mixed
            => (new ReflectionProperty(TaintFlowGraph::class, $prop))->getValue($g);
        $read_array = static fn(TaintFlowGraph $g, string $prop): array => (array) $read_prop($g, $prop);

        $file_a = self::$src_dir_path . 'scoped_a.php';
        $file_b = self::$src_dir_path . 'scoped_b.php';
        $file_inc = self::$src_dir_path . 'scoped_inc.php';
        $file_trait = self::$src_dir_path . 'scoped_trait.php';
        $file_vendor = self::$src_dir_path . 'vendor_file.php';
        $loc_a = new Raw('$a = [];', $file_a, 'scoped_a.php', 0, 4);
        $loc_b = new Raw('$b = [];', $file_b, 'scoped_b.php', 0, 4);
        $loc_inc = new Raw('$i = [];', $file_inc, 'scoped_inc.php', 0, 4);
        $loc_trait = new Raw('$t = [];', $file_trait, 'scoped_trait.php', 0, 4);
        $loc_vendor = new Raw('$v = [];', $file_vendor, 'vendor_file.php', 0, 4);

        // 1. Standalone STEPS_REGEX path must keep serialization round-trip clean (no transient state mutation)
        $standalone = new TaintFlowGraph();
        $st_from = DataFlowNode::getForAssignment('$from', $loc_a);
        $st_to = DataFlowNode::getForAssignment('$to', $loc_a);
        $standalone->addNode($st_from);
        $standalone->addNode($st_to);
        $standalone->addPath($st_from, $st_to, 'arrayvalue-fetch+arrayvalue-assignment');
        $this->assertSame([], $read_prop($standalone, 'invalidated_nested_taint_nodes'));
        $this->assertEquals($standalone, unserialize(serialize($standalone)));

        // 2. Active tracking: genuine leaf creation edges vs external writes, crafted labels, self-loops, STEPS_REGEX
        $graph = new TaintFlowGraph();
        $graph->beginNestedTaintTracking($file_a);

        $tainted = DataFlowNode::getForAssignment('$tainted', $loc_a);
        $variant = DataFlowNode::getForPathVariant($tainted->id, $tainted, "arrayvalue-assignment-'k2'");
        $genuine_leaf = DataFlowNode::getForAssignment('genuine_leaf', $loc_a);
        $external_leaf = DataFlowNode::getForAssignment('external_leaf', $loc_a);
        $crafted_from = DataFlowNode::getForAssignment('x via arrayvalue-assignment', $loc_a);
        $crafted_leaf = DataFlowNode::getForAssignment('crafted_leaf', $loc_a);
        $disqualified_leaf = DataFlowNode::getForAssignment('disqualified_leaf', $loc_a);
        $disqualified_target = DataFlowNode::getForAssignment('$disqualified_target', $loc_a);
        $steps_target = DataFlowNode::getForAssignment('$steps_target', $loc_a);
        $cleared_target = DataFlowNode::getForAssignment('$cleared_target', $loc_a);

        foreach ([
            $tainted,
            $variant,
            $genuine_leaf,
            $external_leaf,
            $crafted_from,
            $crafted_leaf,
            $disqualified_leaf,
            $disqualified_target,
            $steps_target,
            $cleared_target,
        ] as $node) {
            $graph->addNode($node);
        }

        // Genuine leaf creation edges (including shared-parent path variant `=`) survive pass 1 and loop pass 2
        $graph->beginNestedTaintLeafCreation($genuine_leaf);
        $graph->addPath($tainted, $genuine_leaf, "arrayvalue-assignment-'k1'");
        $graph->addPath($variant, $genuine_leaf, '=');
        $graph->endNestedTaintLeafCreation();
        $graph->markNestedTaintNode($genuine_leaf);
        $this->assertTrue($graph->isNestedTaintNode($genuine_leaf->id));

        // Loop pass 2 re-adding genuine creation edges and re-marking must stay valid
        $graph->beginNestedTaintLeafCreation($genuine_leaf);
        $graph->addPath($variant, $genuine_leaf, '=');
        $graph->endNestedTaintLeafCreation();
        $graph->markNestedTaintNode($genuine_leaf);
        $this->assertTrue($graph->isNestedTaintNode($genuine_leaf->id));

        // External non-literal arrayvalue-assignment outside leaf creation permanently invalidates a marked leaf
        $graph->markNestedTaintNode($external_leaf);
        $this->assertTrue($graph->isNestedTaintNode($external_leaf->id));
        $graph->addPath($tainted, $external_leaf, 'arrayvalue-assignment');
        $this->assertFalse($graph->isNestedTaintNode($external_leaf->id));
        $graph->markNestedTaintNode($external_leaf);
        $this->assertFalse($graph->isNestedTaintNode($external_leaf->id));

        // Crafted node label containing " via arrayvalue-assignment" cannot bypass leaf disqualifier
        $graph->addPath($crafted_from, $crafted_leaf, '=');
        $graph->markNestedTaintNode($crafted_leaf);
        $this->assertFalse($graph->isNestedTaintNode($crafted_leaf->id));

        // Disqualifying incoming edges reject leaves and non-leaf targets under active depth > 0 tracking
        $graph->addPath($tainted, $disqualified_leaf, 'arrayvalue-assignment');
        $graph->markNestedTaintNode($disqualified_leaf);
        $this->assertFalse($graph->isNestedTaintNode($disqualified_leaf->id));

        $graph->addPath($genuine_leaf, $disqualified_target, '=', TaintKind::INPUT_HTML);
        $this->assertFalse($graph->isNestedTaintNode($disqualified_target->id));

        // Self-loops are dropped by DataFlowGraph::addPath() and must not spuriously invalidate a marked leaf
        $graph->addPath($genuine_leaf, $genuine_leaf, '=');
        $this->assertTrue($graph->isNestedTaintNode($genuine_leaf->id));

        // Tracked STEPS_REGEX path permanently invalidates target
        $graph->markNestedTaintNode($steps_target);
        $graph->addPath($tainted, $steps_target, 'arrayvalue-fetch+arrayvalue-assignment');
        $this->assertFalse($graph->isNestedTaintNode($steps_target->id));
        $graph->markNestedTaintNode($steps_target);
        $this->assertFalse($graph->isNestedTaintNode($steps_target->id));

        // 3. Nested include deferred clearing: stays valid while parent is active, cleared when parent ends
        $graph->beginNestedTaintTracking($file_inc);
        $inc_leaf = DataFlowNode::getForAssignment('inc_leaf', $loc_inc);
        $graph->addNode($inc_leaf);
        $graph->markNestedTaintNode($inc_leaf);
        $graph->endNestedTaintTracking($file_inc, false, true);
        $this->assertTrue($graph->isNestedTaintNode($inc_leaf->id));

        // End top-level $file_a: both $file_a and deferred $file_inc are cleared
        $graph->endNestedTaintTracking($file_a, false, false);
        $this->assertFalse($graph->isNestedTaintNode($genuine_leaf->id));
        $this->assertFalse($graph->isNestedTaintNode($inc_leaf->id));
        $this->assertSame([], $read_prop($graph, 'nested_taint_nodes'));
        $this->assertSame([], $read_prop($graph, 'nested_taint_incoming'));
        $this->assertSame([], $read_prop($graph, 'nested_taint_leaf_creation_edges'));

        // 4. Cross-file edges into cleared files or non-local vendor/active nodes allocate zero incoming entries
        $vendor_storage = new FunctionStorage();
        $vendor_storage->location = $loc_vendor;
        $active_storage = new FunctionStorage();
        $active_storage->location = $loc_b;
        $vendor_param = DataFlowNode::getForMethodReturn('Vendor::f', $vendor_storage);
        $active_return = DataFlowNode::getForMethodReturn('App::g', $active_storage);
        $graph->beginNestedTaintTracking($file_b);
        $b_from = DataFlowNode::getForAssignment('$b_from', $loc_b);
        $graph->addNode($b_from);
        $graph->addNode($vendor_param);
        $graph->addNode($active_return);
        $graph->addPath($b_from, $cleared_target, '=');
        $graph->addPath($b_from, $vendor_param, 'arg');
        $graph->addPath($b_from, $active_return, '=');
        $graph->endNestedTaintTracking($file_b, false, false);
        $this->assertSame([], $read_prop($graph, 'nested_taint_incoming'));
        $this->assertSame([], $read_prop($graph, 'nested_taint_nodes'));
        $this->assertArrayNotHasKey($file_b, $read_array($graph, 'invalidated_nested_taint_nodes'));
        $this->assertArrayNotHasKey($file_vendor, $read_array($graph, 'unindexed_nested_taint_files'));

        // 5. Retained trait file stays queryable after endNestedTaintTracking()
        $graph->beginNestedTaintTracking($file_trait, true);
        $trait_leaf = DataFlowNode::getForAssignment('trait_leaf', $loc_trait);
        $graph->addNode($trait_leaf);
        $graph->markNestedTaintNode($trait_leaf);
        $graph->endNestedTaintTracking($file_trait, true, false);
        $this->assertTrue($graph->isNestedTaintNode($trait_leaf->id));

        // 6. Mixed depth === 0 -> depth > 0 and addGraph() fall back to $forward_edges safely
        $mixed = new TaintFlowGraph();
        $pre_src = DataFlowNode::getForAssignment('$pre_src', $loc_a);
        $pre_leaf = DataFlowNode::getForAssignment('pre_leaf', $loc_a);
        $pre_target = DataFlowNode::getForAssignment('$pre_target', $loc_a);
        $clean_leaf = DataFlowNode::getForAssignment('clean_leaf', $loc_a);
        foreach ([$pre_src, $pre_leaf, $pre_target, $clean_leaf] as $node) {
            $mixed->addNode($node);
        }
        $mixed->addPath($pre_src, $pre_leaf, '=');
        $mixed->addPath($pre_src, $pre_target, '=');
        $mixed->beginNestedTaintTracking($file_a);
        $mixed->markNestedTaintNode($pre_leaf);
        $mixed->markNestedTaintNode($clean_leaf);
        $mixed->addPath($clean_leaf, $pre_target, '=');
        $this->assertFalse($mixed->isNestedTaintNode($pre_leaf->id));
        $this->assertFalse($mixed->isNestedTaintNode($pre_target->id));
        $this->assertTrue($mixed->isNestedTaintNode($clean_leaf->id));
        $mixed->endNestedTaintTracking($file_a, false, false);

        // Edge targeting an inactive file's local assignment node forces fallback when that file is later tracked
        $cross = new TaintFlowGraph();
        $cross_from = DataFlowNode::getForAssignment('$cross_from', $loc_a);
        $inactive_leaf = DataFlowNode::getForAssignment('inactive_leaf', $loc_b);
        $cross->addNode($cross_from);
        $cross->addNode($inactive_leaf);
        $cross->beginNestedTaintTracking($file_a);
        $cross->addPath($cross_from, $inactive_leaf, '=');
        $cross->endNestedTaintTracking($file_a, false, false);
        $cross->beginNestedTaintTracking($file_b);
        $cross->markNestedTaintNode($inactive_leaf);
        $this->assertFalse($cross->isNestedTaintNode($inactive_leaf->id));
        $cross->endNestedTaintTracking($file_b, false, false);

        // Merging another graph with edges disables incoming-index completeness
        $merged = new TaintFlowGraph();
        $merged->beginNestedTaintTracking($file_a);
        $m_src = DataFlowNode::getForAssignment('$m_src', $loc_a);
        $m_leaf = DataFlowNode::getForAssignment('m_leaf', $loc_a);
        $other = new TaintFlowGraph();
        $other->addNode($m_src);
        $other->addNode($m_leaf);
        $other->addPath($m_src, $m_leaf, '=');
        $merged->addGraph($other);
        $merged->markNestedTaintNode($m_leaf);
        $this->assertFalse($merged->isNestedTaintNode($m_leaf->id));
        $merged->endNestedTaintTracking($file_a, false, false);

        // Merging edges targeting an ALREADY-marked leaf must invalidate that pre-marked leaf
        $merged_pre = new TaintFlowGraph();
        $merged_pre->beginNestedTaintTracking($file_a);
        $merged_pre->addNode($m_leaf);
        $merged_pre->markNestedTaintNode($m_leaf);
        $this->assertTrue($merged_pre->isNestedTaintNode($m_leaf->id));
        $merged_pre->addGraph($other);
        $this->assertFalse($merged_pre->isNestedTaintNode($m_leaf->id));
        $merged_pre->endNestedTaintTracking($file_a, false, false);

        // 7. Post-tracked serialization strips all transient nested-taint fields cleanly
        /** @var TaintFlowGraph $unserialized_graph */
        $unserialized_graph = unserialize(serialize($graph));
        $this->assertSame([], $read_prop($unserialized_graph, 'nested_taint_nodes'));
        $this->assertSame([], $read_prop($unserialized_graph, 'cleared_nested_taint_files'));
        $this->assertSame([], $read_prop($unserialized_graph, 'disqualified_nested_taint_leaves'));
        $this->assertSame([], $read_prop($unserialized_graph, 'reentered_indexed_nested_taint_files'));
        $this->assertSame([], $read_prop($unserialized_graph, 'cross_scope_nested_taint_candidates'));
        $this->assertSame([], $read_prop($unserialized_graph, 'preserved_nested_taint_nodes'));
        $this->assertSame([], $read_prop($unserialized_graph, 'preserved_nested_taint_leaves'));
        $this->assertSame([], $read_prop($unserialized_graph, 'retained_nested_taint_files'));
        $this->assertSame([], $read_prop($unserialized_graph, 'invalidated_nested_taint_nodes'));
        $this->assertSame(0, $read_prop($unserialized_graph, 'nested_taint_tracking_depth'));
        $this->assertFalse($read_prop($unserialized_graph, 'nested_taint_incoming_complete'));
        $this->assertNull($read_prop($unserialized_graph, 'nested_taint_body_suffix'));
        $this->assertSame([], $read_prop($unserialized_graph, 'nested_taint_body_suffix_stack'));
    }

    public function testNestedTaintTrackingInheritedScopesAndReentry(): void
    {
        $read_prop = static fn(TaintFlowGraph $g, string $prop): mixed => (
            new ReflectionProperty(TaintFlowGraph::class, $prop)
        )->getValue($g);

        // 1. Inherited-body scope isolates from declaring file (whether unanalyzed or cleared) and frees cleanly
        $inh = new TaintFlowGraph();
        $inh_base = self::$src_dir_path . 'inh_base.php';
        $inh_child = self::$src_dir_path . 'inh_child.php';
        $loc_inh_base = new Raw('$x = [];', $inh_base, 'inh_base.php', 0, 4);
        $inh->beginNestedTaintTracking($inh_child);
        $inh->beginNestedTaintTracking($inh_base, false, ' for Child');
        $inh_leaf = DataFlowNode::getForAssignment('inh_leaf', $loc_inh_base);
        $inh_var = DataFlowNode::getForAssignment('$inh_var', $loc_inh_base);
        $inh->addNode($inh_leaf);
        $inh->addNode($inh_var);
        $inh->markNestedTaintNode($inh_leaf);
        $inh->addPath($inh_leaf, $inh_var, '=');
        $this->assertTrue($inh->isNestedTaintNode($inh_var->id));
        // Nested recursive entry on the same inherited scope must keep tracking active until outer exits
        $inh->beginNestedTaintTracking($inh_base, false, ' for Child');
        $inh->endNestedTaintTracking($inh_base, false, false, ' for Child');
        $this->assertTrue($inh->isNestedTaintNode($inh_var->id));
        $inh->endNestedTaintTracking($inh_base, false, false, ' for Child');
        $inh->endNestedTaintTracking($inh_child, false, false);
        /** @var array<string, mixed> $unindexed_inh */
        $unindexed_inh = $read_prop($inh, 'unindexed_nested_taint_files');
        /** @var array<string, mixed> $cleared_inh */
        $cleared_inh = $read_prop($inh, 'cleared_nested_taint_files');
        $this->assertArrayNotHasKey($inh_base, $unindexed_inh);
        $this->assertArrayNotHasKey($inh_base, $cleared_inh);
        $this->assertSame([], $read_prop($inh, 'nested_taint_nodes'));
        $this->assertSame([], $read_prop($inh, 'nested_taint_incoming'));
        $this->assertSame([], $read_prop($inh, 'invalidated_nested_taint_nodes'));

        // 2. Re-entering a cleared file tracks clean arrays while preserving pass-1 explicit invalidations and edges
        $file_a = self::$src_dir_path . 'reinc_a.php';
        $file_b = self::$src_dir_path . 'reinc_b.php';
        $loc_a = new Raw('$x = [];', $file_a, 'reinc_a.php', 0, 4);
        $tainted = DataFlowNode::getForAssignment('$tainted', $loc_a);

        $reinc = new TaintFlowGraph();
        $reinc->beginNestedTaintTracking($file_a);
        $re_clean = DataFlowNode::getForAssignment('re_clean', $loc_a);
        $re_unmarked = DataFlowNode::getForAssignment('$re_unmarked', $loc_a);
        $re_prior = DataFlowNode::getForAssignment('re_prior', $loc_a);
        foreach ([$re_clean, $re_unmarked, $re_prior, $tainted] as $node) {
            $reinc->addNode($node);
        }
        $reinc->markNestedTaintNode($re_clean);
        $reinc->addPath($re_clean, $re_unmarked, '=');
        $reinc->unmarkNestedTaintNode($re_unmarked);
        $reinc->addPath($tainted, $re_prior, '=');
        $reinc->endNestedTaintTracking($file_a, false, false);

        $reinc->beginNestedTaintTracking($file_b);
        $reinc->beginNestedTaintTracking($file_a);
        $reinc->markNestedTaintNode($re_clean);
        $reinc->markNestedTaintNode($re_prior);
        $this->assertTrue($reinc->isNestedTaintNode($re_clean->id));
        $this->assertFalse($reinc->isNestedTaintNode($re_unmarked->id));
        $this->assertFalse($reinc->isNestedTaintNode($re_prior->id));
        $reinc->endNestedTaintTracking($file_a, false, true);
        // Deferred included file remains queryable until enclosing file ends
        $this->assertTrue($reinc->isNestedTaintNode($re_clean->id));
        $reinc->endNestedTaintTracking($file_b, false, false);
    }

    public function testNestedTaintTrackingIgnoresNonLocalNodeIds(): void
    {
        $file_a = self::$src_dir_path . 'non_local_a.php';
        $loc_a = new Raw('$x = [];', $file_a, 'non_local_a.php', 0, 4);
        $crafted_dir = self::$src_dir_path . 'dir from old/app.php';
        $crafted_loc = new Raw('$x = 1;', $crafted_dir, 'dir from old/app.php', 0, 4);
        $vendor_storage = new FunctionStorage();
        $vendor_storage->location = new Raw('function h() {}', self::$src_dir_path . 'vendor.php', 'vendor.php', 0, 15);

        $tainted = DataFlowNode::getForAssignment('$tainted', $loc_a);
        $local_leaf = DataFlowNode::getForAssignment('array', $loc_a);
        $spec_node = DataFlowNode::getForMethodReturn('Vendor::h', $vendor_storage, $crafted_loc);
        $closure_node = DataFlowNode::getForMethodReturn('dir from old/app.php:1:1:-:closure', $vendor_storage);
        $closure_arg = DataFlowNode::getForMethodReturn('dir from old/app.php:1:1:-:closure#1', $vendor_storage);
        $narrowed_vendor = DataFlowNode::getForNarrowingAway(
            DataFlowNode::getForMethodReturn('Vendor::k', $vendor_storage),
            TaintKind::INPUT_HTML,
        );
        $arg_key_node = DataFlowNode::getForArgumentKey(
            DataFlowNode::getForMethodArgument('Vendor::h', 0, $vendor_storage),
            'a from b',
            0,
        );
        $ret_key_node = DataFlowNode::getForReturnKey(
            DataFlowNode::getForMethodReturn('Vendor::h', $vendor_storage),
            ['a from b'],
        );
        $path_variant_node = DataFlowNode::getForPathVariant(
            "array['a'] from " . $file_a . ':1-2',
            $local_leaf,
            "arrayvalue-assignment-'a'",
        );
        $this_in_node = DataFlowNode::getForAssignment('$this in Vendor::h', $loc_a);
        $this_out_node = DataFlowNode::getForAssignment('$this out of Vendor::h', $loc_a);
        $narrowed_local = DataFlowNode::getForNarrowingToScalar($local_leaf);
        $key_removed_local = DataFlowNode::getForKeyRemoval($local_leaf, $tainted);

        $this->assertTrue(DataFlowNode::isLocalAssignmentId($local_leaf->id));
        $this->assertTrue(DataFlowNode::isLocalAssignmentId($narrowed_local->id));
        $this->assertTrue(DataFlowNode::isLocalAssignmentId($key_removed_local->id));

        $non_local_nodes = [
            $spec_node,
            $closure_node,
            $closure_arg,
            $narrowed_vendor,
            $arg_key_node,
            $ret_key_node,
            $path_variant_node,
            $this_in_node,
            $this_out_node,
        ];
        foreach ($non_local_nodes as $non_local) {
            $this->assertFalse(DataFlowNode::isLocalAssignmentId($non_local->id));
        }

        $crafted_graph = new TaintFlowGraph();
        $crafted_graph->beginNestedTaintTracking($file_a);
        $crafted_graph->addNode($tainted);
        foreach ($non_local_nodes as $non_local) {
            $crafted_graph->addNode($non_local);
            $crafted_graph->addPath($tainted, $non_local, '=');
        }
        $crafted_graph->endNestedTaintTracking($file_a, false, false);

        $this->assertSame(
            [],
            (new ReflectionProperty(TaintFlowGraph::class, 'unindexed_nested_taint_files'))->getValue($crafted_graph),
        );
        $this->assertSame(
            [],
            (new ReflectionProperty(TaintFlowGraph::class, 'disqualified_nested_taint_leaves'))->getValue(
                $crafted_graph,
            ),
        );
    }

    public function testNestedTaintTrackingWorksForInheritedMethodBodiesInBothFileOrders(): void
    {
        foreach ([false, true] as $child_first) {
            IssueBuffer::clear();
            $this->project_analyzer->trackTaintedInputs();
            $codebase = $this->project_analyzer->getCodebase();
            $codebase->config->throw_exception = false;
            $codebase->analysis_php_version_id = 8_01_00;

            $base_path = self::$src_dir_path . 'Base_' . ($child_first ? '1' : '0') . '.php';
            $child_path = self::$src_dir_path . 'Child_' . ($child_first ? '1' : '0') . '.php';
            $ns = 'InhNestedTaint' . ($child_first ? 'One' : 'Zero');

            $this->addFile($base_path, "<?php\nnamespace {$ns};\nclass Base {\n"
                . "    public function runSafe(): void {\n"
                . "        \$a = ['tainted' => (string) \$_GET['x'], 'safe' => 'ok'];\n"
                . "        \$b = [...\$a];\n"
                . "        echo \$b['safe'];\n"
                . "    }\n"
                . "    public function runTainted(): void {\n"
                . "        \$a = ['tainted' => (string) \$_GET['y'], 'safe' => 'ok'];\n"
                . "        \$b = [...\$a];\n"
                . "        echo \$b['tainted'];\n"
                . "    }\n}\n");
            $this->addFile($child_path, "<?php\nnamespace {$ns};\nclass Child extends Base {}\n"
                . "(new Child())->runSafe();\n(new Child())->runTainted();\n");

            $codebase->addFilesToAnalyze([$base_path => $base_path, $child_path => $child_path]);
            $codebase->scanFiles();

            $graph = new TaintFlowGraph();
            $codebase->taint_flow_graph = $graph;
            $order = $child_first ? [$child_path, $base_path] : [$base_path, $child_path];

            foreach ($order as $path) {
                (new FileAnalyzer($this->project_analyzer, $path, $codebase->config->shortenFileName($path)))
                    ->analyze(new Context());
            }

            $this->assertSame(
                [],
                (new ReflectionProperty(TaintFlowGraph::class, 'unindexed_nested_taint_files'))->getValue($graph),
            );

            $graph->connectSinksAndSources($codebase->progress);
            $taint_snippets = [];
            $unpack_errors = [];
            foreach (IssueBuffer::getIssuesData() as $file_issues) {
                foreach ($file_issues as $issue) {
                    if (str_starts_with($issue->type, 'Tainted')) {
                        $taint_snippets[] = $issue->snippet;
                    } elseif ($issue->type === 'DuplicateArrayKey' || $issue->type === 'EmptyArrayAccess') {
                        $unpack_errors[] = $issue->type;
                    }
                }
            }

            $this->assertSame([], $unpack_errors);
            $this->assertNotSame([], $taint_snippets);
            foreach ($taint_snippets as $snippet) {
                $this->assertTrue(str_contains($snippet, "\$b['tainted']"));
            }
        }
    }

    public function testNestedTaintTrackingWorksWhenClearedFileIsLaterIncluded(): void
    {
        IssueBuffer::clear();
        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->analysis_php_version_id = 8_01_00;

        $inc_path = self::$src_dir_path . 'a_reinc_nested.php';
        $main_path = self::$src_dir_path . 'z_reinc_main.php';

        $this->addFile($inc_path, "<?php\n"
            . "\$a = ['tainted' => (string) \$_GET['x'], 'safe' => 'ok'];\n"
            . "\$b = [...\$a];\n"
            . "echo \$b['safe'];\n");
        $this->addFile($main_path, "<?php\n"
            . "require " . var_export($inc_path, true) . ";\n"
            . "\$c = [...\$a];\n"
            . "echo \$c['safe'];\n"
            . "if ((bool) \$_GET['flag']) { echo \$c['tainted']; }\n");

        $codebase->addFilesToAnalyze([$inc_path => $inc_path, $main_path => $main_path]);
        $codebase->scanFiles();

        $graph = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph;

        // Analyze included file at top level first (clears it), then main file which requires it
        (new FileAnalyzer($this->project_analyzer, $inc_path, $codebase->config->shortenFileName($inc_path)))
            ->analyze(new Context());
        (new FileAnalyzer($this->project_analyzer, $main_path, $codebase->config->shortenFileName($main_path)))
            ->analyze(new Context());

        $graph->connectSinksAndSources($codebase->progress);
        $taint_snippets = [];
        $unpack_errors = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if (str_starts_with($issue->type, 'Tainted')) {
                    $taint_snippets[] = $issue->snippet;
                } elseif ($issue->type === 'DuplicateArrayKey' || $issue->type === 'EmptyArrayAccess') {
                    $unpack_errors[] = $issue->type;
                }
            }
        }

        $this->assertSame([], $unpack_errors);
        $this->assertNotSame([], $taint_snippets);
        foreach ($taint_snippets as $snippet) {
            $this->assertTrue(str_contains($snippet, "\$c['tainted']"));
        }
    }

    public function testNestedTaintTrackingReincludedFileWithDifferentCallersAndInheritedScopes(): void
    {
        // 1. Shared file required by two callers with distinct tainted $x parent nodes must not false-positive
        IssueBuffer::clear();
        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->analysis_php_version_id = 8_01_00;

        $shared = self::$src_dir_path . 'shared_reinc_callers.php';
        $caller1 = self::$src_dir_path . 'caller1_reinc.php';
        $caller2 = self::$src_dir_path . 'caller2_reinc.php';

        $this->addFile($shared, "<?php\n/** @var string \$x */\n"
            . "\$a = ['tainted' => \$x, 'safe' => 'ok'];\n"
            . "\$b = [...\$a];\n"
            . "echo \$b['safe'];\n");
        $this->addFile($caller1, "<?php\n\$x = (string) \$_GET['a'];\nrequire "
            . var_export($shared, true) . ";\n");
        $this->addFile($caller2, "<?php\n\$x = (string) \$_GET['b'];\nrequire "
            . var_export($shared, true) . ";\n");

        $codebase->addFilesToAnalyze([$shared => $shared, $caller1 => $caller1, $caller2 => $caller2]);
        $codebase->scanFiles();

        $graph = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph;
        foreach ([$caller1, $caller2] as $path) {
            (new FileAnalyzer($this->project_analyzer, $path, $codebase->config->shortenFileName($path)))
                ->analyze(new Context());
        }

        $graph->connectSinksAndSources($codebase->progress);
        $this->assertSame([], $this->collectTaintAndUnpackIssues());

        // 1b. Two callers passing a tainted array variable into a shared file must preserve cross-scope precision
        IssueBuffer::clear();
        $shared_arr = self::$src_dir_path . 'shared_reinc_arr.php';
        $arr_caller1 = self::$src_dir_path . 'arr_caller1_reinc.php';
        $arr_caller2 = self::$src_dir_path . 'arr_caller2_reinc.php';

        $this->addFile($shared_arr, "<?php\n"
            . "\$local = \$arr;\n"
            . "\$copy = [...\$local];\n"
            . "echo \$copy['safe'];\n");
        $this->addFile($arr_caller1, "<?php\n\$arr = ['a' => (string) \$_GET['a'], 'safe' => 'ok'];\nrequire "
            . var_export($shared_arr, true) . ";\n");
        $this->addFile($arr_caller2, "<?php\n\$arr = ['a' => (string) \$_GET['b'], 'safe' => 'ok'];\nrequire "
            . var_export($shared_arr, true) . ";\n");

        $codebase->addFilesToAnalyze([
            $shared_arr => $shared_arr,
            $arr_caller1 => $arr_caller1,
            $arr_caller2 => $arr_caller2,
        ]);
        $codebase->scanFiles();

        $graph_arr = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph_arr;
        foreach ([$arr_caller1, $arr_caller2] as $path) {
            (new FileAnalyzer($this->project_analyzer, $path, $codebase->config->shortenFileName($path)))
                ->analyze(new Context());
        }

        $graph_arr->connectSinksAndSources($codebase->progress);
        $this->assertSame([], $this->collectTaintAndUnpackIssues());

        // 1c. Two callers tainting different keys of an array literal in a shared file keep pass-1 clean leaves
        IssueBuffer::clear();
        $shared_keys = self::$src_dir_path . 'shared_reinc_keys.php';
        $keys_caller1 = self::$src_dir_path . 'keys_caller1_reinc.php';
        $keys_caller2 = self::$src_dir_path . 'keys_caller2_reinc.php';

        $this->addFile($shared_keys, "<?php\n/** @var string \$x *//** @var string \$y */\n"
            . "\$arr = ['a' => \$x, 'b' => \$y, 'safe' => 'ok'];\n"
            . "\$copy = [...\$arr];\n"
            . "echo \$copy['safe'];\n");
        $this->addFile($keys_caller1, "<?php\n\$x = (string) \$_GET['a'];\n\$y = 'ok';\nrequire "
            . var_export($shared_keys, true) . ";\n");
        $this->addFile($keys_caller2, "<?php\n\$x = 'ok';\n\$y = (string) \$_GET['b'];\nrequire "
            . var_export($shared_keys, true) . ";\n");

        $codebase->addFilesToAnalyze([
            $shared_keys => $shared_keys,
            $keys_caller1 => $keys_caller1,
            $keys_caller2 => $keys_caller2,
        ]);
        $codebase->scanFiles();

        $graph_keys = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph_keys;
        foreach ([$keys_caller1, $keys_caller2] as $path) {
            (new FileAnalyzer($this->project_analyzer, $path, $codebase->config->shortenFileName($path)))
                ->analyze(new Context());
        }

        $graph_keys->connectSinksAndSources($codebase->progress);
        $this->assertSame([], $this->collectTaintAndUnpackIssues());

        // 2. Shared file required by two inherited methods of the same subclass keeps pass-1 unkeyed
        //    taint across scope clearing even when pass 2 alone is clean and only pass 2 echoes $c['b']
        IssueBuffer::clear();
        $shared_inh = self::$src_dir_path . 'shared_inh_reinc.php';
        $base_inh = self::$src_dir_path . 'base_inh_reinc.php';
        $child1 = self::$src_dir_path . 'child1_inh_reinc.php';
        $child2 = self::$src_dir_path . 'child2_inh_reinc.php';

        $this->addFile($shared_inh, "<?php\n"
            . "\$clean = htmlentities((string) \$_GET['y']);\n"
            . "\$a = ['a' => \$clean, 'b' => htmlentities((string) \$_GET['z'])];\n"
            . "\$a[\$key] = \$val;\n");
        $this->addFile($base_inh, "<?php\nnamespace InhReincSoundness;\nclass Base {\n"
            . "    public function m1(): void { \$key = (string) \$_GET['k']; \$val = (string) \$_GET['x']; require "
            . var_export($shared_inh, true) . "; }\n"
            . "    public function m2(): void { \$key = 'c'; \$val = 'safe'; require "
            . var_export($shared_inh, true) . "; \$c = [...\$a]; echo \$c['b']; }\n}\n");
        $this->addFile($child1, "<?php\nnamespace InhReincSoundness;\nclass Child extends Base {}\n"
            . "(new Child())->m1();\n");
        $this->addFile($child2, "<?php\nnamespace InhReincSoundness;\n(new Child())->m2();\n");

        $codebase->addFilesToAnalyze([
            $shared_inh => $shared_inh,
            $base_inh => $base_inh,
            $child1 => $child1,
            $child2 => $child2,
        ]);
        $codebase->scanFiles();

        // Control: analyzing pass 2 alone has zero taint issues
        $graph_alone = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph_alone;
        (new FileAnalyzer($this->project_analyzer, $child2, $codebase->config->shortenFileName($child2)))
            ->analyze(new Context());
        $graph_alone->connectSinksAndSources($codebase->progress);
        $this->assertSame([], $this->collectTaintAndUnpackIssues());

        // Combined: pass 1 (0 sinks) + pass 2 (1 sink) must report pass-1 unkeyed taint on $c['b']
        IssueBuffer::clear();
        $graph2 = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph2;
        $sinks_prop = new ReflectionProperty(TaintFlowGraph::class, 'sinks');

        (new FileAnalyzer($this->project_analyzer, $child1, $codebase->config->shortenFileName($child1)))
            ->analyze(new Context());
        /** @var array<string, mixed> $sinks_after_pass1 */
        $sinks_after_pass1 = $sinks_prop->getValue($graph2);
        $this->assertCount(0, $sinks_after_pass1);

        (new FileAnalyzer($this->project_analyzer, $child2, $codebase->config->shortenFileName($child2)))
            ->analyze(new Context());
        /** @var array<string, mixed> $sinks_after_pass2 */
        $sinks_after_pass2 = $sinks_prop->getValue($graph2);
        $this->assertCount(1, $sinks_after_pass2);

        /** @var array<string, bool> $cleared_map */
        $cleared_map = (new ReflectionProperty(TaintFlowGraph::class, 'cleared_nested_taint_files'))
            ->getValue($graph2);
        $this->assertTrue(
            $cleared_map[$shared_inh . "\0 for InhReincSoundness\\Child"] ?? null,
        );

        $graph2->connectSinksAndSources($codebase->progress);
        $this->assertSame(['TaintedHtml', 'TaintedTextWithQuotes'], $this->collectTaintAndUnpackIssues());

        // connectSinksAndSources() frees all transient nested-taint tracking maps before resolution
        foreach ([
            'cleared_nested_taint_files',
            'disqualified_nested_taint_leaves',
            'invalidated_nested_taint_nodes',
            'preserved_nested_taint_nodes',
            'preserved_nested_taint_leaves',
            'retained_nested_taint_files',
        ] as $transient_prop) {
            $this->assertSame(
                [],
                (new ReflectionProperty(TaintFlowGraph::class, $transient_prop))->getValue($graph2),
            );
        }

        // 3. Direct graph check: inherited-body pending scope clear preserves invalidation & leaf
        // disqualification for keyed array['...'] leaves, lazily rebuilds incoming index on re-entry,
        // and never retains per-subclass trait scopes inside inherited method bodies
        $graph3 = new TaintFlowGraph();
        $base_path = self::$src_dir_path . 'base_pending_scope.php';
        $inc_path = self::$src_dir_path . 'inc_pending_scope.php';
        $trait_path = self::$src_dir_path . 'trait_pending_scope.php';
        $c1_loc = new Raw('$x = 1;', self::$src_dir_path . 'c1.php', 'c1.php', 0, 7);
        $c2_loc = new Raw('$x = 2;', self::$src_dir_path . 'c2.php', 'c2.php', 0, 7);
        $inc_loc_clean = new Raw("['a' => \$x]", $inc_path, 'inc_pending_scope.php', 0, 11);
        $inc_loc_dirty = new Raw("['b' => \$x]", $inc_path, 'inc_pending_scope.php', 12, 23);
        $inc_loc_var = new Raw('$a', $inc_path, 'inc_pending_scope.php', 24, 26);
        $inc_loc_copy = new Raw('$copy', $inc_path, 'inc_pending_scope.php', 27, 32);

        $x1 = DataFlowNode::getForAssignment('$x', $c1_loc);
        $x2 = DataFlowNode::getForAssignment('$x', $c2_loc);
        $evil = DataFlowNode::getForAssignment('$evil', $c1_loc);
        $leaf_clean = DataFlowNode::getForAssignment("array['a']", $inc_loc_clean);
        $leaf_dirty = DataFlowNode::getForAssignment("array['b']", $inc_loc_dirty);
        $var_node = DataFlowNode::getForAssignment('$a', $inc_loc_var);
        $copy_node = DataFlowNode::getForAssignment('$copy', $inc_loc_copy);

        foreach ([$x1, $x2, $evil, $leaf_clean, $leaf_dirty, $var_node, $copy_node] as $n) {
            $graph3->addNode($n);
        }

        // Pass 1 inside inherited body scope for Sub (including a trait scope that must not be retained)
        $graph3->beginNestedTaintTracking($base_path, false, ' for Sub');
        $graph3->beginNestedTaintTracking($trait_path, true);
        $graph3->endNestedTaintTracking($trait_path, true, false);
        $graph3->beginNestedTaintTracking($inc_path, false);

        $graph3->beginNestedTaintLeafCreation($leaf_clean);
        $graph3->addPath($x1, $leaf_clean, "arrayvalue-assignment-'a'");
        $graph3->endNestedTaintLeafCreation();
        $graph3->markNestedTaintNode($leaf_clean);
        $this->assertTrue($graph3->isNestedTaintNode($leaf_clean->id));

        $graph3->beginNestedTaintLeafCreation($leaf_dirty);
        $graph3->addPath($x1, $leaf_dirty, "arrayvalue-assignment-'b'");
        $graph3->endNestedTaintLeafCreation();
        $graph3->addPath($evil, $leaf_dirty, 'arrayvalue-assignment');
        $graph3->markNestedTaintNode($leaf_dirty);
        $this->assertFalse($graph3->isNestedTaintNode($leaf_dirty->id));

        $graph3->addPath($leaf_clean, $var_node, '=');
        $graph3->unmarkNestedTaintNode($var_node);
        $this->assertFalse($graph3->isNestedTaintNode($var_node->id));
        $graph3->addPath($leaf_clean, $copy_node, '=');
        $this->assertTrue($graph3->isNestedTaintNode($copy_node->id));

        $graph3->endNestedTaintTracking($inc_path, false, true);
        $graph3->endNestedTaintTracking($base_path, false, false, ' for Sub');

        $inc_scope = $inc_path . "\0 for Sub";
        /** @var array<string, bool> $cleared3 */
        $cleared3 = (new ReflectionProperty(TaintFlowGraph::class, 'cleared_nested_taint_files'))
            ->getValue($graph3);
        $this->assertTrue($cleared3[$inc_scope] ?? null);
        $this->assertSame(
            [],
            (new ReflectionProperty(TaintFlowGraph::class, 'retained_nested_taint_files'))->getValue($graph3),
        );

        // Pass 2 inside another inherited method of Sub re-including the same file
        $graph3->beginNestedTaintTracking($base_path, false, ' for Sub');
        $graph3->beginNestedTaintTracking($inc_path, false);

        $unindexed_prop = new ReflectionProperty(TaintFlowGraph::class, 'unindexed_nested_taint_files');
        /** @var array<string, true> $unindexed_before */
        $unindexed_before = $unindexed_prop->getValue($graph3);
        $this->assertArrayHasKey($inc_scope, $unindexed_before);

        $graph3->beginNestedTaintLeafCreation($leaf_clean);
        $graph3->addPath($x2, $leaf_clean, "arrayvalue-assignment-'a'");
        $graph3->endNestedTaintLeafCreation();
        $graph3->markNestedTaintNode($leaf_clean);
        $this->assertTrue($graph3->isNestedTaintNode($leaf_clean->id));

        $graph3->beginNestedTaintLeafCreation($leaf_dirty);
        $graph3->addPath($x2, $leaf_dirty, "arrayvalue-assignment-'b'");
        $graph3->endNestedTaintLeafCreation();
        $graph3->markNestedTaintNode($leaf_dirty);
        $this->assertFalse($graph3->isNestedTaintNode($leaf_dirty->id));

        $graph3->addPath($leaf_clean, $var_node, '=');
        $this->assertFalse($graph3->isNestedTaintNode($var_node->id));

        // First non-leaf query triggers one-time lazy incoming-index rebuild and clears unindexed flag
        $graph3->addPath($leaf_clean, $copy_node, '=');
        $this->assertTrue($graph3->isNestedTaintNode($copy_node->id));
        /** @var array<string, true> $unindexed_after */
        $unindexed_after = $unindexed_prop->getValue($graph3);
        $this->assertArrayNotHasKey($inc_scope, $unindexed_after);

        $graph3->endNestedTaintTracking($inc_path, false, true);
        $graph3->endNestedTaintTracking($base_path, false, false, ' for Sub');
    }

    public function testNestedTaintPreservedCrossScopeSoundnessAndInvalidation(): void
    {
        // 1. Transitive cross-scope array flow: caller1 passes helper's $h into shared, then caller2
        //    re-enters helper with an unkeyed tainted assignment into $h and echoes $copy['b'] in shared.
        //    caller1's $arr must not be preserved across scope clear because its proof depends on helper.
        IssueBuffer::clear();
        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->analysis_php_version_id = 8_01_00;

        $helper = self::$src_dir_path . 'helper_transitive_preserve.php';
        $shared = self::$src_dir_path . 'shared_transitive_preserve.php';
        $caller1 = self::$src_dir_path . 'caller1_transitive_preserve.php';
        $caller2 = self::$src_dir_path . 'caller2_transitive_preserve.php';

        $this->addFile($helper, "<?php\n"
            . "\$clean = htmlentities((string) \$_GET['y']);\n"
            . "\$h = ['a' => \$clean, 'b' => htmlentities((string) \$_GET['z'])];\n"
            . "\$h[\$key] = \$val;\n");
        $this->addFile($shared, "<?php\n"
            . "\$local = \$arr;\n"
            . "if (\$do_echo) {\n"
            . "    \$copy = [...\$local];\n"
            . "    echo \$copy['b'];\n"
            . "}\n");
        $this->addFile($caller1, "<?php\n"
            . "\$key = 'c';\n"
            . "\$val = 'safe';\n"
            . "require " . var_export($helper, true) . ";\n"
            . "\$arr = \$h;\n"
            . "\$do_echo = false;\n"
            . "require " . var_export($shared, true) . ";\n");
        $this->addFile($caller2, "<?php\n"
            . "\$key = (string) \$_GET['k'];\n"
            . "\$val = (string) \$_GET['x'];\n"
            . "require " . var_export($helper, true) . ";\n"
            . "\$arr = ['a' => htmlentities((string) \$_GET['y']), 'b' => htmlentities((string) \$_GET['z'])];\n"
            . "\$do_echo = true;\n"
            . "require " . var_export($shared, true) . ";\n");

        $codebase->addFilesToAnalyze([
            $helper => $helper,
            $shared => $shared,
            $caller1 => $caller1,
            $caller2 => $caller2,
        ]);
        $codebase->scanFiles();

        // Control: analyzing caller2 alone is clean (zero taint issues)
        $graph_alone = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph_alone;
        (new FileAnalyzer($this->project_analyzer, $caller2, $codebase->config->shortenFileName($caller2)))
            ->analyze(new Context());
        $graph_alone->connectSinksAndSources($codebase->progress);
        $this->assertSame([], $this->collectTaintAndUnpackIssues());

        // Combined: pass 1 + pass 2 must report the live transitive taint path through helper -> caller1 -> shared
        IssueBuffer::clear();
        $graph = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph;
        foreach ([$caller1, $caller2] as $path) {
            (new FileAnalyzer($this->project_analyzer, $path, $codebase->config->shortenFileName($path)))
                ->analyze(new Context());
        }
        $graph->connectSinksAndSources($codebase->progress);
        $this->assertSame(['TaintedHtml', 'TaintedTextWithQuotes'], $this->collectTaintAndUnpackIssues());

        // 2. Direct invalidation checks for preserved nodes, addSource(), unmarkNestedTaintNode(), and addGraph()
        $scope_a = self::$src_dir_path . 'preserve_inv_a.php';
        $scope_b = self::$src_dir_path . 'preserve_inv_b.php';
        $scope_inactive = self::$src_dir_path . 'preserve_inv_inactive.php';
        $loc_a1 = new Raw("['a' => 1]", $scope_a, 'preserve_inv_a.php', 0, 10);
        $loc_a2 = new Raw('$arr', $scope_a, 'preserve_inv_a.php', 12, 16);
        $loc_b = new Raw('$local', $scope_b, 'preserve_inv_b.php', 0, 6);
        $loc_inactive = new Raw("['k' => 1]", $scope_inactive, 'preserve_inv_inactive.php', 0, 10);

        $build_preserved = static function () use (
            $scope_a,
            $scope_b,
            $loc_a1,
            $loc_a2,
            $loc_b,
        ): array {
            $g = new TaintFlowGraph();
            $leaf = DataFlowNode::getForAssignment('array', $loc_a1);
            $arr = DataFlowNode::getForAssignment('$arr', $loc_a2);
            $local = DataFlowNode::getForAssignment('$local', $loc_b);
            foreach ([$leaf, $arr, $local] as $n) {
                $g->addNode($n);
            }

            $g->beginNestedTaintTracking($scope_a);
            $g->markNestedTaintNode($leaf);
            $g->addPath($leaf, $arr, '=');
            $g->beginNestedTaintTracking($scope_b);
            $g->addPath($arr, $local, '=');
            $g->endNestedTaintTracking($scope_b, false, true, null, true);
            $g->endNestedTaintTracking($scope_a, false, false);

            return [$g, $leaf, $arr];
        };

        // 2a. addSource() on ancestor leaf invalidates downstream preserved node
        [$g_src, $leaf_src, $arr_src] = $build_preserved();
        $this->assertTrue($g_src->isNestedTaintNode($arr_src->id));
        $g_src->addSource($leaf_src);
        $this->assertFalse($g_src->isNestedTaintNode($arr_src->id));

        // 2b. unmarkNestedTaintNode() on ancestor leaf invalidates downstream preserved node
        [$g_unmark, $leaf_unmark, $arr_unmark] = $build_preserved();
        $this->assertTrue($g_unmark->isNestedTaintNode($arr_unmark->id));
        $g_unmark->unmarkNestedTaintNode($leaf_unmark);
        $this->assertFalse($g_unmark->isNestedTaintNode($arr_unmark->id));

        // 2c. addGraph() carrying only sources (no forward edges) clears preserved nodes
        [$g_merge, $leaf_merge, $arr_merge] = $build_preserved();
        $this->assertTrue($g_merge->isNestedTaintNode($arr_merge->id));
        $other_sources = new TaintFlowGraph();
        $other_sources->addSource($leaf_merge);
        $g_merge->addGraph($other_sources);
        $this->assertFalse($g_merge->isNestedTaintNode($arr_merge->id));

        // 2d. unmarkNestedTaintNode() on an inactive scope while depth > 0 blocks later marking,
        //     while non-local node IDs are ignored without polluting invalidated_nested_taint_nodes
        $g_inactive = new TaintFlowGraph();
        $inactive_leaf = DataFlowNode::getForAssignment('array', $loc_inactive);
        $non_local = DataFlowNode::getForCallableReturn('fn', $loc_inactive);
        $g_inactive->addNode($inactive_leaf);
        $g_inactive->addNode($non_local);

        $g_inactive->beginNestedTaintTracking($scope_a);
        $g_inactive->unmarkNestedTaintNode($inactive_leaf);
        $g_inactive->unmarkNestedTaintNode($non_local);
        $g_inactive->beginNestedTaintTracking($scope_inactive);
        $g_inactive->markNestedTaintNode($inactive_leaf);
        $this->assertFalse($g_inactive->isNestedTaintNode($inactive_leaf->id));
        /** @var array<string, array<string, true>> $invalidated */
        $invalidated = (new ReflectionProperty(TaintFlowGraph::class, 'invalidated_nested_taint_nodes'))
            ->getValue($g_inactive);
        $this->assertArrayHasKey($inactive_leaf->id, $invalidated[$scope_inactive] ?? []);
        $this->assertArrayNotHasKey($non_local->id, $invalidated[$scope_inactive] ?? []);
        $g_inactive->endNestedTaintTracking($scope_inactive, false, true);
        $g_inactive->endNestedTaintTracking($scope_a, false, false);
    }

    /**
     * @return list<string>
     * @psalm-external-mutation-free
     */
    private function collectTaintAndUnpackIssues(): array
    {
        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if (str_starts_with($issue->type, 'Tainted')
                    || $issue->type === 'DuplicateArrayKey'
                    || $issue->type === 'EmptyArrayAccess'
                ) {
                    $issues[] = $issue->type;
                }
            }
        }

        return $issues;
    }

    public function testNestedTaintUnpackedLaterByRefInvalidationAndReentryScaling(): void
    {
        // 1. A later item in the same array literal invalidating an unpacked outer parent via by-ref write
        //    must prevent the unpacked array leaf from being marked nested-only (no missed taint on re-spread).
        IssueBuffer::clear();
        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->analysis_php_version_id = 8_01_00;

        $later_ref_path = self::$src_dir_path . 'unpacked_later_byref_closure.php';
        $later_ref_clean_path = self::$src_dir_path . 'unpacked_later_byref_closure_clean.php';
        $this->addFile($later_ref_clean_path, "<?php\n"
            . "namespace UnpackedLaterByRefClean;\n"
            . "function clean(): string { return 'safe'; }\n"
            . "function f(): void {\n"
            . "    \$u = (string) \$_GET['u'];\n"
            . "    \$a = ['a' => \$u, 'b' => clean()];\n"
            . "    \$x = [\n"
            . "        ...\$a,\n"
            . "        'c' => (static function () use (&\$a): string {\n"
            . "            return 'ok';\n"
            . "        })(),\n"
            . "    ];\n"
            . "    \$y = [...\$x];\n"
            . "    echo \$y['b'];\n"
            . "}\n"
            . "f();\n");
        $this->addFile($later_ref_path, "<?php\n"
            . "namespace UnpackedLaterByRefTainted;\n"
            . "function clean(): string { return 'safe'; }\n"
            . "function f(): void {\n"
            . "    \$u = (string) \$_GET['u'];\n"
            . "    \$a = ['a' => \$u, 'b' => clean()];\n"
            . "    \$x = [\n"
            . "        ...\$a,\n"
            . "        'c' => (static function () use (&\$a): string {\n"
            . "            \$a['b'] = (string) \$_GET['x'];\n"
            . "            return 'ok';\n"
            . "        })(),\n"
            . "    ];\n"
            . "    \$y = [...\$x];\n"
            . "    echo \$y['b'];\n"
            . "}\n"
            . "f();\n");

        $codebase->addFilesToAnalyze([
            $later_ref_clean_path => $later_ref_clean_path,
            $later_ref_path => $later_ref_path,
        ]);
        $codebase->scanFiles();

        // Control: without writing $_GET['x'] to $a['b'], echoing $y['b'] is clean
        $graph_clean = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph_clean;
        (new FileAnalyzer(
            $this->project_analyzer,
            $later_ref_clean_path,
            $codebase->config->shortenFileName($later_ref_clean_path),
        ))->analyze(new Context());
        $graph_clean->connectSinksAndSources($codebase->progress);
        $this->assertSame([], $this->collectTaintAndUnpackIssues());

        // Tainted: closure use (&$a) writes $_GET['x'] into $a['b'] in a later item of the same array literal
        IssueBuffer::clear();
        $graph = new TaintFlowGraph();
        $codebase->taint_flow_graph = $graph;
        (new FileAnalyzer(
            $this->project_analyzer,
            $later_ref_path,
            $codebase->config->shortenFileName($later_ref_path),
        ))->analyze(new Context());
        $graph->connectSinksAndSources($codebase->progress);
        $this->assertSame(['TaintedHtml', 'TaintedTextWithQuotes'], $this->collectTaintAndUnpackIssues());

        // 2. Unindexed scope leaf marking and repeated shared-file re-inclusions each rebuild at most once
        $scale_graph = new TaintFlowGraph();
        for ($file_idx = 0; $file_idx < 20; $file_idx++) {
            $bg_file = self::$src_dir_path . 'scale_bg_' . $file_idx . '.php';
            $bg_loc = new Raw('$x = [];', $bg_file, 'scale_bg_' . $file_idx . '.php', 0, 4);
            $scale_graph->beginNestedTaintTracking($bg_file);

            for ($i = 0; $i < 100; $i++) {
                $prev = DataFlowNode::getForAssignment('bg_' . $file_idx . '_' . $i, $bg_loc);
                $scale_graph->addNode($prev);
                for ($j = 0; $j < 10; $j++) {
                    $next = DataFlowNode::getForAssignment('bgn_' . $file_idx . '_' . $i . '_' . $j, $bg_loc);
                    $scale_graph->addNode($next);
                    $scale_graph->addPath($prev, $next, '=');
                    $prev = $next;
                }
            }

            $scale_graph->endNestedTaintTracking($bg_file, false, false);
        }

        // 2a. Targeting an unanalyzed file marks it unindexed; the first markNestedTaintNode()
        //     lazily rebuilds its incoming index once so 500 subsequent marks stay O(local).
        $trigger_file = self::$src_dir_path . 'scale_trigger.php';
        $unindexed_file = self::$src_dir_path . 'scale_unindexed.php';
        $trigger_loc = new Raw('$t = 1;', $trigger_file, 'scale_trigger.php', 0, 4);
        $unindexed_loc = new Raw('$u = [];', $unindexed_file, 'scale_unindexed.php', 0, 4);

        $t_src = DataFlowNode::getForAssignment('$t_src', $trigger_loc);
        $poisoned_leaf = DataFlowNode::getForAssignment('poisoned_leaf', $unindexed_loc);
        $scale_graph->addNode($t_src);
        $scale_graph->addNode($poisoned_leaf);

        $scale_graph->beginNestedTaintTracking($trigger_file);
        $scale_graph->addPath($t_src, $poisoned_leaf, '=');
        $scale_graph->endNestedTaintTracking($trigger_file, false, false);

        $unindexed_prop = new ReflectionProperty(TaintFlowGraph::class, 'unindexed_nested_taint_files');
        $retained_prop = new ReflectionProperty(TaintFlowGraph::class, 'retained_nested_taint_files');

        $scale_graph->beginNestedTaintTracking($unindexed_file);
        /** @var array<string, true> $unindexed_before */
        $unindexed_before = $unindexed_prop->getValue($scale_graph);
        $this->assertArrayHasKey($unindexed_file, $unindexed_before);

        $start_unindexed = hrtime(true);
        $scale_graph->markNestedTaintNode($poisoned_leaf);
        /** @var array<string, true> $unindexed_after */
        $unindexed_after = $unindexed_prop->getValue($scale_graph);
        $this->assertArrayNotHasKey($unindexed_file, $unindexed_after);
        $this->assertFalse($scale_graph->isNestedTaintNode($poisoned_leaf->id));

        $all_clean_marked = true;
        for ($k = 0; $k < 500; $k++) {
            $clean_leaf = DataFlowNode::getForAssignment('clean_leaf_' . $k, $unindexed_loc);
            $scale_graph->addNode($clean_leaf);
            $scale_graph->markNestedTaintNode($clean_leaf);
            $all_clean_marked = $all_clean_marked && $scale_graph->isNestedTaintNode($clean_leaf->id);
        }
        $elapsed_unindexed_ns = hrtime(true) - $start_unindexed;
        $scale_graph->endNestedTaintTracking($unindexed_file, false, false);

        $this->assertTrue($all_clean_marked);
        $this->assertLessThan(500_000_000, $elapsed_unindexed_ns);

        // 2b. Re-entering a cleared non-inherited shared file promotes it to retained on pass 2
        //     so 100 subsequent re-inclusions stay O(local) without repeating O(E) full scans.
        $shared_multi = self::$src_dir_path . 'scale_shared_multi.php';
        $shared_loc = new Raw('$s = [];', $shared_multi, 'scale_shared_multi.php', 0, 4);
        $s_leaf = DataFlowNode::getForAssignment('array', $shared_loc);
        $s_local = DataFlowNode::getForAssignment('$s_local', $shared_loc);
        $scale_graph->addNode($s_leaf);
        $scale_graph->addNode($s_local);

        $caller0 = self::$src_dir_path . 'scale_caller_0.php';
        $scale_graph->beginNestedTaintTracking($caller0);
        $scale_graph->beginNestedTaintTracking($shared_multi);
        $scale_graph->markNestedTaintNode($s_leaf);
        $scale_graph->addPath($s_leaf, $s_local, '=');
        $this->assertTrue($scale_graph->isNestedTaintNode($s_local->id));
        $scale_graph->endNestedTaintTracking($shared_multi, false, true, null, true);
        $scale_graph->endNestedTaintTracking($caller0, false, false);

        $start_reentry = hrtime(true);
        $all_reentered_nested = true;
        for ($r = 1; $r <= 100; $r++) {
            $caller_r = self::$src_dir_path . 'scale_caller_' . $r . '.php';
            $scale_graph->beginNestedTaintTracking($caller_r);
            $scale_graph->beginNestedTaintTracking($shared_multi);
            $scale_graph->markNestedTaintNode($s_leaf);
            $scale_graph->addPath($s_leaf, $s_local, '=');
            $all_reentered_nested = $all_reentered_nested && $scale_graph->isNestedTaintNode($s_local->id);
            $scale_graph->endNestedTaintTracking($shared_multi, false, true, null, true);
            $scale_graph->endNestedTaintTracking($caller_r, false, false);
        }
        $elapsed_reentry_ns = hrtime(true) - $start_reentry;

        /** @var array<string, true> $retained_after */
        $retained_after = $retained_prop->getValue($scale_graph);
        $this->assertArrayHasKey($shared_multi, $retained_after);
        $this->assertTrue($all_reentered_nested);
        $this->assertLessThan(500_000_000, $elapsed_reentry_ns);

        $scale_graph->connectSinksAndSources($codebase->progress);
        $this->assertSame([], $retained_prop->getValue($scale_graph));
    }

    public function testNestedTaintLookupScalesIndependentlyOfTotalGraphSize(): void
    {
        $graph = new TaintFlowGraph();

        // Populate 20,000 unrelated edges and 2,000 marked arrays across previously analyzed files
        for ($file_idx = 0; $file_idx < 20; $file_idx++) {
            $other_file = self::$src_dir_path . 'other_' . $file_idx . '.php';
            $other_loc = new Raw('$x = [];', $other_file, 'other_' . $file_idx . '.php', 0, 4);
            $graph->beginNestedTaintTracking($other_file);

            for ($i = 0; $i < 100; $i++) {
                $arr = DataFlowNode::getForAssignment('arr_' . $file_idx . '_' . $i, $other_loc);
                $graph->addNode($arr);
                $graph->markNestedTaintNode($arr);
                $prev = $arr;
                for ($j = 0; $j < 10; $j++) {
                    $next = DataFlowNode::getForAssignment('v_' . $file_idx . '_' . $i . '_' . $j, $other_loc);
                    $graph->addNode($next);
                    $graph->addPath($prev, $next, '=');
                    $prev = $next;
                }
            }

            $graph->endNestedTaintTracking($other_file, false, false);
        }

        // Now analyze an active file with 1,000 marked arrays plus a target chain
        $active_file = self::$src_dir_path . 'active.php';
        $active_loc = new Raw('$a = [];', $active_file, 'active.php', 0, 4);
        $graph->beginNestedTaintTracking($active_file);

        for ($i = 0; $i < 1000; $i++) {
            $unrelated = DataFlowNode::getForAssignment('u_' . $i, $active_loc);
            $graph->addNode($unrelated);
            $graph->markNestedTaintNode($unrelated);
        }

        $leaf = DataFlowNode::getForAssignment('target_leaf', $active_loc);
        $mid = DataFlowNode::getForAssignment('$mid', $active_loc);
        $end = DataFlowNode::getForAssignment('$end', $active_loc);
        $untouched = DataFlowNode::getForAssignment('$untouched', $active_loc);
        foreach ([$leaf, $mid, $end, $untouched] as $node) {
            $graph->addNode($node);
        }
        $graph->markNestedTaintNode($leaf);
        $graph->addPath($leaf, $mid, '=');
        $graph->addPath($mid, $end, '=');

        $all_end_nested = true;
        $any_untouched_nested = false;
        $start = hrtime(true);
        for ($i = 0; $i < 1000; $i++) {
            $all_end_nested = $all_end_nested && $graph->isNestedTaintNode($end->id);
            $any_untouched_nested = $any_untouched_nested || $graph->isNestedTaintNode($untouched->id);
        }
        $elapsed_ns = hrtime(true) - $start;

        $graph->endNestedTaintTracking($active_file, false, false);

        $this->assertTrue($all_end_nested);
        $this->assertFalse($any_untouched_nested);
        // Cleared file must conservatively return false if queried later
        $this->assertFalse($graph->isNestedTaintNode($end->id));
        // 2,000 lookups in O(local) time must complete far below 500ms
        $this->assertLessThan(500_000_000, $elapsed_ns);
    }
}
