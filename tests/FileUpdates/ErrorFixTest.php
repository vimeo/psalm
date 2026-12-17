<?php

declare(strict_types=1);

namespace Psalm\Tests\FileUpdates;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;

use function array_keys;
use function count;
use function getcwd;
use function mkdir;
use function realpath;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

final class ErrorFixTest extends TestCase
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->file_provider = new FakeFileProvider();

        $config = new TestConfig();
        $config->throw_exception = false;

        $providers = new Providers(
            $this->file_provider,
            new ParserCacheProvider($config, '', CacheMode::Memory),
            null,
            null,
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
        );
        $this->project_analyzer->setPhpVersion('7.4', 'tests');
    }

    /**
     * @param array<int, array<string, string>> $files
     * @param array<int, int> $error_counts
     * @param array<string, string> $ignored_issues
     */
    #[DataProvider('providerTestErrorFix')]
    public function testErrorFix(
        array $files,
        array $error_counts,
        array $ignored_issues = [],
    ): void {
        $this->project_analyzer->getCodebase()->diff_methods = true;

        $codebase = $this->project_analyzer->getCodebase();

        $config = $codebase->config;

        foreach ($ignored_issues as $error_type => $error_level) {
            $config->setCustomErrorLevel($error_type, $error_level);
        }

        $analyzed_files = [];

        for ($i = 0; $i < count($files); ++$i) {
            $batch = $files[$i];

            foreach ($batch as $file_path => $contents) {
                $this->file_provider->registerFile($file_path, $contents);

                if (!isset($analyzed_files[$file_path])) {
                    $codebase->addFilesToAnalyze([$file_path => $file_path]);
                    $analyzed_files[$file_path] = true;
                }
            }

            if ($i === 0) {
                $codebase->scanFiles();
            } else {
                $codebase->reloadFiles($this->project_analyzer, array_keys($batch));
            }

            $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

            $expected_count = 0;

            $data = IssueBuffer::clear();

            foreach ($data as $file_issues) {
                $expected_count += count($file_issues);
            }

            $this->assertSame($error_counts[$i], $expected_count);
        }
    }

    /**
     * The caller is in a restricted directory, and is not analysed again when only the body of its callee changes:
     * the issue at its call comes and goes with the static write of the callee, and moves with the caller.
     */
    public function testCapabilityRestrictionFollowsTheBodyOfACallee(): void
    {
        $this->inRestrictedProject($this->checkCapabilityRestrictionFollowsTheBodyOfACallee(...));
    }

    /**
     * A method that is not analysed again keeps its record, and the closures in it theirs, with its calls where they
     * moved: the issues stay those of a full run
     */
    public function testCapabilityRestrictionKeepsTheRecordsOfSkippedMethods(): void
    {
        $this->inRestrictedProject(function (string $src): void {
            $codebase = $this->project_analyzer->getCodebase();
            $caller_path = $src . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'A.php';
            $callee_path = $src . DIRECTORY_SEPARATOR . 'Support' . DIRECTORY_SEPARATOR . 'B.php';

            $caller = '<?php
                namespace App;

                final class A {
                    public function other(): int {
                        return 1;
                    }

                    /** @param list<int> $ids */
                    public function restricted(array $ids): void {
                        array_map(function (int $id): int {
                            \Support\B::set($id);
                            return $id;
                        }, $ids);
                    }

                    public function created(): void {
                        $f = \Support\B::make();
                        $f();
                    }

                    public function dispatched(\Support\Base $base): void {
                        (new \Support\Base())->run();
                        $base->run();
                    }

                    public function suppressedFirst(): void {
                        /** @psalm-suppress RestrictedCapability */
                        \Support\B::set(1);
                        \Support\B::set(2);
                    }
                }';
            $callee = '<?php
                namespace Support;

                final class B {
                    private static int $n = 0;

                    public static function other(): int {
                        return 1;
                    }

                    public static function set(int $n): void {
                        self::$n = $n;
                    }

                    public static function make(): \Closure {
                        return static function (): void {
                            self::$n++;
                        };
                    }
                }

                class Base {
                    public function run(): void {}
                }

                final class Child extends Base {
                    private static int $runs = 0;

                    public function run(): void {
                        self::$runs++;
                    }
                }';
            $a = 'src' . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'A.php';
            $b = 'src' . DIRECTORY_SEPARATOR . 'Support' . DIRECTORY_SEPARATOR . 'B.php';
            $issues = static fn(int $shift): array => [
                $a . ':' . (12 + $shift) . ':29 [\Support\B::set($id)] RestrictedCapability: {closure} in'
                    . ' App\A::restricted() needs write-globals through Support\B::set(), which writes Support\B::$n'
                    . ' (' . $b . ':12), but psalm.xml restricts this file to !write-globals',
                $a . ':' . (18 + $shift) . ':30 [\Support\B::make()] RestrictedCapability: App\A::created()'
                    . ' needs write-globals through Support\B::make() → {closure} in Support\B::make(), which writes'
                    . ' Support\B::$n (' . $b . ':17), but psalm.xml restricts this file to !write-globals',
                $a . ':' . (24 + $shift) . ':25 [$base->run()] RestrictedCapability: App\A::dispatched()'
                    . ' needs write-globals through Support\Base::run() as Support\Child::run(), which writes'
                    . ' Support\Child::$runs (' . $b . ':30), but psalm.xml restricts this file to'
                    . ' !write-globals',
                $a . ':' . (30 + $shift) . ':25 [\Support\B::set(2)] RestrictedCapability:'
                    . ' App\A::suppressedFirst() needs write-globals through Support\B::set(), which writes'
                    . ' Support\B::$n (' . $b . ':12), but psalm.xml restricts this file to !write-globals',
            ];

            $this->file_provider->registerFile($caller_path, $caller);
            $this->file_provider->registerFile($callee_path, $callee);
            $codebase->addFilesToAnalyze([$caller_path => $caller_path, $callee_path => $callee_path]);
            $codebase->scanFiles();
            $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
            $this->assertSame($issues(0), self::takeIssues());

            // only other() changes in each file: the other methods, and the closures in them, are not analysed again
            $this->file_provider->registerFile($callee_path, str_replace('return 1;', 'return 2;', $callee));
            $this->file_provider->registerFile($caller_path, str_replace('return 1;', "\n\nreturn 2;", $caller));
            $codebase->reloadFiles($this->project_analyzer, [$callee_path, $caller_path]);
            $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
            $this->assertSame($issues(2), self::takeIssues());
        });
    }

    /**
     * @param Closure(string):void $check given the src directory of a project whose src/App is restricted
     */
    private function inRestrictedProject(Closure $check): void
    {
        $base_dir = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR
            . uniqid('psalm-capability-restrictions-', true);
        mkdir($base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'App', 0o777, true);

        try {
            $config = Config::loadFromXML(
                $base_dir,
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <capabilityRestrictions>
                        <restriction capabilities="!write-globals">
                            <directory name="src/App" />
                        </restriction>
                    </capabilityRestrictions>
                    <issueHandlers>
                        <MissingOverrideAttribute errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            );
            $config->setIncludeCollector(new IncludeCollector());

            $this->project_analyzer = new ProjectAnalyzer(
                $config,
                new Providers(
                    $this->file_provider,
                    new ParserCacheProvider($config, '', CacheMode::Memory),
                    null,
                    null,
                    new FileReferenceCacheProvider($config, '', CacheMode::Memory),
                    new ProjectCacheProvider(),
                ),
            );
            $this->project_analyzer->setPhpVersion('7.4', 'tests');
            $this->project_analyzer->getCodebase()->diff_methods = true;

            $check($base_dir . DIRECTORY_SEPARATOR . 'src');
        } finally {
            Config::removeCacheDirectory($base_dir);
        }
    }

    private function checkCapabilityRestrictionFollowsTheBodyOfACallee(string $src): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $caller_path = $src . DIRECTORY_SEPARATOR . 'App' . DIRECTORY_SEPARATOR . 'A.php';
        $callee_path = $src . DIRECTORY_SEPARATOR . 'Support' . DIRECTORY_SEPARATOR . 'B.php';

        $caller = '<?php
            namespace App;

            final class A {
                public function other(): int {
                    return 1;
                }

                public function run(\Support\B $b): void {
                    $b->set(1);
                }
            }';
        $clean = '<?php
            namespace Support;

            class B {
                private static int $n = 0;

                public function set(int $n): void {
                    echo $n + self::$n;
                }
            }';
        $writing = str_replace('echo $n + self::$n;', 'self::$n = $n;', $clean);

        $src = 'src' . DIRECTORY_SEPARATOR;
        $issue = static fn(int $line): string => $src . 'App' . DIRECTORY_SEPARATOR . 'A.php:' . $line
            . ':21 [$b->set(1)] RestrictedCapability: App\A::run() needs write-globals through Support\B::set(),'
            . ' which writes Support\B::$n (' . $src . 'Support' . DIRECTORY_SEPARATOR . 'B.php:8), but psalm.xml'
            . ' restricts this file to !write-globals';

        $caller_node = CodeUseGraph::functionLikeNode('app\a::run');

        $this->file_provider->registerFile($caller_path, $caller);
        $this->file_provider->registerFile($callee_path, $clean);
        $codebase->addFilesToAnalyze([$caller_path => $caller_path, $callee_path => $callee_path]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([], self::takeIssues());

        // only the body of the callee changes: it writes a static property now
        $codebase->code_use_graph->markMutationInfoStale($caller_node);
        $this->file_provider->registerFile($callee_path, $writing);
        $codebase->reloadFiles($this->project_analyzer, [$callee_path]);
        // as a language server or a diff run does for the project files it doesn't analyse again
        $codebase->analyzer->addFilesToShowResults([$caller_path => $caller_path]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([$issue(10)], self::takeIssues());
        // the caller was not analysed again
        $this->assertFalse($codebase->code_use_graph->getMutationInfo()[$caller_node]['fresh']);

        // nothing changed: the issue is not replayed from the issue cache on top
        $codebase->reloadFiles($this->project_analyzer, []);
        $codebase->analyzer->addFilesToShowResults([$caller_path => $caller_path]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([$issue(10)], self::takeIssues());

        // an edit above the caller moves it down, and the call with it: the caller is still not analysed again
        $this->file_provider->registerFile($caller_path, str_replace('return 1;', "\n\n\nreturn 2;", $caller));
        $codebase->reloadFiles($this->project_analyzer, [$caller_path]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([$issue(13)], self::takeIssues());
        $this->assertFalse($codebase->code_use_graph->getMutationInfo()[$caller_node]['fresh']);

        // the callee stops writing it
        $this->file_provider->registerFile($callee_path, $clean);
        $codebase->reloadFiles($this->project_analyzer, [$callee_path]);
        $codebase->analyzer->addFilesToShowResults([$caller_path => $caller_path]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([], self::takeIssues());
    }

    /**
     * The issues of the run, which it clears for the next one
     *
     * @return list<string>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function takeIssues(): array
    {
        $issues = [];

        foreach (IssueBuffer::clear() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = $issue->file_name . ':' . $issue->line_from . ':' . $issue->column_from
                    . ' [' . $issue->selected_text . '] ' . $issue->type . ': ' . $issue->message;
            }
        }

        return $issues;
    }

    public function testUpdatingAFileKeepsTheGlobalConstantAStubDeclaresToo(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $polyfill = '<?php
            if (!defined("APP_MODE")) {
                define("APP_MODE", "dev");
            }';

        $this->addStubFile($src . 'constants.phpstub', '<?php const APP_MODE = "prod";');
        $this->file_provider->registerFile($src . 'A.php', $polyfill);
        $this->file_provider->registerFile($src . 'B.php', '<?php echo APP_MODE;');

        $codebase->addFilesToAnalyze([$src . 'A.php' => $src . 'A.php', $src . 'B.php' => $src . 'B.php']);
        $codebase->scanFiles();
        $codebase->config->visitStubFiles($codebase);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame([], IssueBuffer::clear());

        $this->file_provider->registerFile($src . 'A.php', $polyfill . ' // changed');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'A.php']);
        $codebase->addFilesToAnalyze([$src . 'B.php' => $src . 'B.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame([], IssueBuffer::clear());
    }

    public function testAMethodWhoseAnalysisIsKeptKeepsItsParameterUses(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $codebase->reportUnusedCode();

        $file = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php';
        $contents = '<?php
            /** @api */
            class A {
                public function show(int $count): void {
                    echo $count;
                }

                public function other(): void {
                    echo "a";
                }
            }

            $a = new A();
            $a->show(1);
            $a->other();';

        $this->file_provider->registerFile($file, $contents);
        $codebase->addFilesToAnalyze([$file => $file]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $this->assertSame([], IssueBuffer::clear());

        // only other() is analysed again
        $this->file_provider->registerFile($file, str_replace('echo "a";', 'echo "b";', $contents));
        $codebase->reloadFiles($this->project_analyzer, [$file]);
        $codebase->addFilesToAnalyze([$file => $file]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $this->assertSame([], IssueBuffer::clear());
    }

    public function testAMethodOfARequiredFileWhoseAnalysisIsKeptKeepsItsParameterUses(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $codebase->reportUnusedCode();

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $this->file_provider->registerFile($src . 'A.php', '<?php
            /** @api */
            class A {
                public function show(int $count): void {
                    echo $count;
                }
            }');
        $main = '<?php
            require __DIR__ . "/A.php";

            (new A())->show(1);';
        $this->file_provider->registerFile($src . 'main.php', $main);

        $codebase->addFilesToAnalyze([$src . 'main.php' => $src . 'main.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $this->assertSame([], IssueBuffer::clear());

        $this->file_provider->registerFile($src . 'main.php', $main . ' // changed');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'main.php']);
        $codebase->addFilesToAnalyze([$src . 'main.php' => $src . 'main.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $this->assertSame([], IssueBuffer::clear());
    }

    /**
     * @return array<string,array{files: array<int, array<string,string>>,error_counts:array<int,int>,ignored_issues?:array<string,string>}>
     */
    public static function providerTestErrorFix(): array
    {
        return [
            'fixMissingColonSyntaxError' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : void {
                                    $a = 5;
                                    echo $a;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : void {
                                    $a = 5
                                    echo $a;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : void {
                                    $a = 5;
                                    echo $a;
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'declareConstantMatchingWildcard' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            const MODE_READ = 1;

                            final class A {
                                /** @param MODE_* $mode */
                                public static function open(int $mode): void {}
                            }

                            A::open(2);',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            const MODE_READ = 1;
                            const MODE_WRITE = 2;

                            final class A {
                                /** @param MODE_* $mode */
                                public static function open(int $mode): void {}
                            }

                            A::open(2);',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            const MODE_READ = 1;

                            final class A {
                                /** @param MODE_* $mode */
                                public static function open(int $mode): void {}
                            }

                            A::open(2);',
                    ],
                ],
                'error_counts' => [1, 0, 1],
            ],
            'addReturnTypesToSingleMethod' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() {
                                    return 5;
                                }

                                public function bar() {
                                    return $this->foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : int {
                                    return 5;
                                }

                                public function bar() {
                                    return $this->foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : int {
                                    return 5;
                                }

                                public function bar() : int {
                                    return $this->foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 1, 0],
                'ignored_issues' => [
                    'MissingReturnType' => Config::REPORT_INFO,
                ],
            ],
            'traitMethodRenameFirstCorrect' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bar() : string {
                                    return "hello";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bat() : string {
                                    return "hello";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bar() : string {
                                    return "hello";
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2, 0],
            ],
            'traitMethodRenameFirstError' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bat() : string {
                                    return "hello";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bar() : string {
                                    return "hello";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bar() : string {
                                    return "hello";
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 0, 0],
            ],
            'addSuppressions' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                public function foo(array $a) : void {
                                    foreach ($a as $b) {
                                        $b->bar();
                                    }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                public function foo(array $a) : void {
                                    /**
                                     * @psalm-suppress MixedAssignment
                                     */
                                    foreach ($a as $b) {
                                        $b->bar();
                                    }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                public function foo(array $a) : void {
                                    /**
                                     * @psalm-suppress MixedAssignment
                                     */
                                    foreach ($a as $b) {
                                        /**
                                         * @psalm-suppress MixedMethodCall
                                         */
                                        $b->bar();
                                    }
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 1, 0],
            ],
            'fixDefault' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                /** @var string */
                                public $foo = 5;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                /** @var string */
                                public $foo = "hello";
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
            ],
            'changeContent' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            function add(int $a, int $b): int {
                                return $a + $b;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            function hasMethod(object $input, string $method): bool {
                                return (new ReflectionClass($input))
                                    ->hasMethod($method);
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'C.php' => '<?php
                            function add(int $a, int $b): int {
                                return $a + $b;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'D.php' => '<?php
                            function hasMethod(object $input, string $method): bool {
                                return (new ReflectionClass($input))
                                    ->hasMethod($method);
                            }',
                    ],
                ],
                'error_counts' => [0, 0, 0, 0],
            ],
            'missingConstructorForTwoVars' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class A {
                                protected int $x;
                                protected int $y;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class A {
                                protected int $x = 0;
                                protected int $y;
                            }',
                    ],
                ],
                'error_counts' => [2, 1],
            ],
            'uninitializedPropertyReadInAnUnchangedConstructorThatAssignsTheOthersFirst' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                private string $a;
                                private string $b;

                                public function __construct(string $a) {
                                    $this->a = $a;
                                    echo $this->b;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                private string $a;
                                private string $b;

                                public function __construct(string $a) {
                                    $this->a = $a;
                                    echo $this->b;
                                }

                                public function getA(): string {
                                    return $this->a;
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 2],
            ],
            'closureAnUnchangedConstructorReachesNoLongerReturns' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                private int $a;

                                public function __construct(?int $a) {
                                    $this->init($a);
                                }

                                private function init(?int $a): void {
                                    $fail = function () { B::fail(); };

                                    if ($a === null) {
                                        $fail();
                                    } else {
                                        $this->a = $a;
                                    }
                                }

                                public function getA(): int {
                                    return $this->a;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                /** @return void */
                                public static function fail() {
                                    echo "no";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                private int $a;

                                public function __construct(?int $a) {
                                    $this->init($a);
                                }

                                private function init(?int $a): void {
                                    $fail = function () { B::fail(); };

                                    if ($a === null) {
                                        $fail();
                                    } else {
                                        $this->a = $a;
                                    }
                                }

                                public function getA(): int {
                                    return $this->a;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                /** @return never */
                                public static function fail() {
                                    throw new Exception("no");
                                }
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
                'ignored_issues' => ['MissingClosureReturnType' => Config::REPORT_SUPPRESS],
            ],
            'missingConstructorForInheritedProperties' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            abstract class A {
                                public int $x;
                                public int $y;
                            }

                            class B extends A {
                                public function __construct() {}
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            abstract class A {
                                public int $x = 0;
                                public int $y;
                            }

                            class B extends A {
                                public function __construct() {}
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            abstract class A {
                                public int $x = 0;
                                public int $y = 0;
                            }

                            class B extends A {
                                public function __construct() {}
                            }',
                    ],
                ],
                'error_counts' => [2, 1, 0],
            ],
            'fixClassDocblockTemplate' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @template K */
                            final class A {
                                /** @param T $x */
                                public function foo($x): void {}
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @template T */
                            final class A {
                                /** @param T $x */
                                public function foo($x): void {}
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
            ],
            'fixNamespacedClassDocblockTemplate' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            /** @template K */
                            final class A {
                                /** @param T $x */
                                public function foo($x): void {}
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            /** @template T */
                            final class A {
                                /** @param T $x */
                                public function foo($x): void {}
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
            ],
            'removeNamespacedFunctionBeforeClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            function bar(): int {
                                $a = 1;
                                $b = 2;
                                $c = 3;
                                echo $a . $b . $c;
                                return "a";
                            }

                            final class A {
                                public function foo(): void {
                                    $a = 1;
                                    $b = 2;
                                    $c = 3;
                                    $d = 4;
                                    $e = 5;
                                    echo $a . $b . $c . $d . $e;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            final class A {
                                public function foo(): void {
                                    $a = 1;
                                    $b = 2;
                                    $c = 3;
                                    $d = 4;
                                    $e = 5;
                                    echo $a . $b . $c . $d . $e;
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 0],
            ],
            'changeParentOfClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            final class A extends B {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            final class A extends C {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
            'changeParentOfClassWithDocblock' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            /** @psalm-suppress MissingConstructor */
                            final class A extends B {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            /** @psalm-suppress MissingConstructor */
                            final class A extends C {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
            'changeParentOfNamespacedClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            final class A extends B {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            final class A extends C {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
            'changeParentOfNamespacedClassWithDocblock' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            /** @psalm-suppress MissingConstructor */
                            final class A extends B {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            /** @psalm-suppress MissingConstructor */
                            final class A extends C {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
        ];
    }
}
