<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\CodeLocation;
use Psalm\CodeLocation\Raw;
use Psalm\Context;
use Psalm\Internal\Analyzer\DataFlowNodeData;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\Path;
use Psalm\Internal\Perf\Collector;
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
use function array_map;
use function array_reverse;
use function array_unique;
use function array_values;
use function hrtime;
use function implode;
use function in_array;
use function json_encode;
use function ksort;
use function memory_get_usage;
use function range;
use function serialize;
use function sort;
use function str_repeat;
use function str_starts_with;
use function substr_count;
use function unserialize;

use const DIRECTORY_SEPARATOR;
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
     * merges them in the given order, serialized as by a worker if $serialize, resolves and returns a stable, fully
     * descriptive fingerprint of every taint issue produced.
     *
     * @param array<string, string> $files
     * @return list<string>
     */
    private function analyzeWithMergeOrder(
        array $files,
        bool $reverse_merge_order,
        bool $serialize = false,
    ): array {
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

            /** @var TaintFlowGraph $partial */
            $partial = $serialize ? unserialize(serialize($partial)) : $partial;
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
     * Analyzes the files of each worker into a graph of its own, one after another, merges the graphs and returns
     * the taint issues with their lines.
     *
     * @param array<string, string> $files
     * @param list<list<string>> $workers the names of the files each worker analyzes
     * @return list<string>
     */
    private function analyzeInWorkers(array $files, array $workers): array
    {
        $this->setUp();
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $paths = [];
        foreach ($files as $name => $contents) {
            $path = self::$src_dir_path . $name;
            $this->addFile($path, $contents);
            $paths[$path] = $path;
        }

        $codebase->addFilesToAnalyze($paths);
        $codebase->scanFiles();
        $this->project_analyzer->getConfig()->visitStubFiles($codebase);

        $merged = new TaintFlowGraph();

        foreach ($workers as $worker_files) {
            $codebase->taint_flow_graph = $graph = new TaintFlowGraph();

            foreach ($worker_files as $name) {
                $path = self::$src_dir_path . $name;
                (new FileAnalyzer($this->project_analyzer, $path, $codebase->config->shortenFileName($path)))
                    ->analyze(new Context());
            }

            $merged->addGraph($graph);
        }

        $codebase->taint_flow_graph = $merged;
        $merged->connectSinksAndSources($codebase->progress);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if (str_starts_with($issue->type, 'Tainted')) {
                    $issues[] = $issue->type . ' ' . $issue->file_name . ':' . $issue->line_from;
                }
            }
        }
        sort($issues);

        return $issues;
    }

    /**
     * The virtual calls of a method share the nodes they dispatch to its overrides through, which the first call
     * analyzed adds, even in the body of a method analyzed for a class inheriting it.
     */
    public function testVirtualCallsDoNotDependOnTheFilesOfAWorker(): void
    {
        foreach (['', '"title"'] as $argument) {
            $files = [
                'Formatter.php' => '<?php
                    interface Formatter {
                        public function format(string $s = ""): string;
                    }
                    final class Exclaimer implements Formatter {
                        public function format(string $s = ""): string { return $s . "!"; }
                    }
                    function shout(Exclaimer $exclaimer): string { return $exclaimer->format("hi"); }',
                'Heading.php' => '<?php
                    class Heading {
                        private Formatter $formatter;
                        public function __construct(Formatter $formatter) { $this->formatter = $formatter; }
                        public function get(): string { return $this->formatter->format(' . $argument . '); }
                    }
                    class PageHeading extends Heading {}',
                'default.php' => '<?php
                    function byDefault(Formatter $formatter): string { return $formatter->format(); }',
                'heading_of_page.php' => '<?php
                    function headingOfPage(PageHeading $heading): string { return $heading->get(); }',
                'page.php' => '<?php
                    function page(Formatter $formatter): void {
                        echo $formatter->format((string) $_GET["name"]);
                    }',
            ];

            $this->assertSameIssuesInAnyWorkers(
                $files,
                [
                    ['heading_of_page.php', 'page.php', 'Formatter.php', 'Heading.php', 'default.php'],
                    ['page.php', 'heading_of_page.php', 'Formatter.php', 'Heading.php', 'default.php'],
                ],
                'TaintedHtml src' . DIRECTORY_SEPARATOR . 'page.php:3',
            );
        }
    }

    /**
     * The same when the body calls the method it overrides, whose nodes are then those of the body.
     */
    public function testVirtualCallsInAnOverrideDoNotDependOnTheFilesOfAWorker(): void
    {
        $files = [
            'Formatter.php' => '<?php
                interface Formatter {
                    public function format(string $s = ""): string;
                }
                class Prefixer implements Formatter {
                    private Formatter $inner;
                    public function __construct(Formatter $inner) { $this->inner = $inner; }
                    public function format(string $s = ""): string { return $this->inner->format() . $s; }
                }
                class TitlePrefixer extends Prefixer {}',
            'title.php' => '<?php
                function title(TitlePrefixer $prefixer): string { return $prefixer->format(); }',
            'page.php' => '<?php
                function page(Formatter $formatter): void {
                    echo $formatter->format((string) $_GET["name"]);
                }',
        ];

        $this->assertSameIssuesInAnyWorkers(
            $files,
            [['title.php', 'page.php', 'Formatter.php'], ['page.php', 'title.php', 'Formatter.php']],
            'TaintedHtml src' . DIRECTORY_SEPARATOR . 'page.php:3',
        );
    }

    /**
     * The body of a trait is analyzed for each class using it, at the same locations.
     */
    public function testTraitsDoNotDependOnTheFilesOfAWorker(): void
    {
        $files = [
            'ShowsId.php' => '<?php
                trait ShowsId {
                    public function show(): void { echo $this->id; }
                }',
            'Article.php' => '<?php
                final class Article {
                    use ShowsId;
                    private string $id;
                    public function __construct() { $this->id = (string) $_GET["id"]; }
                }',
            'Comment.php' => '<?php
                final class Comment {
                    use ShowsId;
                    private int $id = 0;
                }',
        ];

        $this->assertSameIssuesInAnyWorkers(
            $files,
            [['ShowsId.php', 'Article.php', 'Comment.php'], ['ShowsId.php', 'Comment.php', 'Article.php']],
            'TaintedHtml src' . DIRECTORY_SEPARATOR . 'ShowsId.php:3',
        );
    }

    /**
     * The paths of the analysis of a trait for a class still replace each other, as those of what a call escapes.
     */
    public function testTraitsKeepWhatACallEscapes(): void
    {
        $files = [
            'ShowsId.php' => '<?php
                trait ShowsId {
                    public function show(): void {
                        echo filter_var($_GET["id"], FILTER_SANITIZE_NUMBER_INT);
                    }
                }',
            'Article.php' => '<?php
                final class Article { use ShowsId; }',
            'Comment.php' => '<?php
                final class Comment { use ShowsId; }',
        ];

        $this->assertSame([], $this->analyzeInWorkers($files, [['ShowsId.php', 'Article.php', 'Comment.php']]));
    }

    /**
     * Asserts that the issues are the same, $expected_issue included, with a worker per file and with a worker for
     * all of them, in each of the $orders.
     *
     * @param array<string, string> $files
     * @param list<list<string>> $orders
     */
    private function assertSameIssuesInAnyWorkers(array $files, array $orders, string $expected_issue): void
    {
        $issues = $this->analyzeInWorkers(
            $files,
            array_map(static fn(string $name): array => [$name], array_keys($files)),
        );

        $this->assertContains($expected_issue, $issues);

        foreach ($orders as $order) {
            $this->assertSame($issues, $this->analyzeInWorkers($files, [$order]), implode(', ', $order));
        }
    }

    /**
     * The comparisons of the files are merged with their graphs, also those with an operand nothing flows into
     */
    public function testTimingComparisonsAreMerged(): void
    {
        $files = [
            'hashes.php' => '<?php
                final class Hashes {
                    public static function sign(string $data): string { return hash_hmac("sha256", $data, (string) phpversion()); }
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
     * The keys written in the code are found in the merged graph of the files, whatever the order it was merged in, also
     * from the graphs serialized by the workers
     */
    public function testHardcodedSecretsAreMerged(): void
    {
        $files = [
            'signer.php' => '<?php
                final class Signer {
                    public const KEY = "key of the class";
                    /** @param array{key: string, mode: string} $options */
                    public static function sign(string $key, array $options): void {
                        hash_hmac("sha256", "data", $key);
                        hash_hmac("sha256", "data", $options["key"]);
                    }
                }',
            'first.php' => '<?php
                Signer::sign("first", ["key" => "key of the first", "mode" => "strict"]);
                Signer::sign(Signer::KEY, ["key" => (string) getenv("KEY"), "mode" => "strict"]);',
            'second.php' => '<?php
                Signer::sign("second", ["key" => (string) getenv("KEY"), "mode" => "strict"]);',
        ];

        $forward = $this->analyzeWithMergeOrder($files, false);

        // the three keys of the calls, and the one in an array
        $this->assertCount(4, $forward);
        $this->assertSame($forward, $this->analyzeWithMergeOrder($files, true));
        $this->assertSame($forward, $this->analyzeWithMergeOrder($files, false, true));
        $this->assertSame($forward, $this->analyzeWithMergeOrder($files, true, true));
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

    private const BAG = <<<'CODE'
        <?php
        /** @psalm-taint-source user_secret */
        function secret(): string { return ''; }
        class Bag {
            /** @var array<string, mixed> */
            public array $p0 = [];
            /** @var array<string, mixed> */
            public array $p1 = [];
            public function set(string $key, string $value): void { $this->p0[$key] = $value; }
            public function get(string $key): mixed { return $this->p0[$key]; }
            public static function pass(array $a): array { return $a; }
        }

        CODE;

    /**
     * Flows with many keys converge at the property of a class many functions set and read. Past the states a node
     * widens the flows at, a convergence knows nothing of the flows entering it: the flows of all of them share their
     * states, and each place they reach must still report the sources of all.
     */
    public function testFlowsOfManyConvergencesShareStatesAndKeepTheirSources(): void
    {
        $functions = 30;
        $code = self::BAG;
        $first_line = substr_count($code, "\n") + 1;

        for ($i = 0; $i < $functions; $i++) {
            $source = $i % 4 < 2 ? '$_GET' : '$_POST';
            $code .= "function f$i(Bag \$bag): void {"
                . " \$in = Bag::pass(['k$i' => (string) {$source}['a'], 'other' => '']);"
                . " \$bag->set('q$i', (string) \$in['k$i']);"
                . " foreach (Bag::pass(['w$i' => \$bag->get('r')]) as \$value) { echo (string) \$value; }"
                . " }\n";
        }

        Collector::start(null, []);

        try {
            $issues = $this->getTaintIssues($code, 'TaintedHtml');
            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $sources = [];

        foreach ($issues as [$line, $source_line]) {
            $sources[$line][] = $source_line;
        }

        ksort($sources);
        $this->assertSame(range($first_line, $first_line + $functions - 1), array_keys($sources));

        foreach ($sources as $source_lines) {
            // a source for each convergence (see TaintFlowResolution::MAX_CONVERGENCE_KEYS), and for the others
            $this->assertCount(9, $source_lines);
            $this->assertCount(9, array_unique($source_lines));
        }

        $this->assertNotNull($result);
        // 2326 when each convergence has its own
        $this->assertLessThan(1000, $result['taint']['states']);
    }

    /**
     * Where flows knowing none of their open assignments reach a node, others with the same taints go nowhere these
     * don't: they need no state of their own.
     */
    public function testFlowsOthersCoverMakeNoState(): void
    {
        $steps = 50;
        $code = self::BAG;

        for ($i = 0; $i < 30; $i++) {
            $code .= "function f$i(Bag \$bag): void { \$bag->p0['k$i'] = \$_GET['a']; }\n";
        }

        // a source further away than those of the convergences at Bag::$p0, reaching the steps after them
        $code .= "function g(Bag \$bag): void { \$late0 = (string) \$_GET['b'];";

        for ($i = 1; $i <= $steps; $i++) {
            $code .= " \$late$i = rand(0, 1) ? \$late" . ($i - 1) . " : '-' . \$late" . ($i - 1) . ';';
        }

        $code .= " \$x0 = rand(0, 1) ? \$late$steps : (string) \$bag->get('r');";

        for ($i = 1; $i <= $steps; $i++) {
            $code .= " \$x$i = rand(0, 1) ? \$x" . ($i - 1) . " : '-' . \$x" . ($i - 1) . ';';
        }

        $code .= " echo \$x$steps; }\n";

        Collector::start(null, []);

        try {
            $lines = $this->getLinesOfTaintIssues($code, 'TaintedHtml');
            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotSame([], $lines);
        // 447 with a state for each
        $this->assertNotNull($result);
        $this->assertLessThan(400, $result['taint']['states']);
    }

    /**
     * The flows that leave a convergence, as they know nothing of those entering it anymore, get the taints of those
     * entering it later too: here that of a source many steps away.
     *
     * @param list<int> $expected_functions the numbers of the functions echoing the secret
     */
    #[DataProvider('providerLaterTaintsOfConvergences')]
    public function testFlowsLeavingAConvergenceGetItsLaterTaints(
        string $key,
        int $steps,
        string $functions,
        array $expected_functions,
    ): void {
        $code = self::BAG . 'function late(Bag $bag): void { $x0 = secret();';

        for ($i = 1; $i <= $steps; $i++) {
            $code .= " \$x$i = \$x" . ($i - 1) . " . '';";
        }

        $code .= " \$bag->p0['$key'] = \$x$steps; }\n";
        $first_line = substr_count($code, "\n") + 1;

        $lines = array_values(array_unique($this->getLinesOfTaintIssues($code . $functions, 'TaintedUserSecret')));

        $this->assertSame(
            $expected_functions,
            array_map(static fn(int $line): int => $line - $first_line, $lines),
        );
    }

    /**
     * @return iterable<string, array{string, int, string, list<int>}>
     * @psalm-pure
     */
    public static function providerLaterTaintsOfConvergences(): iterable
    {
        yield 'reaching a node with many states' => ['k0', 34, <<<'CODE'
            function f0(Bag $bag): void { $v = (string) $_GET['a']; $bag->p0['k2'] = $v; echo (string) $v; }
            function f1(Bag $bag): void { $v = (string) $_GET['a']; $bag->set('k9', (string) $v); $v = $bag->get('k8'); $bag->p1['k9'] = $v; echo (string) $v; }
            function f2(Bag $bag): void { $v = (string) $_GET['a']; $bag->p0 = ['k0' => $bag->p1]; $bag->p0['k3'] = $v; echo (string) $v; }
            function f3(Bag $bag): void { $v = (string) $_GET['a']; $bag->p0 = $bag->p1; echo (string) $v; }
            function f4(Bag $bag): void { $v = (string) $_GET['a']; $bag->p1['k3'] = $v; $bag->p1['k9'] = $v; echo (string) $v; }
            function f5(Bag $bag): void { $v = (string) $_GET['a']; $bag->p1['k4'] = $v; echo (string) $v; }
            function f6(Bag $bag): void { $v = (string) $_GET['a']; $bag->p0 = ['k2' => $bag->p0]; echo (string) $v; }
            function f7(Bag $bag): void { $v = (string) $_GET['a']; $v = $bag->p0['k9']; echo (string) $v; }
            function f8(Bag $bag): void { $v = (string) $_GET['a']; $bag->p0['k7'] = $v; echo (string) $v; }
            function f9(Bag $bag): void { $v = (string) $_GET['a']; $v = $bag->get('k1'); echo (string) $v; }
            CODE, [1, 7, 9]];

        yield 'converging again at a node with many states' => ['k3', 38, <<<'CODE'
            function f0(Bag $bag): void { $v = (string) $_GET['a']; $a2 = Bag::pass(['k8' => $v]); echo (string) $v; }
            function f1(Bag $bag): void { $v = (string) $_GET['a']; $a0 = Bag::pass(['k24' => $v]); $v = $bag->get('k3'); $bag->p0['k5'] = $v; echo (string) $v; }
            function f2(Bag $bag): void { $v = (string) $_GET['a']; $a1 = Bag::pass(['k9' => $v]); echo (string) $v; }
            function f3(Bag $bag): void { $v = (string) $_GET['a']; $a1 = Bag::pass(['k20' => $v]); echo (string) $v; }
            function f4(Bag $bag): void { $v = (string) $_GET['a']; foreach ($bag->p0 as $w0) { $v = $w0; } $a1 = Bag::pass(['k4' => $v]); echo (string) $v; }
            function f5(Bag $bag): void { $v = (string) $_GET['a']; $a0 = Bag::pass(['k17' => $v]); $a2 = Bag::pass(['k6' => $v]); $a3 = Bag::pass(['k1' => $v]); $v = $a3['k7'] ?? ''; echo (string) $v; }
            function f6(Bag $bag): void { $v = (string) $_GET['a']; $v = $bag->p0['k5']; $a2 = Bag::pass(['k7' => $v]); echo (string) $v; }
            function f7(Bag $bag): void { $v = (string) $_GET['a']; $a1 = Bag::pass(['k7' => $v]); $a2 = Bag::pass(['k10' => $v]); echo (string) $v; }
            function f8(Bag $bag): void { $v = (string) $_GET['a']; $a0 = Bag::pass(['k18' => $v]); echo (string) $v; }
            function f9(Bag $bag): void { $v = (string) $_GET['a']; $a2 = Bag::pass(['k15' => $v]); $v = $a2['k2'] ?? ''; echo (string) $v; }
            CODE, [1, 4, 5, 6]];
    }

    /**
     * @return list<int> the lines of the issues of type $type, sorted
     */
    private function getLinesOfTaintIssues(string $code, string $type): array
    {
        $lines = array_map(static fn(array $issue): int => $issue[0], $this->getTaintIssues($code, $type));
        sort($lines);

        return $lines;
    }

    /**
     * @return list<array{int, int}> the lines of the issues of type $type, and those of their sources
     */
    private function getTaintIssues(string $code, string $type): array
    {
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
        $graph->connectSinksAndSources($codebase->progress);

        $issues = [];

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->type === $type) {
                    foreach ($issue->taint_trace ?? [] as $node) {
                        if ($node instanceof DataFlowNodeData) {
                            $issues[] = [$issue->line_from, $node->line_from];

                            break;
                        }
                    }
                }
            }
        }

        return $issues;
    }
}
