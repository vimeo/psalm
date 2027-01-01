<?php

declare(strict_types=1);

namespace Psalm\Tests\LanguageServer;

use Override;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;

use function array_column;
use function array_slice;
use function count;

final class FileMapTest extends TestCase
{
    private Codebase $codebase;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->file_provider = new FakeFileProvider();

        $config = new TestConfig();

        $providers = new Providers(
            $this->file_provider,
            new ParserCacheProvider($config, CacheMode::Memory),
            null,
            null,
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );

        $this->codebase = new Codebase($config, $providers);

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
            null,
            [],
            1,
            1,
            null,
            $this->codebase,
        );

        $this->project_analyzer->setPhpVersion('7.3', 'tests');
        $this->project_analyzer->getCodebase()->store_node_types = true;
    }

    public function testMapIsUpdatedOnReloadFiles(): void
    {
        $codebase = $this->codebase;
        $config = $codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    function __construct( string $var ) {
                    }
                }
                $a = new A( "foo" );',
        );

        $codebase->file_provider->openFile('somefile.php');
        $codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());
        [ $type_map ] = $codebase->analyzer->getMapsForFile('somefile.php');

        $this->assertNotEmpty($type_map);

        $codebase->file_provider->setOpenContents('somefile.php', '');
        $codebase->reloadFiles($this->project_analyzer, ['somefile.php']);
        [ $type_map ] = $codebase->analyzer->getMapsForFile('somefile.php');

        $this->assertSame([], $type_map);
    }

    public function testGetTypeMap(): void
    {
        $codebase = $this->codebase;
        $config = $codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    function __construct( string $var ) {
                    }
                }
                $a = new A( "foo" );',
        );

        $codebase->file_provider->openFile('somefile.php');
        $codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());
        [ $type_map ] = $codebase->analyzer->getMapsForFile('somefile.php');

        $this->assertSame(
            [
                155 => [
                    156,
                    'A',
                ],
                146 => [
                    148,
                    '146-147:A',
                ],
            ],
            $type_map,
        );
    }

    public function testArrayMapPreservesEmptyArgumentType(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
            $empty = [];
            $others = [1, 2];
            array_map("max", $empty, $others);',
        );

        $codebase = $this->codebase;
        $codebase->file_provider->openFile('somefile.php');
        $codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());
        [, $type_map] = $codebase->analyzer->getMapsForFile('somefile.php');

        // the second $empty
        $this->assertSame('array<never, never>', $type_map[90][1] ?? null);
    }

    public function testArrayMapPreservesTheTypeOfAPaddedArgument(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
            $short = [1];
            $others = [1, 2];
            array_map("max", $short, $others);',
        );

        $codebase = $this->codebase;
        $codebase->file_provider->openFile('somefile.php');
        $codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());
        [, $type_map] = $codebase->analyzer->getMapsForFile('somefile.php');

        // the second $short
        $this->assertSame('list{1}', $type_map[91][1] ?? null);
    }

    public function testAConstantIsReferencedByTheNameOfTheOneRead(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace App;

                const OWN = 1;

                echo OWN, PHP_EOL;',
        );
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());
        [$reference_map] = $this->codebase->analyzer->getMapsForFile('somefile.php');

        $this->assertSame(['App\OWN', 'PHP_EOL'], array_column($reference_map, 1));
    }

    public function testReferencesAreRecordedForLanguageServer(): void
    {
        $this->addReferencesFile();

        [$reference_map] = $this->codebase->analyzer->getMapsForFile('somefile.php');
        $references = array_column($reference_map, 1);

        foreach (['ArrayAccess', 'Foo\I', 'Countable', 'ArrayObject', '$g', 'PHP_EOL', '$_GET'] as $reference) {
            $this->assertContains($reference, $references);
        }
    }

    public function testNoMapIsRecordedOutsideLanguageServer(): void
    {
        $this->codebase->store_node_types = false;

        $this->addReferencesFile();

        $this->assertSame([[], [], []], $this->codebase->analyzer->getMapsForFile('somefile.php'));
        $this->assertSame([], $this->codebase->analyzer->getFileMaps());
    }

    private function addReferencesFile(): void
    {
        $this->codebase->config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Foo;

                use ArrayAccess;

                interface I {}

                class A implements I {
                    public function foo(?\ArrayObject $o): \Countable {
                        global $g;
                        echo \PHP_EOL;
                        echo $_GET["a"];
                        return $o ?? new \SplObjectStorage();
                    }
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMapIsUpdatedAfterEditingMethod(): void
    {
        $codebase = $this->codebase;
        $codebase->diff_methods = true;
        $config = $codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Foo;

                class A {
                    public function first(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                        echo "\n";
                    }

                    public function second(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                    }
                }',
        );

        $codebase->file_provider->openFile('somefile.php');
        $codebase->addFilesToAnalyze(['somefile.php' => 'somefile.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        [$before] = $codebase->analyzer->getMapsForFile('somefile.php');

        $codebase->addTemporaryFileChanges(
            'somefile.php',
            '<?php
                namespace Foo;

                class A {
                    public function first(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");

                        echo "\n";
                    }

                    public function second(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                    }
                }',
        );
        $codebase->reloadFiles($this->project_analyzer, ['somefile.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        [$after] = $codebase->analyzer->getMapsForFile('somefile.php');

        $this->assertCount(count($before), $after);
    }

    public function testMapOfAFileWithoutMethodsIsKeptWhenAnotherFileIsAnalyzed(): void
    {
        $codebase = $this->codebase;
        $codebase->diff_methods = true;
        $config = $codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'functions.php',
            '<?php
                function foo(\DateTimeImmutable $d) : string {
                    return $d->format("Y");
                }',
        );
        $this->addFile(
            'class.php',
            '<?php
                class A {
                    public function bar() : void {}
                }',
        );

        $codebase->addFilesToAnalyze(['functions.php' => 'functions.php', 'class.php' => 'class.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        [$reference_map, $type_map] = $codebase->analyzer->getMapsForFile('functions.php');

        $this->assertNotEmpty($reference_map);
        $this->assertNotEmpty($type_map);

        $codebase->reloadFiles($this->project_analyzer, ['class.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame([$reference_map, $type_map], array_slice(
            $codebase->analyzer->getMapsForFile('functions.php'),
            0,
            2,
        ));
    }

    public function testMapOfAFileWithoutMethodsIsReplacedWhenItIsAnalyzedAgain(): void
    {
        $codebase = $this->codebase;
        $codebase->diff_methods = true;
        $config = $codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'functions.php',
            '<?php
                function foo(\DateTimeImmutable $d) : string {
                    return $d->format("Y");
                }',
        );

        $codebase->file_provider->openFile('functions.php');
        $codebase->addFilesToAnalyze(['functions.php' => 'functions.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        [$reference_map] = $codebase->analyzer->getMapsForFile('functions.php');

        $this->assertContains('DateTimeImmutable::format()', array_column($reference_map, 1));

        $codebase->addTemporaryFileChanges(
            'functions.php',
            '<?php
                function foo(\DateTimeImmutable $d) : string {
                    return "Y";
                }',
        );
        $codebase->reloadFiles($this->project_analyzer, ['functions.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        [$reference_map] = $codebase->analyzer->getMapsForFile('functions.php');

        $this->assertNotContains('DateTimeImmutable::format()', array_column($reference_map, 1));
    }

    public function testMapIsUpdatedAfterDeletingFirstMethod(): void
    {
        $codebase = $this->codebase;
        $codebase->diff_methods = true;
        $config = $codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Foo;

                class A {
                    public function first(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                        echo "\n";
                    }

                    public function second_method(\DateTimeImmutable $d) : void {
                        new \DateTimeImmutable("2010-01-01");
                        echo $d->format("Y");
                    }
                }',
        );

        $codebase->file_provider->openFile('somefile.php');
        $codebase->addFilesToAnalyze(['somefile.php' => 'somefile.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertCount(9, $codebase->analyzer->getMapsForFile('somefile.php')[0]);

        $codebase->addTemporaryFileChanges(
            'somefile.php',
            '<?php
                namespace Foo;

                class A {
                    public function second_method(\DateTimeImmutable $d) : void {
                        new \DateTimeImmutable("2010-01-01");
                        echo $d->format("Y");
                    }
                }',
        );
        $codebase->reloadFiles($this->project_analyzer, ['somefile.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertCount(5, $codebase->analyzer->getMapsForFile('somefile.php')[0]);
    }

    public function testMapIsUpdatedAfterDeletingSecondMethod(): void
    {
        $codebase = $this->codebase;
        $codebase->diff_methods = true;
        $config = $codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Foo;

                class A {
                    public function first(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                        echo "\n";
                    }

                    public function second(\DateTimeImmutable $d) : void {
                       echo $d->format("Y");
                    }
                }',
        );

        $codebase->file_provider->openFile('somefile.php');
        $codebase->addFilesToAnalyze(['somefile.php' => 'somefile.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertCount(8, $codebase->analyzer->getMapsForFile('somefile.php')[0]);

        $codebase->addTemporaryFileChanges(
            'somefile.php',
            '<?php
                namespace Foo;

                class A {
                    public function second(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                    }
                }',
        );
        $codebase->reloadFiles($this->project_analyzer, ['somefile.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertCount(4, $codebase->analyzer->getMapsForFile('somefile.php')[0]);
    }

    public function testMapIsUpdatedAfterAddingMethod(): void
    {
        $codebase = $this->codebase;
        $codebase->diff_methods = true;
        $config = $codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Foo;

                class A {
                    public function first(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                        echo "\n";
                    }

                    public function second(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                    }
                }',
        );

        $codebase->file_provider->openFile('somefile.php');
        $codebase->addFilesToAnalyze(['somefile.php' => 'somefile.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertCount(8, $codebase->analyzer->getMapsForFile('somefile.php')[0]);

        $codebase->addTemporaryFileChanges(
            'somefile.php',
            '<?php
                namespace Foo;

                class A {
                    public function first(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                        echo "\n";
                    }

                    public function third(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                    }

                    public function second(\DateTimeImmutable $d) : void {
                        echo $d->format("Y");
                    }
                }',
        );
        $codebase->reloadFiles($this->project_analyzer, ['somefile.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertCount(12, $codebase->analyzer->getMapsForFile('somefile.php')[0]);
    }
}
