<?php

declare(strict_types=1);

namespace Psalm\Tests\FileUpdates;

use FilesystemIterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_column;
use function array_keys;
use function array_map;
use function getcwd;
use function is_dir;
use function rmdir;
use function str_contains;
use function str_replace;
use function substr;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

use const DIRECTORY_SEPARATOR;

final class CachedStorageTest extends TestCase
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->file_provider = new FakeFileProvider();

        $config = new TestConfig();

        $providers = new Providers(
            $this->file_provider,
            new ParserCacheProvider($config, CacheMode::Memory),
            new FileStorageCacheProvider($config, '', CacheMode::Memory),
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
        );
        $this->project_analyzer->setPhpVersion('7.3', 'tests');
    }

    public function testValidInclude(): void
    {
        $test_name = $this->getTestName();
        if (str_contains($test_name, 'SKIPPED-')) {
            $this->markTestSkipped('Skipped due to a bug.');
        }

        $this->project_analyzer->getCodebase()->diff_methods = true;

        $codebase = $this->project_analyzer->getCodebase();

        $vendor_files = [
            (string) getcwd() . DIRECTORY_SEPARATOR . 'V1.php' => '<?php
                namespace AnotherPackage;
                interface StorageInterface {
                   /** @psalm-mutation-free */
                   public function getRecord(): OperationInterface;
                }',
            (string) getcwd() . DIRECTORY_SEPARATOR . 'V2.php' => '<?php
                namespace AnotherPackage;
                interface OperationInterface {
                   public function getResult(): ResultInterface;
                }',
            (string) getcwd() . DIRECTORY_SEPARATOR . 'V3.php' => '<?php
                namespace AnotherPackage;
                interface ResultInterface {}',
        ];

        $analyzable_files = [
            (string) getcwd() . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                use AnotherPackage\StorageInterface;
                class C {
                    /** @var ?StorageInterface */
                    private $storage;
                    public function zugzug() : void {
                        if (!$this->storage) {
                            return;
                        }
                        $result = $this->storage->getRecord()->getResult();
                    }
                }',
        ];

        foreach ($vendor_files as $file_path => $contents) {
            $this->file_provider->registerFile($file_path, $contents);
            $codebase->scanner->addFilesToShallowScan([$file_path => $file_path]);
        }

        foreach ($analyzable_files as $file_path => $contents) {
            $this->file_provider->registerFile($file_path, $contents);
            $codebase->addFilesToAnalyze([$file_path => $file_path]);
        }

        $codebase->scanFiles();

        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $codebase->reloadFiles($this->project_analyzer, array_keys($analyzable_files + $vendor_files));

        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
    }

    public function testRenamedInterfaceMethodIsReportedOnTheImplementer(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $guard = (string) getcwd() . DIRECTORY_SEPARATOR . 'Guard.php';
        $request_guard = (string) getcwd() . DIRECTORY_SEPARATOR . 'RequestGuard.php';

        $this->file_provider->registerFile($guard, '<?php
            namespace App;
            interface Guard { public function guest(): bool; }');
        $this->file_provider->registerFile($request_guard, '<?php
            namespace App;
            final class RequestGuard implements Guard { public function guest(): bool { return true; } }');

        $codebase->addFilesToAnalyze([$guard => $guard, $request_guard => $request_guard]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->registerFile($guard, '<?php
            namespace App;
            interface Guard { public function isGuest(): bool; }');

        $codebase->reloadFiles($this->project_analyzer, [$guard]);
        $codebase->addFilesToAnalyze([$request_guard => $request_guard]);

        $codebase->config->throw_exception = false;
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($request_guard) as $issue) {
            $issue_types[] = $issue->type;
        }

        self::assertSame(['UnimplementedInterfaceMethod'], $issue_types);
    }

    public function testRescannedParentGetsWhatItsChildrenWriteIntoIt(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $base = (string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php';
        $child = (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php';

        $base_code = '<?php
            namespace App;
            abstract class Base { public function foo(): int { return 1; } }';

        $this->file_provider->registerFile($base, $base_code);
        $this->file_provider->registerFile($child, '<?php
            namespace App;
            final class Child extends Base { public function foo(): int { return 2; } }');

        $codebase->addFilesToAnalyze([$base => $base, $child => $child]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        // the edit only adds a comment
        $this->file_provider->registerFile($base, '<?php // edited' . "\n" . substr($base_code, 6));
        $codebase->reloadFiles($this->project_analyzer, [$base]);

        $base_storage = $codebase->classlike_storage_provider->get('app\base');

        self::assertTrue(($base_storage->methods['foo']->flags & FunctionLikeStorage::OVERRIDDEN_DOWNSTREAM) !== 0);
        self::assertTrue(($base_storage->methods['foo']->flags & FunctionLikeStorage::OVERRIDDEN_SOMEWHERE) !== 0);
        self::assertArrayHasKey('app\child', $base_storage->dependent_classlikes);
        self::assertNotEmpty($codebase->file_storage_provider->get($base)->required_by_file_paths);
    }

    public function testIncludeCyclePreservesLocalDeclarations(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $first = (string) getcwd() . DIRECTORY_SEPARATOR . 'first.php';
        $second = (string) getcwd() . DIRECTORY_SEPARATOR . 'second.php';

        foreach ([$first => $second, $second => $first] as $file => $other) {
            $this->file_provider->registerFile(
                $file,
                '<?php require_once ' . var_export($other, true) . ';
                function shared(): void {}
                const LOCAL_VALUE = 1;',
            );
        }

        $codebase->addFilesToAnalyze([$first => $first, $second => $second]);
        $codebase->scanFiles();

        foreach ([$first, $second] as $file) {
            $storage = $codebase->file_storage_provider->get($file);
            self::assertEqualsIgnoringCase($file, $storage->declaring_function_ids['shared']);
            self::assertSame($file, $storage->declaring_constants['LOCAL_VALUE']);
        }
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $expected the file whose shared() and SHARED each file uses
     */
    #[DataProvider('providerCyclesWithHomonyms')]
    public function testFileOfACycleUsesTheSameHomonymWhateverItsName(array $files, array $expected): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $paths = [];

        foreach ($files as $name => $code) {
            $this->file_provider->registerFile($directory . $name, $code);
            $paths[$directory . $name] = $directory . $name;
        }

        $codebase->addFilesToAnalyze($paths);
        $codebase->scanFiles();

        foreach ($expected as $name => $declaring_name) {
            $storage = $codebase->file_storage_provider->get($directory . $name);
            self::assertEqualsIgnoringCase(
                $directory . $declaring_name,
                $storage->declaring_function_ids['shared'],
                $name,
            );
            self::assertSame($directory . $declaring_name, $storage->declaring_constants['SHARED'], $name);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     * @psalm-pure
     */
    public static function providerCyclesWithHomonyms(): iterable
    {
        $helpers = [
            'helpers_x.php' => '<?php function shared(): int { return 1; } const SHARED = 1;',
            'helpers_y.php' => '<?php function shared(): string { return ""; } const SHARED = "";',
        ];

        foreach (['X.php', 'Z.php'] as $x) {
            yield 'classes referencing each other, X in ' . $x => [
                $helpers + [
                    $x => '<?php require_once __DIR__ . "/helpers_x.php"; class X { public function with(Y $other): void {} }',
                    'Y.php' => '<?php require_once __DIR__ . "/helpers_y.php"; class Y { public function with(X $other): void {} }',
                ],
                [$x => 'helpers_x.php', 'Y.php' => 'helpers_y.php'],
            ];

            yield 'files including each other, X in ' . $x => [
                $helpers + [
                    $x => '<?php require_once __DIR__ . "/Y.php"; require_once __DIR__ . "/helpers_x.php";',
                    'Y.php' => '<?php require_once __DIR__ . "/' . $x . '"; require_once __DIR__ . "/helpers_y.php";',
                ],
                // as in PHP, where the file included first includes its helpers before the other one does
                [$x => 'helpers_y.php', 'Y.php' => 'helpers_x.php'],
            ];

            yield 'a fallback included after the file that includes the helpers, X in ' . $x => [
                $helpers + [
                    $x => '<?php require_once __DIR__ . "/load_x.php"; require_once __DIR__ . "/helpers_y.php"; class X {}',
                    'load_x.php' => '<?php require_once __DIR__ . "/helpers_x.php"; function load_x(X $x): void {}',
                ],
                [$x => 'helpers_x.php', 'load_x.php' => 'helpers_x.php'],
            ];

            yield 'an include further away than a class, X in ' . $x => [
                [
                    'helpers_x.php' => $helpers['helpers_x.php'],
                    'load_x.php' => '<?php require_once __DIR__ . "/helpers_x.php"; function load_x(X $x): void {}',
                    $x => '<?php require_once __DIR__ . "/load_x.php"; class X { public function with(Y $other): void {} }',
                    'Y.php' => '<?php class Y { public function with(X $other): void {} }
                        function shared(): string { return ""; } const SHARED = "";',
                ],
                [$x => 'helpers_x.php', 'load_x.php' => 'helpers_x.php', 'Y.php' => 'Y.php'],
            ];

            yield 'helpers included by another file of the cycle, X in ' . $x => [
                $helpers + [
                    $x => '<?php require_once __DIR__ . "/load_x.php"; class X { public function with(Y $other): void {} }',
                    'load_x.php' => '<?php require_once __DIR__ . "/helpers_x.php"; function load_x(X $x): void {}',
                    'Y.php' => '<?php require_once __DIR__ . "/load_y.php"; class Y { public function with(X $other): void {} }',
                    'load_y.php' => '<?php require_once __DIR__ . "/helpers_y.php"; function load_y(Y $y): void {}',
                ],
                [
                    $x => 'helpers_x.php',
                    'load_x.php' => 'helpers_x.php',
                    'Y.php' => 'helpers_y.php',
                    'load_y.php' => 'helpers_y.php',
                ],
            ];
        }
    }

    public function testReloadedIncluderDoesNotKeepTheOldFunctionsOfTheFileItIncludes(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $functions = (string) getcwd() . DIRECTORY_SEPARATOR . 'functions.php';
        $includer = (string) getcwd() . DIRECTORY_SEPARATOR . 'includer.php';

        $this->file_provider->registerFile($functions, '<?php function foo(): int { return 1; }');
        $this->file_provider->registerFile($includer, '<?php require_once ' . var_export($functions, true) . ';');

        $codebase->addFilesToAnalyze([$functions => $functions, $includer => $includer]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->registerFile($functions, '<?php function bar(): int { return 1; }');
        $codebase->reloadFiles($this->project_analyzer, [$functions, $includer], true);

        $declared = array_keys($codebase->file_storage_provider->get($includer)->declaring_function_ids);

        self::assertSame(['bar'], $declared);
    }

    #[DataProvider('providerRemovedDeclarations')]
    public function testDeclarationRemovedFromTheFileOfAReferencedClassIsUndefined(
        string $declaration,
        string $use,
        ?string $new_code,
        string $issue_type,
    ): void {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $declaring = (string) getcwd() . DIRECTORY_SEPARATOR . 'Declaring.php';
        $user = (string) getcwd() . DIRECTORY_SEPARATOR . 'user.php';

        $this->file_provider->registerFile($declaring, '<?php class Declaring {} ' . $declaration);
        $this->file_provider->registerFile(
            $user,
            '<?php function f(Declaring $_d): void {} function g(): void { ' . $use . ' }',
        );
        $codebase->addFilesToAnalyze([$declaring => $declaring, $user => $user]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        if ($new_code === null) {
            $this->file_provider->deleteFile($declaring);
            $codebase->invalidateInformationForFile($declaring);
        } else {
            $this->file_provider->registerFile($declaring, $new_code);
        }

        $codebase->reloadFiles($this->project_analyzer, [$declaring]);
        $codebase->addFilesToAnalyze([$user => $user]);
        $codebase->config->throw_exception = false;
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        self::assertContains(
            $issue_type,
            array_column(IssueBuffer::getIssuesDataForFile($user), 'type'),
        );
    }

    /**
     * @return iterable<string, array{string, string, ?string, string}>
     * @psalm-pure
     */
    public static function providerRemovedDeclarations(): iterable
    {
        foreach (['the declaration is removed' => '<?php class Declaring {}', 'the file is deleted' => null] as $case => $code) {
            yield 'constant, ' . $case => ['const REMOVED = 1;', 'echo REMOVED;', $code, 'UndefinedConstant'];
            yield 'function, ' . $case => ['function removed(): void {}', 'removed();', $code, 'UndefinedFunction'];
        }
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('providerFilesReachedThroughAnother')]
    public function testFilesReloadedTogetherSeeEachOtherThroughAnUnchangedOne(array $files): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $paths = [];

        foreach ($files as $name => $code) {
            $this->file_provider->registerFile($directory . $name, $code);
            $paths[$directory . $name] = $directory . $name;
        }

        $codebase->addFilesToAnalyze($paths);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->registerFile($directory . 'a.php', $files['a.php'] . ' // edited');
        $this->file_provider->registerFile($directory . 'z.php', $files['z.php'] . ' function added(): void {} const ADDED = 1;');
        $codebase->reloadFiles($this->project_analyzer, [$directory . 'a.php', $directory . 'z.php']);

        $storage = $codebase->file_storage_provider->get($directory . 'a.php');
        self::assertArrayHasKey('added', $storage->declaring_function_ids);
        self::assertArrayHasKey('ADDED', $storage->declaring_constants);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     * @psalm-pure
     */
    public static function providerFilesReachedThroughAnother(): iterable
    {
        yield 'includes' => [[
            'a.php' => '<?php require_once __DIR__ . "/m.php";',
            'm.php' => '<?php require_once __DIR__ . "/n.php";',
            'n.php' => '<?php require_once __DIR__ . "/z.php";',
            'z.php' => '<?php function z(): void {}',
        ]];
        yield 'classes' => [[
            'a.php' => '<?php function a(M $_m): void {}',
            'm.php' => '<?php class M { public function with(Z $_z): void {} }',
            'z.php' => '<?php class Z {}',
        ]];
    }

    /**
     * @param list<string> $reloaded
     */
    #[DataProvider('providerReloadedFilesOfACycle')]
    public function testReloadedFileOfACycleStillPrefersItsIncludes(array $reloaded): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $paths = [];
        $files = [
            'helpers.php' => '<?php function shared(): int { return 1; } const SHARED = 1;',
            'X.php' => '<?php require_once __DIR__ . "/n.php"; require_once __DIR__ . "/m.php"; class X {}',
            'm.php' => '<?php function m(Y $_y): void {}',
            'n.php' => '<?php require_once __DIR__ . "/helpers.php"; function n(X $_x): void {}',
            'Y.php' => '<?php class Y { public function with(X $x): void {} }
                function shared(): string { return ""; } const SHARED = "";',
        ];

        foreach ($files as $name => $code) {
            $this->file_provider->registerFile($directory . $name, $code);
            $paths[$directory . $name] = $directory . $name;
        }

        $codebase->addFilesToAnalyze($paths);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $reloaded_paths = [];
        foreach ($reloaded as $name) {
            $this->file_provider->registerFile($directory . $name, $files[$name] . ' // edited');
            $reloaded_paths[] = $directory . $name;
        }

        $codebase->reloadFiles($this->project_analyzer, $reloaded_paths);

        $storage = $codebase->file_storage_provider->get($directory . 'X.php');
        self::assertEqualsIgnoringCase($directory . 'helpers.php', $storage->declaring_function_ids['shared']);
        self::assertSame($directory . 'helpers.php', $storage->declaring_constants['SHARED']);
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function providerReloadedFilesOfACycle(): iterable
    {
        yield 'one file' => [['X.php']];
        yield 'two files' => [['X.php', 'n.php']];
    }

    public function testReloadedFileDoesNotGetBackWhatItLostThroughACycle(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $paths = [];

        foreach (['A' => 'B', 'B' => 'C', 'C' => 'A'] as $class => $next) {
            $path = $directory . $class . '.php';
            $paths[$path] = $path;
            $this->file_provider->registerFile($path, '<?php
                class ' . $class . ' { public function with(' . $next . ' $next): void {} }
                function of_' . $class . '(): void {}
                const OF_' . $class . ' = 1;');
        }

        $codebase->addFilesToAnalyze($paths);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $reloaded = $directory . 'A.php';
        $this->file_provider->registerFile($reloaded, '<?php class A { public function with(B $next): void {} }');
        $codebase->reloadFiles($this->project_analyzer, [$reloaded]);

        $storage = $codebase->file_storage_provider->get($reloaded);
        self::assertEqualsCanonicalizing(['of_b', 'of_c'], array_keys($storage->declaring_function_ids));
        self::assertEqualsCanonicalizing(['OF_B', 'OF_C'], array_keys($storage->declaring_constants));
    }

    public function testDeletedFileOpenInTheEditorIsNotScannedAgainAfterItIsClosed(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $base = (string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php';
        $child = (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php';

        $this->file_provider->registerFile($base, '<?php class Base {}');
        $this->file_provider->registerFile($child, '<?php class Child extends Base {}');
        $codebase->addFilesToAnalyze([$base => $base, $child => $child]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->openFile($child);
        $this->file_provider->deleteFile($child);
        $codebase->invalidateInformationForFile($child);
        $codebase->reloadFiles($this->project_analyzer, [$base, $child]);

        $this->file_provider->registerFile($base, '<?php class Base { public function bar(): void {} }');
        $codebase->reloadFiles($this->project_analyzer, [$base]);

        self::assertFalse($codebase->classlike_storage_provider->has('child'));
        self::assertTrue($codebase->classlike_storage_provider->has('base'));
    }

    public function testForcedReloadKeepsTheFilesInheritingFromAnother(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        // a server loads the reference cache only once
        $codebase->file_reference_provider->loadReferenceCache();
        $base = (string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php';
        $child = (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php';
        $user = (string) getcwd() . DIRECTORY_SEPARATOR . 'User.php';

        $this->file_provider->registerFile($base, '<?php class Base { public function foo(): void {} }');
        $this->file_provider->registerFile($child, '<?php class Child extends Base {}');
        $this->file_provider->registerFile($user, '<?php class User {}');

        $codebase->addFilesToAnalyze([$base => $base, $child => $child, $user => $user]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $codebase->reloadFiles($this->project_analyzer, [$user], true);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->registerFile($base, '<?php class Base { public function bar(): void {} }');
        $codebase->reloadFiles($this->project_analyzer, [$base]);

        self::assertSame(
            ['bar'],
            array_keys($codebase->classlike_storage_provider->get('child')->declaring_method_ids),
        );
    }

    #[DataProvider('providerAnonymousClasses')]
    public function testAnonymousClassGetsTheRenamedMemberOfTheOnlyReloadedFile(
        string $base_code,
        string $middle_code,
        string $user_code,
        string $issue_type,
    ): void {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $base = (string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php';
        $middle = (string) getcwd() . DIRECTORY_SEPARATOR . 'Middle.php';
        $user = (string) getcwd() . DIRECTORY_SEPARATOR . 'user.php';

        $this->file_provider->registerFile($base, $base_code);
        $this->file_provider->registerFile($middle, $middle_code);
        $this->file_provider->registerFile($user, $user_code);

        $codebase->addFilesToAnalyze([$base => $base, $middle => $middle, $user => $user]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->registerFile($base, str_replace('foo', 'bar', $base_code));
        $codebase->reloadFiles($this->project_analyzer, [$base]);
        $codebase->addFilesToAnalyze([$user => $user]);
        $codebase->config->throw_exception = false;
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $members = [];
        foreach ($codebase->file_storage_provider->get($user)->classlikes_in_file as $class_name) {
            $storage = $codebase->classlike_storage_provider->get($class_name);
            $members[] = array_keys([...$storage->declaring_method_ids, ...$storage->constants]);
        }

        self::assertSame([['bar']], $members);
        self::assertSame([$issue_type], array_column(IssueBuffer::getIssuesDataForFile($user), 'type'));
    }

    /**
     * @return iterable<string, array{base_code: string, middle_code: string, user_code: string, issue_type: string}>
     * @psalm-pure
     */
    public static function providerAnonymousClasses(): iterable
    {
        yield 'parentClass' => [
            'base_code' => '<?php class Base { public function foo(): void {} }',
            'middle_code' => '<?php',
            'user_code' => '<?php (new class extends Base {})->foo();',
            'issue_type' => 'UndefinedMethod',
        ];
        yield 'parentOfParentClass' => [
            'base_code' => '<?php class Base { public function foo(): void {} }',
            'middle_code' => '<?php class Middle extends Base {}',
            'user_code' => '<?php (new class extends Middle {})->foo();',
            'issue_type' => 'UndefinedMethod',
        ];
        // a class doesn't get the methods of an interface, only its constants
        yield 'interface' => [
            'base_code' => '<?php interface Base { public const foo = 1; }',
            'middle_code' => '<?php',
            'user_code' => '<?php new class implements Base { /** @var int */ public $own = self::foo; };',
            'issue_type' => 'UndefinedConstant',
        ];
        yield 'trait' => [
            'base_code' => '<?php trait Base { public function foo(): void {} }',
            'middle_code' => '<?php',
            'user_code' => '<?php (new class { use Base; })->foo();',
            'issue_type' => 'UndefinedMethod',
        ];
    }

    public function testFileOfAnonymousClassInheritsFromTheFileOfItsMixin(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $target = (string) getcwd() . DIRECTORY_SEPARATOR . 'Target.php';
        $user = (string) getcwd() . DIRECTORY_SEPARATOR . 'user.php';

        $this->file_provider->registerFile($target, '<?php class Target { public function foo(): void {} }');
        $this->file_provider->registerFile($user, '<?php new /** @mixin Target */ class {};');

        $codebase->addFilesToAnalyze([$target => $target, $user => $user]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $codebase->file_reference_provider->updateReferenceCache($codebase, [$target => $target]);

        self::assertSame([$user], $codebase->file_reference_provider->getFilesInheritingFromFile($target));
    }

    public function testStubbedClassIsReportedAfterItsInterfaceMethodIsRenamed(): void
    {
        $cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-13779-', true);

        try {
            $project_analyzer = $this->newPersistentProjectAnalyzer($cache_directory);
            $codebase = $project_analyzer->getCodebase();
            $guard = (string) getcwd() . DIRECTORY_SEPARATOR . 'Guard.php';
            $request_guard = (string) getcwd() . DIRECTORY_SEPARATOR . 'RequestGuard.php';
            $stub = (string) getcwd() . DIRECTORY_SEPARATOR . 'RequestGuard.phpstub';

            $this->registerGuardFiles($guard, $request_guard);
            $this->file_provider->registerFile($stub, '<?php
                namespace App;
                final class RequestGuard { public function guest(): bool {} }');

            $codebase->addFilesToAnalyze([$guard => $guard, $request_guard => $request_guard]);
            $codebase->scanFiles();
            $codebase->analyzer->analyzeFiles($project_analyzer, 1, false);

            // the stub moves the class's stmt_location to its path, but its cache entry stays under the file
            // that declared it
            $codebase->register_stub_files = true;
            $codebase->scanner->addStubFileToDeepScan($stub);
            $codebase->scanFiles();
            $codebase->register_stub_files = false;

            $codebase->reloadFiles($project_analyzer, [$this->renameGuardMethod($guard)]);

            $issue_types = $this->analyzeRequestGuard($project_analyzer, $request_guard);
        } finally {
            self::removeDirectory($cache_directory);
        }

        self::assertSame(['UnimplementedInterfaceMethod'], $issue_types);
    }

    public function testInterfaceRemovedFromAClassWithAPartialStubIsGoneWithAWarmCache(): void
    {
        $cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-partial-stub-', true);
        $class = (string) getcwd() . DIRECTORY_SEPARATOR . 'Money.php';
        $stub = (string) getcwd() . DIRECTORY_SEPARATOR . 'Money.phpstub';
        $this->file_provider->registerFile($stub, '<?php /** @method int amount() */ class Money {}');

        $with_interface = '<?php
            final class Money implements Countable { public function count(): int { return 1; } }';
        $without_interface = '<?php
            class Money { public function count(): int { return 1; } }';
        $headers = [];

        try {
            foreach ([$with_interface, $with_interface, $without_interface, $without_interface] as $contents) {
                $this->file_provider->registerFile($class, $contents);
                FileStorageProvider::deleteAll();
                ClassLikeStorageProvider::deleteAll();

                $codebase = $this->newPersistentProjectAnalyzer($cache_directory)->getCodebase();
                $codebase->scanner->addFileToShallowScan($class);
                $codebase->scanFiles();

                $codebase->register_stub_files = true;
                $codebase->scanner->addStubFileToDeepScan($stub);
                $codebase->scanFiles();
                $codebase->register_stub_files = false;

                $storage = $codebase->classlike_storage_provider->get('Money');
                $headers[] = [$storage->class_implements, ($storage->flags & ClassLikeStorage::FINAL) !== 0];
            }
        } finally {
            self::removeDirectory($cache_directory);
        }

        self::assertSame([
            [['countable' => 'Countable'], true],
            [['countable' => 'Countable'], true],
            [[], false],
            [[], false],
        ], $headers);
    }

    /**
     * The stub's scan needs the file of the class in full, for the parent of the class: the cache holds that file
     * without what the stub adds
     */
    public function testMethodRemovedFromTheStubOfAClassNextToItsParentIsGoneWithAWarmCache(): void
    {
        $cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-stub-next-to-parent-', true);
        $library = (string) getcwd() . DIRECTORY_SEPARATOR . 'Cache.php';
        $stub = (string) getcwd() . DIRECTORY_SEPARATOR . 'Cache.phpstub';
        $this->file_provider->registerFile($library, '<?php
            namespace Lib;
            abstract class Store {}
            class Cache extends Store { public static function declared(): string { return "a"; } }');
        $return_types = [];

        try {
            foreach (['public static function fromStub(): void {}', ''] as $method) {
                $this->file_provider->registerFile($stub, '<?php
                    namespace Lib;
                    class Cache extends Store {
                        /** @return non-empty-string */
                        public static function declared(): string {}
                        ' . $method . '
                    }');
                FileStorageProvider::deleteAll();
                ClassLikeStorageProvider::deleteAll();

                // the array cache would keep the storages of the first scan of the file
                $codebase = $this->newPersistentProjectAnalyzer($cache_directory, false)->getCodebase();
                $codebase->config->addStubFile($stub);
                $codebase->scanner->addFileToShallowScan($library);
                $codebase->scanFiles();
                $codebase->config->visitStubFiles($codebase);

                $return_types[] = array_map(
                    static fn(MethodStorage $storage): ?string => $storage->return_type?->getId(),
                    $codebase->classlike_storage_provider->get('Lib\Cache')->methods,
                );
            }
        } finally {
            self::removeDirectory($cache_directory);
        }

        self::assertSame([
            ['declared' => 'non-empty-string', 'fromstub' => 'void'],
            ['declared' => 'non-empty-string'],
        ], $return_types);
    }

    public function testInvalidatedClassIsReportedAfterItsInterfaceMethodIsRenamed(): void
    {
        $cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-13779-', true);

        try {
            $project_analyzer = $this->newPersistentProjectAnalyzer($cache_directory);
            $codebase = $project_analyzer->getCodebase();
            $guard = (string) getcwd() . DIRECTORY_SEPARATOR . 'Guard.php';
            $request_guard = (string) getcwd() . DIRECTORY_SEPARATOR . 'RequestGuard.php';

            $this->registerGuardFiles($guard, $request_guard);

            $codebase->addFilesToAnalyze([$guard => $guard, $request_guard => $request_guard]);
            $codebase->scanFiles();
            $codebase->analyzer->analyzeFiles($project_analyzer, 1, false);

            // as the language server does for the files it was asked to analyze
            $codebase->reloadFiles($project_analyzer, [$this->renameGuardMethod($guard), $request_guard], true);

            $issue_types = $this->analyzeRequestGuard($project_analyzer, $request_guard);
        } finally {
            self::removeDirectory($cache_directory);
        }

        self::assertSame(['UnimplementedInterfaceMethod'], $issue_types);
    }

    /**
     * Storages are read back from the disk, while the ones the array cache holds are populated in place
     */
    private function newPersistentProjectAnalyzer(string $cache_directory, bool $array_cache = true): ProjectAnalyzer
    {
        $config = new TestConfig();
        $config->cache_directory = $cache_directory;
        $config->array_cache = $array_cache;

        $project_analyzer = new ProjectAnalyzer($config, new Providers(
            $this->file_provider,
            new ParserCacheProvider($config, CacheMode::Memory),
            new FileStorageCacheProvider($config, ''),
            new ClassLikeStorageCacheProvider($config, ''),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        ));
        $project_analyzer->setPhpVersion('7.3', 'tests');
        $project_analyzer->getCodebase()->diff_methods = true;

        return $project_analyzer;
    }

    private function registerGuardFiles(string $guard, string $request_guard): void
    {
        $this->file_provider->registerFile($guard, '<?php
            namespace App;
            interface Guard { public function guest(): bool; }');
        $this->file_provider->registerFile($request_guard, '<?php
            namespace App;
            final class RequestGuard implements Guard { public function guest(): bool { return true; } }');
    }

    private function renameGuardMethod(string $guard): string
    {
        $this->file_provider->registerFile($guard, '<?php
            namespace App;
            interface Guard { public function isGuest(): bool; }');

        return $guard;
    }

    /** @return list<string> */
    private function analyzeRequestGuard(ProjectAnalyzer $project_analyzer, string $request_guard): array
    {
        $codebase = $project_analyzer->getCodebase();
        $codebase->addFilesToAnalyze([$request_guard => $request_guard]);
        $codebase->config->throw_exception = false;
        $codebase->analyzer->analyzeFiles($project_analyzer, 1, false, true);

        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($request_guard) as $issue) {
            $issue_types[] = $issue->type;
        }

        return $issue_types;
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        // Config::removeCacheDirectory() deadlocks here: it waits for an exclusive lock, which the live caches of
        // this process hold as shared
        /** @var iterable<SplFileInfo> $entries */
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        // on Windows, a directory stays while the live caches have a file of it open
        foreach ($entries as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        @rmdir($directory);
    }
}
