<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Scanner;

use Closure;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use Psalm\Type;
use Psalm\Type\Union;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_intersect_key;
use function array_keys;
use function array_map;
use function count;
use function dirname;
use function file_get_contents;
use function getenv;
use function glob;
use function is_array;
use function is_object;
use function ksort;
use function mkdir;
use function putenv;
use function rmdir;
use function serialize;
use function str_contains;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * The test cases reuse the scans of the stubs (see MemoizedStubScanner): they must see what a scan gives
 */
final class MemoizedStubScannerTest extends TestCase
{
    private const NATIVE_CLASSES_OF_A_SNIPPET = '<?php
        final class Failure extends RuntimeException {}

        /** @implements IteratorAggregate<int, string> */
        final class Names implements IteratorAggregate, Countable {
            /** @var ArrayObject<int, string> */
            private ArrayObject $names;

            public function __construct() {
                $this->names = new ArrayObject();
            }

            public function getIterator(): Iterator {
                return new ArrayIterator($this->names->getArrayCopy());
            }

            public function count(): int {
                return (new SplObjectStorage())->count();
            }
        }';

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string, 3?: bool, 4?: bool, 5?: class-string}>
     * @psalm-pure
     */
    public static function providerCodebases(): iterable
    {
        yield 'noClass' => ['7.4', '<?php echo 1;'];
        yield 'preloadedStubs' => ['8.1', '<?php echo 1;', '<?php echo 1;', true];
        yield 'taintAnalysis' => [
            '8.0',
            '<?php throw new Exception("a");',
            '<?php throw new Exception("a");',
            false,
            true,
        ];
        yield 'reflectedClasses' => [
            '8.3',
            '<?php throw new LogicException((new DateTime())->format("c"));',
            '<?php echo 1;',
            true,
        ];
        yield 'extendedClasses' => [
            '8.4',
            self::NATIVE_CLASSES_OF_A_SNIPPET,
            '<?php echo count(new ArrayObject());',
            true,
        ];
        yield 'newestVersion' => ['8.6', '<?php echo count(new ArrayObject());', '<?php echo 1;', true, true];
        // BcMath\Number::round(mode: \RoundingMode::HalfAwayFromZero)
        yield 'classWhoseConstantIsTheDefaultOfAParam' => [
            '8.5',
            '<?php function f(Random\IntervalBoundary $boundary): string { return $boundary->name; }',
            '<?php function f(RoundingMode $mode): string { return $mode->name; }',
        ];
        // a param of the functions of the namespace defaults to the constant, the global one unless it is declared there
        yield 'constantThatIsTheDefaultOfAParam' => [
            '8.6',
            '<?php echo 1;',
            '<?php namespace Openssl; const OPENSSL_ENCODING_PEM = "a";',
        ];
        // the stubs declare or name all of them
        yield 'classesOfTheStubs' => [
            '8.6',
            '<?php interface Stringable { public function __toString(): string; } class SplObjectStorage {}',
            '<?php namespace Uri\Rfc3986; enum UriType { case Other; }',
        ];
        yield 'stringInterpreter' => [
            '8.1',
            '<?php echo DateTimeInterface::ATOM;',
            '<?php echo DateTimeInterface::ATOM;',
            false,
            false,
            ShoutingStringInterpreter::class,
        ];
    }

    /**
     * @param string $earlier_code the code of the case whose scans of the stubs are reused
     * @param class-string|null $earlier_plugin
     */
    #[DataProvider('providerCodebases')]
    public function testAReusedScanGivesTheSameCodebase(
        string $php_version,
        string $code,
        ?string $earlier_code = null,
        bool $preload = false,
        bool $taint_analysis = false,
        ?string $earlier_plugin = null,
    ): void {
        $scan =
            /**
             * @param class-string|null $plugin
             * @return array<string, array<string>>
             */
            fn(string $code, bool $memoize, ?string $plugin = null): array
                => $this->getScannedCodebase($php_version, $code, $preload, $taint_analysis, $memoize, $plugin);

        $scanned = $scan($code, false);
        $scan($earlier_code ?? $code, true, $earlier_plugin);
        $recorded = $scan($code, true);

        $restored_scans = MemoizedStubScanner::$restored_scans;
        $restored = $scan($code, true);
        self::assertGreaterThan($restored_scans, MemoizedStubScanner::$restored_scans);

        foreach ($scanned as $part => $expected) {
            self::assertSame($expected, $recorded[$part], $part);
            self::assertSame($expected, $restored[$part], $part);
        }
    }

    public function testAScanIsReusedFromAnotherProcess(): void
    {
        $this->shareScans(function (string $directory): void {
            $scanned = $this->getScannedStub('SPL.phpstub', '<?php echo 1;', null, true);
            $paths = self::getSharedScans($directory);
            self::assertNotSame([], $paths);

            MemoizedStubScanner::forgetScans();
            $restored_scans = MemoizedStubScanner::$restored_scans;
            self::assertSame($scanned, $this->getScannedStub('SPL.phpstub', '<?php echo 1;', null, true));
            self::assertGreaterThan($restored_scans, MemoizedStubScanner::$restored_scans);
            self::assertSame($paths, self::getSharedScans($directory));
        });
    }

    public function testAScanIsNotReusedFromAnotherProcessWithoutADirectory(): void
    {
        $this->shareScans(function (string $directory): void {
            putenv('PSALM_STUB_SCANS_DIR');
            $scanned = $this->getScannedStub('SPL.phpstub', '<?php echo 1;', null, true);
            self::assertSame([], self::getSharedScans($directory));

            MemoizedStubScanner::forgetScans();
            $restored_scans = MemoizedStubScanner::$restored_scans;
            self::assertSame($scanned, $this->getScannedStub('SPL.phpstub', '<?php echo 1;', null, true));
            self::assertSame($restored_scans, MemoizedStubScanner::$restored_scans);
        });
    }

    public function testAScanIsNotReusedFromAnotherStateOfAnotherProcess(): void
    {
        // SplFileObject::fseek(int $offset, int $whence = SEEK_SET)
        $prepare = static function (Codebase $codebase): void {
            $codebase->addGlobalConstantType('SEEK_SET', Type::getString('a'));
        };
        $expected = $this->getScannedStub('SPL.phpstub', '<?php echo 1;', $prepare, false);

        $this->shareScans(function (string $directory) use ($prepare, $expected): void {
            $this->getScannedStub('SPL.phpstub', '<?php echo 1;', null, true);
            $paths = self::getSharedScans($directory);

            MemoizedStubScanner::forgetScans();
            self::assertTrue($expected === $this->getScannedStub('SPL.phpstub', '<?php echo 1;', $prepare, true));
            self::assertGreaterThan(count($paths), count(self::getSharedScans($directory)));
        });
    }

    /**
     * A type that is marked as checked is not checked again, so its issues would be missing in the next process
     */
    public function testASharedScanHoldsNoCheckedType(): void
    {
        $this->shareScans(function (string $directory): void {
            // the scan of the stub uses the same object
            $type = Type::getEmptyArray();
            $checked = $type->checked;
            /** @psalm-suppress InaccessibleProperty as TypeChecker does */
            $type->checked = true;

            try {
                $this->getScannedStub('Reflection.phpstub', '<?php echo 1;', null, true);
            } finally {
                /** @psalm-suppress InaccessibleProperty as TypeChecker does */
                $type->checked = $checked;
            }

            $paths = self::getSharedScans($directory);
            self::assertNotSame([], $paths);

            foreach ($paths as $path) {
                $has_checked_type = str_contains((string) file_get_contents($path), 's:7:"checked";b:1;');
                self::assertFalse($has_checked_type, $path);
            }
        });
    }

    /**
     * Runs the test with an empty directory of shared scans, as the first process of a CI job
     *
     * @param Closure(string): void $test
     */
    private function shareScans(Closure $test): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-stub-scans-', true);
        mkdir($directory);
        $earlier_directory = getenv('PSALM_STUB_SCANS_DIR');
        putenv('PSALM_STUB_SCANS_DIR=' . $directory);
        MemoizedStubScanner::forgetScans();

        try {
            $test($directory);
        } finally {
            putenv('PSALM_STUB_SCANS_DIR' . ($earlier_directory === false ? '' : '=' . $earlier_directory));
            array_map(unlink(...), self::getSharedScans($directory));
            rmdir($directory);
        }
    }

    /**
     * @return list<string>
     */
    private static function getSharedScans(string $directory): array
    {
        $paths = glob($directory . DIRECTORY_SEPARATOR . '*');

        return $paths === false ? [] : $paths;
    }

    /**
     * Two states a scan of the stub gives different results from
     *
     * @return iterable<string, array{
     *     0: string,
     *     1: string,
     *     2: string,
     *     3?: (Closure(Codebase): void)|null,
     *     4?: Closure(Codebase): void,
     * }>
     * @psalm-pure
     */
    public static function providerStates(): iterable
    {
        $amqp = 'extensions' . DIRECTORY_SEPARATOR . 'amqp.phpstub';

        // Uri\Rfc3986\Uri::getUriType(): ?UriType
        yield 'classNamedRelatively' => [
            'PhpVersionedClasses.phpstub',
            '<?php enum UriType { case Other; }',
            '<?php namespace Uri\Rfc3986; enum UriType { case Other; }',
        ];
        // the stub doesn't name the interface of its __toString() methods
        yield 'classNotNamed' => [
            'extensions' . DIRECTORY_SEPARATOR . 'decimal.phpstub',
            '<?php interface Other { public function __toString(): string; }',
            '<?php interface Stringable { public function __toString(): string; }',
        ];
        // AMQPChannel::__construct(AMQPConnection $connection). The file of a polyfill may declare a class for other PHP
        // versions only
        yield 'classWithAFileAndNoStorage' => [
            $amqp,
            '<?php echo 1;',
            '<?php echo 1;',
            null,
            static function (Codebase $codebase): void {
                $codebase->scanner->setClassLikeFilePath('amqpconnection', 'AMQPConnection.php');
            },
        ];
        // ClientInterface::sendRequest(): @throws ClientExceptionInterface If an error happens…
        yield 'classNamedByAThrowsTagOnly' => [
            'libraries' . DIRECTORY_SEPARATOR . 'psr' . DIRECTORY_SEPARATOR . 'http-client.phpstub',
            '<?php echo 1;',
            '<?php echo 1;',
            null,
            static function (Codebase $codebase): void {
                $codebase->scanner->setClassLikeFilePath(
                    'psr\http\client\clientexceptioninterface',
                    'ClientExceptionInterface.php',
                );
            },
        ];
        // an interface of ReflectionMethod, which reflection registers before it
        yield 'ancestorNotNamed' => [
            'Reflection.phpstub',
            '<?php echo 1;',
            '<?php function f(Stringable $value): string { return (string) $value; }',
        ];
        // both extend ReflectionFunctionAbstract, which the stub refines
        yield 'orderOfTheDescendants' => [
            'Reflection.phpstub',
            '<?php function f(ReflectionFunction $a, ReflectionMethod $b): void {}',
            '<?php function f(ReflectionMethod $b, ReflectionFunction $a): void {}',
        ];
        // AMQPChannelException extends AMQPException, which the stub declares further
        yield 'alias' => [
            $amqp,
            '<?php echo 1;',
            '<?php echo 1;',
            null,
            static function (Codebase $codebase): void {
                $codebase->classlikes->addClassAlias('Mine', 'AMQPException');
            },
        ];
        // AMQPException extends Exception
        yield 'parentScannedWithoutItsBodies' => [
            $amqp,
            '<?php echo 1;',
            '<?php echo 1;',
            static function (Codebase $codebase): void {
                $codebase->scanner->setClassLikeFilePath('exception', 'Exception.php');
            },
            static function (Codebase $codebase): void {
                $codebase->scanner->setClassLikeFilePath('exception', 'Exception.php');
                $codebase->scanner->addThreadData([[], [], [], [], [], [], ['exception' => true], [], [], [], []]);
            },
        ];
        // SplFileObject::fseek(int $offset, int $whence = SEEK_SET)
        yield 'globalConstant' => [
            'SPL.phpstub',
            '<?php echo 1;',
            '<?php echo 1;',
            null,
            static function (Codebase $codebase): void {
                $codebase->addGlobalConstantType('SEEK_SET', Type::getString('a'));
            },
        ];
        yield 'unresolvedGlobalConstant' => [
            'SPL.phpstub',
            '<?php echo 1;',
            '<?php echo 1;',
            null,
            static function (Codebase $codebase): void {
                $codebase->addUnresolvedGlobalConstant('SEEK_SET', new ScalarValue(1));
            },
        ];
    }

    /**
     * @param (Closure(Codebase): void)|null $prepare
     * @param (Closure(Codebase): void)|null $prepare_other
     */
    #[DataProvider('providerStates')]
    public function testAScanIsNotReusedFromAnotherState(
        string $stub,
        string $code,
        string $other_code,
        ?Closure $prepare = null,
        ?Closure $prepare_other = null,
    ): void {
        $scanned = $this->getScannedStub($stub, $code, $prepare, false);
        $other_scanned = $this->getScannedStub($stub, $other_code, $prepare_other, false);
        self::assertNotSame($scanned, $other_scanned);

        foreach ([1, 2] as $_) {
            self::assertSame($other_scanned, $this->getScannedStub($stub, $other_code, $prepare_other, true));
            self::assertSame($scanned, $this->getScannedStub($stub, $code, $prepare, true));
        }
    }

    /**
     * The descriptions of the stubs hold the word "a"
     */
    public function testAClassNamedLikeAWordOfTheDescriptionsChangesNoScan(): void
    {
        $count_restored_scans = function (string $code): int {
            $this->tearDown();
            $this->setUp();
            $restored_scans = MemoizedStubScanner::$restored_scans;
            $this->addFile('somefile.php', $code);
            $this->analyzeFile('somefile.php', new Context());

            return MemoizedStubScanner::$restored_scans - $restored_scans;
        };
        $code = '<?php class A {}';
        $other_code = '<?php class A { public int $property = 1; }';

        $count_restored_scans($code);
        $restored_scans = $count_restored_scans($code);
        self::assertGreaterThan(0, $restored_scans);
        self::assertSame($restored_scans, $count_restored_scans($other_code));
        self::assertSame(
            $this->getScannedStub('SPL.phpstub', $other_code, null, false),
            $this->getScannedStub('SPL.phpstub', $other_code, null, true),
        );
    }

    public function testEveryStubCanBeRead(): void
    {
        $directory = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'stubs';
        $stubs = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $stub */
        foreach ($stubs as $stub) {
            self::assertNotSame(
                [[], []],
                MemoizedStubScanner::readStub((string) file_get_contents($stub->getPathname())),
                $stub->getPathname(),
            );
        }
    }

    /**
     * What the scan of the stub gives, and queues
     *
     * @param (Closure(Codebase): void)|null $prepare
     * @return array<string>
     */
    private function getScannedStub(string $stub, string $code, ?Closure $prepare, bool $memoize): array
    {
        $this->tearDown();
        $this->setUp();
        $this->project_analyzer->setPhpVersion('8.6', 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        $this->addFile(self::$src_dir_path . 'somefile.php', $code);
        $codebase->addFilesToAnalyze([self::$src_dir_path . 'somefile.php' => self::$src_dir_path . 'somefile.php']);
        $codebase->scanFiles();

        if ($prepare !== null) {
            $prepare($codebase);
        }

        $path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . $stub;
        $codebase->register_stub_files = true;
        $codebase->scanner->addStubFileToDeepScan($path);
        $file_storage = $codebase->file_storage_provider->create($path);
        $scanner = $memoize ? new MemoizedStubScanner($path, $stub, true) : new FileScanner($path, $stub, true);
        $scanner->scan($codebase, $file_storage);
        $queue = $codebase->scanner->takeQueue();
        // looked up by the name of a class only
        ksort($queue[2]);

        return [
            'queue' => self::describe($queue),
            'file' => self::describe($file_storage),
            'waiting to be populated' => self::describe(array_keys($codebase->classlike_storage_provider->getNew())),
            ...array_map(
                self::describe(...),
                array_intersect_key(ClassLikeStorageProvider::getAll(), $file_storage->classlikes_in_file),
            ),
        ];
    }

    /**
     * All the scan of the code and of the stubs leaves, populated
     *
     * @param class-string|null $plugin
     * @return array<string, array<string>>
     */
    private function getScannedCodebase(
        string $php_version,
        string $code,
        bool $preload,
        bool $taint_analysis,
        bool $memoize,
        ?string $plugin,
    ): array {
        $this->tearDown();
        $this->setUp();
        self::assertInstanceOf(TestConfig::class, $this->testConfig);
        $this->testConfig->memoize_stub_scans = $memoize;
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $codebase = $this->project_analyzer->getCodebase();

        if ($plugin !== null) {
            $codebase->config->eventDispatcher->registerClass($plugin);
        }
        if ($taint_analysis) {
            $this->project_analyzer->trackTaintedInputs();
            // registers the taint handlers of Psalm, as the taint tests do
            $codebase->config->initializePlugins($this->project_analyzer);
        }
        if ($preload) {
            $codebase->config->visitPreloadedStubFiles($codebase);
        }

        $this->addFile(self::$src_dir_path . 'somefile.php', $code);
        $codebase->addFilesToAnalyze([self::$src_dir_path . 'somefile.php' => self::$src_dir_path . 'somefile.php']);
        $codebase->scanFiles();
        $codebase->config->visitStubFiles($codebase);

        $scanner_data = $codebase->scanner->getThreadData();
        // looked up by the name of a class only, so in any order: the classes to scan deep, the file of each, those
        // scanned deep and the reflected ones
        foreach ([3, 5, 6, 8] as $part) {
            ksort($scanner_data[$part]);
        }

        return [
            'classes' => array_map(self::describe(...), ClassLikeStorageProvider::getAll()),
            'files' => array_map(self::describe(...), FileStorageProvider::getAll()),
            'functions' => array_map(self::describe(...), $codebase->functions->getAllStubbedFunctions()),
            'constants' => array_map(self::describe(...), $codebase->getAllStubbedConstants()),
            'deprecated constants' => array_map(self::describe(...), $codebase->getAllDeprecatedGlobalConstants()),
            'unresolved constants' => array_map(self::describe(...), $codebase->getAllUnresolvedGlobalConstants()),
            'names' => array_map(self::describe(...), $codebase->classlikes->getThreadData()),
            'scanner' => array_map(self::describe(...), $scanner_data),
            'waiting to be populated' => array_keys($codebase->classlike_storage_provider->getNew()),
        ];
    }

    /**
     * The value with, instead of its objects, their classes and properties: two storages may share an immutable
     * object or have one each
     */
    private static function describe(mixed $value): string
    {
        return serialize(self::expandObjects($value));
    }

    /**
     * @psalm-pure
     */
    private static function expandObjects(mixed $value): mixed
    {
        if (is_object($value)) {
            $properties = (array) $value;
            // a type keeps how it is printed, once that is computed
            unset($properties["\0" . Union::class . "\0id"], $properties["\0" . Union::class . "\0exact_id"]);

            return [$value::class, self::expandObjects($properties)];
        }

        return is_array($value) ? array_map(self::expandObjects(...), $value) : $value;
    }
}
