<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\NullCancellation;
use Amp\Sync\Channel;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Fork\InitScannerTask;
use Psalm\Internal\Fork\ShutdownScannerTask;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Storage\FunctionStorage;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Type;

use function Amp\Sync\createChannelPair;
use function array_keys;
use function array_slice;

final class ScannerTasksTest extends TestCase
{
    /**
     * A forked scanner worker starts with the stubs the parent has, which the parent does not need back, so it
     * reports only the functions and constants it added itself.
     */
    public function testWorkerReportsOnlyTheGlobalsItAdded(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        /** @var Channel<void, void> $channel */
        [$channel] = createChannelPair();

        $codebase->functions->addGlobalFunction('inherited_function', new FunctionStorage());
        $codebase->addGlobalConstantType('INHERITED_CONSTANT', Type::getInt());
        $codebase->addUnresolvedGlobalConstant('INHERITED_UNRESOLVED_CONSTANT', new ScalarValue(1));

        (new InitScannerTask())->run($channel, new NullCancellation());

        $codebase->functions->addGlobalFunction('Added_Function', new FunctionStorage());
        $codebase->addGlobalConstantType('ADDED_CONSTANT', Type::getString());
        $codebase->addUnresolvedGlobalConstant('ADDED_UNRESOLVED_CONSTANT', new ScalarValue(2));

        $result = (new ShutdownScannerTask())->run($channel, new NullCancellation());

        $this->assertSame(['added_function'], array_keys($result['global_functions']));
        $this->assertSame(['ADDED_CONSTANT'], array_keys($result['global_constants']));
        $this->assertSame(['ADDED_UNRESOLVED_CONSTANT'], array_keys($result['unresolved_global_constants']));
    }

    /**
     * Merging what a worker reports into the parent leaves it with the same globals as merging all the worker has
     * (see Functions::addGlobalFunctions()), including when the worker replaced a stub it inherited.
     */
    public function testMergingWhatTheWorkerReportsLeavesTheParentWithAllOfTheWorkersGlobals(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        /** @var Channel<void, void> $channel */
        [$channel] = createChannelPair();

        $inherited = new FunctionStorage();
        $codebase->functions->addGlobalFunction('inherited_function', $inherited);
        $inherited_constant = Type::getInt();
        $codebase->addGlobalConstantType('INHERITED_CONSTANT', $inherited_constant);

        (new InitScannerTask())->run($channel, new NullCancellation());

        $added = new FunctionStorage();
        $codebase->functions->addGlobalFunction('inherited_function', new FunctionStorage());
        $codebase->functions->addGlobalFunction('added_function', $added);
        $added_constant = Type::getString();
        $codebase->addGlobalConstantType('INHERITED_CONSTANT', Type::getString());
        $codebase->addGlobalConstantType('ADDED_CONSTANT', $added_constant);

        $result = (new ShutdownScannerTask())->run($channel, new NullCancellation());

        // The stubs are static, so the parent is a new codebase with only what it had before the fork
        $parent = (new ProjectAnalyzer(
            $this->testConfig,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        ))->getCodebase();
        $parent->functions->addGlobalFunction('inherited_function', $inherited);
        $parent->addGlobalConstantType('INHERITED_CONSTANT', $inherited_constant);
        $parent->functions->addGlobalFunctions($result['global_functions']);
        $parent->addGlobalConstantTypes($result['global_constants']);

        $this->assertSame(
            ['inherited_function' => $inherited, 'added_function' => $added],
            $parent->functions->getAllStubbedFunctions(),
        );
        $this->assertSame(
            ['INHERITED_CONSTANT' => $inherited_constant, 'ADDED_CONSTANT' => $added_constant],
            $parent->getAllStubbedConstants(),
        );
    }

    /**
     * A forked scanner worker starts with the scan state of the parent, which it reports back only where it changed.
     */
    public function testWorkerReportsOnlyTheScanStateItChanged(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        /** @var Channel<void, void> $channel */
        [$channel] = createChannelPair();

        $this->addInheritedScanState($codebase);

        (new InitScannerTask())->run($channel, new NullCancellation());

        $this->addWorkerScanState($codebase);

        $result = (new ShutdownScannerTask())->run($channel, new NullCancellation());

        [, $files_to_deep_scan, , , , $classlike_files, , $scanned_files, , $scanned_file_hashes]
            = $result['scanner_data'];
        $this->assertSame(['/src/c.php' => '/src/c.php'], $files_to_deep_scan);
        $this->assertSame(['/src/a.php' => true, '/src/c.php' => true], $scanned_files);
        $this->assertSame(['/src/a.php' => 'a', '/src/c.php' => 'c'], $scanned_file_hashes);
        // sent whole, see Scanner::getThreadDataSince()
        $this->assertSame(['foo' => '/src/foo.php', 'bar' => '/src/c.php'], $classlike_files);

        [$existing_classlikes_lc, $classlike_kinds_lc] = $result['classlikes_data'];
        $this->assertSame(['missing' => true, 'bar' => true], $existing_classlikes_lc);
        $this->assertSame(['missing' => 1, 'bar' => 1], $classlike_kinds_lc);
    }

    /**
     * Merging what a worker reports leaves the parent with the scan state merging all the worker has gave it, in the
     * same order: the parent's own entries first.
     */
    public function testMergingWhatTheWorkerReportsLeavesTheParentWithTheWorkersScanState(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        /** @var Channel<void, void> $channel */
        [$channel] = createChannelPair();

        $this->addInheritedScanState($codebase);

        (new InitScannerTask())->run($channel, new NullCancellation());

        $this->addWorkerScanState($codebase);

        $result = (new ShutdownScannerTask())->run($channel, new NullCancellation());

        $parent = (new ProjectAnalyzer(
            $this->testConfig,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        ))->getCodebase();
        $this->addInheritedScanState($parent);
        $parent->classlikes->addThreadData($result['classlikes_data']);
        $parent->scanner->addThreadData($result['scanner_data']);

        [, $files_to_deep_scan, , , , $classlike_files, , $scanned_files, , $scanned_file_hashes]
            = $parent->scanner->getThreadData();
        $this->assertSame(
            ['/src/a.php' => '/src/a.php', '/src/b.php' => '/src/b.php', '/src/c.php' => '/src/c.php'],
            $files_to_deep_scan,
        );
        $this->assertSame(['/src/a.php' => true, '/src/b.php' => true, '/src/c.php' => true], $scanned_files);
        $this->assertSame(['/src/b.php' => 'b', '/src/a.php' => 'a', '/src/c.php' => 'c'], $scanned_file_hashes);
        $this->assertSame(['foo' => '/src/foo.php', 'bar' => '/src/c.php'], $classlike_files);

        // after the classlikes the codebase starts with
        [$existing_classlikes_lc, $classlike_kinds_lc] = $parent->classlikes->getThreadData();
        $this->assertSame(
            ['foo' => true, 'missing' => true, 'bar' => true],
            array_slice($existing_classlikes_lc, -3, null, true),
        );
        $this->assertSame(['foo' => 1, 'missing' => 1, 'bar' => 1], array_slice($classlike_kinds_lc, -3, null, true));
    }

    /**
     * The entries the parent holds keep their place ahead of those a worker reports, as when the worker reported
     * everything it inherited.
     */
    public function testMergingAWorkersNewEntriesPutsThemAfterTheParentsOwn(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addThreadData([[], ['/src/a.php' => '/src/a.php'], [], [], [], [], [], [], [], [], []]);
        $codebase->classlikes->addFullyQualifiedClassName('Foo');

        $codebase->scanner->addThreadData([[], ['/src/b.php' => '/src/b.php'], [], [], [], [], [], [], [], [], []]);
        $codebase->classlikes->addThreadData([['bar' => true], ['bar' => 1], ['Bar' => 1], [], []]);

        $this->assertSame(
            ['/src/a.php' => '/src/a.php', '/src/b.php' => '/src/b.php'],
            $codebase->scanner->getThreadData()[1],
        );
        [$existing_classlikes_lc, $classlike_kinds_lc, $classlike_kinds] = $codebase->classlikes->getThreadData();
        $this->assertSame(['foo' => true, 'bar' => true], array_slice($existing_classlikes_lc, -2, null, true));
        $this->assertSame(['foo' => 1, 'bar' => 1], array_slice($classlike_kinds_lc, -2, null, true));
        $this->assertSame(['Foo' => 1, 'Bar' => 1], array_slice($classlike_kinds, -2, null, true));
    }

    /**
     * The parent before the fork: two files to deep scan, one scanned shallowly so far, a class and a missing one
     */
    private function addInheritedScanState(Codebase $codebase): void
    {
        $codebase->scanner->addThreadData([
            [],
            ['/src/a.php' => '/src/a.php', '/src/b.php' => '/src/b.php'],
            [],
            [],
            [],
            [],
            [],
            ['/src/a.php' => false, '/src/b.php' => true],
            [],
            ['/src/b.php' => 'b'],
            [],
        ]);
        $codebase->classlikes->addFullyQualifiedClassName('Foo', '/src/foo.php');
        $codebase->classlikes->registerMissingClassLike('missing');
    }

    /**
     * The worker deep scans a.php and a new file declaring Bar, and finds the missing class
     */
    private function addWorkerScanState(Codebase $codebase): void
    {
        $codebase->scanner->addFileToDeepScan('/src/c.php');
        $codebase->scanner->addThreadData([
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            ['/src/a.php' => true, '/src/c.php' => true],
            [],
            ['/src/a.php' => 'a', '/src/c.php' => 'c'],
            [],
        ]);
        $codebase->classlikes->addFullyQualifiedClassName('Missing');
        $codebase->classlikes->addFullyQualifiedClassName('Bar', '/src/c.php');
    }
}
