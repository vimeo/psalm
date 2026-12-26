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
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use Psalm\Type\TaintKind;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_column;
use function array_keys;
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

        self::assertTrue($base_storage->methods['foo']->overridden_downstream);
        self::assertTrue($base_storage->methods['foo']->overridden_somewhere);
        self::assertArrayHasKey('app\child', $base_storage->dependent_classlikes);
        self::assertNotEmpty($codebase->file_storage_provider->get($base)->required_by_file_paths);
    }

    public function testRescannedParentGivesItsChildrenItsPluginPropertyTaintSources(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $codebase->config->run_taint_analysis = true;
        $base = (string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php';
        $child = (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php';

        $handler = new class implements AfterClassLikeVisitInterface {
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
            {
                if (str_contains((string) $event->getStmt()->getDocComment()?->getText(), '@marked')) {
                    $event->getStorage()->addPropertyReadTaintSource('email', TaintKind::PII);
                }
            }
        };
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($handler::class);
        $codebase->config->initializePlugins($this->project_analyzer);

        $marked = '<?php
            namespace App;
            /** @marked */
            abstract class Base {}';

        $this->file_provider->registerFile($base, $marked);
        $this->file_provider->registerFile($child, '<?php
            namespace App;
            final class Child extends Base {}');

        $codebase->addFilesToAnalyze([$base => $base, $child => $child]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $sources = static fn(): array => $codebase->classlike_storage_provider->get('app\child')
            ->plugin_property_taint_sources;

        self::assertSame(['email' => TaintKind::PII], $sources());

        $this->file_provider->registerFile($base, '<?php
            namespace App;
            abstract class Base {}');
        $codebase->reloadFiles($this->project_analyzer, [$base]);

        self::assertSame([], $sources());

        $this->file_provider->registerFile($base, $marked);
        $codebase->reloadFiles($this->project_analyzer, [$base]);

        self::assertSame(['email' => TaintKind::PII], $sources());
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
                $headers[] = [$storage->class_implements, $storage->final];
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
    private function newPersistentProjectAnalyzer(string $cache_directory): ProjectAnalyzer
    {
        $config = new TestConfig();
        $config->cache_directory = $cache_directory;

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
