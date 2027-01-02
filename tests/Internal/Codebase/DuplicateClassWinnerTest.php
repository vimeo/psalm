<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Tests\TestCase;

use function array_keys;
use function array_map;
use function basename;
use function getcwd;
use function ksort;
use function str_contains;
use function str_replace;
use function strtolower;

use const DIRECTORY_SEPARATOR;

/**
 * A class declared in several files belongs to the file a single process keeps, however the scanner's processes
 * finish.
 */
final class DuplicateClassWinnerTest extends TestCase
{
    private const SOURCES = [
        'a' => '<?php
namespace Lib;
if (!class_exists(Lazy::class, false)) {
    final class Lazy { public function trans(string $id): string { return $id; } }
}',
        'b' => '<?php
namespace Lib;
if (!class_exists(Lazy::class, false)) {
    final class Lazy { /** @return mixed */ public function trans(string $id) { return $id; } }
}',
        'c' => '<?php
namespace Lib;
final class LAZY {}',
    ];

    private string $dir;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'duplicate_class' . DIRECTORY_SEPARATOR;
        $this->project_analyzer->getCodebase()->config->throw_exception = false;

        // the issues of the project files are the ones reported
        foreach (['a', 'b', 'c'] as $name) {
            $this->project_analyzer->getCodebase()->analyzer->addFilesToAnalyze(
                [$this->dir . $name . '.php' => $this->dir . $name . '.php'],
            );
        }

        ClassLikeStorageProvider::deleteAll();
        FileStorageProvider::deleteAll();
        IssueBuffer::clear();
    }

    /**
     * @param list<string> $arrival the processes, in the order they finished in (w1 scanned a, w2 scanned b)
     */
    #[DataProvider('providerArrival')]
    public function testPoolMergeKeepsTheDeclarationInTheSmallestPath(array $arrival): void
    {
        $processes = [
            'w1' => $this->scanAlone('a'),
            'w2' => $this->scanAlone('b'),
        ];

        foreach ($arrival as $process) {
            [$file_path, $classlike_storages] = $processes[$process];
            $codebase = $this->project_analyzer->getCodebase();
            $codebase->file_storage_provider->create($file_path);
            $codebase->classlike_storage_provider->addMore(
                $classlike_storages,
                [],
                $codebase->analysis_php_version_id,
            );
            $codebase->scanner->addThreadData([[], [], [], [], [], ['lib\lazy' => $file_path], [], [], [], [], []]);
        }

        $this->project_analyzer->getCodebase()->classlike_storage_provider->reportDuplicates();

        $winner_file = $this->dir . 'a.php';
        $loser_file = $this->dir . 'b.php';

        // the file of the dropped declaration is not analysed, as in a single process
        $file_storage_provider = $this->project_analyzer->getCodebase()->file_storage_provider;
        self::assertFalse($file_storage_provider->get($winner_file)->has_visitor_issues);
        self::assertTrue($file_storage_provider->get($loser_file)->has_visitor_issues);

        self::assertSame($processes['w1'][1]['lib\lazy'], ClassLikeStorageProvider::getAll()['lib\lazy']);
        self::assertSame(
            $winner_file,
            $this->project_analyzer->getCodebase()->scanner->getClassLikeFilePath('lib\lazy'),
        );

        $issues = IssueBuffer::getIssuesData();
        self::assertSame([$loser_file], array_keys($issues));
        self::assertCount(1, $issues[$loser_file]);
        self::assertSame('DuplicateClass', $issues[$loser_file][0]->type);
        self::assertSame(
            'Class Lib\Lazy has already been defined in ' . $winner_file,
            $issues[$loser_file][0]->message,
        );
    }

    /**
     * However the files are split between the processes, each dropped declaration is reported once, with the file of
     * the one kept in the end.
     *
     * @param list<list<string>> $processes the files of each process, in the order the processes finished in
     */
    #[DataProvider('providerProcesses')]
    public function testEveryDuplicateNamesTheDeclarationKeptInTheEnd(array $processes): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $this->mergeProcesses($processes);

        self::assertSame(
            $this->dir . 'a.php',
            $codebase->classlike_storage_provider->get('lib\lazy')->location?->file_path,
        );
        self::assertSame(
            [
                'b.php' => ['Class Lib\Lazy has already been defined in ' . $this->dir . 'a.php'],
                'c.php' => ['Class Lib\LAZY has already been defined in ' . $this->dir . 'a.php'],
            ],
            $this->getMessages(),
        );
    }

    /**
     * @return iterable<string, array{list<list<string>>}>
     * @psalm-pure
     */
    public static function providerProcesses(): iterable
    {
        yield 'one process' => [[['a', 'b', 'c']]];
        yield 'the kept one alone, last' => [[['b', 'c'], ['a']]];
        yield 'the kept one alone, first' => [[['a'], ['b', 'c']]];
        yield 'three processes, in reverse order' => [[['c'], ['b'], ['a']]];
        yield 'three processes, the kept one in the middle' => [[['c'], ['a'], ['b']]];
    }

    /**
     * Two declarations of the same process are both duplicates of the native class the main process knew.
     */
    public function testDuplicatesOfANativeClassDoNotNameEachOther(): void
    {
        $native = new ClassLikeStorage('Lib\Lazy');
        $this->mergeProcesses([['b', 'c']], ['lib\lazy' => $native]);

        self::assertSame($native, ClassLikeStorageProvider::getAll()['lib\lazy']);
        self::assertSame(
            [
                'b.php' => ['Class Lib\Lazy has already been defined'],
                'c.php' => ['Class Lib\LAZY has already been defined'],
            ],
            $this->getMessages(),
        );
    }

    /**
     * A process forgets what was scanned before it started, so it drops the declaration that is kept in the end.
     */
    public function testTheDeclarationScannedBeforeThePoolIsNotADuplicateOfAnother(): void
    {
        [$earlier_file, $earlier] = $this->scanAlone('b');
        $this->project_analyzer->getCodebase()->scanner->addFileToDeepScan($earlier_file);
        $this->mergeProcesses([['a', 'b']], $earlier);

        self::assertSame($earlier['lib\lazy'], ClassLikeStorageProvider::getAll()['lib\lazy']);
        self::assertSame(
            ['a.php' => ['Class Lib\Lazy has already been defined in ' . $this->dir . 'b.php']],
            $this->getMessages(),
        );
    }

    /**
     * Declarations in files whose issues are not reported are alternatives, like polyfills of a dependency: the
     * one in the smallest path is kept, and the classes extending it are still analysed.
     *
     * @param list<string> $arrival the processes, in the order they finished in (w1 scanned a, w2 scanned b)
     */
    #[DataProvider('providerArrival')]
    public function testPoolMergeOfDeclarationsInUnreportedFilesIsNotADuplicate(array $arrival): void
    {
        $this->dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'duplicate_class'
            . DIRECTORY_SEPARATOR;

        $processes = [
            'w1' => $this->scanAlone('a'),
            'w2' => $this->scanAlone('b'),
        ];

        foreach ($arrival as $process) {
            [$file_path, $classlike_storages] = $processes[$process];
            $codebase = $this->project_analyzer->getCodebase();
            $codebase->classlike_storage_provider->addMore(
                $classlike_storages,
                [],
                $codebase->analysis_php_version_id,
            );
            $codebase->scanner->addThreadData([[], [], [], [], [], ['lib\lazy' => $file_path], [], [], [], [], []]);
        }

        $this->project_analyzer->getCodebase()->classlike_storage_provider->reportDuplicates();

        $kept = ClassLikeStorageProvider::getAll()['lib\lazy'];

        self::assertSame($processes['w1'][1]['lib\lazy'], $kept);
        self::assertFalse($kept->has_visitor_issues);
        self::assertSame([], IssueBuffer::getIssuesData());
    }

    /**
     * The project's declaration wins over a dependency's, even in a larger path, and is not a duplicate.
     *
     * @param list<string> $arrival the processes, in the order they finished in (w1 scanned a, w2 scanned b)
     */
    #[DataProvider('providerArrival')]
    public function testPoolMergeKeepsTheProjectDeclarationOverADependencyOne(array $arrival): void
    {
        $processes = [
            'w1' => $this->scanAlone('a', (string) getcwd() . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR),
            'w2' => $this->scanAlone('b'),
        ];

        foreach ($arrival as $process) {
            [$file_path, $classlike_storages] = $processes[$process];
            $codebase = $this->project_analyzer->getCodebase();
            $codebase->classlike_storage_provider->addMore(
                $classlike_storages,
                [],
                $codebase->analysis_php_version_id,
            );
            $codebase->scanner->addThreadData([[], [], [], [], [], ['lib\lazy' => $file_path], [], [], [], [], []]);
        }

        $this->project_analyzer->getCodebase()->classlike_storage_provider->reportDuplicates();

        $kept = ClassLikeStorageProvider::getAll()['lib\lazy'];

        self::assertSame($processes['w2'][1]['lib\lazy'], $kept);
        self::assertFalse($kept->has_visitor_issues);
        self::assertSame(
            $this->dir . 'b.php',
            $this->project_analyzer->getCodebase()->scanner->getClassLikeFilePath('lib\lazy'),
        );
        self::assertSame([], IssueBuffer::getIssuesData());
    }

    /**
     * The project's declaration replaces a dependency's that the merging process scanned before the pool.
     */
    public function testPoolMergeKeepsTheProjectDeclarationOverADependencyOneScannedBeforeThePool(): void
    {
        [$worker_file, $worker_storages] = $this->scanAlone('b');
        $codebase = $this->project_analyzer->getCodebase();
        $earlier_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'a.php';

        $this->file_provider->registerFile($earlier_file, self::SOURCES['a']);
        $codebase->scanner->addFileToShallowScan($earlier_file);
        $codebase->scanner->scanFiles($codebase->classlikes);
        $earlier = ClassLikeStorageProvider::getAll();

        $codebase->classlike_storage_provider->addMore($worker_storages, $earlier, $codebase->analysis_php_version_id);
        $codebase->classlike_storage_provider->reportDuplicates();
        $codebase->scanner->addThreadData([[], [], [], [], [], ['lib\lazy' => $worker_file], [], [], [], [], []]);

        $kept = ClassLikeStorageProvider::getAll()['lib\lazy'];

        self::assertSame($worker_storages['lib\lazy'], $kept);
        self::assertFalse($kept->has_visitor_issues);
        self::assertSame($worker_file, $codebase->scanner->getClassLikeFilePath('lib\lazy'));
        self::assertSame([], IssueBuffer::getIssuesData());
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function providerArrival(): iterable
    {
        yield 'process with the smallest path finishes first' => [['w1', 'w2']];
        yield 'process with the smallest path finishes last' => [['w2', 'w1']];
    }

    /**
     * A class the merging process scanned before the pool (an autoloaded file, an earlier scan pass) keeps its
     * declaration, as in a single process, even when a worker found one in a smaller path.
     */
    public function testPoolMergeKeepsTheDeclarationScannedBeforeThePool(): void
    {
        [$worker_file, $worker_storages] = $this->scanAlone('a');
        $codebase = $this->project_analyzer->getCodebase();
        $earlier_file = $this->dir . 'b.php';

        $this->file_provider->registerFile($earlier_file, self::SOURCES['b']);
        $codebase->scanner->addFileToShallowScan($earlier_file);
        $codebase->scanner->scanFiles($codebase->classlikes);
        $earlier = ClassLikeStorageProvider::getAll();

        $codebase->classlike_storage_provider->addMore($worker_storages, $earlier, $codebase->analysis_php_version_id);
        $codebase->classlike_storage_provider->reportDuplicates();
        $codebase->scanner->addThreadData([[], [], [], [], [], ['lib\lazy' => $worker_file], [], [], [], [], []]);

        self::assertSame($earlier['lib\lazy'], ClassLikeStorageProvider::getAll()['lib\lazy']);
        self::assertSame($earlier_file, $codebase->scanner->getClassLikeFilePath('lib\lazy'));

        $issues = IssueBuffer::getIssuesData();
        self::assertSame([$worker_file], array_keys($issues));
        self::assertCount(1, $issues[$worker_file]);
        self::assertSame('DuplicateClass', $issues[$worker_file][0]->type);
        self::assertSame(
            'Class Lib\Lazy has already been defined in ' . $earlier_file,
            $issues[$worker_file][0]->message,
        );
    }

    /**
     * A worker that rescans the file of the declaration held before the pool (a shallow scan queued for a deep
     * one) does not hand the class to a later worker's declaration in a smaller path.
     */
    public function testPoolMergeKeepsTheDeclarationScannedBeforeThePoolWhenAWorkerRescansIt(): void
    {
        [$worker_file, $worker_storages] = $this->scanAlone('a');
        [$earlier_file, $rescanned_storages] = $this->scanAlone('b');
        $codebase = $this->project_analyzer->getCodebase();

        $codebase->classlike_storage_provider->addMore(
            ['lib\lazy' => clone $rescanned_storages['lib\lazy']],
            [],
            $codebase->analysis_php_version_id,
        );
        $earlier = ClassLikeStorageProvider::getAll();

        foreach ([$rescanned_storages, $worker_storages] as $storages) {
            $codebase->classlike_storage_provider->addMore($storages, $earlier, $codebase->analysis_php_version_id);
        }

        $codebase->classlike_storage_provider->reportDuplicates();

        self::assertSame(
            $earlier_file,
            ClassLikeStorageProvider::getAll()['lib\lazy']->location?->file_path,
        );

        $issues = IssueBuffer::getIssuesData();
        self::assertSame([$worker_file], array_keys($issues));
        self::assertSame('DuplicateClass', $issues[$worker_file][0]->type);
    }

    /**
     * A project declaration of a native class replaces its stub only below the PHP version the stub's `@since`
     * gives, as in a single process.
     */
    #[DataProvider('providerPolyfillVersion')]
    public function testPoolMergeReplacesAStubbedNativeClassOnlyBelowItsSince(
        int $analysis_php_version_id,
        bool $replaced,
    ): void {
        [, $worker_storages] = $this->scanAlone('a');
        [, $native_storages] = $this->scanAlone('b');
        $codebase = $this->project_analyzer->getCodebase();

        $native_storage = $native_storages['lib\lazy'];
        $native_storage->stubbed = true;
        $native_storage->user_defined = false;
        $native_storage->since_php_version_id = 8_02_00;
        $codebase->classlike_storage_provider->addMore($native_storages, [], $analysis_php_version_id);
        $earlier = ClassLikeStorageProvider::getAll();

        $codebase->classlike_storage_provider->addMore($worker_storages, $earlier, $analysis_php_version_id);
        $codebase->classlike_storage_provider->reportDuplicates();

        self::assertSame(
            $replaced ? $worker_storages['lib\lazy'] : $native_storage,
            ClassLikeStorageProvider::getAll()['lib\lazy'],
        );
        self::assertSame(
            $replaced ? [] : ['DuplicateClass'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesData()[$this->dir . 'a.php'] ?? [],
            ),
        );
    }

    /**
     * @return iterable<string, array{int, bool}>
     * @psalm-pure
     */
    public static function providerPolyfillVersion(): iterable
    {
        yield 'below the since: polyfill' => [8_01_00, true];
        yield 'at the since: duplicate' => [8_02_00, false];
        yield 'above the since: duplicate' => [8_03_00, false];
    }

    /**
     * An autoload file makes Psalm reflect the native class before the project's files are scanned.
     *
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerRedeclaredNativeClass')]
    public function testRedeclaredNativeClassOfReflection(
        string $class,
        string $dir,
        bool $in_pool,
        bool $replaced,
        array $expected_issues,
        string $php_version = '8.1',
    ): void {
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . 'native.php';
        $class_lc = strtolower($class);
        if ($dir === 'src') {
            // its issues are the ones reported
            $codebase->analyzer->addFilesToAnalyze([$file_path => $file_path]);
        }
        $namespace = str_contains($class, '\\') ? 'namespace Random; ' : '';
        $this->file_provider->registerFile(
            $file_path,
            '<?php ' . $namespace . 'class ' . basename(str_replace('\\', '/', $class)) . ' extends \Exception {}',
        );

        $worker_classes = $worker_files = [];
        if ($in_pool) {
            $codebase->scanner->addFileToShallowScan($file_path);
            $codebase->scanner->scanFiles($codebase->classlikes);
            $worker_classes = [$class_lc => ClassLikeStorageProvider::getAll()[$class_lc]];
            $worker_files = [strtolower($file_path) => $codebase->file_storage_provider->get($file_path)];
            $codebase->scanner->removeClassLike($class_lc);
            ClassLikeStorageProvider::deleteAll();
            FileStorageProvider::deleteAll();
        }

        $codebase->scanner->registerReflectedClassLikeStorage($class);
        $native = ClassLikeStorageProvider::getAll()[$class_lc];
        $native->populated = true;
        $native->dependent_classlikes = ['lib\child' => true];
        $child = $codebase->classlike_storage_provider->create('Lib\Child');
        $child->populated = true;

        if ($in_pool) {
            $codebase->file_storage_provider->addMore($worker_files, $codebase->functions);
            $codebase->classlike_storage_provider->addMore(
                $worker_classes,
                ClassLikeStorageProvider::getAll(),
                $codebase->analysis_php_version_id,
            );
            $codebase->classlike_storage_provider->reportDuplicates();
            $codebase->scanner->addThreadData([[], [], [], [], [], [$class_lc => $file_path], [], [], [], [], []]);
        } else {
            $codebase->scanner->addFileToShallowScan($file_path);
            $codebase->scanner->scanFiles($codebase->classlikes);
        }

        $kept = ClassLikeStorageProvider::getAll()[$class_lc];
        self::assertSame($replaced ? $file_path : null, $kept->location?->file_path);
        self::assertSame($expected_issues !== [], $kept->has_visitor_issues);
        self::assertSame(!$replaced, $child->populated);
        self::assertSame($replaced, $codebase->scanner->hasClassLikeFilePath($class_lc));
        self::assertSame(!$replaced, $codebase->file_storage_provider->get($file_path)->has_visitor_issues);
        self::assertSame(
            $expected_issues,
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesData()[$file_path] ?? [],
            ),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool, 3: bool, 4: list<string>, 5?: string}>
     * @psalm-pure
     */
    public static function providerRedeclaredNativeClass(): iterable
    {
        foreach (['one process' => false, 'pool' => true] as $name => $in_pool) {
            yield "$name, class of PHP 7.3" => [
                'JsonException',
                'src',
                $in_pool,
                false,
                ['DuplicateClass: Class JsonException has already been defined'],
            ];
            yield "$name, class of PHP 7.3 in a dependency" => ['JsonException', 'vendor', $in_pool, false, []];
            yield "$name, class with methods newer than it" => [
                'DOMElement',
                'src',
                $in_pool,
                false,
                ['DuplicateClass: Class DOMElement has already been defined'],
            ];
            yield "$name, class of PHP 8.2" => ['Random\RandomException', 'src', $in_pool, true, []];
            yield "$name, class of PHP 8.0 without methods" => [
                'OpenSSLCertificate',
                'src',
                $in_pool,
                true,
                [],
                '7.4',
            ];
            yield "$name, class without methods in the version that has it" => [
                'OpenSSLCertificate',
                'src',
                $in_pool,
                false,
                ['DuplicateClass: Class OpenSSLCertificate has already been defined'],
                '8.0',
            ];
            yield "$name, class older than its only methods" => [
                'DOMNameSpaceNode',
                'src',
                $in_pool,
                false,
                ['DuplicateClass: Class DOMNameSpaceNode has already been defined'],
                '8.0',
            ];
            yield "$name, class of PHP 8.2 in a dependency" => [
                'Random\RandomException',
                'vendor',
                $in_pool,
                true,
                [],
            ];
        }
    }

    /**
     * Stubs are not sorted: a later stub refines an earlier one.
     *
     * @param list<string> $registration_order
     */
    #[DataProvider('providerStubOrder')]
    public function testStubsKeepTheOrderTheyAreRegisteredIn(array $registration_order, string $first): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->register_stub_files = true;

        foreach ($registration_order as $key) {
            $this->file_provider->registerFile($this->dir . $key . '.php', '<?php namespace Lib; class Foo {}');
            $codebase->scanner->addFileToShallowScan($this->dir . $key . '.php');
        }

        $codebase->scanner->scanFiles($codebase->classlikes);

        self::assertSame($this->dir . $first . '.php', ClassLikeStorageProvider::getAll()['lib\foo']->location?->file_path);
        self::assertSame([], IssueBuffer::getIssuesData());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function providerStubOrder(): iterable
    {
        yield 'the stub with the smallest path first' => [['a', 'b'], 'a'];
        yield 'the stub with the smallest path last' => [['b', 'a'], 'b'];
    }

    /**
     * @param list<list<string>> $processes the files of each process, in the order the processes finished in
     * @param array<string, ClassLikeStorage> $earlier the storages from before the processes started
     */
    private function mergeProcesses(array $processes, array $earlier = []): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $provider = $codebase->classlike_storage_provider;
        $results = [];

        foreach ($processes as $keys) {
            foreach ($keys as $key) {
                $file_path = $this->dir . $key . '.php';
                $this->file_provider->registerFile($file_path, self::SOURCES[$key]);
                $codebase->scanner->scanAPath($file_path);
            }

            $results[] = [ClassLikeStorageProvider::getAll(), $provider->getDuplicates()];
            $provider->reportDuplicates();
            ClassLikeStorageProvider::deleteAll();
            FileStorageProvider::deleteAll();
            IssueBuffer::clear();
        }

        $provider->addMore($earlier, [], $codebase->analysis_php_version_id);

        foreach ($results as [$classlike_storages, $duplicates]) {
            $provider->addMore($classlike_storages, $earlier, $codebase->analysis_php_version_id);
            $provider->addDuplicates($duplicates);
        }

        $provider->reportDuplicates();
    }

    /**
     * @return array<string, list<string>> the messages by file name
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getMessages(): array
    {
        $messages = [];

        foreach (IssueBuffer::getIssuesData() as $file_path => $issues) {
            $messages[basename($file_path)] = array_map(
                static fn(IssueData $issue): string => $issue->message,
                $issues,
            );
        }

        ksort($messages);

        return $messages;
    }

    /**
     * Scans a file as a process that has seen nothing else would: its storages, then forgotten.
     *
     * @return array{string, array<string, ClassLikeStorage>}
     */
    private function scanAlone(string $key, ?string $dir = null): array
    {
        $codebase = $this->project_analyzer->getCodebase();
        $file_path = ($dir ?? $this->dir) . $key . '.php';

        $this->file_provider->registerFile($file_path, self::SOURCES[$key]);
        $codebase->scanner->addFileToShallowScan($file_path);
        $codebase->scanner->scanFiles($codebase->classlikes);

        $classlike_storages = ClassLikeStorageProvider::getAll();

        foreach (array_keys($classlike_storages) as $name_lc) {
            $codebase->scanner->removeClassLike($name_lc);
        }

        ClassLikeStorageProvider::deleteAll();
        FileStorageProvider::deleteAll();
        IssueBuffer::clear();

        return [$file_path, $classlike_storages];
    }
}
