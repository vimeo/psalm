<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Overlay\ReferenceIndex;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;

use function array_combine;
use function array_keys;
use function array_values;
use function count;
use function is_array;
use function ksort;
use function str_contains;

final class FileReferenceTest extends TestCase
{
    protected ProjectAnalyzer $project_analyzer;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project_analyzer->getCodebase()->collectLocations();
        $this->project_analyzer->setPhpVersion('7.4', 'tests');
    }

    /**
     * @param array<int, string> $expected_locations
     */
    #[DataProvider('providerReferenceLocations')]
    public function testReferenceLocations(string $input_code, string $symbol, array $expected_locations): void
    {
        $test_name = $this->getTestName();
        if (str_contains($test_name, 'SKIPPED-')) {
            $this->markTestSkipped('Skipped due to a bug.');
        }

        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $context = new Context();

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $input_code);

        $this->analyzeFile($file_path, $context);

        $found_references = $this->project_analyzer->getCodebase()->findReferencesToSymbol($symbol);
        $found_references = array_values($found_references);

        $this->assertCount(count($found_references), $expected_locations);

        foreach ($found_references as &$loc) {
            $loc = $loc->getLineNumber() . ':' . $loc->getColumn()
                    . ':' . $loc->getSelectedText();
        } unset($loc);

        $this->assertEquals($expected_locations, $found_references);
    }

    public function testLeadingBackslashFindsTheSameReferencesForEverySymbolKind(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace App;

                function helper(): int {
                    return 1;
                }

                final class H {
                    public const C = 1;
                    public int $p = 1;

                    public function a(): int {
                        return $this->p + self::C + helper();
                    }
                }

                echo (new H())->a();',
        );

        $this->analyzeFile($file_path, new Context());

        $codebase = $this->project_analyzer->getCodebase();

        foreach (['App\\H', 'App\\H::a', 'App\\H::$p', 'App\\H::C', 'App\\helper'] as $symbol) {
            $references = $codebase->findReferencesToSymbol($symbol);

            $this->assertNotEmpty($references, $symbol);
            $this->assertSame(
                array_keys($references),
                array_keys($codebase->findReferencesToSymbol('\\' . $symbol)),
                $symbol,
            );
        }
    }

    public function testInaccessibleAndMissingConstantsUsedOutsideMethodsAreReferenced(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        $this->addFile($file_path, '<?php
            class A { private const C = 1; }
            echo A::C;
            echo A::MISSING;');
        $this->analyzeFile($file_path, new Context());

        $this->assertCount(1, $codebase->findReferencesToSymbol('A::C'));
        $this->assertArrayHasKey(
            CodeUseGraph::fileNode($file_path),
            $codebase->code_use_graph->getReferencingNodes(CodeUseGraph::missingClassConstantNode('a', 'MISSING')),
        );
    }

    public function testTheConstantOfATraitIsReferencedThroughTheClassUsingItAndItsAlias(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $expected = ['2:81:self::C', '5:22:A::C', '6:22:AliasOfA::C'];

        $this->testReferenceLocationsThroughInheritingClasses(
            '<?php
                trait T { public const C = 1; public function m(): int { return self::C; } }
                class A { use T; }
                class_alias(A::class, "AliasOfA");
                echo A::C;
                echo AliasOfA::C;',
            ['T::C' => $expected, 'A::C' => $expected, 'AliasOfA::C' => $expected],
        );
    }

    public function testAnEnumCaseIsReferencedThroughTheAliasOfItsEnum(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $expected = ['4:22:Suit::Hearts', '5:22:SuitAlias::Hearts'];

        $this->testReferenceLocationsThroughInheritingClasses(
            '<?php
                enum Suit { case Hearts; }
                class_alias(Suit::class, "SuitAlias");
                $a = Suit::Hearts;
                $b = SuitAlias::Hearts;',
            ['Suit::Hearts' => $expected, 'SuitAlias::Hearts' => $expected],
        );
    }

    public function testReferenceLocationsAreRemovedWithTheirSourceNode(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $this->file_provider->registerFile(
            $file_path,
            '<?php
                class A {}
                final class B {
                    public function useA(): void {
                        new A();
                    }
                }
                (new B())->useA();',
        );
        $codebase->reloadFiles($this->project_analyzer, [$file_path]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        self::assertNotSame([], $codebase->findReferencesToClassLike('A'));
        $codebase->code_use_graph->removeReferencesFrom(CodeUseGraph::functionLikeNode('b::usea'));
        self::assertSame([], $codebase->findReferencesToClassLike('A'));
    }

    public function testRemovedSourceNodeCanBeReassignedToAnotherFile(): void
    {
        $graph = new CodeUseGraph();
        $source_node = CodeUseGraph::functionLikeNode('a::foo');
        $target_node = CodeUseGraph::classNode('b');
        $context = new Context();
        $context->calling_method_id = 'a::foo';

        $graph->addReference($target_node, $context, null, CodeUseGraph::EDGE_USE, '/old.php');
        self::assertSame('/old.php', $graph->getNodeFile($source_node));

        $graph->removeReferencesFrom($source_node);
        self::assertNull($graph->getNodeFile($source_node));

        $graph->addReference($target_node, $context, null, CodeUseGraph::EDGE_USE, '/new.php');
        self::assertSame('/new.php', $graph->getNodeFile($source_node));
    }

    public function testUsedReferencesExcludeDeadSources(): void
    {
        $graph = new CodeUseGraph();
        $used_source = CodeUseGraph::functionLikeNode('a::used');
        $dead_source = CodeUseGraph::functionLikeNode('a::dead');
        $target = CodeUseGraph::functionLikeNode('a::target');

        $graph->markAsPublicApi($used_source);
        $graph->addEdge($used_source, $target);
        $graph->addEdge($dead_source, $target);
        $graph->resolve(static fn(string $_): bool => false);

        self::assertSame([$used_source => true], $graph->getUsedReferencingNodes($target));
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/12586
     */
    public function testLineOneLocationHasOneBasedColumnAndFullSnippet(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, "<?php class A {} new A();\n");

        $this->analyzeFile($file_path, new Context());

        $found_references = $this->project_analyzer->getCodebase()->findReferencesToSymbol('A');

        // `new A()` is recorded both as the whole expression and as the class name
        $actual = [];
        foreach ($found_references as $location) {
            $actual[$location->getColumn()] = $location->getLineNumber()
                . ':' . $location->getColumn()
                . ':' . $location->getSelectedText()
                . ':' . $location->getSnippet();
        }
        ksort($actual);

        $this->assertSame(
            [
                18 => '1:18:new A():<?php class A {} new A();',
                22 => '1:22:A:<?php class A {} new A();',
            ],
            $actual,
        );
    }

    public function testFunctionNamedByACallableStringIsUsedWhenLocationsAreNotCollected(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->collect_locations = false;
        $codebase->code_use_graph->collect_locations = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function helper(int $i): int {
                    return $i;
                }

                function apply(callable $f): void {
                    $f(1);
                }

                final class U {
                    public function a(): void {
                        apply("helper");
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $graph = $codebase->code_use_graph;

        $this->assertArrayHasKey(
            CodeUseGraph::functionLikeNode('u::a'),
            $graph->getReferencingNodes(CodeUseGraph::functionLikeNode('helper'))
                + $graph->getReferencingNodes(CodeUseGraph::functionLikeReturnNode('helper')),
        );
    }

    /**
     * @param array<string,array<string,bool>> $expected_references
     */
    #[DataProvider('providerReferencedMethods')]
    public function testReferencedMethods(
        string $input_code,
        array $expected_references,
    ): void {
        $test_name = $this->getTestName();
        if (str_contains($test_name, 'SKIPPED-')) {
            $this->markTestSkipped('Skipped due to a bug.');
        }

        $context = new Context();

        $file_path = '/var/www/somefile.php';

        $this->addFile($file_path, $input_code);

        $this->analyzeFile($file_path, $context);

        $graph = $this->project_analyzer->getCodebase()->code_use_graph;

        /**
         * @psalm-suppress MixedAssignment
         * @psalm-capabilities write-refs
         */
        $ksort_recursive = static function (array &$arr) use (&$ksort_recursive): void {
            ksort($arr);
            foreach ($arr as &$value) {
                if (is_array($value)) {
                    $ksort_recursive($value);
                }
            }
        };

        $all = $graph->getAllReferences();
        $ksort_recursive($all);
        $this->assertSame($expected_references, $all);
    }

    /**
     * @param array<string, list<string>> $expected_locations
     */
    #[DataProvider('providerReferenceLocationsThroughInheritingClasses')]
    public function testReferenceLocationsThroughInheritingClasses(string $input_code, array $expected_locations): void
    {
        $this->addFile(self::$src_dir_path . 'somefile.php', $input_code);
        $this->analyzeFile(self::$src_dir_path . 'somefile.php', new Context());

        $found = [];

        foreach (array_keys($expected_locations) as $symbol) {
            $found[$symbol] = [];

            foreach ($this->project_analyzer->getCodebase()->findReferencesToSymbol($symbol) as $location) {
                $found[$symbol][] = $location->getLineNumber() . ':' . $location->getColumn()
                    . ':' . $location->getSelectedText();
            }
        }

        $this->assertSame($expected_locations, $found);
    }

    /**
     * @param Closure(ClassLikeStorageProvider, string): mixed $break_the_chain
     * @param array<string, array<string, true>> $expected_references
     */
    #[DataProvider('providerBrokenInheritanceChains')]
    public function testReferencedMethodsStopWhereTheChainIsBroken(
        Closure $break_the_chain,
        array $expected_references,
    ): void {
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            class A { public function m(): int { return 1; } }
            class B extends A {}
            class C extends B {}');
        $this->analyzeFile($file_path, new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $break_the_chain($codebase->classlike_storage_provider, $file_path);

        $this->assertTrue($codebase->methods->methodExists($codebase, new MethodIdentifier('C', 'm'), 'caller::f'));

        $references = $codebase->code_use_graph->getAllReferences();

        foreach ($expected_references as $node => $callers) {
            $this->assertSame($callers, $references[$node] ?? null, $node);
        }
    }

    /**
     * @return array<string, array{Closure(ClassLikeStorageProvider, string): mixed, array<string, array<string, true>>}>
     */
    public static function providerBrokenInheritanceChains(): array
    {
        return [
            // the file of B was deleted: the call still resolves to A::m
            'storageIsGone' => [
                static fn(ClassLikeStorageProvider $provider, string $file_path) => $provider->remove('B', $file_path),
                [
                    'func c::m' => ['func caller::f' => true],
                    'func b::m' => ['func caller::f' => true],
                    'func a::m' => ['func caller::f' => true],
                ],
            ],
            // the populator never writes a cycle; the walk must still stop
            'pointerCycle' => [
                static fn(ClassLikeStorageProvider $provider): string => $provider->get('B')->inherited_method_sources['m'] = 'c',
                [
                    'func c::m' => ['func caller::f' => true],
                    'func b::m' => ['func caller::f' => true],
                ],
            ],
        ];
    }

    public function testAnalysisPersistsEveryResultToTheReferenceCache(): void
    {
        $config = new TestConfig();
        $cache = new FileReferenceCacheProvider($config, '', CacheMode::Memory);
        $file_path = $this->scanFileWithReferenceCache($cache);
        $this->project_analyzer->getCodebase()->store_node_types = true;
        $this->project_analyzer->getCodebase()->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        self::assertArrayHasKey('b::foo', $cache->getAnalyzedMethodCache()[$file_path] ?? []);
        self::assertNotSame([], $cache->getFileMapCache()[$file_path] ?? []);
        self::assertNotSame([], $cache->getTypeCoverage()[$file_path] ?? []);
        $issue = $cache->getCachedIssues()[$file_path][0] ?? null;
        self::assertInstanceOf(IssueData::class, $issue);
        self::assertSame('InvalidReturnStatement', $issue->type);
        self::assertSame([$file_path], $cache->getCachedFileReferences()[$file_path]['i'] ?? null);
    }

    public function testAnalysisSkipsTheFileReferencesNothingReads(): void
    {
        $parent_path = $this->analyzeParentAndChild();

        self::assertSame(
            [],
            $this->project_analyzer->getCodebase()->file_reference_provider->getFilesInheritingFromFile($parent_path),
        );
    }

    public function testAnalysisKeepsTheFileReferencesForTheCache(): void
    {
        $cache = new FileReferenceCacheProvider(new TestConfig(), '', CacheMode::Memory);
        $this->file_provider = new FakeFileProvider();
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers($this->file_provider, new FakeParserCacheProvider(), null, null, $cache),
        );
        $parent_path = $this->analyzeParentAndChild();

        self::assertSame(
            [self::$src_dir_path . 'child.php'],
            $cache->getCachedFileReferences()[$parent_path]['i'] ?? null,
        );
    }

    /**
     * @return iterable<string, array{Closure(Codebase): void}>
     */
    public static function providerInMemoryFileReferenceReaders(): iterable
    {
        yield 'diff run' => [static function (Codebase $codebase): void {
            $codebase->diff_methods = true;
        }];
        yield 'server' => [static function (Codebase $codebase): void {
            $codebase->server_mode = true;
        }];
        yield 'language server' => [static function (Codebase $codebase): void {
            $codebase->language_server = true;
        }];
    }

    /**
     * @param Closure(Codebase): void $make_reader
     */
    #[DataProvider('providerInMemoryFileReferenceReaders')]
    public function testAnalysisKeepsTheFileReferencesForInMemoryReaders(Closure $make_reader): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $make_reader($codebase);
        $parent_path = $this->analyzeParentAndChild();

        self::assertSame(
            [self::$src_dir_path . 'child.php'],
            $codebase->file_reference_provider->getFilesInheritingFromFile($parent_path),
        );
    }

    public function testCacheSavedWithoutEdgesIsOnlyLoadedByRunsThatDoNotNeedThem(): void
    {
        $cache = new FileReferenceCacheProvider(new TestConfig(), '', CacheMode::Memory);
        $file_path = $this->scanFileWithReferenceCache($cache);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->code_use_graph->record_edges = false;
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        self::assertFalse($cache->getCachedCodeUseGraph()['edges_recorded'] ?? null);

        // a run needing the edges loads nothing of the cache, `--diff` would trust the analysed methods it has
        FileReferenceProvider::clearCache();
        $needs_edges = new FileReferenceProvider($this->file_provider, $cache);
        self::assertFalse($needs_edges->loadReferenceCache());
        self::assertSame([], $needs_edges->getAnalyzedMethods());

        FileReferenceProvider::clearCache();
        $without_edges = new FileReferenceProvider($this->file_provider, $cache);
        $without_edges->code_use_graph->record_edges = false;
        self::assertTrue($without_edges->loadReferenceCache());
        self::assertArrayHasKey($file_path, $without_edges->getAnalyzedMethods());
    }

    public function testCacheSavedWithEdgesIsLoadedByAnyRun(): void
    {
        $cache = new FileReferenceCacheProvider(new TestConfig(), '', CacheMode::Memory);
        $this->scanFileWithReferenceCache($cache);
        $this->project_analyzer->getCodebase()->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        self::assertTrue($cache->getCachedCodeUseGraph()['edges_recorded'] ?? null);

        $needs_edges = new FileReferenceProvider($this->file_provider, $cache);
        self::assertTrue($needs_edges->loadReferenceCache());
        self::assertNotSame([], $needs_edges->code_use_graph->getAllReferences());

        // the edges stay in the cache, but nothing reads them
        $without_edges = new FileReferenceProvider($this->file_provider, $cache);
        $without_edges->code_use_graph->record_edges = false;
        self::assertTrue($without_edges->loadReferenceCache());
        self::assertSame([], $without_edges->code_use_graph->getAllReferences());
    }

    public function testCacheSavedBeforeEdgesWereOptionalIsLoadedByRunsNeedingThem(): void
    {
        $cache = new FileReferenceCacheProvider(new TestConfig(), '', CacheMode::Memory);
        $this->scanFileWithReferenceCache($cache);
        $this->project_analyzer->getCodebase()->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $cached = $cache->getCachedCodeUseGraph();
        self::assertNotNull($cached);
        self::assertArrayHasKey('edges_recorded', $cached);
        unset($cached['edges_recorded']);
        $cache->setCachedCodeUseGraph($cached);

        $needs_edges = new FileReferenceProvider($this->file_provider, $cache);
        self::assertTrue($needs_edges->loadReferenceCache());
        self::assertNotSame([], $needs_edges->code_use_graph->getAllReferences());
    }

    public function testUpdatingReferenceCacheWithoutEdgesLeavesTheFileReferences(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $file_path = self::$src_dir_path . 'a.php';
        $this->file_provider->registerFile($file_path, '<?php class A {}');
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $provider = $codebase->file_reference_provider;
        $provider->code_use_graph->record_edges = false;
        $provider->addFileInheritanceToClass('/b.php', 'a');
        $provider->code_use_graph->addReference(
            CodeUseGraph::classNode('a'),
            null,
            null,
            CodeUseGraph::EDGE_USE,
            '/b.php',
        );
        $provider->updateReferenceCache($codebase, [$file_path => true]);

        self::assertSame([], $provider->getFilesInheritingFromFile($file_path));
        self::assertSame([], $provider->getFilesReferencingFile($file_path));
    }

    public function testCacheMissingAnItemIsNotPartlyLoaded(): void
    {
        $cache = $this->getMockBuilder(FileReferenceCacheProvider::class)
            ->setConstructorArgs([new TestConfig(), '', CacheMode::Memory])
            ->onlyMethods(['getCachedIssues'])
            ->getMock();
        $cache->expects(self::atLeastOnce())->method('getCachedIssues')->willReturn(null);

        $file_path = $this->scanFileWithReferenceCache($cache);
        $this->project_analyzer->getCodebase()->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        self::assertArrayHasKey('b::foo', $cache->getAnalyzedMethodCache()[$file_path] ?? []);

        FileReferenceProvider::clearCache();
        $provider = new FileReferenceProvider($this->file_provider, $cache);

        self::assertFalse($provider->loadReferenceCache());
        self::assertSame([], $provider->getAnalyzedMethods());
    }

    public function testAnalysisWritesTheReferenceCacheOnce(): void
    {
        $cache = $this->getMockBuilder(FileReferenceCacheProvider::class)
            ->setConstructorArgs([new TestConfig(), '', CacheMode::Memory])
            ->onlyMethods(['setCachedFileReferences'])
            ->getMock();

        $this->scanFileWithReferenceCache($cache);
        $cache->expects(self::once())->method('setCachedFileReferences');
        $this->project_analyzer->getCodebase()->analyzer->analyzeFiles($this->project_analyzer, 1, false);
    }

    public function testUpdatingReferenceCacheKeepsReferencesAsLists(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $file_path = self::$src_dir_path . 'a.php';
        $this->file_provider->registerFile($file_path, '<?php class A {}');
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $provider = $codebase->file_reference_provider;
        $graph = $provider->code_use_graph;
        $class_node = CodeUseGraph::classNode('a');

        $provider->addFileInheritanceToClass('/b.php', 'a');
        $graph->addReference($class_node, null, null, CodeUseGraph::EDGE_USE, '/b.php');
        $provider->updateReferenceCache($codebase, [$file_path => true]);

        $provider->addFileInheritanceToClass('/c.php', 'a');
        $graph->addReference($class_node, null, null, CodeUseGraph::EDGE_USE, '/c.php');
        $provider->updateReferenceCache($codebase, [$file_path => true]);

        self::assertSame(['/b.php', '/c.php'], $provider->getFilesInheritingFromFile($file_path));
        self::assertSame(['/b.php', '/c.php'], $provider->getFilesReferencingFile($file_path));
    }

    public function testUpdatingInheritingFilesRecordsTheirNames(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $file_path = self::$src_dir_path . 'a.php';
        $this->file_provider->registerFile($file_path, '<?php class A {}');
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $provider = $codebase->file_reference_provider;

        $provider->addFileInheritanceToClass('/b.php', 'a');
        $provider->updateInheritingFiles($codebase, [$file_path => true]);

        $provider->addFileInheritanceToClass('/c.php', 'a');
        $provider->updateInheritingFiles($codebase, [$file_path => true]);

        self::assertSame(['/b.php', '/c.php'], $provider->getFilesInheritingFromFile($file_path));
    }

    public function testFileOfAClassInheritsFromTheClassesItsMixinLookupReaches(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $deep_path = self::$src_dir_path . 'deep.php';
        $mid_path = self::$src_dir_path . 'mid.php';
        $host_path = self::$src_dir_path . 'host.php';
        $this->file_provider->registerFile($deep_path, '<?php final class Deep {}');
        $this->file_provider->registerFile($mid_path, '<?php /** @mixin Deep */ final class Mid {}');
        $this->file_provider->registerFile(
            $host_path,
            '<?php /** @mixin Mid */ trait ForwardsCalls {} abstract class Base { use ForwardsCalls; } final class Host extends Base {}',
        );
        $codebase->addFilesToAnalyze([$deep_path => $deep_path, $mid_path => $mid_path, $host_path => $host_path]);
        $codebase->scanFiles();

        $provider = $codebase->file_reference_provider;
        $provider->updateReferenceCache($codebase, [$deep_path => true, $mid_path => true]);

        // a change to the mixin of the mixin of a trait of the parent class reaches the file of the class
        self::assertEqualsCanonicalizing([$mid_path, $host_path], $provider->getFilesInheritingFromFile($deep_path));
        self::assertSame([$host_path], $provider->getFilesInheritingFromFile($mid_path));
    }

    public function testFileOfAnInterfaceInheritsFromTheMixinsOfTheInterfacesItExtends(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $mixin_path = self::$src_dir_path . 'mixin.php';
        $host_path = self::$src_dir_path . 'host.php';
        $this->file_provider->registerFile($mixin_path, '<?php final class Forwarded {}');
        $this->file_provider->registerFile(
            $host_path,
            '<?php /** @mixin Forwarded */ interface Base {} interface Middle extends Base {}',
        );
        $child_path = self::$src_dir_path . 'child.php';
        $this->file_provider->registerFile($child_path, '<?php interface Child extends Middle {}');
        $codebase->addFilesToAnalyze([
            $mixin_path => $mixin_path,
            $host_path => $host_path,
            $child_path => $child_path,
        ]);
        $codebase->scanFiles();

        $provider = $codebase->file_reference_provider;
        $provider->updateReferenceCache($codebase, [$mixin_path => true]);

        self::assertEqualsCanonicalizing(
            [$host_path, $child_path],
            $provider->getFilesInheritingFromFile($mixin_path),
        );
    }

    public function testFileOfTheClassUsingATraitReferencesWhatTheTraitMethodsUse(): void
    {
        $files = $this->analyzeProject([
            'a.php' => '<?php class A { public function foo(): void {} }',
            't.php' => '<?php trait T { public function viaTrait(A $a): void { $a->foo(); } }',
            'c.php' => '<?php final class C { use T; }',
        ]);

        // the body of a trait method is analysed with the class using the trait
        $this->assertDependents(
            $files['a.php'],
            [],
            [$files['a.php'], $files['t.php'], $files['c.php']],
        );
    }

    public function testFileOfAClassDependsOnTheClassesItsConstantExpressionsName(): void
    {
        $files = $this->analyzeProject([
            'a.php' => '<?php final class A { public const Y = 10; }',
            'b.php' => '<?php final class B { public const X = A::Y * 2; }',
            'd.php' => '<?php final class D { public function f(): bool { return B::X === 22; } }',
            'unrelated.php' => '<?php final class U { public const X = 2; }',
        ]);

        // D reads B::X only, which is A::Y * 2 wherever it is read
        $this->assertDependents($files['a.php'], [$files['b.php']], [$files['a.php'], $files['b.php'], $files['d.php']]);
    }

    public function testFileOfAClassDependsOnTheClassesItsParameterDefaultsName(): void
    {
        $this->project_analyzer->getCodebase()->all_functions_global = true;

        $template_docblock = '/**
             * @template T
             * @param T $i
             * @return T
             */';

        $files = $this->analyzeProject([
            'a.php' => '<?php final class A { public const Y = 10; }',
            'e.php' => '<?php final class E { ' . $template_docblock . ' public function f($i = A::Y) { return $i; } }',
            'functions.php' => '<?php ' . $template_docblock . ' function helper($i = A::Y) { return $i; }',
            'g.php' => '<?php final class G { public function f(E $e): int { return $e->f() + helper(); } }',
        ]);

        // the type of $e->f() and helper() is that of A::Y
        $this->assertDependents(
            $files['a.php'],
            [$files['e.php'], $files['functions.php']],
            [$files['a.php'], $files['e.php'], $files['functions.php'], $files['g.php']],
        );
    }

    public function testFileOfAnEnumDependsOnTheClassesItsCaseValuesName(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $files = $this->analyzeProject([
            'a.php' => '<?php final class A { public const Y = 10; }',
            'b.php' => '<?php enum B: int { case X = A::Y * 2; }',
            'd.php' => '<?php final class D { public function f(): bool { return B::X->value === 22; } }',
        ]);

        // the scan may infer the value of the case from A already
        $this->assertDependents($files['a.php'], [$files['b.php']], [$files['a.php'], $files['b.php'], $files['d.php']]);
    }

    public function testFileOfAClassDependsOnTheEnumsWhoseCasePropertiesItsConstantExpressionsRead(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $files = $this->analyzeProject([
            'a.php' => '<?php enum A: int { case Y = 10; }',
            'b.php' => '<?php final class B { public const X = A::Y->value * 2; }',
            'd.php' => '<?php final class D { public function f(): bool { return B::X === 22; } }',
        ]);

        $this->assertDependents($files['a.php'], [$files['b.php']], [$files['a.php'], $files['b.php'], $files['d.php']]);
    }

    public function testFileOfAClassDependsOnTheClassesWhoseAliasesItsConstantExpressionsName(): void
    {
        $files = $this->analyzeProject([
            'a.php' => '<?php final class A { public const Y = 10; } class_alias("A", "AliasOfA");',
            'b.php' => '<?php final class B { public const X = AliasOfA::Y * 2; }',
            'd.php' => '<?php final class D { public function f(): bool { return B::X === 22; } }',
        ]);

        $this->assertDependents($files['a.php'], [$files['b.php']], [$files['a.php'], $files['b.php'], $files['d.php']]);
    }

    public function testFileOfAClassDependsOnTheClassesItImportsTypesFrom(): void
    {
        $files = $this->analyzeProject([
            'a.php' => '<?php /** @psalm-type TA = array{a: int} */ final class A {}',
            'imp.php' => '<?php
                /** @psalm-import-type TA from A */
                final class Imp {
                    /** @param TA $x */
                    public function f(array $x): int { return $x["a"]; }
                }',
        ]);

        $this->assertDependents($files['a.php'], [$files['imp.php']], [$files['a.php'], $files['imp.php']]);
    }

    /**
     * @param list<string> $inheriting the files depending on the file like on a parent
     * @param list<string> $dependents the files to analyse again when the file changes
     */
    private function assertDependents(string $file, array $inheriting, array $dependents): void
    {
        self::assertEqualsCanonicalizing(
            $inheriting,
            $this->project_analyzer->getCodebase()->file_reference_provider->getFilesInheritingFromFile($file),
        );
        self::assertEqualsCanonicalizing(
            $dependents,
            array_values($this->project_analyzer->getReferencedFilesFromDiff([$file])),
        );
    }

    public function testTheReferenceIndexKeepsTheDependentsOfAFullRun(): void
    {
        $files = $this->analyzeProject([
            'a.php' => '<?php class A { public function foo(): void {} }',
            'b.php' => '<?php final class B extends A {}',
            'c.php' => '<?php final class C { public function f(A $a): void { $a->foo(); } }',
            'd.php' => '<?php namespace App; function helper(): void {}',
        ]);
        $codebase = $this->project_analyzer->getCodebase();

        $index = ReferenceIndex::build($codebase, array_values($files), [$files['a.php'] => 'hash']);

        self::assertSame([$files['b.php']], $index->files[$files['a.php']]['i']);
        self::assertContains($files['c.php'], $index->files[$files['a.php']]['a']);
        self::assertSame([$files['c.php']], $index->members[CodeUseGraph::functionLikeNode('a::foo')]);
        self::assertContains('app\helper', $index->functions);

        $cache = new FileReferenceCacheProvider($codebase->config, '', CacheMode::Memory);
        $index->save($cache);
        self::assertEquals($index, ReferenceIndex::load($cache));
    }

    /**
     * @param array<string, string> $contents file name => contents
     * @return array<string, string> file name => path
     */
    private function analyzeProject(array $contents): array
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        // a diff run reads the files referencing each file
        $codebase->diff_methods = true;

        $files = [];
        foreach ($contents as $name => $file_contents) {
            $files[$name] = self::$src_dir_path . $name;
            $this->file_provider->registerFile($files[$name], $file_contents);
        }

        $codebase->addFilesToAnalyze(array_combine($files, $files));
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        return $files;
    }

    /**
     * @return string the file of the parent class
     */
    private function analyzeParentAndChild(): string
    {
        $parent_path = self::$src_dir_path . 'parent.php';
        $child_path = self::$src_dir_path . 'child.php';
        $this->file_provider->registerFile($parent_path, '<?php class ParentClass {}');
        $this->file_provider->registerFile($child_path, '<?php final class ChildClass extends ParentClass {}');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->addFilesToAnalyze([$parent_path => $parent_path, $child_path => $child_path]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        return $parent_path;
    }

    private function scanFileWithReferenceCache(FileReferenceCacheProvider $cache): string
    {
        $this->file_provider = new FakeFileProvider();
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers($this->file_provider, new FakeParserCacheProvider(), null, null, $cache),
        );
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $codebase->config->throw_exception = false;

        $this->file_provider->registerFile(
            $file_path,
            '<?php
                class A {}
                class B extends A {
                    public function foo(): int {
                        return "a";
                    }
                }',
        );
        $codebase->reloadFiles($this->project_analyzer, [$file_path]);

        return $file_path;
    }

    /**
     * @return array<string,array{string,string,array<int,string>}>
     * @psalm-pure
     */
    public static function providerReferenceLocations(): array
    {
        return [
            'getClassLocation' => [
                '<?php
                    class A {}

                    new A();',
                'A',
                [
                    '4:25:A',
                    '4:21:new A()',
                ],
            ],
            'getMethodLocation' => [
                '<?php
                    class A {
                        /** @psalm-mutation-free */
                        public function foo(): void {}
                    }

                    (new A())->foo();',
                'A::foo',
                ['7:32:foo'],
            ],
            'getFunctionLocation' => [
                '<?php
                    namespace App;

                    function helper(): int {
                        return 1;
                    }

                    final class H {
                        public function a(): int {
                            return helper();
                        }
                    }

                    helper();
                    $f = \\App\\helper(...);',
                'App\\helper',
                [
                    '10:36:helper',
                    '14:21:helper',
                    '15:26:\\App\\helper',
                ],
            ],
            'getFunctionLocationByItsFullyQualifiedName' => [
                '<?php
                    namespace App;

                    function helper(): int {
                        return 1;
                    }

                    helper();',
                '\\App\\helper',
                ['8:21:helper'],
            ],
            'getFunctionLocationPassedToCallableWithSignature' => [
                '<?php
                    function helper(int $i): int {
                        return $i;
                    }

                    /** @param callable(int):int $f */
                    function apply(callable $f): int {
                        return $f(1);
                    }

                    final class U {
                        public function a(): int {
                            return apply("helper");
                        }
                    }',
                'helper',
                ['13:42:"helper"'],
            ],
            'getFunctionLocationPassedToCallable' => [
                '<?php
                    function helper(int $i): int {
                        return $i;
                    }

                    function apply(callable $f): void {
                        $f(1);
                    }

                    final class U {
                        public function a(): void {
                            apply("helper");
                        }
                    }',
                'helper',
                ['12:35:"helper"'],
            ],
            'getFunctionLocationPassedToNullableCallable' => [
                '<?php
                    function helper(int $i): int {
                        return $i;
                    }

                    function apply(?callable $f): void {
                        if ($f) {
                            $f(1);
                        }
                    }

                    final class U {
                        public function a(): void {
                            apply("helper");
                        }
                    }',
                'helper',
                ['14:35:"helper"'],
            ],
            'getFunctionLocationPassedToCallableInVariable' => [
                '<?php
                    function helper(int $i): int {
                        return $i;
                    }

                    function apply(callable $f): void {
                        $f(1);
                    }

                    final class U {
                        public function a(): void {
                            $f = "helper";
                            apply($f);
                        }
                    }',
                'helper',
                ['13:35:$f'],
            ],
            'getFunctionLocationPassedToCallableAfterIsCallable' => [
                '<?php
                    function helper(int $i): int {
                        return $i;
                    }

                    /** @param callable(int):int $f */
                    function apply(callable $f): int {
                        return $f(1);
                    }

                    final class U {
                        /** @param mixed $x */
                        public function a($x): int {
                            if (is_callable($x)) {
                                echo "callable";
                            }

                            return apply("helper");
                        }
                    }',
                'helper',
                ['18:42:"helper"'],
            ],
            'getFunctionLocationCalledThroughUnionOfNames' => [
                '<?php
                    function helper(int $i): int {
                        return $i;
                    }

                    final class U {
                        public function a(): int {
                            $f = rand(0, 1) ? "helper" : "intval";

                            return $f(6);
                        }
                    }',
                'helper',
                ['10:36:$f'],
            ],
            'getMethodLocationPassedToCallableWithSignature' => [
                '<?php
                    final class M {
                        public static function m(int $i): int {
                            return $i;
                        }
                    }

                    /** @param callable(int):int $f */
                    function apply(callable $f): int {
                        return $f(1);
                    }

                    final class U {
                        public function a(): int {
                            return apply("M::m");
                        }
                    }',
                'M::m',
                ['15:42:"M::m"'],
            ],
            'getMethodLocationCalledThroughUnionOfNames' => [
                '<?php
                    final class M {
                        public static function m(int $i): int {
                            return $i;
                        }
                    }

                    final class U {
                        public function a(): int {
                            $f = rand(0, 1) ? "M::m" : "intval";

                            return $f(6);
                        }
                    }',
                'M::m',
                ['10:47:"M::m"', '12:36:$f'],
            ],
            'getMethodLocationWithUsedReturnValue' => [
                '<?php
                    final class A {
                        public function foo(): ?string {
                            return null;
                        }
                    }

                    function f(A $a): string {
                        return $a->foo() ?? "";
                    }

                    function g(A $a): void {
                        $a->foo();
                    }',
                'A::foo',
                ['9:36:foo', '13:29:foo'],
            ],
            'getStaticMethodLocationOncePerCall' => [
                '<?php
                    class A {
                        public static function foo(): int {
                            return 1;
                        }
                    }

                    final class B extends A {}

                    A::foo();
                    echo B::foo();',
                'A::foo',
                ['10:24:foo', '11:29:foo'],
            ],
            'getInterfaceMethodLocationWithUsedReturnValue' => [
                '<?php
                    interface I {
                        public function foo(): string;
                    }

                    function f(I $i): string {
                        return $i->foo();
                    }',
                'I::foo',
                ['7:36:foo'],
            ],
            'getPropertyLocation' => [
                '<?php
                    class A {
                        /** @var int */
                        public $foo = 1;
                    }

                    echo (new A())->foo;',
                'A::$foo',
                ['7:26:(new A())->foo'],
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, list<string>>}>
     * @psalm-pure
     */
    public static function providerReferenceLocationsThroughInheritingClasses(): array
    {
        return [
            'throughNestedTraits' => [
                '<?php
                    trait T1 { public function m(): int { return 1; } }
                    trait T2 { use T1; }
                    class A { use T2; }
                    class B extends A {}
                    echo (new B())->m();',
                [
                    'T1::m' => ['6:37:m'],
                    'T2::m' => ['6:37:m'],
                    'A::m' => ['6:37:m'],
                    'B::m' => ['6:37:m'],
                ],
            ],
            'throughInterfaceChain' => [
                '<?php
                    interface I { public function m(): int; }
                    interface J extends I {}
                    interface K extends J {}
                    function f(K $k): int { return $k->m(); }',
                [
                    'I::m' => ['5:56:m'],
                    'J::m' => ['5:56:m'],
                    'K::m' => ['5:56:m'],
                ],
            ],
            'throughReflectedParent' => [
                '<?php
                    class C extends Exception {}
                    class D extends C {}
                    echo (new D("a"))->getMessage();',
                [
                    'Exception::getMessage' => ['4:40:getMessage'],
                    'C::getMessage' => ['4:40:getMessage'],
                    'D::getMessage' => ['4:40:getMessage'],
                    'Exception::__construct' => ['4:27:new D("a")'],
                    'C::__construct' => ['4:27:new D("a")'],
                    'D::__construct' => ['4:27:new D("a")'],
                ],
            ],
            'throughTraitAliasAndInsteadof' => [
                '<?php
                    trait TA { public function shared(): int { return 1; } }
                    trait TB { public function shared(): int { return 2; } }
                    class Al { use TA, TB { TB::shared insteadof TA; TA::shared as sharedA; } }
                    class AlChild extends Al {}
                    echo (new Al())->sharedA();
                    echo (new AlChild())->sharedA();',
                [
                    'Al::sharedA' => ['7:43:sharedA'],
                    'TA::shared' => ['6:38:sharedA', '7:43:sharedA'],
                    'TB::shared' => [],
                    'AlChild::sharedA' => ['7:43:sharedA'],
                ],
            ],
            'propertyOfAParentClass' => [
                '<?php
                    class A { public int $p = 1; public static int $s = 1; }
                    class B extends A {}
                    class C { public int $p = 1; }
                    echo (new B())->p;
                    echo (new A())->p;
                    echo B::$s;
                    echo (new C())->p;',
                [
                    'A::$p' => ['5:26:(new B())->p', '6:26:(new A())->p'],
                    'B::$p' => ['5:26:(new B())->p', '6:26:(new A())->p'],
                    'B::$s' => ['7:26:B::$s'],
                    'C::$p' => ['8:26:(new C())->p'],
                ],
            ],
            'constantOfAParentClassAndInterface' => [
                '<?php
                    interface I { const K = 1; }
                    class A implements I { /** @var int */ const C = 1; }
                    class B extends A {}
                    class D extends B { /** @var int */ const C = 2; }
                    echo A::C;
                    echo B::C;
                    echo D::C;
                    echo B::K;',
                [
                    'I::K' => ['9:26:B::K'],
                    'A::C' => ['6:26:A::C', '7:26:B::C'],
                    'B::C' => ['6:26:A::C', '7:26:B::C'],
                    'D::C' => ['8:26:D::C'],
                ],
            ],
            'constantOfANativeInterface' => [
                '<?php
                    class A extends DateTime {}
                    echo DateTimeInterface::ATOM;
                    echo DateTime::ATOM;
                    echo A::ATOM;',
                [
                    'DateTimeInterface::ATOM' => [
                        '3:26:DateTimeInterface::ATOM',
                        '4:26:DateTime::ATOM',
                        '5:26:A::ATOM',
                    ],
                    'DateTime::ATOM' => ['4:26:DateTime::ATOM', '5:26:A::ATOM'],
                ],
            ],
            'constantUsedOutsideMethods' => [
                '<?php
                    class A { const C = 1; }
                    class B {
                        const D = A::C;
                        public int $p = A::C;
                        public function m(int $i = A::C): int { return A::C; }
                    }
                    function f(int $i = A::C): int { return A::C; }
                    echo A::C;',
                [
                    'A::C' => [
                        '4:35:A::C',
                        '5:41:A::C',
                        '6:52:A::C',
                        '6:72:A::C',
                        '8:41:A::C',
                        '8:61:A::C',
                        '9:26:A::C',
                    ],
                ],
            ],
            'throughAnAliasOfANestedTraitMethod' => [
                '<?php
                    trait TX { public function shared(): int { return 1; } }
                    trait TA { use TX; }
                    class A { use TA { shared as sharedA; } }
                    class B extends A {}
                    echo (new B())->sharedA();',
                [
                    // as before the pointers: the alias is looked up by its own name in TA, which knows only `shared`
                    'TX::shared' => [],
                    'TA::shared' => ['6:37:sharedA'],
                    'A::sharedA' => ['6:37:sharedA'],
                    'B::sharedA' => ['6:37:sharedA'],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{
     *              0: string,
     *              1: array<string,array<string,bool>>
     * }>
     * @psalm-pure
     */
    public static function providerReferencedMethods(): array
    {
        return [
            'getClassReferences' => [
                '<?php
                    namespace Foo;

                    class A {
                        /** @psalm-mutation-free */
                        public static function bat() : void {
                        }
                    }

                    class B {
                        /** @psalm-mutation-free */
                        public function __construct() {
                            new A();
                            A::bat();
                        }

                        /** @psalm-mutation-free */
                        public function bar() : void {
                            (new C)->foo();
                        }
                    }

                    class C {
                        /** @psalm-mutation-free */
                        public function foo() : void {
                            new A();
                        }
                    }

                    class D {
                        /** @var ?string */
                        public $foo;
                        /** @psalm-pure */
                        public function __construct() {}
                    }

                    $d = new D();
                    $d->foo = "bar";

                    $a = new A();',
                [
                    'class foo\\a' => [
                        'file /var/www/somefile.php' => true,
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'class foo\\c' => [
                        'func foo\\b::bar' => true,
                    ],
                    'class foo\\d' => [
                        'file /var/www/somefile.php' => true,
                    ],
                    'func foo\\a::bat' => [
                        'func foo\\b::__construct' => true,
                        'return foo\\a::bat' => true,
                    ],
                    'func foo\\c::foo' => [
                        'func foo\\b::bar' => true,
                    ],
                    'func foo\\d::__construct' => [
                        'return foo\\d::__construct' => true,
                    ],
                    'missing-method foo\\a::__construct' => [
                        'file /var/www/somefile.php' => true,
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'missing-method foo\\c::__construct' => [
                        'func foo\\b::bar' => true,
                    ],
                    'property foo\\d::$foo' => [
                        'file /var/www/somefile.php' => true,
                    ],
                    'return foo\\a::bat' => [
                        'func foo\\b::__construct' => true,
                    ],
                    'return foo\\d::__construct' => [
                        'file /var/www/somefile.php' => true,
                    ],
                    'use-alias use:A:bcf863c38be34a3d' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'use-alias use:C:bcf863c38be34a3d' => [
                        'func foo\\b::bar' => true,
                    ],
                ],
            ],
            'interpolateClassCalls' => [
                '<?php
                    namespace Foo;

                    class A {
                        /** @psalm-mutation-free */
                        public function __construct() {}
                        /** @psalm-mutation-free */
                        public static function bar() : void {}
                    }

                    class B extends A { }

                    class C extends B { }

                    class D {
                        /** @psalm-mutation-free */
                        public function bat() : void {
                            $c = new C();
                            $c->bar();
                        }
                    }',
                [
                    'class foo\\a' => [
                        'class foo\\b' => true,
                        'func foo\\d::bat' => true,
                    ],
                    'class foo\\b' => [
                        'class foo\\c' => true,
                    ],
                    'class foo\\c' => [
                        'func foo\\d::bat' => true,
                    ],
                    'func foo\\a::__construct' => [
                        'return foo\\a::__construct' => true,
                    ],
                    'func foo\\a::bar' => [
                        'func foo\\d::bat' => true,
                    ],
                    'func foo\\b::__construct' => [
                        'return foo\\b::__construct' => true,
                    ],
                    'func foo\\b::bar' => [
                        'func foo\\d::bat' => true,
                    ],
                    'func foo\\c::__construct' => [
                        'return foo\\c::__construct' => true,
                    ],
                    'func foo\\c::bar' => [
                        'func foo\\d::bat' => true,
                    ],
                    'return foo\\a::__construct' => [
                        'func foo\\d::bat' => true,
                    ],
                    'return foo\\b::__construct' => [
                        'func foo\\d::bat' => true,
                    ],
                    'return foo\\c::__construct' => [
                        'func foo\\d::bat' => true,
                    ],
                    'use-alias use:C:bcf863c38be34a3d' => [
                        'func foo\\d::bat' => true,
                    ],
                ],
            ],
            'constantRefs' => [
                '<?php
                    namespace Foo;

                    class A {
                        const C = "bar";
                    }

                    class B {
                        public function __construct() {
                            echo A::C;
                        }
                    }

                    class C {
                        public function foo() : void {
                            echo A::C;
                        }
                    }',
                [
                    'class foo\\a' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'const foo\\a::C' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'use-alias use:A:bcf863c38be34a3d' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                ],
            ],
            'staticPropertyRefs' => [
                '<?php
                    namespace Foo;

                    class A {
                        /** @var int */
                        public static $fooBar = 5;
                    }

                    class B {
                        public function __construct() {
                            echo A::$fooBar;
                        }
                    }

                    class C {
                        public function foo() : void {
                            echo A::$fooBar;
                        }
                    }',
                [
                    'class foo\\a' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'property foo\\a::$fooBar' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'use-alias use:A:bcf863c38be34a3d' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                ],
            ],
            'instancePropertyRefs' => [
                '<?php
                    namespace Foo;

                    class A {
                        /** @var int */
                        public $fooBar = 5;
                    }

                    class B {
                        public function __construct() {
                            echo (new A)->fooBar;
                        }
                    }

                    class C {
                        public function foo() : void {
                            echo (new A)->fooBar;
                        }
                    }',
                [
                    'class foo\\a' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'missing-method foo\\a::__construct' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'property foo\\a::$fooBar' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                    'use-alias use:A:bcf863c38be34a3d' => [
                        'func foo\\b::__construct' => true,
                        'func foo\\c::foo' => true,
                    ],
                ],
            ],
            'traitAbstractRefs' => [
                '<?php
                    namespace Ns;

                    abstract class A {
                        /** @psalm-mutation-free */
                        public function foo() : void {}
                    }

                    trait T {
                        /** @psalm-mutation-free */
                        public function bar(A $a) : void {
                            $a->foo();
                        }
                    }

                    class C {
                        use T;
                    }',
                [
                    'class ns\\a' => [
                        'func ns\\c::bar' => true,
                    ],
                    'class ns\\t' => [
                        'class ns\\c' => true,
                    ],
                    'func ns\\a::foo' => [
                        'func ns\\c::bar' => true,
                    ],
                    'use-alias use:A:bcf863c38be34a3d' => [
                        'func ns\\c::bar' => true,
                    ],
                ],
            ],
        ];
    }
}
