<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Perf;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpParser\Node\Stmt\Nop;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ConcatAnalyzer;
use Psalm\Internal\EventDispatcher;
use Psalm\Internal\Perf\Collector;
use Psalm\Internal\Perf\DumpWriter;
use Psalm\Internal\Type\IntMask;
use Psalm\Plugin\EventHandler\ClassFilePathProviderInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\StatementsSource;
use Psalm\Tests\Config\Plugin\EventHandler\TaintedCall\TaintedCallPlugin;
use Psalm\Type\TaintKind;

use function array_column;
use function array_map;
use function range;
use function strval;

/**
 * @psalm-import-type WorkerPerf from Collector
 * @psalm-import-type FileRecord from Collector
 * @psalm-import-type StatementRecord from Collector
 * @psalm-import-type FunctionRecord from Collector
 */
final class CollectorTest extends TestCase
{
    /** The nanoseconds Collector reads as the time; a test moves it with advance() instead of waiting */
    private int $now_ns = 1_000_000_000;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        Collector::setClock(fn(): int => $this->now_ns);
    }

    #[Override]
    protected function tearDown(): void
    {
        Collector::reset();
        Collector::setClock(null);
        parent::tearDown();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function advance(int $microseconds): void
    {
        $this->now_ns += $microseconds * 1_000;
    }

    public function testExecutionsOfOneStatementAreOneHotItemWithTheirPasses(): void
    {
        Collector::start(null, []);

        for ($i = 0; $i < 30; ++$i) {
            Collector::recordStatement('src/F.php', 271, 'Stmt_If', 40_000, 41_000);
        }

        Collector::recordStatement('src/F.php', 5, 'Stmt_Echo', 1_500, 1_500);

        for ($i = 0; $i < 2; ++$i) {
            Collector::recordFunction('src/F.php', 20, 'A::__construct', 'initializations', 20_000, 20_000);
            Collector::recordFunction('src/F.php', 20, 'A::__construct', 'body', 20_000, 20_000);
        }

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame([[271, 30, 1_200_000], [5, 1, 1_500]], array_map(
            static fn(array $r): array => [$r['line'], $r['passes'], $r['self_us']],
            $result['hot']['statements'],
        ));
        // each pass of the constructor is an entry of its own
        $this->assertSame(['body', 'initializations'], array_column($result['hot']['functions'], 'pass'));
        $this->assertSame([2, 2], array_column($result['hot']['functions'], 'passes'));
    }

    public function testAddWorkerDataMergesWhatTheWorkersRecorded(): void
    {
        Collector::start(null, []);
        Collector::poolStart('analysis', 2);
        $statement = ['path' => 'src/F.php', 'line' => 3, 'node' => 'Stmt_If', 'passes' => 2, 'self_us' => 5, 'wall_us' => 7];
        $function = ['path' => 'src/F.php', 'line' => 1, 'id' => 'f', 'pass' => 'body', 'passes' => 1, 'self_us' => 4,
            'wall_us' => 9];

        Collector::addWorkerData(self::workerPerf(
            101,
            [self::file('analysis', 'src/A.php', 101, 1_000), self::file('scan', 'src/Lazy.php', 101, 400)],
            [$statement],
            [$function],
        ));
        Collector::addWorkerData(self::workerPerf(102, [self::file('analysis', 'src/B.php', 102, 500)], [$statement], [$function]));
        Collector::poolEnd();

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame([[4, 10, 14]], array_map(
            static fn(array $r): array => [$r['passes'], $r['self_us'], $r['wall_us']],
            $result['hot']['statements'],
        ));
        $this->assertSame([[2, 8, 18]], array_map(
            static fn(array $r): array => [$r['passes'], $r['self_us'], $r['wall_us']],
            $result['hot']['functions'],
        ));
        // the scan inside the analysis of a file is part of it, so it is not busy time of its own
        $this->assertSame([[101, 1, 1_000], [102, 1, 500]], array_map(
            static fn(array $worker): array => [$worker['pid'], $worker['tasks'], $worker['busy_us']],
            $result['pools'][0]['workers'],
        ));
        $this->assertSame(
            ['parses' => 4, 'cache_hits' => 6],
            $result['parser'],
        );
    }

    public function testThePoolSummaryNamesTheFileThatEndedLastAndTheCpuShare(): void
    {
        Collector::start(null, []);
        Collector::poolStart('analysis', 3);
        Collector::addWorkerData(['end_us' => 3_000_000] + self::workerPerf(101, [
            ['start_us' => 100_000, 'cpu_us' => 500_000] + self::file('analysis', 'src/A.php', 101, 1_000_000),
            ['start_us' => 1_100_000, 'cpu_us' => 1_000_000] + self::file('analysis', 'src/Slow.php', 101, 1_900_000),
            // inside the analysis of src/Slow.php
            ['start_us' => 2_900_000] + self::file('scan', 'src/Lazy.php', 101, 100_000),
        ]));
        Collector::addWorkerData(['end_us' => 1_200_000] + self::workerPerf(102, [
            ['start_us' => 100_000, 'cpu_us' => 620_000] + self::file('analysis', 'src/B.php', 102, 1_100_000),
        ]));
        Collector::poolEnd();
        // a later pool with a worker of the same pid
        Collector::poolStart('analysis', 1);
        Collector::addWorkerData(['start_us' => 4_000_000, 'end_us' => 5_000_000] + self::workerPerf(101, [
            ['start_us' => 4_000_000] + self::file('analysis', 'src/Later.php', 101, 1_000_000),
        ]));
        Collector::poolEnd();
        // a worker that got no file
        Collector::poolStart('scan', 0);
        Collector::addWorkerData(['role' => 'scan'] + self::workerPerf(103, []));
        Collector::poolEnd();
        // a pool without the data of its workers
        Collector::poolStart('scan', 1);
        Collector::poolEnd();

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $summary = DumpWriter::summary(
            $result,
            ['classlikes' => 0, 'functions' => 0, 'methods' => 0, 'file_storages' => 0],
            null,
        );
        $this->assertStringContainsString(
            "\nanalysis pool: 2 workers, 3 tasks, busy imbalance 1.45 (max / mean), cpu 53% of busy time\n"
            . "  tail 1.80 s, last file: src/Slow.php (1.90 s, started 1.10 s into the run)\n"
            . "\nanalysis pool: 1 workers, 1 tasks, busy imbalance 1.00 (max / mean), cpu 100% of busy time\n"
            . "  tail 0.00 s, last file: src/Later.php (1.00 s, started 4.00 s into the run)\n"
            . "\nscan pool: 1 workers, 0 tasks, busy imbalance 1.00 (max / mean), cpu 100% of busy time\n"
            . "  tail 0.00 s\n"
            . "\nSlowest files by CPU\n",
            $summary,
        );
    }

    public function testNestedStatementsAreTimedByTheirOwnTime(): void
    {
        Collector::start(null, []);
        $source = $this->createStub(StatementsSource::class);
        $source->method('getFilePath')->willReturn('/p/src/N.php');
        $source->method('getFileName')->willReturn('src/N.php');

        // as StatementsAnalyzer does: the outer statement starts, and its child is analysed inside it
        $outer_start = Collector::statementStart();
        $inner_start = Collector::statementStart();
        $this->advance(5_000);
        Collector::statementEnd($source, new Nop(['startLine' => 11]), $inner_start);
        $this->advance(5_000);
        Collector::statementEnd($source, new Nop(['startLine' => 10]), $outer_start);

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $wall = array_column($result['hot']['statements'], 'wall_us', 'line');
        $self = array_column($result['hot']['statements'], 'self_us', 'line');

        // the outer one took 10 ms with the inner one, and 5 ms of its own
        $this->assertSame(10_000, $wall[10]);
        $this->assertSame(5_000, $self[10]);
        $this->assertSame(5_000, $wall[11]);
        $this->assertSame(5_000, $self[11]);
    }

    public function testAStatementTakesTheTimeOfAllItsChildren(): void
    {
        Collector::start(null, []);
        $source = $this->createStub(StatementsSource::class);
        $source->method('getFilePath')->willReturn('/p/src/N.php');
        $source->method('getFileName')->willReturn('src/N.php');

        $outer = Collector::statementStart();
        foreach ([11, 12] as $line) {
            $inner = Collector::statementStart();
            $this->advance(5_000);
            Collector::statementEnd($source, new Nop(['startLine' => $line]), $inner);
        }
        $this->advance(2_000);
        Collector::statementEnd($source, new Nop(['startLine' => 10]), $outer);

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(
            [11 => 5_000, 12 => 5_000, 10 => 2_000],
            array_column($result['hot']['statements'], 'self_us', 'line'),
        );
    }

    public function testFunctionLikePassesAreRankedByTheirOwnTime(): void
    {
        Collector::start(null, []);

        // an outer pass of 100 ms, with an inner pass of 60 ms in it
        $outer = Collector::functionStart();
        $this->advance(40_000);
        $inner = Collector::functionStart();
        $this->advance(60_000);
        Collector::functionEnd('/p/src/F.php', 'src/F.php', 20, 'inner', false, $inner);
        Collector::functionEnd('/p/src/F.php', 'src/F.php', 10, 'outer', false, $outer);

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        // the inner pass took more of its own time than the outer one, though the outer one took longer in all
        $this->assertSame(['inner', 'outer'], array_column($result['hot']['functions'], 'id'));
        $this->assertSame(
            ['inner' => 60_000, 'outer' => 40_000],
            array_column($result['hot']['functions'], 'self_us', 'id'),
        );
        $this->assertSame(
            ['inner' => 60_000, 'outer' => 100_000],
            array_column($result['hot']['functions'], 'wall_us', 'id'),
        );
    }

    public function testAFileRecordHoldsThePathItStartedWithAndTheStorageOfItsOwnScan(): void
    {
        Collector::start(null, []);

        $analysis = Collector::fileStart('/proj/src/A.php', 'src/A.php');
        $scan = Collector::fileStart('/proj/src/Lazy.php', 'src/Lazy.php');
        Collector::setScan('reused', 120);
        Collector::scanEnd($scan, true);
        // a file that is not scanned at all
        Collector::scanEnd(Collector::fileStart('/proj/src/Skipped.php', 'src/Skipped.php'), false);
        Collector::analysisEnd($analysis, 3);

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(
            [
                ['src/A.php', 'analysis', null, null, 3],
                ['src/Lazy.php', 'scan', 'reused', 120, null],
                ['src/Skipped.php', 'scan', 'cold', 0, null],
            ],
            array_map(
                static fn(array $r): array => [
                    $r['path'], $r['op'], $r['storage'] ?? null, $r['size_bytes'] ?? null, $r['issues'] ?? null,
                ],
                $result['files'],
            ),
        );
    }

    public function testAPoolHoldsTheSizeOfTheResultsOfItsOwnWorkers(): void
    {
        Collector::start(null, []);
        Collector::poolStart('scan', 1);
        Collector::poolEnd();
        // outside of a pool
        Collector::payload(1_000);
        Collector::poolStart('analysis', 2);
        Collector::payload(30);
        Collector::payload(50);
        Collector::payload(20);
        Collector::poolEnd();

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(
            [[null, null], [100, 50]],
            array_map(
                static fn(array $pool): array => [$pool['payload_bytes'] ?? null, $pool['payload_max_bytes'] ?? null],
                $result['pools'],
            ),
        );
    }

    public function testHandlersOfCallTaintsAreTimed(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->registerClass(TaintedCallPlugin::class);
        $event = new AddRemoveCallTaintsEvent(
            $this->createStub(Codebase::class),
            'dirty',
            null,
            null,
            $this->createStub(CodeLocation::class),
        );
        Collector::start(null, []);

        $this->assertSame([TaintKind::INPUT_HTML, 0], $dispatcher->dispatchAddRemoveCallTaints($event));

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(
            [
                [TaintedCallPlugin::class, 'AddCallTaints', 'plugin', 1],
                [TaintedCallPlugin::class, 'RemoveCallTaints', 'plugin', 1],
            ],
            array_map(
                static fn(array $hook): array => [$hook['handler'], $hook['hook'], $hook['origin'], $hook['calls']],
                $result['hooks'],
            ),
        );
    }

    public function testHandlersOfClassFilePathsAreTimed(): void
    {
        $provider = new class implements ClassFilePathProviderInterface {
            /** @psalm-pure */
            #[Override]
            public static function getClassFilePath(string $class): ?string
            {
                return $class === self::class ? __FILE__ : null;
            }
        };
        $dispatcher = new EventDispatcher();
        $dispatcher->registerClass($provider::class);
        Collector::start(null, []);

        $this->assertSame(__FILE__, $dispatcher->dispatchClassFilePath($provider::class));

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(
            [['ClassFilePathProvider', 1]],
            array_map(
                static fn(array $hook): array => [$hook['hook'], $hook['calls']],
                $result['hooks'],
            ),
        );
    }

    public function testAClosureIsWrappedOnlyWhileCollecting(): void
    {
        $handler = static fn(Nop $stmt): int => $stmt->getStartLine();
        $this->assertSame($handler, Collector::wrap($handler, 'MethodParams'));

        Collector::start(null, []);
        $wrapped = Collector::wrap($handler, 'MethodParams');
        $this->assertNotSame($handler, $wrapped);
        $this->assertSame(7, $wrapped(new Nop(['startLine' => 7])));

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(['MethodParams' => 1], array_column($result['hooks'], 'calls', 'hook'));
    }

    public function testCapsAreCountedByTheFileTheyAreHitInAndMergedFromTheWorkers(): void
    {
        Collector::cap('algebra.simplify_cnf.too_many_clauses');
        Collector::start(null, []);
        Collector::cap('taint.filters');

        $analysis = Collector::fileStart('/proj/src/A.php', 'src/A.php');
        Collector::cap('algebra.simplify_cnf.too_many_clauses');
        $scan = Collector::fileStart('/proj/src/Lazy.php', 'src/Lazy.php');
        Collector::cap('algebra.simplify_cnf.too_many_clauses');
        Collector::scanEnd($scan, false);
        // back in the analysis of the file that the scan happened in
        Collector::cap('algebra.simplify_cnf.too_many_clauses');
        Collector::analysisEnd($analysis, 0);
        Collector::cap('taint.filters');

        $worker_places = ['src/B.php' => 5, 'src/C.php' => 3, 'src/D.php' => 1, 'src/E.php' => 1, 'src/F.php' => 1];
        Collector::addWorkerData(self::workerPerf(101, [], caps: [
            'algebra.simplify_cnf.too_many_clauses' => $worker_places,
            'taint.filters' => ['' => 4],
        ]));

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(
            [
                [
                    'name' => 'algebra.simplify_cnf.too_many_clauses',
                    'count' => 14,
                    // the files where it was hit most, then by path
                    'places' => [
                        ['path' => 'src/B.php', 'count' => 5],
                        ['path' => 'src/C.php', 'count' => 3],
                        ['path' => 'src/A.php', 'count' => 2],
                        ['path' => 'src/D.php', 'count' => 1],
                        ['path' => 'src/E.php', 'count' => 1],
                    ],
                ],
                // hit outside of any file
                ['name' => 'taint.filters', 'count' => 6, 'places' => []],
            ],
            $result['caps'],
        );
    }

    public function testAWorkerReportsOnlyTheCapsItHit(): void
    {
        Collector::start(null, []);
        Collector::cap('taint.filters');
        Collector::workerStart('analysis');

        $analysis = Collector::fileStart('/proj/src/A.php', 'src/A.php');
        Collector::cap('if.too_many_clauses');
        Collector::analysisEnd($analysis, 0);

        $this->assertSame(['if.too_many_clauses' => ['src/A.php' => 1]], Collector::workerData()['caps'] ?? null);
    }

    public function testAThresholdCountsOnlyWhenItCutsTheAnalysisShort(): void
    {
        Collector::start(null, []);

        $this->assertNotSame('int', IntMask::getType(0b1_1111_1111)->getId());
        $this->assertSame('int<0, 1023>', IntMask::getType(0b11_1111_1111)->getId());
        $this->assertSame(['ac', 'ad', 'bc', 'bd'], ConcatAnalyzer::concatLiterals(['a', 'b'], ['c', 'd']));
        $this->assertNull(
            ConcatAnalyzer::concatLiterals(array_map(strval(...), range(1, 9)), array_map(strval(...), range(1, 8))),
        );

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        $this->assertSame(
            ['concat.literal_combinations' => 1, 'int_mask.literal_bits' => 1],
            array_column($result['caps'], 'count', 'name'),
        );
    }

    public function testWorkIsCountedAndMergedFromTheWorkers(): void
    {
        Collector::work('expressions');
        Collector::start(null, []);
        Collector::work('expressions');
        Collector::work('expressions');
        Collector::work('context.clones');
        Collector::statementEnd($this->createStub(StatementsSource::class), new Nop(), Collector::statementStart());
        Collector::functionEnd('/proj/src/A.php', 'src/A.php', 3, 'f', false, Collector::functionStart());

        Collector::addWorkerData(self::workerPerf(101, [], work: ['expressions' => 3, 'loop.body_passes' => 1]));

        $result = Collector::finish(0, 0);

        $this->assertNotNull($result);
        // by name, and nothing of what was done before the collection started
        $this->assertSame(
            [
                'context.clones' => 1,
                'expressions' => 5,
                'function_like.passes' => 1,
                'loop.body_passes' => 1,
                'statements' => 1,
            ],
            $result['work'],
        );
    }

    public function testAWorkerReportsOnlyTheWorkItDid(): void
    {
        Collector::start(null, []);
        Collector::work('context.clones');
        Collector::workerStart('analysis');
        Collector::work('expressions');

        $this->assertSame(['expressions' => 1], Collector::workerData()['work'] ?? null);
    }

    public function testDisabledCollectorRecordsNothing(): void
    {
        $this->assertFalse(Collector::$enabled);
        $this->assertSame('', Collector::stage('scan.files'));
        $this->assertNull(Collector::workerData());

        Collector::poolStart('scan', 10);
        Collector::addWorkerData(self::workerPerf(1, [self::file('scan', 'src/A.php', 1, 10)]));
        Collector::poolEnd();

        $this->assertNull(Collector::finish(0, 0));
    }

    /**
     * @return array<string, array{string, string, ?string, string}> the path on disk, the path Psalm prints,
     *     the root of Psalm, what the dump shows
     * @psalm-pure
     */
    public static function displayPaths(): array
    {
        return [
            'project file' => ['/proj/src/A.php', 'src/A.php', null, 'src/A.php'],
            'absolute path of a missing file' => ['/home/me/src/A.php', '/home/me/src/A.php', null, '<external>/A.php'],
            'file of another phar' => [
                'phar:///x/other.phar/a/B.php',
                '../../phar:///x/other.phar/a/B.php',
                '/opt/psalm',
                '<external>/other.phar/a/B.php',
            ],
            'Psalm outside the project' => [
                '/opt/psalm/stubs/Core.phpstub',
                '../../opt/psalm/stubs/Core.phpstub',
                '/opt/psalm',
                '<psalm>/stubs/Core.phpstub',
            ],
        ];
    }

    #[DataProvider('displayPaths')]
    public function testDisplayPathNeverShowsADirectoryPsalmDidNotPrint(
        string $file_path,
        string $file_name,
        ?string $psalm_root,
        string $expected,
    ): void {
        $this->assertSame($expected, Collector::displayPath($file_path, $file_name, $psalm_root));
    }

    /**
     * @return FileRecord
     * @psalm-pure
     */
    private static function file(string $op, string $path, int $pid, int $wall_us): array
    {
        return [
            'op' => $op, 'path' => $path, 'pid' => $pid, 'start_us' => 0, 'wall_us' => $wall_us,
            'cpu_us' => $wall_us, 'peak_growth_bytes' => 0,
        ];
    }

    /**
     * @param list<FileRecord> $files
     * @param list<StatementRecord> $statements
     * @param list<FunctionRecord> $functions
     * @param array<string, array<string, int>> $caps
     * @param array<string, int> $work
     * @return WorkerPerf
     * @psalm-pure
     */
    private static function workerPerf(
        int $pid,
        array $files,
        array $statements = [],
        array $functions = [],
        array $caps = [],
        array $work = [],
    ): array {
        return [
            'pid' => $pid, 'role' => 'analysis', 'start_us' => 10, 'end_us' => 10_000, 'cpu_us' => 5_000,
            'cpu_sys_us' => 100, 'php_start_bytes' => 1_000, 'peak_growth_bytes' => 2_000, 'max_rss_bytes' => 3_000,
            'files' => $files, 'statements' => $statements, 'functions' => $functions, 'hooks' => [],
            'parser' => ['parses' => 2, 'cache_hits' => 3], 'caps' => $caps,
            'work' => $work,
        ];
    }
}
