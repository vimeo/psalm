<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Incremental\Fingerprints;
use Psalm\Internal\Incremental\ReadRecorder;
use Psalm\Internal\Incremental\ResultCache;
use Psalm\Internal\Incremental\StorageHasher;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Storage\MethodStorage;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;

use function array_map;
use function basename;
use function define;
use function dirname;
use function file_put_contents;
use function gc_collect_cycles;
use function is_dir;
use function json_encode;
use function microtime;
use function mkdir;
use function realpath;
use function sort;
use function str_replace;
use function strtoupper;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

/**
 * With `--diff`, a run has the issues of a run without a cache, and analyses only the files that a change reaches
 */
final class ResultCacheTest extends TestCase
{
    private static string $temporary_directory;

    private string $cache_directory;

    private string $base_dir = __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir';

    /** The directory of the analysed files, `src` of the base directory if null */
    private ?string $source_dir = null;

    private string $config_elements = '';

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];

        self::$temporary_directory = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR
            . 'psalm-results-' . uniqid('', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        RuntimeCaches::clearAll();
        // the caches of the last run lock their directories as long as they exist
        new ProjectAnalyzer(new TestConfig(), new Providers(new FakeFileProvider()));
        gc_collect_cycles();
        Config::removeCacheDirectory(self::$temporary_directory);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->cache_directory = self::$temporary_directory . DIRECTORY_SEPARATOR . uniqid('', true);
    }

    /**
     * The autoloader of a project may define the time of the run
     */
    public function testConstantThatTheAutoloaderDefines(): void
    {
        $name = 'PSALM_TEST_' . strtoupper(uniqid());
        $files = [
            'A.php' => '<?php function a(): string { return ' . $name . '; }',
            'B.php' => '<?php function b(): string { return "b"; }',
        ];
        $this->runPsalm($files, '', true);
        define($name, 1);

        [, $expected] = $this->runPsalm($files, '', false);
        [$analyzed_files, $issues] = $this->runPsalm($files, '', true);

        self::assertSame($expected, $issues);
        self::assertSame(['A.php'], $analyzed_files);
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string|null> $changes null deletes the file
     * @param list<string> $analyzed the files that the run after the changes analyses
     * @param array{string, string} $modes the attributes of the config before and after the changes
     */
    #[DataProvider('provideChanges')]
    public function testChange(array $files, array $changes, array $analyzed, array $modes = ['', '']): void
    {
        [, $first] = $this->runPsalm($files, $modes[0], true);

        $changed_files = $files;
        foreach ($changes as $name => $contents) {
            if ($contents === null) {
                unset($changed_files[$name]);
            } else {
                $changed_files[$name] = $contents;
            }
        }

        [, $expected] = $this->runPsalm($changed_files, $modes[1], false);
        [$analyzed_files, $issues] = $this->runPsalm($changed_files, $modes[1], true);

        self::assertSame($expected, $issues);
        self::assertSame($analyzed, $analyzed_files);
        self::assertNotSame($first, $issues, 'The change should change the issues');

        // and the results of this run are those of the next one
        [$analyzed_files, $issues] = $this->runPsalm($changed_files, $modes[1], true);
        self::assertSame($expected, $issues);
        self::assertSame([], $analyzed_files);
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: array<string, string|null>, 2: list<string>, 3?: array{string, string}}>
     * @psalm-pure
     */
    public static function provideChanges(): iterable
    {
        $unrelated = '<?php function unrelated(): int { return "a"; }';

        yield 'signatureOfAMethod' => [
            [
                'A.php' => '<?php class A { public function f(): int { return 1; } }',
                'B.php' => '<?php function b(A $a): int { return $a->f(); }',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php class A { public function f(): string { return ""; } }'],
            ['A.php', 'B.php'],
        ];

        yield 'signatureOfAnIndirectParent' => [
            [
                'A.php' => '<?php class A { public function f(): int { return 1; } }',
                'B.php' => '<?php class B extends A {}',
                'C.php' => '<?php class C extends B {}',
                'D.php' => '<?php function d(C $c): int { return $c->f(); }',
                'E.php' => $unrelated,
            ],
            ['A.php' => '<?php class A { public function f(): string { return ""; } }'],
            ['A.php', 'B.php', 'C.php', 'D.php'],
        ];

        yield 'missingClassAdded' => [
            ['B.php' => '<?php echo (new A())->f();', 'C.php' => $unrelated],
            ['A.php' => '<?php class A { public function f(): string { return ""; } }'],
            ['A.php', 'B.php'],
        ];

        yield 'classDeleted' => [
            ['A.php' => '<?php class A {}', 'B.php' => '<?php new A();', 'C.php' => $unrelated],
            ['A.php' => null],
            ['B.php'],
        ];

        yield 'missingFunctionAdded' => [
            ['B.php' => '<?php require_once __DIR__ . "/A.php"; echo f();', 'C.php' => $unrelated],
            ['A.php' => '<?php function f(): string { return ""; }'],
            ['A.php', 'B.php'],
        ];

        yield 'signatureOfAnIncludedFunction' => [
            [
                'A.php' => '<?php function f(): int { return 1; }',
                'B.php' => '<?php require_once __DIR__ . "/A.php"; function b(): int { return f(); }',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php function f(): string { return ""; }'],
            ['A.php', 'B.php'],
        ];

        yield 'includedFileDeleted' => [
            [
                'A.php' => '<?php function f(): string { return ""; }',
                'B.php' => '<?php require_once __DIR__ . "/A.php"; echo f();',
                'C.php' => $unrelated,
            ],
            ['A.php' => null],
            ['B.php'],
        ];

        yield 'typeOfAGlobalConstant' => [
            [
                'A.php' => '<?php const X = 1;',
                'B.php' => '<?php require_once __DIR__ . "/A.php"; function b(): int { return X; }',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php const X = "x";'],
            ['A.php', 'B.php'],
        ];

        yield 'constantDeclaredInANamespaceInAnotherCase' => [
            [
                'A.php' => '<?php namespace Foo;',
                'B.php' => '<?php function b(): int { return \foo\VALUE; }',
                'F.php' => $unrelated,
            ],
            ['A.php' => '<?php namespace Foo; const VALUE = 1;'],
            ['A.php', 'B.php'],
        ];

        yield 'classConstantUsedByAnotherOne' => [
            [
                'A.php' => '<?php class A { const X = 1; }',
                'B.php' => '<?php class B { const Y = A::X; }',
                'C.php' => '<?php function c(): int { return B::Y; }',
                'D.php' => $unrelated,
            ],
            ['A.php' => '<?php class A { const X = "x"; }'],
            ['A.php', 'B.php', 'C.php'],
        ];

        yield 'importedTypeAlias' => [
            [
                'A.php' => '<?php /** @psalm-type T = int */ class A {}',
                'B.php' => '<?php /** @psalm-import-type T from A */ class B { /** @return T */ function f() { return 1; } }',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php /** @psalm-type T = string */ class A {}'],
            ['A.php', 'B.php'],
        ];

        yield 'trait' => [
            [
                'A.php' => '<?php trait T { public function f(): int { return $this->g(); } abstract function g(): int; }',
                'B.php' => '<?php class B { use T; function g(): int { return 1; } }',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php trait T { public function f(): int { return "a"; } abstract function g(): int; }'],
            ['A.php', 'B.php'],
        ];

        yield 'classUnrelatedToTheUsersOfATrait' => [
            [
                'A.php' => '<?php class A { use T; }',
                'B.php' => '<?php class B {}',
                'T.php' => '<?php trait T {
                    public function f(): string {
                        if (!$this instanceof A) { return $this->b(); }
                        return "";
                    }
                }',
            ],
            ['B.php' => '<?php class B { public function b(): int { return ""; } }'],
            ['B.php'],
        ];

        yield 'traitUsedByAClassItDoesNotName' => [
            [
                'A.php' => '<?php class A { use T; }',
                'B.php' => '<?php class B { public function b(): string { return ""; } }',
                'C.php' => $unrelated,
                'D.php' => '<?php class D { use T; public function b(): string { return ""; } }',
                'T.php' => '<?php trait T {
                    public function f(): string {
                        if (!$this instanceof A) { return $this->b(); }
                        return "";
                    }
                }',
            ],
            ['B.php' => '<?php class B { use T; public function b(): int { return 1; } }'],
            ['A.php', 'B.php', 'D.php'],
        ];

        yield 'mixedAssignmentInALoopOfATraitOfTwoClasses' => [
            [
                'A.php' => '<?php class A { use T; }',
                'B.php' => '<?php class B { use T; }',
                'C.php' => $unrelated,
                'T.php' => '<?php trait T {
                    /** @param array<string, mixed> $config */
                    public function read(array $config, string $key): mixed {
                        $return = $config;
                        foreach (explode(".", $key) as $k) {
                            if (!is_array($return) || !isset($return[$k])) { return null; }
                            $return = $return[$k];
                        }
                        return $return;
                    }
                }',
            ],
            ['C.php' => '<?php function c(): int { return "c"; }'],
            ['C.php'],
        ];

        yield 'interfaceMethodAdded' => [
            [
                'A.php' => '<?php interface A {}',
                'B.php' => '<?php class B implements A {}',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php interface A { public function f(): void; }'],
            ['A.php', 'B.php'],
        ];

        yield 'enumCaseAdded' => [
            [
                'A.php' => '<?php enum A { case X; }',
                'B.php' => '<?php function b(A $a): int { return match ($a) { A::X => 1 }; }',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php enum A { case X; case Y; }'],
            ['A.php', 'B.php'],
        ];

        yield 'casingOfAClass' => [
            [
                'A.php' => '<?php class Foo {}',
                'B.php' => '<?php new Foo();',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php class FOO {}'],
            ['A.php', 'B.php'],
        ];

        yield 'bodyOfAMethodTheConstructorCalls' => [
            [
                'A.php' => '<?php abstract class A { protected int $p; protected function init(): void { $this->p = 1; } }',
                'B.php' => '<?php class B extends A { function __construct() { $this->init(); } }',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php abstract class A { protected int $p; protected function init(): void { echo ""; } }'],
            ['A.php', 'B.php'],
        ];

        // the files calling the method share what is found of its overrides
        yield 'bodyOfAnOverrideThatAnInheritedMethodCalls' => [
            [
                'A.php' => '<?php class A { public ?int $p = null; final public function run(): void { $this->step(); } protected function step(): void {} }',
                'B.php' => '<?php class B extends A { protected function step(): void {} }',
                'C.php' => '<?php class C extends B {}',
                'D.php' => '<?php function d(C $c): int { $c->p = 1; $c->run(); return $c->p; }',
                'E.php' => '<?php function e(C $c): int { $c->p = 1; $c->run(); return $c->p; }',
                'F.php' => $unrelated,
            ],
            ['B.php' => '<?php class B extends A { protected function step(): void { $this->p = null; } }'],
            ['A.php', 'B.php', 'C.php', 'D.php', 'E.php'],
        ];

        // the files including A.php share what is found of the files reading its variables
        yield 'variableOfAnIncludedFileThatAnotherIncluderReads' => [
            [
                'A.php' => '<?php $v = 1;',
                'B.php' => '<?php require __DIR__ . "/A.php"; echo "b";',
                'C.php' => '<?php require __DIR__ . "/A.php"; echo "c";',
                'D.php' => '<?php require __DIR__ . "/A.php"; echo "d";',
                'E.php' => $unrelated,
            ],
            ['D.php' => '<?php require __DIR__ . "/A.php"; echo $v;'],
            ['A.php', 'B.php', 'C.php', 'D.php'],
            [' findUnusedCode="true"', ' findUnusedCode="true"'],
        ];

        // B.php no longer knows which flags it gives
        yield 'flagsOfAClassDeclaredAgain' => [
            [
                'A.php' => '<?php final class Flags { public const HTML = JSON_HEX_TAG | JSON_HEX_AMP; }',
                'B.php' => '<?php function b(): void { echo json_encode($_GET["b"], Flags::HTML); }',
                'D.php' => '<?php',
                'F.php' => $unrelated,
            ],
            ['D.php' => '<?php final class Flags { public const HTML = 0; }'],
            ['A.php', 'B.php', 'D.php'],
            ['runTaintAnalysis="true"', 'runTaintAnalysis="true"'],
        ];

        // B.php and D.php create a Store, in the order of their paths
        yield 'orderOfTheCallsOfAConstructor' => [
            [
                'A.php' => '<?php final class Store {
                    public function __construct(private string $prefix) {}
                    public function put(string $id, string $v): void { apcu_store($this->prefix . $id, $v); }
                    public function get(string $id): string { return (string) apcu_fetch($this->prefix . $id); }
                }',
                'B.php' => '<?php final class B { public function b(): Store { return new Store("b"); } }',
                'D.php' => '<?php final class D { public function d(): Store { return new Store("d"); } }',
                'F.php' => $unrelated,
            ],
            [
                'B.php' => '<?php final class D { public function d(): Store { return new Store("d"); } }',
                'D.php' => '<?php final class B { public function b(): Store { return new Store("b"); }
                    public function e(): int { return "a"; } }',
            ],
            ['B.php', 'D.php'],
            ['runTaintAnalysis="true"', 'runTaintAnalysis="true"'],
        ];

        yield 'propertyInitializedByAnotherMethod' => [
            [
                'A.php' => '<?php abstract class A { protected function init(): void {} }',
                'B.php' => '<?php class B extends A { protected int $p; function __construct() { $this->init(); } }',
                'C.php' => $unrelated,
            ],
            [
                'A.php' => '<?php abstract class A { abstract protected function init(): void; }',
            ],
            ['A.php', 'B.php'],
        ];

        yield 'fileReadingTheConstantsOfAllFiles' => [
            [
                'A.php' => '<?php function a(): int { return 1; }',
                'B.php' => '<?php /** @return PHP_URL_* */ function b(): int { return PHP_URL_HOST; }',
            ],
            ['A.php' => '<?php function a(): int { return "a"; }'],
            ['A.php'],
        ];

        yield 'positionsOnly' => [
            ['A.php' => '<?php class A { public int $x = "a"; }', 'B.php' => '<?php echo (new A())->y;'],
            ['A.php' => "<?php\n\n\nclass A { public int \$x = 'a'; }"],
            ['A.php'],
        ];

        yield 'taintThroughAnotherFile' => [
            [
                'A.php' => '<?php function a(string $s): string { return $s === "" ? "a" : "b"; }',
                'B.php' => '<?php require_once __DIR__ . "/A.php"; echo a((string) $_GET["a"]);',
                'C.php' => $unrelated,
            ],
            ['A.php' => '<?php function a(string $s): string { return $s; }'],
            // the trace has the positions of A.php
            ['A.php', 'B.php'],
            ['runTaintAnalysis="true"', 'runTaintAnalysis="true"'],
        ];

        yield 'unusedMethod' => [
            [
                'A.php' => '<?php final class A { public function f(): void {} }',
                'B.php' => '<?php (new A())->f();',
                'C.php' => $unrelated,
            ],
            ['B.php' => '<?php new A();'],
            ['B.php'],
            ['findUnusedCode="true"', 'findUnusedCode="true"'],
        ];

        yield 'docblockTypeOfAConstantNamingAnother' => [
            [
                'A.php' => '<?php class A { /** @var int */ const X = Z::V; }',
                'B.php' => '<?php function b(A $a): int { return $a::X; }',
                'C.php' => $unrelated,
                'Z.php' => '<?php class Z { const V = 1; }',
            ],
            ['A.php' => '<?php class A { /** @var int|string */ const X = Z::V; }'],
            ['A.php', 'B.php'],
        ];

        yield 'valueOfAConstantNamedByAnOverride' => [
            [
                'A.php' => '<?php class A { /** @var int */ const X = 1; }',
                'B.php' => '<?php echo C::X;',
                'C.php' => '<?php class C extends A { const X = Z::V; }',
                'D.php' => $unrelated,
                'Z.php' => '<?php class Z { const V = 1; }',
            ],
            ['Z.php' => '<?php class Z { const V = "v"; }'],
            ['B.php', 'C.php', 'Z.php'],
        ];

        $directories = [];
        for ($i = 0; $i < 1000; $i++) {
            $directories["a_directory_with_a_long_name_$i/C.php"] = '<?php';
        }

        yield 'manyDirectories' => [
            ['a/A.php' => '<?php class A {}', 'b/B.php' => '<?php new A();'] + $directories,
            ['a/A.php' => '<?php class A { public function __construct(int $i) {} }'],
            ['A.php', 'B.php'],
        ];

        yield 'config' => [
            ['A.php' => '<?php function a($a): void {}', 'B.php' => $unrelated],
            [],
            ['A.php', 'B.php'],
            ['errorLevel="8"', 'errorLevel="1"'],
        ];
    }

    public function testWhatTheConfigMemoizesDoesNotChangeItsHash(): void
    {
        $config = $this->loadConfig('');
        $plugin_file_reads = $config->getPluginFileReads();
        $hash = (new StorageHasher())->hashGraph($config);
        $file_path = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php';
        self::assertTrue($config->isInProjectDirs($file_path));
        $config->config_warnings[] = 'Using 4 threads';
        $config->getLowestComposerPhpVersionIdOf($file_path);
        $plugin_file_reads->getCacheDependencies();

        self::assertSame($hash, (new StorageHasher())->hashGraph($config));
        self::assertNotSame($hash, (new StorageHasher())->hashGraph($this->loadConfig('errorLevel="8"')));
    }

    public function testTheOrderThePopulationMeetsTheMethodsInDoesNotChangeTheHashOfAMethod(): void
    {
        $method = new MethodStorage();
        $method->this_property_mutations = ['a' => true, 'b' => false];
        $method->this_property_item_mutations = ['c' => ['d' => true, 'e' => false]];
        $method->param_calls = [['this', 'f', 0, null], ['this', 'g', 1, null]];

        $reordered = new MethodStorage();
        $reordered->this_property_mutations = ['b' => false, 'a' => true];
        $reordered->this_property_item_mutations = ['c' => ['e' => false, 'd' => true]];
        $reordered->param_calls = [['this', 'g', 1, null], ['this', 'f', 0, null]];

        $other = new MethodStorage();
        $other->this_property_mutations = ['a' => false, 'b' => true];
        $other->this_property_item_mutations = $method->this_property_item_mutations;
        $other->param_calls = $method->param_calls;

        $hasher = new StorageHasher();
        self::assertSame($hasher->hash($method), $hasher->hash($reordered));
        self::assertNotSame($hasher->hash($method), $hasher->hash($other));
    }

    public function testTheLookupsOfAClassRecordIt(): void
    {
        $this->addFile($this->base_dir . DIRECTORY_SEPARATOR . 'A.php', '<?php class A { public function f(): void {} }');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanFiles();
        $codebase->classlikes->addClassAlias('A', 'B');

        ReadRecorder::start();
        self::assertSame('f', $codebase->methods->getStorage(new MethodIdentifier('A', 'f'))->cased_name);
        self::assertSame([Fingerprints::CLASSLIKE . 'a'], ReadRecorder::stop());

        ReadRecorder::start();
        self::assertNotNull($codebase->classlikes->getStorageFor('B'));
        self::assertSame([Fingerprints::CLASSLIKE . 'b', Fingerprints::CLASSLIKE . 'a'], ReadRecorder::stop());

        // declaring the class changes the result
        ReadRecorder::start();
        self::assertNull($codebase->classlikes->getStorageFor('Missing'));
        self::assertSame([Fingerprints::CLASSLIKE . 'missing'], ReadRecorder::stop());
    }

    /**
     * @param string $name of the file the config reads
     * @param string $config the elements of the config
     */
    #[DataProvider('provideChangesOfFilesOfTheConfig')]
    public function testChangeOfAFileOfTheConfig(
        string $name,
        string $before,
        string $after,
        string $file,
        string $config = '',
    ): void {
        $this->base_dir = self::$temporary_directory . DIRECTORY_SEPARATOR . uniqid('project', true);
        $this->config_elements = $config;
        mkdir($this->base_dir . DIRECTORY_SEPARATOR . 'src', 0777, true);
        $path = $this->base_dir . DIRECTORY_SEPARATOR . $name;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path));
        }

        $files = ['A.php' => $file];

        file_put_contents($path, $before);
        [, $first] = $this->runPsalm($files, '', true);

        file_put_contents($path, $after);
        // another process does not have the contents read before
        (new FakeFileProvider())->forgetContents($path);
        [, $expected] = $this->runPsalm($files, '', false);
        [$analyzed_files, $issues] = $this->runPsalm($files, '', true);
        self::assertSame($expected, $issues);
        self::assertSame(['A.php'], $analyzed_files);
        self::assertNotSame($first, $issues);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4?: string}>
     * @psalm-pure
     */
    public static function provideChangesOfFilesOfTheConfig(): iterable
    {
        yield 'typeOfAMethodInTheMetadataOfPhpStorm' => [
            '.phpstorm.meta.php',
            '<?php namespace PHPSTORM_META { override(\A::get(0), map(["" => \A::class])); }',
            '<?php namespace PHPSTORM_META { override(\A::get(0), map(["" => \B::class])); }',
            '<?php class B {} class A { /** @return mixed */ public static function get(string $s) { return $s; } }
                function a(): A { return A::get("a"); }',
        ];

        yield 'typeOfAFunctionInADirectoryOfMetadataOfPhpStorm' => [
            '.phpstorm.meta.php' . DIRECTORY_SEPARATOR . 'a.meta.php',
            '<?php namespace PHPSTORM_META { override(\get(0), map(["" => \A::class])); }',
            '<?php namespace PHPSTORM_META { override(\get(0), map(["" => \B::class])); }',
            '<?php class A {} class B {} /** @return mixed */ function get(string $s) { return $s; }
                function a(): A { return get("a"); }',
        ];

        yield 'constantOfANamespaceOfAStub' => [
            'stub.phpstub',
            '<?php namespace Lib; const X = 1;',
            '<?php namespace Lib; const X = "x";',
            '<?php function a(): int { return \Lib\X; }',
            '<stubs><file name="stub.phpstub" /></stubs>',
        ];
    }

    public function testMovedCodeOfADirectoryOutsideOfThatOfTheConfig(): void
    {
        $project_dir = self::$temporary_directory . DIRECTORY_SEPARATOR . 'moved';
        $this->base_dir = $project_dir . DIRECTORY_SEPARATOR . 'config';
        $this->source_dir = $project_dir . DIRECTORY_SEPARATOR . 'src';
        mkdir($this->base_dir, 0777, true);
        mkdir($this->source_dir);
        $taint = 'runTaintAnalysis="true"';
        $files = [
            'A.php' => '<?php class A { public static function a(string $s): void { echo $s; } }',
            'B.php' => '<?php A::a((string) $_GET["a"]);',
        ];

        $this->runPsalm($files, $taint, true);
        $files['A.php'] = str_replace('<?php ', "<?php\n\n\n", $files['A.php']);

        [, $expected] = $this->runPsalm($files, $taint, false);
        [, $issues] = $this->runPsalm($files, $taint, true);
        self::assertNotSame([], $expected);
        self::assertSame($expected, $issues);
    }

    public function testChangeOfTheComposerJsonOfAPackage(): void
    {
        $this->base_dir = self::$temporary_directory . DIRECTORY_SEPARATOR . 'project';
        $package_dir = $this->base_dir . DIRECTORY_SEPARATOR . 'src';
        mkdir($package_dir, 0777, true);
        file_put_contents($this->base_dir . DIRECTORY_SEPARATOR . 'composer.json', '{"require": {"php": "^8.3"}}');
        $composer_json = $package_dir . DIRECTORY_SEPARATOR . 'composer.json';
        $files = [
            'A.php' => '<?php function a(string $s): int { return mb_strlen($s); }',
            'B.php' => '<?php function b(): int { return "a"; }',
        ];

        file_put_contents($composer_json, '{"require": {"ext-mbstring": "*"}}');
        [$analyzed_files, $first] = $this->runPsalm($files, '', true);
        self::assertSame(['A.php', 'B.php'], $analyzed_files);
        [$analyzed_files] = $this->runPsalm($files, '', true);
        self::assertSame([], $analyzed_files);

        file_put_contents($composer_json, '{"require": {}}');
        [, $expected] = $this->runPsalm($files, '', false);
        [$analyzed_files, $issues] = $this->runPsalm($files, '', true);
        self::assertSame($expected, $issues);
        self::assertSame(['A.php'], $analyzed_files);
        self::assertNotSame($first, $issues);
    }

    /**
     * The stubs are scanned at each run, and may have issues of their own, as that of the DOM classes
     */
    public function testClassExtendingOneOfAStub(): void
    {
        $files = [
            'A.php' => '<?php class A extends DOMDocument { public function a(): void { $this->formatOutput = true; } }',
        ];
        [$analyzed_files, $first] = $this->runPsalm($files, '', true);
        self::assertSame(['A.php'], $analyzed_files);

        [$analyzed_files, $issues] = $this->runPsalm($files, '', true);
        self::assertSame($first, $issues);
        self::assertSame([], $analyzed_files);
    }

    private function loadConfig(string $attributes): Config
    {
        return Config::loadFromXML(
            $this->base_dir,
            '<?xml version="1.0"?>
                <psalm ' . $attributes . '>
                    <projectFiles>
                        <directory name="' . ($this->source_dir ?? 'src') . '" />
                    </projectFiles>
                    ' . $this->config_elements . '
                </psalm>',
        );
    }

    /**
     * A run in a new process
     *
     * @param array<string, string> $files
     * @return array{list<string>, list<string>} the files analysed and the issues
     */
    private function runPsalm(array $files, string $attributes, bool $is_diff): array
    {
        RuntimeCaches::clearAll();

        $config = $this->loadConfig($attributes);
        $config->setIncludeCollector(new IncludeCollector());
        $config->cache_directory = $this->cache_directory;
        $config->collectPredefinedConstants();

        $file_provider = new FakeFileProvider();
        foreach ($files as $name => $contents) {
            $file_provider->registerFile(
                ($this->source_dir ?? $config->base_dir . DIRECTORY_SEPARATOR . 'src') . DIRECTORY_SEPARATOR . $name,
                $contents,
            );
        }

        $mode = $is_diff ? CacheMode::Persistent : CacheMode::Memory;
        $project_analyzer = new ProjectAnalyzer($config, new Providers(
            $file_provider,
            new ParserCacheProvider($config, $mode),
            new FileStorageCacheProvider($config, '', $mode),
            new ClassLikeStorageCacheProvider($config, '', $mode),
            new FileReferenceCacheProvider($config, '', $mode),
            new ProjectCacheProvider(),
        ));
        $project_analyzer->setPhpVersion('8.3', 'tests');
        $codebase = $project_analyzer->getCodebase();

        if ($config->run_taint_analysis) {
            $project_analyzer->trackTaintedInputs();
        }

        if ($config->find_unused_code) {
            $codebase->reportUnusedCode();
        }

        $result_cache = null;

        if ($is_diff) {
            $result_cache = new ResultCache($codebase, $config, '', CacheMode::Persistent, []);
            $codebase->analyzer->result_cache = $result_cache;
        }

        $project_analyzer->check($config->base_dir, false);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = $issue->type . ' ' . basename($issue->file_name) . ':' . $issue->line_from . ':'
                    . $issue->column_from . ' ' . $issue->severity . ' ' . $issue->message
                    . ' ' . json_encode($issue->taint_trace, JSON_THROW_ON_ERROR);
            }
        }
        sort($issues);

        $analyzed_files = array_map(basename(...), $result_cache?->getAnalyzedFiles() ?? []);
        sort($analyzed_files);

        return [$analyzed_files, $issues];
    }
}
