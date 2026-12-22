<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Overlay\ReferenceIndex;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\VersionUtils;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Filesystem\Filesystem;

use function array_column;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_values;
use function basename;
use function define;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function ksort;
use function mkdir;
use function preg_replace;
use function sort;
use function str_replace;
use function substr;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * The index `psalm --record-references` stores for `psalm --overlay`: a dependent file missing there is a lost issue
 */
final class ReferenceIndexEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private const FILES = [
        'Base.php' => 'abstract class Base {
            protected string $name;
            protected string $other;
            public function __construct(bool $flag) {
                $this->other = "";
                if ($flag) { $this->name = "a"; } else { $this->name = "b"; }
                $this->configure();
                helper();
            }
            abstract protected function configure(): void;
            /** @param list<Third> $thirds */
            public function take($thirds): void {}
        }',
        'Middle.php' => 'abstract class Middle extends Base {}',
        // the children take the type of $thirds from Base: one object, which a process may check only once
        'Child.php' => 'final class Child extends Base {
            protected function configure(): void {}
            public function take($thirds): void {}
        }',
        'AnonymousChild.php' => 'new class (true) extends Base {
            protected function configure(): void {}
            public function take($thirds): void {}
        };',
        'AnonymousGrandchild.php' => 'new class (true) extends Middle { protected function configure(): void {} };',
        'Contract.php' => 'interface Contract { public function run(): void; }',
        'AnonymousImplementation.php' => 'new class implements Contract { public function run(): void {} };',
        'Shared.php' => 'trait Shared { public function third(): int { return (new Third())->value(); } }',
        'AnonymousUser.php' => 'new class { use Shared; };',
        'NamedUser.php' => 'final class NamedUser { use Shared; public function help(): void { helper(); } }',
        'Third.php' => 'final class Third { public function value(): int { return 1; } }',
        'functions.php' => 'function helper(): Third { return new Third(); }',
    ];

    private string $project;

    #[Override]
    public function setUp(): void
    {
        $this->project = TemporaryDirectory::create('PsalmReferenceIndexTest_');
        file_put_contents($this->project . '/psalm.xml', '<?xml version="1.0"?>
            <psalm errorLevel="1" findUnusedCode="false" cacheDirectory="' . $this->project . '/cache">
                <projectFiles><directory name="src" /></projectFiles>
            </psalm>');
    }

    #[Override]
    public function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    /** In its own process: the version of Psalm is a part of the cache key, and other tests define another one */
    #[RunInSeparateProcess]
    public function testTheIndexDoesNotDependOnThreadsOrFileOrder(): void
    {
        define('PSALM_VERSION', VersionUtils::getPsalmVersion());
        $index = $this->recordIndex();

        $this->assertSame([
            'Base.php' => ['AnonymousChild.php', 'AnonymousGrandchild.php', 'Child.php', 'Middle.php'],
            'Contract.php' => ['AnonymousImplementation.php'],
            'Middle.php' => ['AnonymousGrandchild.php'],
            'Shared.php' => ['AnonymousUser.php', 'NamedUser.php'],
        ], array_filter(array_map(static fn(array $dependents): array => $dependents['i'], $index['files'])));
        $this->assertSame($index, $this->recordIndex(threads: 3), 'with 3 threads');
        $this->assertSame($index, $this->recordIndex(reversed: true), 'with the files in reverse order');
    }

    public function testABodyChangeAnalysesTheFilesOfAnonymousChildren(): void
    {
        $this->record();
        // the constructor writes the same properties as before, so what other files see of Base stays the same
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1',
                '--memory-limit=4G'],
            $this->project,
            self::agentEnvVarsToUnset(),
            json_encode(['overlays' => [[
                'path' => 'src/10_Base.php',
                'contents' => '<?php namespace App; '
                    . str_replace('$this->name = "b"', '$this->other = "b"', self::FILES['Base.php']),
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        /** @var array{analyzed_files: list<string>, new_issues: list<array{type: string, file_name: string}>} $answer */
        $answer = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        // not the files that use nothing of Base
        $this->assertSame([
            'src/10_Base.php',
            'src/11_Middle.php',
            'src/12_Child.php',
            'src/13_AnonymousChild.php',
            'src/14_AnonymousGrandchild.php',
        ], $answer['analyzed_files']);
        $this->assertSame([
            'src/10_Base.php' => 'PropertyNotSetInConstructor',
            'src/12_Child.php' => 'PropertyNotSetInConstructor',
            'src/13_AnonymousChild.php' => 'PropertyNotSetInConstructor',
            'src/14_AnonymousGrandchild.php' => 'PropertyNotSetInConstructor',
        ], array_column($answer['new_issues'], 'type', 'file_name'));
    }

    private function record(int $threads = 1, bool $reversed = false): void
    {
        (new Filesystem())->remove([$this->project . '/src', $this->project . '/cache']);
        mkdir($this->project . '/src');
        // Psalm sorts the files by path
        $number = $reversed ? 99 : 10;
        foreach (self::FILES as $name => $contents) {
            $file = 'src/' . $number . '_' . $name;
            file_put_contents($this->project . '/' . $file, '<?php namespace App; ' . $contents);
            $number += $reversed ? -1 : 1;
        }
        // the last file is the one with the function
        file_put_contents(
            $this->project . '/composer.json',
            json_encode(['autoload' => ['classmap' => ['src/'], 'files' => [$file]]], JSON_THROW_ON_ERROR),
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--record-references', '--no-progress', '--threads=' . $threads,
                '--memory-limit=4G'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $process->run();
        $this->assertContains($process->getExitCode(), [0, 2], $process->getErrorOutput());
    }

    /**
     * What the index holds about the files of the project, by their names without the number
     *
     * @return array{files: array<string, array{i: list<string>, a: list<string>}>, members: array<string, list<string>>}
     */
    private function recordIndex(int $threads = 1, bool $reversed = false): array
    {
        $this->record($threads, $reversed);
        $index = ReferenceIndex::load(new FileReferenceCacheProvider(
            Config::loadFromXMLFile($this->project . '/psalm.xml', $this->project),
            '',
            CacheMode::ReadOnly,
        ));
        $this->assertNotNull($index);

        $names = [];
        foreach ($index->project_files as $path) {
            $names[$path] = substr(basename($path), 3);
        }
        /**
         * @param list<string> $paths
         * @return list<string>
         * @psalm-pure
         */
        $to_names = static function (array $paths) use ($names): array {
            $paths = array_values(array_intersect_key($names, array_fill_keys($paths, true)));
            sort($paths);

            return $paths;
        };

        $files = [];
        foreach (array_intersect_key($index->files, $names) as $path => $dependents) {
            $files[$names[$path]] = array_map($to_names, $dependents);
        }
        ksort($files);

        $members = [];
        foreach ($index->members as $node => $paths) {
            // the name of an anonymous class holds the path of its file
            $members[(string) preg_replace('/(?<=_src_)\d\d_/', '', $node)] = $to_names($paths);
        }
        ksort($members);

        return ['files' => $files, 'members' => $members];
    }
}
