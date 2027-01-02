<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\CodeLocation;
use Psalm\CodeLocation\Raw;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintFlowResolution;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\Path;
use Psalm\Internal\Perf;
use Psalm\IssueBuffer;
use Psalm\Storage\FunctionStorage;
use Psalm\Type\TaintKind;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;

use function array_column;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_reverse;
use function explode;
use function hrtime;
use function implode;
use function in_array;
use function is_array;
use function is_object;
use function json_decode;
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
        int $max_filter_states = TaintFlowResolution::MAX_FILTER_STATES,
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
        $merged->connectSinksAndSources($codebase->progress, $max_filter_states);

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
     * The calls of a method and its body share its return node, which must be the same whichever file adds it.
     *
     * @param array<string, string> $files
     */
    #[DataProvider('providerCallsSharingAReturnNode')]
    public function testReturnNodesAreTheSameInEveryFile(array $files): void
    {
        $forward = $this->analyzeWithMergeOrder($files, false);

        $this->assertNotEmpty($forward);
        $this->assertSame($forward, $this->analyzeWithMergeOrder($files, true));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     * @psalm-pure
     */
    public static function providerCallsSharingAReturnNode(): iterable
    {
        yield 'methodCalledInAnotherCase' => [[
            'Preview.php' => '<?php
                class Preview {
                    public string $type = "";
                    /** @psalm-impure */
                    public function getMimeType(): string { return $this->type; }
                }
                function fill(Preview $preview): void { $preview->type = (string) $_GET["type"]; }',
            'show.php' => '<?php
                function show(Preview $preview): void { echo $preview->getMimetype(); }',
        ]];

        yield 'thisNarrowedToASubclassOverridingTheMethod' => [[
            'Container.php' => '<?php
                class Container {
                    public function get(): string { return $this->resolve(); }
                    public function make(): string { return $this instanceof Application ? $this->resolve() : ""; }
                    /** @psalm-impure */
                    protected function resolve(): string { return (string) $_GET["id"]; }
                }',
            'Application.php' => '<?php
                class Application extends Container {
                    /** @psalm-impure */
                    protected function resolve(): string { return parent::resolve(); }
                }',
            'show.php' => '<?php
                function show(Application $app): void { echo $app->make(); }',
        ]];

        yield 'aliasOfAMethodOfATraitTheClassHasAnotherOf' => [[
            'macro.php' => '<?php
                class Child extends Relation {}
                function macro(Child $child): void { echo $child->readMacro(); }',
            'Relation.php' => '<?php
                trait Macroable {
                    /** @psalm-impure */
                    public function read(): string { return (string) $_GET["macro"]; }
                }
                class Relation {
                    use Macroable { read as readMacro; }
                    /** @psalm-impure */
                    public function read(): string { return (string) $_GET["id"]; }
                }',
            'show.php' => '<?php
                function show(Relation $relation): void { echo $relation->read(); }',
        ]];

        yield 'classNamedInAnotherCase' => [[
            'Cache.php' => '<?php
                class ArrayCache {
                    public string $value = "";
                    /** @psalm-impure */
                    public function set(string $value): void { $this->value = $value; echo $value; }
                    /** @psalm-impure */
                    public function get(): string { return $this->value; }
                }',
            'set.php' => '<?php
                function setDirectly(ArrayCache $cache): void { $cache->set((string) $_GET["a"]); echo $cache->get(); }',
            'show.php' => '<?php
                function setThroughAnotherName(Arraycache $cache): void { $cache->set((string) $_GET["b"]); echo $cache->get(); }',
        ]];

        yield 'parameterOfAMethodOfATraitTypedByAnInterface' => [[
            'Page.php' => '<?php
                interface HasHeader {
                    /**
                     * @param string $header
                     * @psalm-impure
                     */
                    public function header($header): void;
                }
                trait PrintsHeader {
                    /** @psalm-impure */
                    public function header($header): void { echo $header; }
                }
                class Page implements HasHeader { use PrintsHeader; }',
            'interface.php' => '<?php
                function onInterface(HasHeader $page): void { $page->header((string) $_GET["a"]); }',
            'class.php' => '<?php
                function onClass(Page $page): void { $page->header((string) $_GET["b"]); }',
        ]];
    }

    /**
     * Analyzes the files of each worker into a graph of its own, one after another, merges the graphs and returns
     * the taint issues with their lines.
     *
     * @param array<string, string> $files
     * @param list<list<string>> $workers the names of the files each worker analyzes
     * @param array<string, string> $stub_files
     * @return list<string>
     */
    private function analyzeInWorkers(
        array $files,
        array $workers,
        bool $track_unused_variables = false,
        bool $all_functions_global = false,
        ?int $analysis_php_version_id = null,
        array $stub_files = [],
    ): array {
        $this->setUp();
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->find_unused_variables = $track_unused_variables;
        $codebase->all_functions_global = $all_functions_global;
        if ($analysis_php_version_id !== null) {
            $codebase->analysis_php_version_id = $analysis_php_version_id;
        }

        foreach ($stub_files as $name => $contents) {
            $this->addStubFile($name, $contents);
        }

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
            $codebase->taint_flow_graph = new TaintFlowGraph();
            $graph = $codebase->taint_flow_graph;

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
     * The code of a trait has the types of the class it is analyzed for, not those of the last class analyzed.
     */
    public function testSourcesOfTraitsDoNotDependOnTheOrderOfTheClasses(): void
    {
        $files = [
            'Reads.php' => '<?php
                trait Reads {
                    public function show(): void { echo (string) filter_input(INPUT_GET, "id", $this->filter); }
                }',
            'Number.php' => '<?php
                final class Number {
                    use Reads;
                    /** @var 519 */
                    private int $filter = FILTER_SANITIZE_NUMBER_INT;
                }',
            'Text.php' => '<?php
                final class Text {
                    use Reads;
                    /** @var 516 */
                    private int $filter = FILTER_UNSAFE_RAW;
                }',
        ];

        $this->assertSameIssuesInAnyWorkers(
            $files,
            [['Reads.php', 'Number.php', 'Text.php'], ['Reads.php', 'Text.php', 'Number.php']],
            'TaintedHtml src' . DIRECTORY_SEPARATOR . 'Reads.php:3',
        );
    }

    /**
     * The paths of the analysis of a trait for a class replace each other, as those of what a call escapes.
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
     * A file is analyzed again in each file including it, with the variables it has there.
     */
    public function testIncludedFilesDoNotDependOnTheFilesOfAWorker(): void
    {
        $files = [
            'title.php' => '<?php
                echo strtoupper($title);',
            'page.php' => '<?php
                $title = (string) $_GET["title"];
                require __DIR__ . "/title.php";',
            'counter.php' => '<?php
                $title = (string) (int) $_GET["count"];
                require __DIR__ . "/title.php";',
        ];

        $this->assertSameIssuesInAnyWorkers(
            $files,
            [
                ['title.php', 'page.php', 'counter.php'],
                ['title.php', 'counter.php', 'page.php'],
                ['page.php', 'counter.php', 'title.php'],
            ],
            'TaintedHtml src' . DIRECTORY_SEPARATOR . 'title.php:2',
        );
    }

    /**
     * The bodies of an included file read the constants of the file including it.
     */
    public function testBodiesOfIncludedFilesDoNotDependOnTheFilesOfAWorker(): void
    {
        $files = [
            'jobs.php' => '<?php
                function readJob(string $id): string { return (string) file_get_contents(ROOT . $id); }
                final class Jobs {
                    public function read(string $id): string { return (string) file_get_contents(ROOT . $id); }
                }
                readJob((string) $_GET["id"]);
                (new Jobs())->read((string) $_GET["id"]);',
            'fixed.php' => '<?php
                define("ROOT", "/var/www/");
                require_once __DIR__ . "/jobs.php";',
            'computed.php' => '<?php
                define("ROOT", str_repeat("a", rand(0, 1)));
                require_once __DIR__ . "/jobs.php";',
        ];

        foreach ([2, 4] as $line) {
            $this->assertSameIssuesInAnyWorkers(
                $files,
                [['jobs.php', 'computed.php', 'fixed.php'], ['fixed.php', 'jobs.php', 'computed.php']],
                'TaintedSSRF src' . DIRECTORY_SEPARATOR . 'jobs.php:' . $line,
            );
        }
    }

    public function testFileIncludedTwiceByAFileKeepsTheTaintsOfBothIncludes(): void
    {
        $files = [
            'title.php' => '<?php
                echo strtoupper($title);',
            'page.php' => '<?php
                $title = (string) $_GET["title"];
                require __DIR__ . "/title.php";
                $title = (string) (int) $_GET["count"];
                require __DIR__ . "/title.php";',
        ];

        $this->assertContains(
            'TaintedHtml src' . DIRECTORY_SEPARATOR . 'title.php:2',
            $this->analyzeInWorkers($files, [['page.php']]),
        );
    }

    /**
     * What a call of an included file hashes is what each file including it gives it.
     */
    public function testHashesOfIncludedFilesDoNotDependOnTheFilesOfAWorker(): void
    {
        $files = [
            'fixed.php' => '<?php
                $data = "fixed" . (string) phpversion();
                require __DIR__ . "/check.php";',
            'page.php' => '<?php
                $data = (string) $_GET["data"];
                require __DIR__ . "/check.php";',
            'check.php' => '<?php
                if (md5($data) === (string) phpversion()) { echo "ok"; }',
        ];

        $this->assertSameIssuesInAnyWorkers(
            $files,
            [['check.php', 'page.php', 'fixed.php'], ['check.php', 'fixed.php', 'page.php']],
            'TaintedTimingComparison src' . DIRECTORY_SEPARATOR . 'check.php:2',
        );
    }

    /**
     * A hash is a secret if a file including the one computing it gives it a key.
     */
    public function testKeyedHashesOfIncludedFilesDoNotDependOnTheFilesOfAWorker(): void
    {
        $files = [
            'plain.php' => '<?php
                $key = "";
                require __DIR__ . "/check.php";',
            'keyed.php' => '<?php
                $key = (string) getenv("APP_KEY");
                require __DIR__ . "/check.php";',
            'check.php' => '<?php
                $hash = sodium_crypto_generichash("data", $key);
                if ($hash === (string) phpversion()) { echo "ok"; }',
        ];

        $this->assertSameIssuesInAnyWorkers(
            $files,
            [['check.php', 'keyed.php', 'plain.php'], ['check.php', 'plain.php', 'keyed.php']],
            'TaintedTimingComparison src' . DIRECTORY_SEPARATOR . 'check.php:3',
        );
    }

    /**
     * The paths of an analysis of a file replace each other, as those of what a call escapes.
     */
    public function testIncludedFilesKeepWhatACallEscapes(): void
    {
        $files = [
            'title.php' => '<?php
                function showId(): void { echo filter_var($_GET["id"], FILTER_SANITIZE_NUMBER_INT); }
                echo filter_var($_GET["title"], FILTER_SANITIZE_NUMBER_INT);',
            'page.php' => '<?php
                require __DIR__ . "/title.php";',
            'counter.php' => '<?php
                require __DIR__ . "/title.php";
                require __DIR__ . "/title.php";',
        ];

        $this->assertSame([], $this->analyzeInWorkers($files, [['title.php', 'page.php', 'counter.php']]));
    }

    /**
     * Separate files declaring a function with the same name do not share taint or purity nodes.
     */
    #[DataProvider('providerTrackUnusedVariables')]
    public function testSameNameFunctionsInSeparateFilesDoNotShareTaint(bool $track_unused_variables): void
    {
        // Impure same-name functions (#18658)
        $impure_files = [
            'hello.php' => '<?php
                function show(string $text): void
                {
                    echo $text;
                }
                show("Hello");',
            'length.php' => '<?php
                function show(string $text): void
                {
                    echo strlen($text);
                }
                if (isset($_GET["name"]) && is_string($_GET["name"])) {
                    show($_GET["name"]);
                }',
        ];

        $this->assertSame(
            [],
            $this->analyzeInWorkers(
                $impure_files,
                [['hello.php'], ['length.php']],
                track_unused_variables: $track_unused_variables,
            ),
        );

        // Pure same-name functions
        $pure_files = [
            'echo.php' => '<?php
                function format(string $text): string { return $text; }
                echo format("Hello");',
            'count.php' => '<?php
                function format(string $text): string { return (string) strlen($text); }
                echo format((string) $_GET["name"]);',
        ];
        $this->assertSame(
            [],
            $this->analyzeInWorkers(
                $pure_files,
                [['echo.php', 'count.php']],
                track_unused_variables: $track_unused_variables,
            ),
        );

        // Pure function in one file must not be despecialized by an impure same-name function in another
        $mixed_purity_files = [
            'pure.php' => '<?php
                function helper(string $text): string { return $text; }
                helper((string) $_GET["a"]);
                echo helper("safe");',
            'impure.php' => '<?php
                function helper(string $text): string { echo "log"; return $text; }
                helper("x");',
        ];
        $this->assertSame(
            [],
            $this->analyzeInWorkers(
                $mixed_purity_files,
                [['pure.php', 'impure.php']],
                track_unused_variables: $track_unused_variables,
            ),
        );

        // Namespaced same-name functions and first-class callables
        $namespaced_files = [
            'a.php' => '<?php
                namespace App;
                function show(string $text): void { echo $text; }
                $f = show(...);
                $f("Hello");',
            'b.php' => '<?php
                namespace App;
                function show(string $text): void { echo strlen($text); }
                $f = show(...);
                $f((string) $_GET["name"]);',
        ];
        $this->assertSame(
            [],
            $this->analyzeInWorkers(
                $namespaced_files,
                [['a.php', 'b.php']],
                track_unused_variables: $track_unused_variables,
                analysis_php_version_id: 8_01_00,
            ),
        );
    }

    /**
     * By-reference parameters, static variables, callable parameters, generator sends, and hardcoded secrets stay
     * isolated between same-name functions declared in separate files.
     */
    public function testSameNameFunctionsInSeparateFilesIsolateAllFunctionNodes(): void
    {
        $byref_files = [
            'a.php' => '<?php
                function fill(string &$out): void { $out = (string) $_GET["x"]; }
                $a = "";
                fill($a);',
            'b.php' => '<?php
                function fill(string &$out): void { $out = "safe"; }
                $b = "";
                fill($b);
                echo $b;',
        ];
        $this->assertSame([], $this->analyzeInWorkers($byref_files, [['a.php', 'b.php']]));

        $static_files = [
            'a.php' => '<?php
                function cache(string $x): string { static $v = ""; $v = $x; return $v; }
                cache((string) $_GET["x"]);',
            'b.php' => '<?php
                function cache(string $x): string { static $v = ""; echo $v; return $x; }
                cache("safe");',
        ];
        $this->assertSame([], $this->analyzeInWorkers($static_files, [['a.php', 'b.php']]));

        $callable_param_files = [
            'a.php' => '<?php
                /** @param callable(string): void $cb */
                function apply(callable $cb): void { $cb((string) $_GET["x"]); }
                apply(static function (string $s): void { strlen($s); });',
            'b.php' => '<?php
                /** @param callable(string): void $cb */
                function apply(callable $cb): void { $cb("safe"); }
                apply(static function (string $s): void { echo $s; });',
        ];
        $this->assertSame([], $this->analyzeInWorkers($callable_param_files, [['a.php', 'b.php']]));

        $callable_return_files = [
            'a.php' => '<?php
                /** @param callable(): string $cb */
                function invoke(callable $cb): void { echo $cb(); }
                invoke(static fn(): string => "safe");',
            'b.php' => '<?php
                /** @param callable(): string $cb */
                function invoke(callable $cb): void { strlen($cb()); }
                invoke(static fn(): string => (string) $_GET["x"]);',
        ];
        $this->assertSame([], $this->analyzeInWorkers($callable_return_files, [['a.php', 'b.php']]));

        $generator_files = [
            'a.php' => '<?php
                /** @return Generator<int, string, string, void> */
                function gen(): Generator { $v = yield "a"; echo $v; }
                $g = gen();
                $g->send("safe");',
            'b.php' => '<?php
                /** @return Generator<int, string, string, void> */
                function gen(): Generator { $v = yield "b"; strlen($v); }
                $g = gen();
                $g->send((string) $_GET["x"]);',
        ];
        $this->assertSame([], $this->analyzeInWorkers($generator_files, [['a.php', 'b.php']]));

        $secret_files = [
            'secret_a.php' => '<?php
                function signing_key(): string { return "0123456789abcdef"; }
                hash_hmac("sha256", "msg", signing_key());',
            'secret_b.php' => '<?php
                function signing_key(): string { return (string) $_GET["k"]; }
                hash_hmac("sha256", "msg", signing_key());',
        ];
        $this->assertSame(
            ['TaintedHardcodedSecret src' . DIRECTORY_SEPARATOR . 'secret_a.php:3'],
            $this->analyzeInWorkers($secret_files, [['secret_a.php', 'secret_b.php']]),
        );

        $secret_arg_files = [
            'wrap_a.php' => '<?php
                function wrap_key(string $k): string { return trim($k); }
                hash_hmac("sha256", "msg", wrap_key("0123456789abcdef"));',
            'wrap_b.php' => '<?php
                function wrap_key(string $k): string { return (string) strlen($k); }
                hash_hmac("sha256", "msg", wrap_key((string) $_GET["k"]));',
        ];
        $this->assertSame(
            ['TaintedHardcodedSecret src' . DIRECTORY_SEPARATOR . 'wrap_a.php:3'],
            $this->analyzeInWorkers($secret_arg_files, [['wrap_a.php', 'wrap_b.php']]),
        );

        $func_get_args_files = [
            'a.php' => '<?php
                function collect(): void { $args = func_get_args(); echo (string) ($args[0] ?? ""); }
                collect("safe");',
            'b.php' => '<?php
                function collect(): void { $args = func_get_args(); strlen((string) ($args[0] ?? "")); }
                collect((string) $_GET["x"]);',
        ];
        $this->assertSame([], $this->analyzeInWorkers($func_get_args_files, [['a.php', 'b.php']]));

        $store_files = [
            'a.php' => '<?php
                /** @psalm-flow ($v) -> Store::$data["a"] */
                function put_a(string $v): void {}
                /**
                 * @param callable(string): void $cb
                 * @psalm-flow Store::$data["a"] -> $cb()
                 */
                function watch(callable $cb): void {}
                put_a((string) $_GET["x"]);
                watch(static function (string $s): void { strlen($s); });',
            'b.php' => '<?php
                /**
                 * @param callable(string): void $cb
                 * @psalm-flow Store::$data["b"] -> $cb()
                 */
                function watch(callable $cb): void {}
                watch(static function (string $s): void { echo $s; });',
        ];
        $this->assertSame([], $this->analyzeInWorkers($store_files, [['a.php', 'b.php']]));
    }

    /**
     * Cross-file calls via require or allFunctionsGlobal still flow taint into the resolved function, and traces keep
     * the readable function name without internal file hashes.
     */
    public function testSameNameFunctionFlowsAcrossFilesWhenResolvedToSameDeclaration(): void
    {
        $require_files = [
            'helpers.php' => '<?php
                function show(string $text): void { echo $text; }',
            'page.php' => '<?php
                require_once __DIR__ . "/helpers.php";
                show((string) $_GET["name"]);',
        ];

        $issues = $this->analyzeInWorkers($require_files, [['helpers.php', 'page.php']]);
        $this->assertContains('TaintedHtml src' . DIRECTORY_SEPARATOR . 'helpers.php:2', $issues);

        $trace_labels = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->type === 'TaintedHtml') {
                    foreach ($issue->taint_trace ?? [] as $step) {
                        $trace_labels[] = is_array($step) ? $step['label'] : $step->label;
                    }
                }
            }
        }
        $this->assertContains('show#1', $trace_labels);
        foreach ($trace_labels as $label) {
            $this->assertStringNotContainsString('@', $label);
        }

        $global_files = [
            'helpers.php' => '<?php
                function render_global(string $text): void { echo $text; }',
            'page.php' => '<?php
                render_global((string) $_GET["name"]);',
        ];
        $global_issues = $this->analyzeInWorkers(
            $global_files,
            [['helpers.php', 'page.php']],
            all_functions_global: true,
        );
        $this->assertContains('TaintedHtml src' . DIRECTORY_SEPARATOR . 'helpers.php:2', $global_issues);

        // Two files declaring the same function with allFunctionsGlobal="true"
        $global_same_name_files = [
            'a.php' => '<?php
                function show(string $text): void { echo strlen($text); }
                show("Hello");',
            'b.php' => '<?php
                function show(string $text): void { echo $text; }
                if (isset($_GET["t"]) && is_string($_GET["t"])) { show($_GET["t"]); }',
        ];
        $global_same_name_issues = $this->analyzeInWorkers(
            $global_same_name_files,
            [['a.php', 'b.php']],
            all_functions_global: true,
        );
        $this->assertContains('TaintedHtml src' . DIRECTORY_SEPARATOR . 'b.php:2', $global_same_name_issues);

        // Project function that also has a configured stub
        $stubbed_project_files = [
            'render.php' => '<?php
                function render(string $text): void { echo $text; }
                render((string) $_GET["t"]);',
        ];
        $stubbed_issues = $this->analyzeInWorkers(
            $stubbed_project_files,
            [['render.php']],
            stub_files: [
                'stubs.php' => '<?php
                    function render(string $text): void {}',
            ],
        );
        $this->assertContains('TaintedHtml src' . DIRECTORY_SEPARATOR . 'render.php:2', $stubbed_issues);

        // Hardcoded secret flowing through a function declared in a required file
        $secret_require_files = [
            'helpers.php' => '<?php
                function get_key(): string { return "super-secret-api-key-1234567890"; }',
            'page.php' => '<?php
                require_once __DIR__ . "/helpers.php";
                hash_hmac("sha256", "data", get_key());',
        ];
        $secret_issues = $this->analyzeInWorkers($secret_require_files, [['helpers.php', 'page.php']]);
        $this->assertContains('TaintedHardcodedSecret src' . DIRECTORY_SEPARATOR . 'page.php:3', $secret_issues);
    }

    /**
     * @return iterable<string, array{bool}>
     * @psalm-pure
     */
    public static function providerTrackUnusedVariables(): iterable
    {
        yield 'taint only' => [false];
        yield 'tracking unused variables' => [true];
    }

    /**
     * A path of a file replaces those the file has added, also around the analysis of a file it includes, but not one
     * of an earlier analysis of the file, of the same type or not.
     */
    public function testPathsOfAnEarlierAnalysisOfAFileAreKept(): void
    {
        $location = new Raw('$a = 1;', self::$src_dir_path . 'somefile.php', 'somefile.php', 0, 4);
        $a = DataFlowNode::getForAssignment('$a', $location);
        $b = DataFlowNode::getForAssignment('$b', $location);
        $graph = new TaintFlowGraph();
        $graph->addNode($a);

        $outer_paths = $graph->startFile('a.php');
        $graph->addPath($a, $b, '=');
        $graph->addPath($a, $b, '=', 0, TaintKind::INPUT_HTML | TaintKind::INPUT_SQL);
        $graph->endAnalysis($outer_paths);
        $this->assertSame(
            ['=' => TaintKind::INPUT_HTML | TaintKind::INPUT_SQL],
            $this->getRemovedTaints($graph, $a, $b),
        );

        $outer_paths = $graph->startFile('a.php');
        $graph->addPath($a, $b, '=');
        $included_outer_paths = $graph->startFile('b.php');
        $graph->endAnalysis($included_outer_paths);
        $graph->addPath($a, $b, '=', 0, TaintKind::INPUT_HTML | TaintKind::INPUT_SHELL);
        $graph->endAnalysis($outer_paths);
        $this->assertSame(['=' => TaintKind::INPUT_HTML], $this->getRemovedTaints($graph, $a, $b));

        $outer_paths = $graph->startFile('a.php');
        $graph->addPath($a, $b, 'arg', 0, TaintKind::INPUT_FILE);
        $graph->endAnalysis($outer_paths);
        $this->assertSame(
            ['=' => TaintKind::INPUT_HTML, 'arg' => TaintKind::INPUT_FILE],
            $this->getRemovedTaints($graph, $a, $b),
        );

        // the last step of a path removes its taints
        $c = DataFlowNode::getForAssignment('$c', $location);
        foreach ([TaintKind::INPUT_SQL, TaintKind::INPUT_SHELL] as $other_taint) {
            $outer_paths = $graph->startFile('a.php');
            $graph->addPath($a, $c, 'arraykey-fetch+arrayvalue-fetch', 0, TaintKind::INPUT_HTML | $other_taint);
            $graph->endAnalysis($outer_paths);
        }
        $step = DataFlowNode::getForPathVariant($a->id, $a, 'arraykey-fetch');
        $step = DataFlowNode::getForPathVariant($step->id, $step, 'arrayvalue-fetch');
        $this->assertSame(['=' => TaintKind::INPUT_HTML], $this->getRemovedTaints($graph, $step, $c));
    }

    /**
     * An analysis of statements from another state replaces the paths it has added, but not those of the analyses
     * before it, also inside another one.
     */
    public function testPathsOfTheAnalysesFromEachStateAreKept(): void
    {
        $location = new Raw('$a = 1;', self::$src_dir_path . 'somefile.php', 'somefile.php', 0, 4);
        $a = DataFlowNode::getForAssignment('$a', $location);
        $b = DataFlowNode::getForAssignment('$b', $location);
        $graph = new TaintFlowGraph();
        $graph->addNode($a);
        $all = TaintKind::INPUT_HTML | TaintKind::INPUT_SQL | TaintKind::INPUT_SHELL | TaintKind::INPUT_FILE;

        $graph->addPath($a, $b, '=', 0, $all);
        $outer_paths = $graph->startOtherState();
        $graph->addPath($a, $b, '=');
        $graph->addPath($a, $b, '=', 0, $all & ~TaintKind::INPUT_FILE);
        $inner_paths = $graph->startOtherState();
        $graph->addPath($a, $b, '=', 0, $all & ~TaintKind::INPUT_SHELL);
        $graph->endAnalysis($inner_paths);
        $this->assertSame(
            ['=' => TaintKind::INPUT_HTML | TaintKind::INPUT_SQL],
            $this->getRemovedTaints($graph, $a, $b),
        );

        $graph->addPath($a, $b, '=', 0, TaintKind::INPUT_HTML);
        $graph->endAnalysis($outer_paths);
        $this->assertSame(['=' => TaintKind::INPUT_HTML], $this->getRemovedTaints($graph, $a, $b));

        $graph->addPath($a, $b, '=', 0, $all);
        $this->assertSame(['=' => $all], $this->getRemovedTaints($graph, $a, $b));
    }

    /**
     * The taints that the paths from $from to $to remove, by type, without their shadows
     *
     * @return array<string, int>
     */
    private function getRemovedTaints(TaintFlowGraph $graph, DataFlowNode $from, DataFlowNode $to): array
    {
        /** @var array<string, array<string, Path>> $edges */
        $edges = (new ReflectionProperty(DataFlowGraph::class, 'forward_edges'))->getValue($graph);
        $removed_taints = [];

        foreach ($edges[$from->id] as $to_id => $path) {
            // the path to $to, or to a node of its own leading there
            if ($to_id === $to->id || isset($edges[$to_id][$to->id])) {
                $removed_taints[$path->type] = $path->removed_taints & TaintKind::ALL_INPUT;
            }
        }
        ksort($removed_taints);

        return $removed_taints;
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
     * A file included by two others is analyzed by the worker of each, with the variables they have: what is unpacked
     * in an array literal of it may be its first item for one of them only
     */
    public function testCommandOfAnIncludedFileKeepsTheLowestKeyOfEveryWorker(): void
    {
        $include = static fn(string $prefix): string => '<?php
            $args = [(string) $_GET["a"]];
            $prefix = ' . $prefix . ';
            include __DIR__ . "/command.php";
            proc_open($command, [], $pipes);';
        $files = [
            'command.php' => '<?php
                /** @var list<string> $args */
                $command = [...$prefix ?? [], ...$args];',
            'program.php' => $include('[]'),
            'script.php' => $include('["php", "script.php"]'),
        ];

        foreach ([false, true] as $reversed) {
            $issues = $this->analyzeWithMergeOrder($files, $reversed, true);

            $this->assertNotEmpty($issues);
            $this->assertStringContainsString('program.php', implode('', $issues));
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
     * The main process reports the taint issues, so it needs the code each worker saw them suppressed in.
     */
    public function testSuppressionsOfEveryWorkerAreKept(): void
    {
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $file_contents = "<?php\n" . str_repeat("echo \$x;\n", 4);
        $this->addFile($file_path, $file_contents);
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $source = DataFlowNode::getForTaint(
            'source',
            new Raw($file_contents, $file_path, 'somefile.php', 0, 4),
            TaintKind::INPUT_HTML,
        );

        $graph = new TaintFlowGraph();

        // each worker has a sink on the line $index + 2 of the file, and the first two suppress its issue
        foreach (range(0, 3) as $index) {
            $start = 6 + $index * 9;
            $sink = DataFlowNode::getForTaint(
                "sink $index",
                new Raw($file_contents, $file_path, 'somefile.php', $start, $start + 4),
                TaintKind::INPUT_HTML,
            );

            $worker = new TaintFlowGraph();
            $worker->addSource($source);
            $worker->addSink($sink);
            $worker->addPath($source, $sink, '=');

            if ($index < 3) {
                $worker->addSuppressions(
                    [$index => $index < 2 ? 'TaintedHtml' : 'TaintedSql'],
                    $file_path,
                    $start,
                    $start + 7,
                );
            }

            /** @var TaintFlowGraph $unserialized */
            $unserialized = unserialize(serialize($worker));
            $graph->addGraph($unserialized);
        }

        $codebase->taint_flow_graph = $graph;
        $graph->connectSinksAndSources($codebase->progress);

        $lines = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $lines[] = $issue->type . ':' . $issue->line_from;
        }

        $this->assertSame(['TaintedHtml:4', 'TaintedHtml:5'], $lines);
    }

    /**
     * Two workers' sinks with the same id keep the taints of both, whichever graph is merged first
     *
     * @param list<int> $taints_of_the_workers
     */
    #[DataProvider('providerTaintsOfTwoSources')]
    public function testSinksOfTheSameIdAreMergedWithTheTaintsOfBoth(array $taints_of_the_workers): void
    {
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $file_contents = "<?php\necho \$x;\n";
        $this->addFile($file_path, $file_contents);
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $location = new Raw($file_contents, $file_path, 'somefile.php', 6, 10);
        $graph = new TaintFlowGraph();

        foreach ($taints_of_the_workers as $taints) {
            $codebase->taint_flow_graph = new TaintFlowGraph();
            $worker = $codebase->taint_flow_graph;
            $source = DataFlowNode::getForTaint('source', $location, TaintKind::INPUT_HTML | TaintKind::INPUT_SQL);
            $worker->addSource($source);
            $sink = $codebase->addTaintSink('sink', $location, $taints);
            self::assertInstanceOf(DataFlowNode::class, $sink);
            $worker->addPath($source, $sink, '=');

            /** @var TaintFlowGraph $unserialized */
            $unserialized = unserialize(serialize($worker));
            $graph->addGraph($unserialized);
        }

        $codebase->taint_flow_graph = $graph;
        $graph->connectSinksAndSources($codebase->progress);

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ':' . $issue->line_from;
        }
        sort($issues);

        $this->assertSame(['TaintedHtml:2', 'TaintedSql:2'], $issues);
    }

    /**
     * The messages the workers' plugins gave a sink are kept for the taints each was given for, and the first in sort
     * order is used for a taint several were given for, whichever graph is merged first
     */
    #[DataProvider('providerReversed')]
    public function testMessagesOfTheSinksOfWorkersAreMerged(bool $reversed): void
    {
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $file_contents = "<?php\necho \$x;\n";
        $this->addFile($file_path, $file_contents);
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $location = new Raw($file_contents, $file_path, 'somefile.php', 6, 10);
        $graph = new TaintFlowGraph();

        $sinks_of_the_workers = [
            [TaintKind::INPUT_HTML, 'Shown in the page'],
            [TaintKind::INPUT_SQL, 'Run as a query'],
            [TaintKind::INPUT_HTML, 'Also shown in the page'],
        ];

        foreach ($reversed ? array_reverse($sinks_of_the_workers) : $sinks_of_the_workers as [$taints, $message]) {
            $codebase->taint_flow_graph = new TaintFlowGraph();
            $worker = $codebase->taint_flow_graph;
            $source = DataFlowNode::getForTaint('source', $location, TaintKind::INPUT_HTML | TaintKind::INPUT_SQL);
            $worker->addSource($source);
            $sink = $codebase->addTaintSink('sink', $location, $taints, $message);
            self::assertInstanceOf(DataFlowNode::class, $sink);
            $worker->addPath($source, $sink, '=');

            /** @var TaintFlowGraph $unserialized */
            $unserialized = unserialize(serialize($worker));
            $graph->addGraph($unserialized);
        }

        $codebase->taint_flow_graph = $graph;
        $graph->connectSinksAndSources($codebase->progress);

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ': ' . $issue->message;
        }
        sort($issues);

        $this->assertSame(['TaintedHtml: Also shown in the page', 'TaintedSql: Run as a query'], $issues);
    }

    /**
     * @return array<string, array{bool}>
     * @psalm-pure
     */
    public static function providerReversed(): array
    {
        return ['in order' => [false], 'reversed' => [true]];
    }

    /**
     * Two workers' sources with the same id keep the taints of both, whichever graph is merged first
     *
     * @param list<int> $taints_of_the_workers
     */
    #[DataProvider('providerTaintsOfTwoSources')]
    public function testSourcesOfTheSameIdAreMergedWithTheTaintsOfBoth(array $taints_of_the_workers): void
    {
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $file_contents = "<?php\necho \$x;\n";
        $this->addFile($file_path, $file_contents);
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $location = new Raw($file_contents, $file_path, 'somefile.php', 6, 10);
        $sink = DataFlowNode::getForTaint('sink', $location, TaintKind::INPUT_HTML | TaintKind::INPUT_SQL);
        $graph = new TaintFlowGraph();

        foreach ($taints_of_the_workers as $taints) {
            $source = DataFlowNode::getForTaint('source', $location, $taints);
            $worker = new TaintFlowGraph();
            $worker->addSource($source);
            $worker->addSink($sink);
            $worker->addPath($source, $sink, '=');

            /** @var TaintFlowGraph $unserialized */
            $unserialized = unserialize(serialize($worker));
            $graph->addGraph($unserialized);
        }

        $codebase->taint_flow_graph = $graph;
        $graph->connectSinksAndSources($codebase->progress);

        $types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $types[] = $issue->type;
        }
        sort($types);

        $this->assertSame(['TaintedHtml', 'TaintedSql'], $types);
    }

    /**
     * @return array<string, array{list<int>}>
     * @psalm-pure
     */
    public static function providerTaintsOfTwoSources(): array
    {
        return [
            'html first' => [[TaintKind::INPUT_HTML, TaintKind::INPUT_SQL]],
            'sql first' => [[TaintKind::INPUT_SQL, TaintKind::INPUT_HTML]],
        ];
    }

    /**
     * A system secret source gives the source of the same id secret keys, also if a complement of system secrets
     * (which leaves secret keys out) was added for the id first
     */
    #[DataProvider('providerComplementFirst')]
    public function testASystemSecretSourceAddsSecretKeysToTheComplementOfTheSameId(bool $complement_first): void
    {
        IssueBuffer::clear();

        $this->project_analyzer->trackTaintedInputs();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $file_contents = "<?php\necho \$x;\n";
        $this->addFile($file_path, $file_contents);
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $complement = $codebase->getOrRegisterTaint('~system_secret');

        $location = new Raw($file_contents, $file_path, 'somefile.php', 6, 10);
        $sink = DataFlowNode::getForTaint('sink', $location, TaintKind::SECRET_KEY);
        $graph = new TaintFlowGraph();
        $graph->addSink($sink);

        $taints_of_the_sources = $complement_first
            ? [$complement, TaintKind::SYSTEM_SECRET]
            : [TaintKind::SYSTEM_SECRET, $complement];
        foreach ($taints_of_the_sources as $taints) {
            $source = DataFlowNode::getForTaint('source', $location, $taints);
            $graph->addSource($source);
            $graph->addPath($source, $sink, '=');
        }

        $codebase->taint_flow_graph = $graph;
        $graph->connectSinksAndSources($codebase->progress);

        $types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $types[] = $issue->type;
        }

        $this->assertSame(['TaintedTimingComparison'], $types);
    }

    /**
     * @return array<string, array{bool}>
     * @psalm-pure
     */
    public static function providerComplementFirst(): array
    {
        return ['complement first' => [true], 'system secret first' => [false]];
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
     * The nodes added while a file is analysed, by it or by a file it includes, don't keep their locations past its end
     */
    public function testNodesAreEncodedAtTheEndOfTheirFile(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $location = new Raw('$a = 1;', $file_path, 'somefile.php', 0, 4);
        $a = DataFlowNode::getForAssignment('$a', $location);
        $b = DataFlowNode::getForAssignment('$b', $location);
        $c = DataFlowNode::getForAssignment('$c', $location);

        $graph = new TaintFlowGraph();
        $outer_paths = $graph->startFile('a.php');
        $graph->addNode($a);
        $graph->addNode($b);
        $included_outer_paths = $graph->startFile('b.php');
        $graph->addNode($b);
        $graph->endAnalysis($included_outer_paths);
        $graph->addNode($a);
        $graph->addNode($c);

        $property = new ReflectionProperty(TaintFlowGraph::class, 'nodes');
        /** @var array<string, string|DataFlowNode> $nodes */
        $nodes = $property->getValue($graph);
        $this->assertSame([$a->id => $a, $c->id => $c], array_filter($nodes, is_object(...)));

        $graph->endAnalysis($outer_paths);

        /** @var array<string, string|DataFlowNode> $nodes */
        $nodes = $property->getValue($graph);
        $this->assertSame([$a->id, $b->id, $c->id], array_keys($nodes));
        $this->assertSame([], array_filter($nodes, is_object(...)));
    }

    /**
     * A path `=` without taints doesn't have to be added again, unless another path has replaced it since
     */
    public function testPlainPathsAreMissingOnceAnotherPathReplacesOne(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $location = new Raw('$a = 1;', $file_path, 'somefile.php', 0, 4);

        $graph = new TaintFlowGraph();
        $a = DataFlowNode::getForAssignment('$a', $location);
        $b = DataFlowNode::getForAssignment('$b', $location);
        $global = DataFlowNode::getForGlobalVariable('a');
        // the value read from a global holds its node, which has no path to itself
        $nodes = [$a->id => $a, $b->id => $b, $global->id => $global];

        $this->assertFalse($graph->hasPlainPaths($nodes, $global));
        $graph->addPath($a, $global, '=');
        $this->assertFalse($graph->hasPlainPaths($nodes, $global));
        $graph->addPath($b, $global, '=');
        $this->assertTrue($graph->hasPlainPaths($nodes, $global));

        $graph->addPath($b, $global, '=', 0, TaintKind::INPUT_NOSQL);
        $this->assertFalse($graph->hasPlainPaths($nodes, $global));
        $graph->addPath($b, $global, '=');
        $this->assertTrue($graph->hasPlainPaths($nodes, $global));

        $graph->addPath($b, $global, 'param-out');
        $this->assertFalse($graph->hasPlainPaths($nodes, $global));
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

        $read = fn(string $property): array => (array) (fn(): mixed => $this->{$property})->call($unserialized);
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

    /**
     * PHP allocates 320 bytes for an object of up to 17 properties, 384 from the 18th.
     */
    public function testLocationFitsIn320Bytes(): void
    {
        $before = memory_get_usage();
        $locations = [];
        foreach (range(1, 10_000) as $_) {
            $locations[] = CodeLocation::fromCompactState('/a/b.php', 'b.php', 10, 100, 120, []);
        }
        $bytes_per_location = (memory_get_usage() - $before) / 10_000;

        $this->assertCount(10_000, $locations);
        // with the array holding them: ~365, ~429 with 18 properties
        $this->assertLessThan(400, $bytes_per_location);
    }

    public function testCompactStateReturnsTheStateItWasMadeFrom(): void
    {
        // Private, protected and public properties: their keys in (array) $this differ
        $state = [
            'file_end' => 119,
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
     * Every property but the file, raw offsets, raw line number, previous location and located code goes in the
     * compact state, in the order of the declarations, once it differs from its value in a location made of those alone.
     */
    public function testCompactStateHoldsEveryOtherProperty(): void
    {
        $kept = [
            'file_path',
            'file_name',
            'raw_line_number',
            'raw_file_start',
            'raw_file_end',
            'previous_location',
            'located_code',
        ];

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

    /**
     * Each key fetched from the parameter of a specialized function is followed on its own (see
     * TaintFlowResolution::getFilter()). Past MAX_FILTER_STATES, what they reach is walked once for all of them, and
     * still reported with the sources of each call.
     */
    public function testManyKeysFetchedFromAParameterKeepTheSourcesOfEachCall(): void
    {
        $body = '';
        for ($i = 1; $i <= 60; $i++) {
            $body .= "        if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $steps = '';
        for ($i = 1; $i <= 300; $i++) {
            // two ways to go on, or the walk would skip the nodes
            $steps .= "        \$s = rand(0, 1) ? \$s . 'a' : \$s . 'b';\n";
        }

        Perf\Collector::start(null, []);
        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            class Page {
                public int $shown = 0;
                public function show(string $s): void {
                    $this->shown++;
' . $steps . '
                    echo $s;
                }
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function render(Page $page, array $a): void {
                $html = "";
' . $body . '
                $page->show($html);
            }
            render(new Page(), ["k1" => (string) $_GET["a"]]);
            render(new Page(), ["k60" => (string) $_POST["b"]]);
            render(new Page(), ["k30" => (string) $_COOKIE["c"]]);
            render(new Page(), ["other" => (string) $_REQUEST["d"]]);'], false, max_filter_states: 5_000);
        $caps = array_column(Perf\Collector::finish(0, 0)['caps'] ?? [], 'count', 'name');
        Perf\Collector::reset();

        $sources = [];

        foreach ($issues as $issue) {
            foreach (['$_GET', '$_POST', '$_COOKIE', '$_REQUEST'] as $source) {
                if (str_starts_with($issue, '["TaintedHtml"') && str_contains($issue, $source)) {
                    $sources[$source] = true;
                }
            }
        }

        ksort($sources);
        $this->assertSame(['$_COOKIE', '$_GET', '$_POST'], array_keys($sources));
        $this->assertArrayHasKey('taint.filter_states', $caps);
    }

    /**
     * A fetch of a key set before the flows converged asks which key they were set under: each call keeps its sources
     * past that fetch too.
     */
    public function testManyKeysFetchedFromAParameterKeepTheSourcesPastAnotherFetch(): void
    {
        $body = '';
        for ($i = 1; $i <= 60; $i++) {
            $body .= "        if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $steps = '';
        for ($i = 1; $i <= 300; $i++) {
            $steps .= "        \$s = rand(0, 1) ? \$s . 'a' : \$s . 'b';\n";
        }

        $array_steps = '';
        for ($i = 1; $i <= 13; $i++) {
            $array_steps .= "        if (rand(0, 1)) { \$row = ['outer' => ['n$i' => \$s]]; }\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            class Page {
                public int $shown = 0;
                public function show(string $s): void {
                    $this->shown++;
' . $steps . '
                    $row = ["outer" => ["title" => "t"]];
' . $array_steps . '
                    $row = rand(0, 1) ? $row : $row;
                    $row = rand(0, 1) ? $row : $row;
                    echo $row["outer"]["n3"];
                    echo $row["outer"]["title"];
                }
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function render(Page $page, array $a): void {
                $html = "";
' . $body . '
                $page->show($html);
            }
            render(new Page(), ["k1" => (string) $_GET["a"]]);
            render(new Page(), ["k60" => (string) $_POST["b"]]);
            render(new Page(), ["k30" => (string) $_COOKIE["c"]]);
            render(new Page(), ["other" => (string) $_REQUEST["d"]]);'], false, max_filter_states: 5_000);

        $sources = [];

        foreach ($issues as $issue) {
            foreach (['$_GET', '$_POST', '$_COOKIE', '$_REQUEST'] as $source) {
                if (str_starts_with($issue, '["TaintedHtml"') && str_contains($issue, $source)) {
                    $sources[$source] = ($sources[$source] ?? 0) + 1;
                }
            }
        }

        ksort($sources);
        $this->assertSame(['$_COOKIE' => 1, '$_GET' => 1, '$_POST' => 1], $sources);
    }

    /**
     * What a call gives a function changing global state, called in a specialized one, leaves through that call only.
     */
    public function testManyKeysFetchedInAnImpureFunctionLeaveThroughTheirCall(): void
    {
        $body = '';
        for ($i = 1; $i <= 60; $i++) {
            $body .= "        if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $steps = '';
        for ($i = 1; $i <= 100; $i++) {
            $steps .= "        \$html = rand(0, 1) ? \$html . 'a' : \$html . 'b';\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            /** @param array<string, string> $a */
            function build(array $a): string {
                global $n;
                $n = 1;
                $html = "";
' . $body . $steps . '
                return $html;
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function render(array $a): string {
                return build($a);
            }
            echo render(["k1" => (string) $_GET["a"]]);
            echo render(["k2" => "safe"]);'], false, max_filter_states: 1_000);

        $this->assertCount(
            1,
            array_filter($issues, static fn(string $issue): bool => str_starts_with($issue, '["TaintedHtml"')),
        );
    }

    /**
     * However many keys a specialized function sets, a fetch of one doesn't take the values of the others.
     */
    public function testManyKeysFetchedFromAParameterKeepTheManyKeysTheFunctionSets(): void
    {
        $body = '';
        for ($i = 1; $i <= 20; $i++) {
            $body .= "        if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $keys = '';
        for ($i = 1; $i <= 9; $i++) {
            $keys .= "'r$i' => \$html, ";
        }

        $steps = '';
        for ($i = 1; $i <= 100; $i++) {
            $steps .= "        \$row = rand(0, 1) ? \$row + ['p' => 'a'] : \$row + ['q' => 'b'];\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function render(array $a): void {
                $html = "";
' . $body . '
                $row = [' . $keys . '"safe" => str_repeat("a", rand(1, 2))];
' . $steps . '
                echo $row["safe"];
            }
            render(["k1" => (string) $_GET["a"]]);'], false, max_filter_states: 1_000);

        $this->assertSame([], $issues);
    }

    /**
     * What a place in a string removed stays removed: only the path of the URL is tainted.
     */
    public function testManyKeysFetchedFromAParameterKeepWhatAPlaceInAStringRemoves(): void
    {
        $body = '';
        for ($i = 1; $i <= 60; $i++) {
            $body .= "        if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $steps = '';
        for ($i = 1; $i <= 100; $i++) {
            $steps .= "        \$url = rand(0, 1) ? \$url . 'a' : \$url . 'b';\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function render(array $a): void {
                $html = "";
' . $body . '
                $url = "https://example.com/" . $html;
' . $steps . '
                file_get_contents($url);
            }
            render(["k1" => (string) $_GET["a"]]);'], false, max_filter_states: 1_000);

        $this->assertSame(
            ['TaintedUrlComponent'],
            array_map(static fn(string $issue): string => explode('"', $issue)[1], $issues),
        );
    }

    /**
     * A function called past the limit of another one keeps its own calls apart.
     */
    public function testManyKeysFetchedFromAParameterKeepTheCallsOfOtherFunctions(): void
    {
        $fetches =
            /** @psalm-pure */
            static function (int $count): string {
                $body = '';
                for ($i = 1; $i <= $count; $i++) {
                    $body .= "        if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
                }

                return $body;
            };

        $steps = static fn(string $var, int $count): string
            => str_repeat("        \$$var = rand(0, 1) ? \$$var . 'a' : \$$var . 'b';\n", $count);

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            function wrap(string $s): string {
                global $n;
                $n = 1;
                return $s;
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function big(array $a): void {
                $html = "";
' . $fetches(60) . $steps('html', 100) . '
                echo wrap(htmlspecialchars($html, ENT_QUOTES));
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function small(array $a): string {
                $html = wrap("x");
' . $fetches(14) . $steps('html', 30) . '
                return $html;
            }
            big(["k1" => (string) $_GET["a"]]);
            $q = (string) $_POST["b"];
' . $steps('q', 200) . '
            echo small(["k1" => $q]);
            echo small(["k2" => "safe"]);'], false, max_filter_states: 1_000);

        $last_issues = array_filter(
            $issues,
            static fn(string $issue): bool => str_contains($issue, 'echo small([\"k2\" => \"safe\"]);'),
        );

        $this->assertNotSame([], $last_issues);
        $this->assertSame([], array_filter($last_issues, static fn(string $issue): bool => str_contains($issue, '$_POST')));
    }

    /**
     * The flows a filter gets from a walk that went on before they converged do converge.
     */
    public function testManyCallsKeepTheSinksOfEachKeyFetched(): void
    {
        $body = '';
        for ($i = 1; $i <= 20; $i++) {
            $body .= "\necho \$a['k$i'];";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             * @return array<string, string>
             * @psalm-flow ($a) -> return
             */
            function h(array $a): array {' . $body . '
                return $a;
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function r(array $a): void {
                ' . str_repeat("h(\$a);\n", 100) . '
                $b = h($a);
                echo $b["k13"];
            }
            r(["k13" => (string) $_GET["a"]]);
            r(["k1" => "x"]);'], false, max_filter_states: 500);

        $lines = [];

        foreach ($issues as $issue) {
            if (str_starts_with($issue, '["TaintedHtml"')) {
                /** @var array{string, string, int} $decoded */
                $decoded = json_decode($issue, true, 512, JSON_THROW_ON_ERROR);
                $lines[$decoded[2]] = true;
            }
        }

        $this->assertCount(21, $lines);
    }

    /**
     * Past nodes where flows from outside of the calls converged before those of the calls came, each call keeps its
     * sources too.
     */
    public function testManyKeysFetchedFromAParameterKeepTheSourcesPastEarlierFlows(): void
    {
        $body = '';
        for ($i = 1; $i <= 60; $i++) {
            $body .= "        if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $steps = '';
        for ($i = 1; $i <= 300; $i++) {
            $steps .= "        \$html = rand(0, 1) ? \$html . 'a' : \$html . 'b';\n";
        }

        $array_steps = '';
        for ($i = 1; $i <= 5; $i++) {
            $array_steps .= "        \$row = rand(0, 1) ? \$row : \$row;\n";
        }

        $earlier = '';
        for ($i = 1; $i <= 14; $i++) {
            $earlier .= "        \$page->show(['outer' => ['n$i' => (string) \$_POST['s']]]);\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            class Page {
                public int $shown = 0;
                /** @param array<string, array<string, string>> $row */
                public function show(array $row): void {
                    $this->shown++;
' . $array_steps . '
                    echo $row["outer"]["n1"];
                }
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function render(Page $page, array $a): void {
                $html = "";
' . $body . $steps . '
                $page->show(["outer" => ["n1" => $html]]);
            }
            $page = new Page();
' . $earlier . '
            render($page, ["k1" => (string) $_GET["a"]]);
            render($page, ["k60" => (string) $_REQUEST["b"]]);
            render($page, ["k30" => (string) $_COOKIE["c"]]);'], false, max_filter_states: 5_000);

        $sources = [];

        foreach ($issues as $issue) {
            foreach (['$_GET', '$_POST', '$_COOKIE', '$_REQUEST'] as $source) {
                if (str_starts_with($issue, '["TaintedHtml"') && str_contains($issue, $source)) {
                    $sources[$source] = true;
                }
            }
        }

        ksort($sources);
        $this->assertSame(['$_COOKIE', '$_GET', '$_POST', '$_REQUEST'], array_keys($sources));
    }

    /**
     * Past MAX_FILTER_STATES too, what a call of a specialized function gives it leaves through that call only.
     */
    public function testManyKeysFetchedFromAParameterLeaveThroughTheirCall(): void
    {
        $body = '';
        for ($i = 1; $i <= 60; $i++) {
            $body .= "        if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $steps = '';
        for ($i = 1; $i <= 300; $i++) {
            $steps .= "        \$html = rand(0, 1) ? \$html . 'a' : \$html . 'b';\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function render(array $a): string {
                $html = "";
' . $body . $steps . '
                return $html;
            }
            echo render(["k1" => (string) $_GET["a"]]);
            echo render(["k2" => "safe"]);'], false, max_filter_states: 5_000);

        $lines = [];

        foreach ($issues as $issue) {
            /** @var array{string, string, int} $data */
            $data = json_decode($issue, true, 512, JSON_THROW_ON_ERROR);
            [$type, , $line] = $data;

            if ($type === 'TaintedHtml') {
                $lines[$line] = true;
            }
        }

        // the line of the first call
        $this->assertSame([371 => true], $lines);
    }

    /**
     * Past MAX_FILTER_STATES too, a fetch of a key the specialized function sets, in it or from what it returns, doesn't
     * take the values of the others.
     */
    public function testManyKeysFetchedFromAParameterKeepTheKeysTheFunctionSets(): void
    {
        $body = '';
        for ($i = 1; $i <= 60; $i++) {
            $body .= "                if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $step = "                \$b = rand(0, 1) ? \$b + ['p' => 'a'] : \$b + ['q' => 'b'];\n";

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             * @return array<string, string>
             */
            function render(array $a): array {
                $html = "";
' . $body . '
                $b = ["tainted" => $html, "safe" => str_repeat("a", rand(1, 2))];
' . str_repeat($step, 300) . '
                echo $b["safe"];
                echo $b["tainted"];

                return $b;
            }
            echo render(["k1" => (string) $_GET["a"]])["safe"];
            echo render(["k1" => (string) $_GET["a"]])["tainted"];'], false, max_filter_states: 5_000);

        $lines = [];

        foreach ($issues as $issue) {
            /** @var array{string, string, int} $data */
            $data = json_decode($issue, true, 512, JSON_THROW_ON_ERROR);
            [$type, , $line] = $data;

            if ($type === 'TaintedHtml') {
                $lines[$line] = true;
            }
        }

        ksort($lines);
        // the lines of the two "tainted" keys
        $this->assertSame([373 => true, 378 => true], $lines);
    }

    /**
     * Past MAX_FILTER_STATES too, a call made in a specialized function gets the taint of the key it is given under, and
     * its fetches of the other keys don't take it.
     */
    public function testManyCallsFetchingKeysOfAParameterTakeTheTaintOfItsKey(): void
    {
        $fetches = '';
        for ($i = 1; $i <= 13; $i++) {
            $fetches .= "                echo \$a['k$i'];\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             * @return array<string, string>
             * @psalm-flow ($a) -> return
             */
            function show(array $a): array {
' . $fetches . '
                return $a;
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function render(array $a): void {
' . str_repeat("                show(\$a);\n", 400) . '
            }
            render(["k13" => (string) $_GET["a"]]);
            render(["k1" => "safe"]);'], false, max_filter_states: 5_000);

        $lines = [];

        foreach ($issues as $issue) {
            /** @var array{string, string, int} $data */
            $data = json_decode($issue, true, 512, JSON_THROW_ON_ERROR);
            [$type, , $line] = $data;

            if ($type === 'TaintedHtml') {
                $lines[$line] = true;
            }
        }

        // the line fetching the last key
        $this->assertSame([21 => true], $lines);
    }

    /**
     * Past MAX_FILTER_STATES too, what the calls of a specialized function leave in a static property is reported once
     */
    public function testManyKeysFetchedFromAParameterLeaveTheCallsInSharedState(): void
    {
        $body = '';
        for ($i = 1; $i <= 60; $i++) {
            $body .= "                if (rand(0, 1)) { \$html = \$html . \$a['k$i']; }\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            final class Page {
                public static string $html = "";
            }
            /**
             * @psalm-taint-specialize
             * @param array<string, string> $a
             */
            function fill(array $a): void {
                $html = "";
' . $body . str_repeat("                \$html = rand(0, 1) ? \$html . 'a' : \$html . 'b';\n", 200) . '
                Page::$html = $html;
            }
            fill(["k1" => (string) $_GET["a"]]);
            fill(["k2" => (string) $_POST["b"]]);
            fill(["k3" => (string) $_COOKIE["c"]]);
            echo Page::$html;'], false, max_filter_states: 5_000);

        $this->assertCount(
            1,
            array_filter($issues, static fn(string $issue): bool => str_starts_with($issue, '["TaintedHtml"')),
        );
    }

    /**
     * MAX_FILTER_STATES only bounds the walks of calls: a property many arrays are set in is a convergence already, and
     * reports the first flow giving it each taint
     */
    public function testManyKeysFetchedFromAPropertyKeepTheSourcesTheyHad(): void
    {
        $sets = '';
        foreach (range(1, 14) as $i) {
            $sets .= "                if (rand(0, 1)) { Store::\$a['x'] = ['k$i' => (string) \$_GET['a']]; }\n";
        }

        $fetches = '';
        foreach (range(1, 60) as $i) {
            $fetches .= "                if (rand(0, 1)) { \$html = \$html . \$a['x']['k$i']; }\n";
        }

        $issues = $this->analyzeWithMergeOrder(['page.php' => '<?php
            final class Store {
                /** @var array<string, array<string, string>> */
                public static array $a = [];
            }
            function fill(): void {
' . $sets . '
            }
            function show(): void {
                $a = Store::$a;
                $html = "";
' . $fetches . str_repeat("                \$html = rand(0, 1) ? \$html . 'a' : \$html . 'b';\n", 300) . '
                echo $html;
            }
            fill();
            show();'], false, max_filter_states: 5_000);

        $this->assertCount(
            12,
            array_filter($issues, static fn(string $issue): bool => str_starts_with($issue, '["TaintedHtml"')),
        );
    }
}
