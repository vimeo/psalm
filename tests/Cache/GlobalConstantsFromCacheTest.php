<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;

use function basename;
use function define;
use function defined;
use function microtime;

use const DIRECTORY_SEPARATOR;

/**
 * A global constant of a file scanned from the cache must have the type a fresh scan of the file gives it.
 */
final class GlobalConstantsFromCacheTest extends TestCase
{
    /** Defined in this process, as a constant the project's autoloader defines is in Psalm's process. */
    private const RUNTIME_CONSTANT = 'PSALM_TEST_CONSTANT_DEFINED_BY_THE_AUTOLOADER';

    private const NATIVE_CONSTANT_TYPE_UNKNOWN = <<<'PHP'
        <?php
        /** @return int */
        function unknownValue() { return 1; }
        define('E_ALL', unknownValue());
        PHP;

    private const NATIVE_CONSTANT_TYPE_KNOWN = <<<'PHP'
        <?php
        define('E_ALL', 'a');
        PHP;

    private const RETURNS_NATIVE_CONSTANT = <<<'PHP'
        <?php
        function nativeConstant(): int { return E_ALL; }
        PHP;

    private const RUNTIME_CONSTANT_TYPE_UNKNOWN = <<<'PHP'
        <?php
        /** @return string */
        function unknownPath() { return '/app'; }
        define('PSALM_TEST_CONSTANT_DEFINED_BY_THE_AUTOLOADER', unknownPath());
        PHP;

    private const RETURNS_RUNTIME_CONSTANT = <<<'PHP'
        <?php
        function root(): string { return PSALM_TEST_CONSTANT_DEFINED_BY_THE_AUTOLOADER; }
        PHP;

    private const USER_CONSTANT_TYPE_UNKNOWN = <<<'PHP'
        <?php
        /** @return int */
        function unknownValue() { return 1; }
        define('USER_CONSTANT', unknownValue());
        PHP;

    private const DEFINES_USER_CONSTANT = <<<'PHP'
        <?php
        define('USER_CONSTANT', 'a');
        PHP;

    private const RETURNS_USER_CONSTANT = <<<'PHP'
        <?php
        function userConstant(): int { return USER_CONSTANT; }
        PHP;

    private const DEFINES_ENUM_CONSTANT = <<<'PHP'
        <?php
        const FAVOURITE = Suit::Hearts;
        PHP;

    private const DECLARES_ENUM = <<<'PHP'
        <?php
        enum Suit { case Hearts; }
        PHP;

    private const RETURNS_ENUM_CONSTANT = <<<'PHP'
        <?php
        function favourite(): int { return FAVOURITE; }
        PHP;

    private const READS_NAMESPACED_CONSTANTS = <<<'PHP'
        <?php
        namespace Lib;

        /** @return 7 */
        function unqualified(): int { return JSON_THROW_ON_ERROR; }

        /** @return 7 */
        function qualified(): int { return \Lib\JSON_THROW_ON_ERROR; }

        /** @return 'd' */
        function byDefine(): string { return DEFINED; }

        function readOld(): int { return OLD; }
        PHP;

    private const DECLARES_NAMESPACED_CONSTANTS = <<<'PHP'
        <?php
        namespace Lib;

        const JSON_THROW_ON_ERROR = 7;

        define('Lib\DEFINED', 'd');

        /** @deprecated */
        const OLD = 1;
        PHP;

    private const READS_GLOBAL_CONSTANT = <<<'PHP'
        <?php
        function global_one(): int { return GLOBAL_ONE; }
        PHP;

    private const DECLARES_GLOBAL_CONSTANT = <<<'PHP'
        <?php
        const GLOBAL_ONE = 1;
        PHP;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        RuntimeCaches::clearAll();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|write-globals
     */
    #[Override]
    public function tearDown(): void
    {
        RuntimeCaches::clearAll();

        parent::tearDown();
    }

    /**
     * The mixed type of a polyfill of a native constant doesn't replace the native one.
     */
    public function testNativeConstantOfUnknownTypeKeepsItsNativeType(): void
    {
        $this->assertWarmScanMatchesColdScan(
            ['a.php' => self::NATIVE_CONSTANT_TYPE_UNKNOWN, 'b.php' => self::RETURNS_NATIVE_CONSTANT],
            [],
        );
    }

    /**
     * A constant that the project's autoloader defines while Psalm loads it, like DRUPAL_ROOT.
     */
    public function testConstantDefinedAtRuntimeOfUnknownTypeKeepsItsRuntimeType(): void
    {
        if (!defined(self::RUNTIME_CONSTANT)) {
            define(self::RUNTIME_CONSTANT, '/app');
        }

        $this->assertWarmScanMatchesColdScan(
            ['a.php' => self::RUNTIME_CONSTANT_TYPE_UNKNOWN, 'b.php' => self::RETURNS_RUNTIME_CONSTANT],
            [],
        );
    }

    public function testNativeConstantOfKnownTypeIsReplaced(): void
    {
        $this->assertWarmScanMatchesColdScan(
            ['a.php' => self::NATIVE_CONSTANT_TYPE_KNOWN, 'b.php' => self::RETURNS_NATIVE_CONSTANT],
            ['b.php:InvalidReturnStatement', 'b.php:InvalidReturnType'],
        );
    }

    public function testConstantOfUnknownTypeIsMixed(): void
    {
        $this->assertWarmScanMatchesColdScan(
            ['a.php' => self::USER_CONSTANT_TYPE_UNKNOWN, 'b.php' => self::RETURNS_USER_CONSTANT],
            ['b.php:MixedReturnStatement'],
        );
    }

    public function testConstantOfKnownType(): void
    {
        $this->assertWarmScanMatchesColdScan(
            ['a.php' => self::DEFINES_USER_CONSTANT, 'b.php' => self::RETURNS_USER_CONSTANT],
            ['b.php:InvalidReturnStatement', 'b.php:InvalidReturnType'],
        );
    }

    /**
     * A constant whose value depends on a class is resolved when it is fetched.
     */
    public function testConstantDependingOnAClass(): void
    {
        $this->assertWarmScanMatchesColdScan(
            ['a.php' => self::DEFINES_ENUM_CONSTANT, 'b.php' => self::RETURNS_ENUM_CONSTANT, 'c.php' => self::DECLARES_ENUM],
            ['b.php:InvalidReturnStatement', 'b.php:InvalidReturnType'],
        );
    }

    /**
     * The constants of a namespace are known in a file analysed before the file declaring them, in place of the
     * global constants of the same name, and so is their deprecation.
     */
    public function testNamespacedConstantsOfAFileAnalysedLater(): void
    {
        $this->assertWarmScanMatchesColdScan(
            ['a.php' => self::READS_NAMESPACED_CONSTANTS, 'b.php' => self::DECLARES_NAMESPACED_CONSTANTS],
            ['a.php:DeprecatedConstant'],
            false,
        );
    }

    public function testGlobalConstantOfAnotherFileIsUnknownWithoutAllConstantsGlobal(): void
    {
        $this->assertWarmScanMatchesColdScan(
            ['a.php' => self::READS_GLOBAL_CONSTANT, 'b.php' => self::DECLARES_GLOBAL_CONSTANT],
            ['a.php:UndefinedConstant', 'a.php:MixedReturnStatement'],
            false,
        );
    }

    /**
     * The scan makes the last definition known, wherever it is
     *
     * @param list<string> $expected
     */
    #[DataProvider('provideDefinitionsOfOneConstant')]
    public function testConstantDefinedTwice(string $contents, array $expected): void
    {
        self::defineMask();

        $this->assertWarmScanMatchesColdScan(
            [
                'a.php' => '<?php ' . $contents,
                'b.php' => '<?php final class B {
                    /** @return 2 */
                    public function f(): int { return PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER; }
                }',
            ],
            $expected,
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function provideDefinitionsOfOneConstant(): iterable
    {
        $one = 'define("PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER", 1);';
        $two = 'define("PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER", 2);';

        yield 'function last' => [$one . ' function f(): void { ' . $two . ' }', []];
        yield 'only in a method' => ['final class A { public static function f(): void { ' . $two . ' } }', []];
        yield 'type the scan does not know last' => [
            'if (PHP_SAPI === "cli") { ' . $one . ' } else {
                define("PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER", unknown()); }
                /** @return int */ function unknown() { return 1; }',
            ['b.php:InvalidReturnStatement', 'b.php:InvalidReturnType'],
        ];
        yield 'deprecated one whose type the scan does not know first' => [
            '/** @return int */ function unknown() { return 1; }
                /** @deprecated */
                define("PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER", unknown());
                function f(): void { ' . $two . ' }',
            [],
        ];
    }

    /**
     * The scan of an autoloaded file scans the files of the classes it names without their methods
     */
    public function testShallowScanDoesNotRegisterWhatAMethodDefines(): void
    {
        $config = self::createConfig(false);
        $providers = self::createProviders(
            $config,
            ['a.php' => '<?php final class A { public static function f(): void { define("ONLY_IN_A_METHOD", 1); } }'],
        );
        $this->analyze($config, $providers);
        RuntimeCaches::clearAll();

        $codebase = (new ProjectAnalyzer($config, $providers))->getCodebase();
        $codebase->register_autoload_files = true;
        $codebase->scanner->addFileToShallowScan(
            $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'a.php',
        );
        $codebase->scanFiles();

        self::assertTrue($codebase->classlike_storage_provider->has('A'));
        self::assertNull($codebase->getStubbedConstantType('ONLY_IN_A_METHOD'));
    }

    /**
     * Not known in other files after a fresh scan either
     */
    public function testNamespacedConstantThatOnlyAFunctionDefines(): void
    {
        $this->assertWarmScanMatchesColdScan(
            [
                'a.php' => '<?php function f(): void { define("Lib\\ONLY_IN_A_FUNCTION", 2); }',
                'b.php' => '<?php function g(): int { return \Lib\ONLY_IN_A_FUNCTION; }',
            ],
            ['b.php:UndefinedConstant', 'b.php:MixedReturnStatement'],
            all_constants_global: false,
        );
    }

    /**
     * b.php is scanned again in each run, with the constants a.php has in the cache
     */
    public function testConstantOfAConstantThatAFunctionDefines(): void
    {
        $this->assertWarmScanMatchesColdScan(
            [
                'a.php' => '<?php function f(): void { define("SOURCE", 2); }',
                'b.php' => '<?php const COPY = SOURCE;',
                'c.php' => '<?php final class C { /** @return 2 */ public function f(): int { return COPY; } }',
            ],
            [],
        );
    }

    private static function defineMask(): void
    {
        if (!defined('PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER')) {
            define('PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER', 1);
        }
    }

    /**
     * The scan can't tell the value, which is 1 in this process
     */
    public function testIntMaskOfAConstantDefinedAtRuntimeHasItsValue(): void
    {
        self::defineMask();

        $this->assertWarmScanMatchesColdScan(
            [
                'a.php' => '<?php /** @return int */ function bit() { return 1; }
                    define("PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER", bit());',
                'b.php' => '<?php final class B {
                    /** @param int-mask<PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER, 2> $flags */
                    public function f(int $flags): int { return $flags; }
                    public function g(): int { return $this->f(4); }
                }',
            ],
            ['b.php:InvalidArgument'],
        );
    }

    /**
     * The function did not run: the constant is 1 in this process, though the scan reads 4 last
     */
    public function testIntMaskOfAConstantThatAFunctionDefinesToo(): void
    {
        self::defineMask();

        $this->assertWarmScanMatchesColdScan(
            [
                'a.php' => '<?php define("PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER", 1);
                    function forTests(): void { define("PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER", 4); }',
                'b.php' => '<?php final class B {
                    /** @param int-mask<PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER, 2> $flags */
                    public function f(int $flags): int { return $flags; }
                    public function g(): int { return $this->f(4); }
                }',
            ],
            ['b.php:InvalidArgument'],
        );
    }

    /**
     * The value of a constant comes from this process, which another file can change: the storage that has it is not
     * cached, while the one that reads only its own constants is.
     */
    #[DataProvider('provideReadsOfAConstantDefinedAtRuntime')]
    public function testValueOfThisProcessIsNotCached(string $declares, string $reads): void
    {
        self::defineMask();
        if (!defined(self::RUNTIME_CONSTANT)) {
            define(self::RUNTIME_CONSTANT, '/app');
        }

        $config = self::createConfig(true);
        $providers = self::createProviders($config, ['a.php' => $declares, 'b.php' => $reads]);
        $this->analyze($config, $providers);

        $src_dir = $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $cache = $providers->file_storage_provider->cache;
        self::assertNotNull($cache);
        self::assertNotNull($cache->getLatestFromCache($src_dir . 'a.php', $declares));
        self::assertNull($cache->getLatestFromCache($src_dir . 'b.php', $reads));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideReadsOfAConstantDefinedAtRuntime(): iterable
    {
        yield 'constant declared in the file too' => [
            self::RUNTIME_CONSTANT_TYPE_UNKNOWN,
            self::RUNTIME_CONSTANT_TYPE_UNKNOWN . "\nconst COPY = " . self::RUNTIME_CONSTANT . ';',
        ];
        yield 'constant in an int-mask' => [
            '<?php const PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER = 1;
                const COPY = PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER;',
            '<?php /** @return int-mask<PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER, 4> */ function f(): int { return 4; }',
        ];
    }

    /**
     * What the scan of a file took from another one is not kept when the other one changes.
     *
     * @param array<string, string> $files the contents by name in `src`: the issues appear once a.php is $changed
     * @param list<string> $expected `file:type` of the issues
     */
    #[DataProvider('provideNamesOfAnotherFile')]
    public function testNameOfAnotherFileThatChanges(array $files, string $changed, array $expected): void
    {
        self::defineMask();

        $config = self::createConfig(true);
        $providers = self::createProviders($config, $files);
        self::assertSame([], $this->analyze($config, $providers));

        $files['a.php'] = $changed;
        // the next runs are in this process too, which can't define the constant again
        $config->outdated_constants = ['PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER' => true];
        self::assertSame($expected, $this->analyze($config, self::createProviders($config, $files)), 'cold');
        $providers = self::createProviders($config, $files, $providers);
        self::assertSame($expected, $this->analyze($config, $providers), 'warm');
        // now with what the last run cached, as the files may not depend on each other any more
        self::assertSame($expected, $this->analyze($config, $providers), 'warm again');
    }

    /**
     * @return iterable<string, array{array<string, string>, string, list<string>}>
     * @psalm-pure
     */
    public static function provideNamesOfAnotherFile(): iterable
    {
        $invalid_return = ['c.php:InvalidReturnStatement', 'c.php:InvalidReturnType'];

        yield 'constant of a constant' => [
            [
                'a.php' => '<?php const BASE = 1;',
                'b.php' => '<?php const DERIVED = BASE;',
                'c.php' => '<?php final class C { /** @return 1 */ public function f(): int { return DERIVED; } }',
            ],
            '<?php const BASE = 2;',
            $invalid_return,
        ];

        yield 'constant of a constant whose type the scan did not know' => [
            [
                'a.php' => '<?php /** @return int */ function one() { return 1; } define("BASE", one());',
                'b.php' => '<?php define("DERIVED", BASE);',
                'c.php' => '<?php final class C {
                    /** @psalm-suppress MixedReturnStatement */
                    public function f(): int { return DERIVED; }
                }',
            ],
            '<?php define("BASE", "a");',
            $invalid_return,
        ];

        yield 'constant in an int-mask' => [
            [
                'a.php' => '<?php const PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER = 1;',
                'b.php' => '<?php abstract class B {
                    /** @return int-mask<PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER, 4> */
                    public function f(): int { return 4; }
                }',
                'c.php' => '<?php final class C extends B { /** @return int-mask<1, 4> */ public function g(): int { return $this->f(); } }',
            ],
            '<?php const PSALM_TEST_MASK_DEFINED_BY_THE_AUTOLOADER = 2;',
            $invalid_return,
        ];

        yield 'class_alias of a parent class' => [
            [
                'a.php' => '<?php class_alias(Original::class, "Alias");',
                'b.php' => '<?php abstract class Original { public function one(): int { return 1; } }',
                'c.php' => '<?php final class C extends Alias { public function f(): int { return $this->one(); } }',
            ],
            '<?php',
            ['c.php:UndefinedClass', 'c.php:UnanalyzedCode'],
        ];
    }

    /**
     * @param array<string, string> $files the contents by name in `src`
     * @param list<string> $expected `file:type` of the issues
     */
    private function assertWarmScanMatchesColdScan(
        array $files,
        array $expected,
        bool $all_constants_global = true,
    ): void {
        $config = self::createConfig($all_constants_global);
        $providers = self::createProviders($config, $files);

        self::assertSame($expected, $this->analyze($config, $providers), 'cold');
        self::assertSame($expected, $this->analyze($config, $providers), 'warm');
    }

    private static function createConfig(bool $all_constants_global): Config
    {
        $config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            '<?xml version="1.0"?>'
            . '<psalm allConstantsGlobal="' . ($all_constants_global ? 'true' : 'false') . '">'
            . '<projectFiles><directory name="src" /></projectFiles>'
            . '</psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        return $config;
    }

    /**
     * @param array<string, string> $files the contents by name in `src`
     * @param ?Providers $earlier what holds the caches, new ones if null
     */
    private static function createProviders(Config $config, array $files, ?Providers $earlier = null): Providers
    {
        $file_provider = new FakeFileProvider();
        foreach ($files as $name => $contents) {
            $file_provider->registerFile(
                __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR
                    . $name,
                $contents,
            );
        }

        return new Providers(
            $file_provider,
            $earlier->parser_cache_provider ?? new ParserCacheProvider($config, CacheMode::Memory),
            $earlier->file_storage_provider->cache ?? new FileStorageCacheProvider($config, '', CacheMode::Memory),
            $earlier->classlike_storage_provider->cache
                ?? new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );
    }

    /**
     * @return list<string> `file:type` of the issues
     */
    private function analyze(Config $config, Providers $providers): array
    {
        RuntimeCaches::clearAll();
        IssueBuffer::clear();

        $project_analyzer = new ProjectAnalyzer($config, $providers);
        // what the command line does
        $project_analyzer->getCodebase()->all_constants_global = $config->all_constants_global;
        $project_analyzer->check($config->base_dir);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = basename($issue->file_path) . ':' . $issue->type;
            }
        }

        return $issues;
    }
}
