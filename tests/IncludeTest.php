<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use Psalm\CodeLocation;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Issue\InvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeFileAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeFileAnalysisEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Storage\ClassLikeStorage;
use ReflectionProperty;

use function addslashes;
use function array_combine;
use function array_keys;
use function array_map;
use function basename;
use function define;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function implode;
use function in_array;
use function ksort;
use function mkdir;
use function preg_quote;
use function realpath;
use function rmdir;
use function set_include_path;
use function set_time_limit;
use function sort;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtoupper;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const DIRECTORY_SEPARATOR;

final class IncludeTest extends TestCase
{
    /**
     * @param array<int, string> $files_to_check
     * @param array<string, string> $files
     * @param list<string> $ignored_issues
     */
    #[DataProvider('providerTestValidIncludes')]
    public function testValidInclude(
        array $files,
        array $files_to_check,
        bool $hoist_constants = false,
        array $ignored_issues = [],
        string $php_version = '7.4',
    ): void {
        $this->project_analyzer->setPhpVersion($php_version, 'tests');

        $codebase = $this->project_analyzer->getCodebase();

        foreach ($files as $file_path => $contents) {
            $this->addFile($file_path, $contents);
            $codebase->scanner->addFilesToShallowScan([$file_path => $file_path]);
        }

        foreach ($files_to_check as $file_path) {
            $codebase->addFilesToAnalyze([$file_path => $file_path]);
        }

        $config = $codebase->config;
        $config->skip_checks_on_unresolvable_includes = true;

        foreach ($ignored_issues as $error_level) {
            $config->setCustomErrorLevel($error_level, Config::REPORT_SUPPRESS);
        }

        $codebase->scanFiles();

        $config->hoist_constants = $hoist_constants;

        foreach ($files_to_check as $file_path) {
            $file_analyzer = new FileAnalyzer($this->project_analyzer, $file_path, $config->shortenFileName($file_path));
            $file_analyzer->analyze();
        }
    }

    /**
     * @param array<int, string> $files_to_check
     * @param array<string, string> $files
     * @param list<string> $directories
     */
    #[DataProvider('providerTestInvalidIncludes')]
    public function testInvalidInclude(
        array $files,
        array $files_to_check,
        string $error_message,
        array $directories = [],
    ): void {
        if (str_contains($this->getTestName(), 'SKIPPED-')) {
            $this->markTestSkipped();
        }

        $codebase = $this->project_analyzer->getCodebase();

        foreach ($files as $file_path => $contents) {
            $this->addFile($file_path, $contents);
            $codebase->scanner->addFilesToShallowScan([$file_path => $file_path]);
        }

        foreach ($files_to_check as $file_path) {
            $codebase->addFilesToAnalyze([$file_path => $file_path]);
        }

        foreach ($directories as $directory) {
            $this->file_provider->fake_directories[$directory] = true;
        }

        $config = $codebase->config;
        $config->skip_checks_on_unresolvable_includes = false;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/\b' . preg_quote($error_message, '/') . '\b/');

        $codebase->scanFiles();

        foreach ($files_to_check as $file_path) {
            $file_analyzer = new FileAnalyzer($this->project_analyzer, $file_path, $config->shortenFileName($file_path));
            $file_analyzer->analyze();
        }
    }

    /**
     * @param list<string> $analyzed_files the file, then those it includes, as often as they are analyzed
     */
    #[DataProvider('providerFilesIncludingEachOther')]
    public function testFilesIncludingEachOtherAreAnalyzedOnce(string $code, string $values, array $analyzed_files): void
    {
        $hook = new class implements BeforeFileAnalysisInterface {
            /** @var list<string> */
            public static array $analyzed_files = [];

            #[Override]
            public static function beforeAnalyzeFile(BeforeFileAnalysisEvent $event): void
            {
                self::$analyzed_files[] = basename($event->getStatementsSource()->getFilePath());
            }
        };
        $hook::$analyzed_files = [];

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($hook::class);

        $dir = (string) getcwd() . DIRECTORY_SEPARATOR;

        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->addFile($dir . $name . '.php', str_replace('{name}', $name, $code));
        }

        $this->addFile($dir . 'values.php', $values);

        $this->assertSame([], $this->analyzeFilesInOrder(['a.php']));
        $this->assertSame($analyzed_files, $hook::$analyzed_files);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerFilesIncludingEachOther(): iterable
    {
        $includes = '
            require_once "a.php";
            require_once "b.php";
            require_once "c.php";
            require_once "d.php";
        ';
        $function = ' function {name}(): void {} ';
        $files = ['a.php', 'b.php', 'c.php', 'd.php'];

        yield 'use' => ['<?php use Foo\Bar;' . $includes . $function, '<?php', $files];
        yield 'groupUse' => ['<?php use Foo\{Bar, Baz};' . $includes . $function, '<?php', $files];
        yield 'strictTypes' => ['<?php declare(strict_types=1);' . $includes . $function, '<?php', $files];
        yield 'comment' => ['<?php' . $includes . $function . '// the end', '<?php', $files];
        yield 'namespace' => ['<?php namespace Foo;' . $includes . $function, '<?php', $files];
        yield 'fileDocblock' => ['<?php /** @license MIT */ use Foo\Bar;' . $includes . $function, '<?php', $files];

        yield 'includedFileWithOtherCode' => [
            '<?php use Foo\Bar;' . $includes . 'require_once "values.php";' . $function,
            '<?php $x = 5;',
            ['a.php', 'b.php', 'c.php', 'd.php', 'values.php'],
        ];

        yield 'otherCode' => ['<?php $x = 5;' . $includes . $function, '<?php', $files];
        yield 'otherCodeInNamespace' => ['<?php namespace Foo; $x = 5;' . $includes . $function, '<?php', $files];
        yield 'otherCodeAfterTheIncludes' => ['<?php' . $includes . $function . '$x = 5;', '<?php', $files];

        yield 'includesInFunctions' => [
            '<?php use Foo\Bar; function {name}(): void {' . $includes . '}',
            '<?php',
            $files,
        ];

        yield 'includesInFunctionsAndOutsideOfThem' => [
            '<?php use Foo\Bar;' . $includes . 'function {name}(): void {' . $includes . '}',
            '<?php',
            $files,
        ];
    }

    /**
     * `require_once` runs the file unless it ran before, which only the code of the same scope and block is sure of
     */
    #[DataProvider('providerCodeRequiringAFileAgain')]
    public function testFileRequiredAgain(string $code, string $expected_type): void
    {
        $dir = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($dir . 'values.php', '<?php $x = 5; return "values";');
        $this->addFile($dir . 'guarded.php', '<?php if (rand(0, 1)) { return; } require_once "values.php";');
        $this->addFile($dir . 'unguarded.php', '<?php require_once "values.php"; return 1;');
        $this->addFile($dir . 'classes.php', '<?php
            class A { public static function f(string $s): void {} public function g(string $s): void {} }
            class B { public static function f(string $s): void {} public function g(string $s): void {} }
        ');
        $this->addFile($dir . 'main.php', '<?php
            require_once "classes.php";
            /** @param A|B $o */
            function run(bool $b, $o): void {
                ' . $code . '
                /** @psalm-trace $x */;
            }
        ');

        $this->assertSame(['main.php: Trace@6'], $this->analyzeFilesInOrder(['main.php']));
        $this->assertSame(
            '$x: ' . $expected_type,
            IssueBuffer::getIssuesDataForFile($dir . 'main.php')[0]->message,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerCodeRequiringAFileAgain(): iterable
    {
        $require = 'require_once "values.php";';

        yield 'keepsTheVariables' => [$require . ' $x = "changed"; ' . $require, "'changed'"];
        yield 'returnsTrue' => [$require . ' $x = require_once "values.php";', 'true'];
        yield 'withRequire' => [$require . ' $x = "changed"; require "values.php";', '5'];
        yield 'afterRequire' => ['require "values.php"; $x = "changed"; ' . $require, "'changed'"];
        yield 'afterIf' => ['if ($b) { ' . $require . ' } ' . $require, '5'];
        yield 'afterElse' => ['if ($b) { echo 1; } else { ' . $require . ' } ' . $require, '5'];
        yield 'afterAnd' => ['$b && require_once "values.php"; ' . $require, '5'];
        yield 'afterOr' => ['$b || require_once "values.php"; ' . $require, '5'];
        yield 'afterTernary' => ['$b ? require_once "values.php" : 1; ' . $require, '5'];
        yield 'afterSwitch' => ['switch ($b) { case true: ' . $require . ' } ' . $require, '5'];
        yield 'afterWhile' => ['while (rand(0, 1)) { ' . $require . ' } ' . $require, '5'];
        yield 'afterForeach' => ['foreach ([1, 2] as $_) { ' . $require . ' } ' . $require, '5'];
        yield 'afterTry' => [
            'try { if ($b) { throw new Exception(); } ' . $require . ' } catch (Exception $_) {} ' . $require,
            '5',
        ];
        yield 'afterClosure' => ['(function (): void { ' . $require . ' })(); ' . $require, '5'];
        yield 'afterAFileThatMayReturnBefore' => [
            'require_once "guarded.php"; $x = require_once "values.php";',
            "'values'",
        ];
        yield 'afterAFileThatReturnsAfter' => [
            'require_once "unguarded.php"; $x = require_once "values.php";',
            'true',
        ];
        yield 'inAnArgumentOfSeveralStaticMethods' => [
            '($b ? A::class : B::class)::f(require_once "values.php");',
            '5',
        ];
        yield 'inAnArgumentOfSeveralMethods' => ['$o->g(require_once "values.php");', '5'];
        yield 'afterArrowFunction' => ['(fn() => require_once "values.php")(); ' . $require, '5'];
    }

    /**
     * The constructor and the method it calls have their own variables, which each sets with its own include
     */
    #[DataProvider('providerConstructorsCallingAMethodThatRequiresTheSameFile')]
    public function testFileRequiredByAConstructorAndTheMethodItCalls(string $constructor_code): void
    {
        $dir = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($dir . 'values.php', '<?php $x = 5; return "values";');
        $this->addFile($dir . 'main.php', '<?php
            final class A {
                public string $p;

                public function __construct(bool $b) {
                    ' . $constructor_code . '
                    $this->p = "a" . $x;
                }

                private function init(bool $b): void {
                    if ($b) {
                        return;
                    }

                    echo strlen(require_once "values.php") + $x;
                }
            }
        ');

        $this->assertSame([], $this->analyzeFilesInOrder(['main.php']));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerConstructorsCallingAMethodThatRequiresTheSameFile(): iterable
    {
        yield 'callsBefore' => ['$this->init($b); require_once "values.php";'];
        yield 'callsAfter' => ['require_once "values.php"; $this->init($b);'];
    }

    /**
     * The globals `callWriter()` writes are those of the `writeGlobal()` the calling file includes, whichever file
     * is analyzed first
     *
     * @param list<string> $file_names
     */
    #[DataProvider('providerGlobalWriteScopesInEntryOrders')]
    public function testGlobalsWrittenThroughAnotherFunctionAreThoseTheCallingFileSees(
        string $calls,
        array $file_names,
    ): void {
        $dir = (string) getcwd() . DIRECTORY_SEPARATOR;

        $this->addFile($dir . 'helpers.php', '<?php
            function writeGlobal(): void {
                global $x;
                $x = "written";
            }
        ');
        $this->addFile($dir . 'noop_helpers.php', '<?php
            function writeGlobal(): void {
            }
        ');
        $this->addFile($dir . 'lib.php', '<?php
            function callWriter(): void {
                writeGlobal();
            }
        ');
        $this->addFile($dir . 'entry.php', '<?php
            require_once "helpers.php";
            require_once "lib.php";
            ' . str_replace('{expected}', 'mixed', $calls));
        $this->addFile($dir . 'other_entry.php', '<?php
            require_once "noop_helpers.php";
            require_once "lib.php";
            ' . str_replace('{expected}', '\'safe\'', $calls));

        $this->assertSame([], $this->analyzeFilesInOrder($file_names));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerGlobalWriteScopesInEntryOrders(): iterable
    {
        $scopes = [
            'file scope, called twice' => '
                $x = "safe";
                callWriter();
                /** @psalm-check-type-exact $x = {expected} */;
                $x = "safe";
                callWriter();
                /** @psalm-check-type-exact $x = {expected} */;',
            'global in a function' => '
                function f(): void {
                    global $x;
                    $x = "safe";
                    callWriter();
                    /** @psalm-check-type-exact $x = {expected} */;
                }',
        ];

        foreach ($scopes as $scope => $calls) {
            yield $scope . ', writing entry first' => [$calls, ['entry.php', 'other_entry.php']];
            yield $scope . ', no-op entry first' => [$calls, ['other_entry.php', 'entry.php']];
        }
    }

    /**
     * @return array<string,array{files:array<string,string>,files_to_check:array<int,string>,hoist_constants?:bool,ignored_issues?:list<string>,php_version?:string}>
     */
    public static function providerTestValidIncludes(): array
    {
        return [
            'requireGuardedByFileExistsWithParentDirectory' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php' => '<?php
                        if (file_exists(__DIR__ . "/../optional.php")) {
                            require __DIR__ . "/../optional.php";
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php',
                ],
            ],
            'requireOfAResolvedPathCheckedByFileExistsInAnAndCondition' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php' => '<?php
                        function load(bool $flag): void {
                            if ($flag && is_file(__DIR__ . "/optional.php")) {
                                require __DIR__ . "/optional.php";
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php',
                ],
            ],
            'requireOfARelativePathCheckedByFileExists' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        if (file_exists("optional.php")) {
                            require "optional.php";
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'relativePathFromTheDirectoryOfTheEntryScript' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'entry.php' => '<?php
                        define("ROOT_DIR", "../");
                        require __DIR__ . "/../lib/sub/inner.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'inner.php' => '<?php
                        require_once ROOT_DIR . "examples/TemplateChecker.php";
                        require_once "./TemplateChecker.php";
                        require_once "TemplateChecker.php";',
                    // found on the disk, analysed with this code
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'TemplateChecker.php' => '<?php
                        $checker = 1;',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'entry.php',
                ],
            ],
            'relativePathInTheProjectDirectoryAndInTheOneOfTheEntryScript' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR
                        . 'composer-based' . DIRECTORY_SEPARATOR . 'echo-checker' . DIRECTORY_SEPARATOR . 'entry.php' => '<?php
                        require __DIR__ . "/../../../../lib/inner.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'inner.php' => '<?php
                        require_once "composer.json";
                        echo $name;',
                    // both are on the disk, analysed with this code
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'composer.json' => '<?php
                        $name = "project";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR
                        . 'composer-based' . DIRECTORY_SEPARATOR . 'echo-checker' . DIRECTORY_SEPARATOR . 'composer.json' => '<?php
                        $other = 1;',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR
                        . 'composer-based' . DIRECTORY_SEPARATOR . 'echo-checker' . DIRECTORY_SEPARATOR . 'entry.php',
                ],
            ],
            'requireOfAPathCheckedThroughAVariable' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        $file = __DIR__ . "/optional.php";
                        if (is_file($file)) {
                            require __DIR__ . "/optional.php";
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'requireGuardedByIsFileWithDotSegments' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php' => '<?php
                        if (is_file(__DIR__ . "/./sub/../optional.php")) {
                            require __DIR__ . "/sub/../optional.php";
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php',
                ],
            ],
            'requireInTheElseOfAnElseifCheckedByIsFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @return mixed */
                        function load(?int $n, string $file) {
                            if ($n !== null) {
                                return $n;
                            } elseif (!is_file($file)) {
                                return null;
                            } else {
                                return include $file;
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'requireAfterAnIfWithAnElseifCheckedByIsFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @return mixed */
                        function load(?int $n, string $file) {
                            if ($n !== null) {
                                return $n;
                            } elseif (!is_file($file)) {
                                return null;
                            }

                            return include $file;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'requireAfterAnIfWithAnElseifCheckedByIsFileAndAnElse' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @return mixed */
                        function load(?int $n, string $file) {
                            if ($n !== null) {
                                return $n;
                            } elseif (!is_file($file)) {
                                return null;
                            } else {
                                echo $file;
                            }

                            return include $file;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'basicRequire' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        class B {
                            public function foo(): void {
                                (new A)->fooFoo();
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        class A{
                            /** @psalm-mutation-free */
                            public function fooFoo(): void {

                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'includedCodeRefiningThisKeepsTheRefinement' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        class ParentExample {
                            public function main(): int {
                                require __DIR__ . "/file1.php";

                                return $this->childOnly();
                            }
                        }

                        class ChildExample extends ParentExample {
                            public function childOnly(): int {
                                return 1;
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        if (!$this instanceof ChildExample) {
                            throw new RuntimeException();
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'hoist_constants' => false,
            ],
            'hoistedConstantUsedBeforeItsDeclaration' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        class B {
                            const C = A;
                        }

                        echo A;
                        new B;

                        const A = 5;',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => true,
            ],
            'includedCodeCheckingThisDoesNotChangeIt' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        class Example {
                            public function main(): Example {
                                require __DIR__ . "/file1.php";

                                return $this;
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        if (!$this instanceof stdClass) {
                            throw new RuntimeException();
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => ['RedundantCondition'],
            ],
            'requireSingleStringType' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        $a = "file1.php";
                        require($a);

                        class B {
                            public function foo(): void {
                                (new A)->fooFoo();
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        class A{
                            /** @psalm-mutation-free */
                            public function fooFoo(): void {

                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'nestedRequire' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        class A{
                            /** @psalm-mutation-free */
                            public function fooFoo(): void {

                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        class B extends A{
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php' => '<?php
                        require("file2.php");

                        class C extends B {
                            /** @psalm-mutation-free */
                            public function doFoo(): void {
                                $this->fooFoo();
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php',
                ],
            ],
            'requireNamespace' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        namespace Foo;

                        class A{
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        class B {
                            public function foo(): void {
                                (new Foo\A);
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'requireFunction' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-mutation-free */
                        function fooFoo(): void {

                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        fooFoo();',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'functionCalledInTheFileDeclaringItThatIsRequiredThroughAVariable' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once __DIR__ . "/helpers.php";

                        function addOne(int $i): int {
                            return $i + 1;
                        }

                        function addThree(int $i): int {
                            return addOne(double($i));
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'helpers.php' => '<?php
                        function double(int $i): int {
                            return $i * 2;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        function load(): void {
                            $file = __DIR__ . "/file1.php";
                            require $file;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'namespacedRequireFunction' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-mutation-free */
                        function fooFoo(): void {

                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        namespace Foo;

                        require("file1.php");

                        \fooFoo();',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'requireConstant' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        const FOO = 5;
                        define("BAR", "bat");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        echo FOO;
                        echo BAR;',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'requireNamespacedWithUse' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        namespace Foo;

                        class A{
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        use Foo\A;

                        class B {
                            public function foo(): void {
                                (new A);
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'noInfiniteRequireLoop' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once("file2.php");
                        require_once("file3.php");

                        class B extends A {
                            /** @psalm-mutation-free */
                            public function doFoo(): void {
                                $this->fooFoo();
                            }
                        }

                        class C {}

                        new D();',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require_once("file3.php");

                        class A{
                            /** @psalm-mutation-free */
                            public function fooFoo(): void { }
                        }

                        new C();',

                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php' => '<?php
                        require_once("file1.php");

                        class D{ }

                        new C();',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php',
                ],
            ],
            'analyzeAllClasses' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once("file2.php");
                        class B extends A {
                            public function doFoo(): void {
                                $this->fooFoo();
                            }
                        }
                        class C {
                            /** @psalm-mutation-free */
                            public function barBar(): void { }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require_once("file1.php");
                        class A{
                            /** @psalm-mutation-free */
                            public function fooFoo(): void { }
                        }
                        class D extends C {
                            /** @psalm-mutation-free */
                            public function doBar(): void {
                                $this->barBar();
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'loopWithInterdependencies' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once("file2.php");
                        class A {}
                        class D extends C {}
                        new B();',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require_once("file1.php");
                        class C {}
                        class B extends A {}
                        new D();',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'variablesOfAFileIncludedThroughAnotherOneInEachFunction' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        function first(): int {
                            require("settings.php");
                            return $x;
                        }

                        function second(): int {
                            require("settings.php");
                            return $x;
                        }

                        function branches(bool $b): int {
                            if ($b) {
                                require_once("settings.php");
                            } else {
                                require_once("settings.php");
                            }

                            return $x;
                        }

                        function afterABranch(bool $b): int {
                            if ($b) {
                                require_once("settings.php");
                            }

                            require_once("settings.php");

                            return $x;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'settings.php' => '<?php
                        declare(strict_types=1);
                        require_once("values.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'values.php' => '<?php
                        $x = 5;',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'variablesOfAFileIncludedThroughAnotherOneInALoop' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        /** @param list<int> $list */
                        function inForeach(array $list): void {
                            foreach ($list as $_) {
                                require_once("settings.php");
                                echo $x;
                            }
                        }

                        function inCondition(int $n): void {
                            while ($n-- > 0 && (require_once("settings.php"))) {
                                echo $x;
                                require_once("settings.php");
                            }
                        }

                        function inWhile(int $n): void {
                            $previous = 0;
                            while ($n-- > 0) {
                                require_once("settings.php");
                                echo $x + $previous;
                                $previous = $x;
                            }
                        }

                        function inDoAfterAContinue(): void {
                            do {
                                if (rand(0, 1)) {
                                    continue;
                                }
                                require_once("settings.php");
                            } while ((require_once("settings.php")) && $x > rand(0, 9));
                        }

                        function inForAfterAContinue(int $n): void {
                            for (; $n-- > 0; require_once("settings.php"), print($x)) {
                                if (rand(0, 1)) {
                                    continue;
                                }
                                require_once("settings.php");
                            }
                        }

                        function inDo(int $n): void {
                            do {
                                require_once("settings.php");
                                echo $x;
                                $n--;
                            } while ($n > 0);
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'settings.php' => '<?php
                        declare(strict_types=1);
                        require_once("values.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'values.php' => '<?php
                        $x = 5;',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'variablesOfAFileIncludedThroughAnotherOneAgainAfterATry' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        function f(): int {
                            try {
                                require_once("settings.php");
                            } catch (Exception $e) {
                            }

                            require_once("settings.php");

                            return $x;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'settings.php' => '<?php
                        declare(strict_types=1);
                        require_once("values.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'values.php' => '<?php
                        $x = 5;',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'plainRequireSetsTheVariablesAgain' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        function f(): int {
                            require("settings.php");
                            $x = "a";
                            echo $x;
                            require("settings.php");

                            return $x;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'settings.php' => '<?php
                        declare(strict_types=1);
                        require("values.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'values.php' => '<?php
                        $x = 5;',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'docblockOfADeclareWithABlockTypesTheVariablesOfEachIncluder' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        function first(): string {
                            require("template.php");
                            return $title;
                        }

                        function second(): string {
                            require("template.php");
                            return $title;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'template.php' => '<?php
                        /** @var string $title */
                        declare(ticks=1) {
                            function render(): void {}
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'variablesOfAFileIncludedThroughAChainInEachFunction' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        function first(): string {
                            require("template.php");
                            return $title;
                        }

                        function second(): string {
                            require("template.php");
                            return $title;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'template.php' => '<?php
                        use Foo\Bar;
                        require_once("chain.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'chain.php' => '<?php
                        declare(strict_types=1);
                        require_once("values.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'values.php' => '<?php
                        $title = "a";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'docblockOfAUseTypesTheVariablesOfEachIncluder' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        function first(): string {
                            require("template.php");
                            return $title;
                        }

                        function second(): string {
                            require("template.php");
                            return $title;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'template.php' => '<?php
                        /** @var string $title */
                        use Foo\Bar;

                        function render(): void {}',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'variadicArgs' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once("file2.php");
                        variadicArgs(5, 2, "hello");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        /** @psalm-mutation-free */
                        function variadicArgs() : void {
                            $args = func_get_args();
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'globalIncludedVar' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        $a = 5;
                        require_once("file2.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require_once("file3.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php' => '<?php
                        function getGlobal() : void {
                            global $a;

                            echo $a;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'returnNamespacedFunctionCallType' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        namespace Foo;

                        class A{
                            /** @psalm-mutation-free */
                            function doThing() : void {}
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        namespace Bar;

                        require("file1.php");

                        use Foo\A;

                        /** @return A */
                        function getThing() {
                            return new A;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php' => '<?php
                        namespace Bat;

                        require("file2.php");

                        class C {
                            function boop() : void {
                                \Bar\getThing()->doThing();
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php',
                ],
            ],
            'functionUsedElsewhere' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once("file2.php");
                        require_once("file3.php");
                        function foo() : void {}',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        foo();
                        array_filter([1, 2, 3, 4], "bar");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php' => '<?php
                        function bar(int $i) : bool { return (bool) rand(0, 1); }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'closureInIncludedFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once("file2.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        return function(): string { return "asd"; };',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'hoistConstants' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once("file2.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        function bat() : void {
                            echo FOO . BAR;
                        }

                        define("FOO", 5);
                        const BAR = "BAR";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'hoist_constants' => true,
            ],
            'hoistedNamespacedConstantDoesNotShadowTheGlobalConstant' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        namespace Lib {
                            const PHP_INT_SIZE = 2;
                        }

                        namespace Other {
                            /** @psalm-check-type-exact $size = 4|8 */
                            $size = PHP_INT_SIZE;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => true,
            ],
            'hoistConstantsSkipsFirstClassCallableDefine' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        define(...);',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => true,
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'duplicateClasses' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        class A {
                            /** @var string|null */
                            protected $a;
                            public function aa() : void {}
                            public function bb() : void { $this->aa(); }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        class A {
                            /** @var string|null */
                            protected $b;
                            public function dd() : void {}
                            public function zz() : void { $this->dd(); }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => ['DuplicateClass'],
            ],
            'duplicateClassesProperty' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        class A {
                            protected $a;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        class A {
                            protected $b;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => ['DuplicateClass', 'MissingPropertyType'],
            ],
            'functionsDefined' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'index.php' => '<?php
                        include "func.php";
                        include "Base.php";
                        include "Child.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'func.php' => '<?php
                        namespace ns;

                        /** @psalm-mutation-free */
                        function func(): void {}

                        define("ns\\cons", 0);

                        cons;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php' => '<?php
                        namespace ns;

                        func();

                        cons;

                        class Base {
                            /** @psalm-mutation-free */
                            public function __construct() {}
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php' => '<?php
                        namespace ns;

                        func();

                        cons;

                        class Child extends Base {
                            /**
                             * @var int
                             */
                            public $x;

                            /** @psalm-external-mutation-free */
                            public function __construct() {
                                parent::__construct();

                                $this->x = 5;
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'index.php',
                ],
            ],
            'suppressMissingFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function getEndpoints() : void {
                            $listFile = "tests/fixtures/stubs/custom_functions.phpstub";
                            if (!file_exists($listFile)) {
                                throw new RuntimeException("Endpoint list not found");
                            }
                            include $listFile;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'emptyArrayAfterAnUnresolvableIncludeMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function config(string $dir): mixed {
                            $cfg = [];
                            /** @psalm-suppress UnresolvableInclude */
                            require $dir . "/config.php";
                            if (isset($cfg["app"])) {
                                return $cfg["app"];
                            }
                            return null;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayAfterAnIncludeOfAMissingFileMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function config(): mixed {
                            $cfg = [];
                            /** @psalm-suppress MissingFile */
                            require "doesnotexist.php";
                            if (isset($cfg["app"])) {
                                return $cfg["app"];
                            }
                            return null;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayAfterAnIncludeOfAFileCheckedWithFileExistsMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function config(string $file): mixed {
                            $cfg = [];
                            if (!file_exists($file)) {
                                return null;
                            }
                            require $file;
                            if (isset($cfg["app"])) {
                                return $cfg["app"];
                            }
                            return null;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'appendingToAnEmptyArrayAfterAnUnresolvableIncludeBuildsAList' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /**
                         * @param list<non-empty-string> $files
                         * @return list<string>
                         */
                        function loadAll(array $files): array {
                            $loaded = [];
                            foreach ($files as $file) {
                                /** @psalm-suppress UnresolvableInclude */
                                require $file;
                                $loaded[] = $file;
                            }
                            return $loaded;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'superglobalNarrowedToAnEmptyArrayGetsItsTypeBackAfterAnUnresolvableInclude' => [
                'files' => [
                    // the type of a superglobal is an alias of this stub, which these tests do not load
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'RecursiveTypes.phpstub'
                        => (string) file_get_contents(__DIR__ . '/../stubs/RecursiveTypes.phpstub'),
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function field(): string {
                            if (empty($_POST)) {
                                /** @psalm-suppress UnresolvableInclude */
                                require (string) getenv("ROOT") . "/maintenance.php";
                            }
                            $v = $_POST["a"] ?? "";
                            return is_string($v) ? $v : "";
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'emptyArrayAfterAnIncludeOfAnIgnoredFileMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function config(): mixed {
                            $cfg = [];
                            require __DIR__ . "/src/Psalm/Internal/Stubs/config.php";
                            if (isset($cfg["app"])) {
                                return $cfg["app"];
                            }
                            return null;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Psalm'
                        . DIRECTORY_SEPARATOR . 'Internal' . DIRECTORY_SEPARATOR . 'Stubs' . DIRECTORY_SEPARATOR
                        . 'config.php' => '<?php
                        $cfg = ["app" => 1];',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayAfterAnUnresolvableIncludeInABranchMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function config(string $dir, bool $load): mixed {
                            $cfg = [];
                            if ($load) {
                                /** @psalm-suppress UnresolvableInclude */
                                require $dir . "/config.php";
                            }
                            return $cfg["app"] ?? null;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayAfterAnUnresolvableIncludeInAForeachMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @param list<string> $files */
                        function load(array $files): mixed {
                            $config = [];
                            foreach ($files as $file) {
                                /** @psalm-suppress UnresolvableInclude */
                                include $file;
                            }
                            return $config["db"] ?? null;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayAfterAnUnresolvableIncludeInAWhileMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @param list<string> $files */
                        function load(array $files): mixed {
                            $config = [];
                            while (($file = array_shift($files)) !== null) {
                                /** @psalm-suppress UnresolvableInclude */
                                include $file;
                            }
                            return $config["db"] ?? null;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayAfterAnUnresolvableIncludeInAForMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @param list<string> $files */
                        function load(array $files): mixed {
                            $config = [];
                            for ($i = 0; $i < count($files); $i++) {
                                /** @psalm-suppress UnresolvableInclude */
                                include $files[$i];
                            }
                            return $config["db"] ?? null;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayAfterAnUnresolvableIncludeInADoWhileMayBeFilled' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function load(string $dir): mixed {
                            $config = [];
                            $i = 0;
                            do {
                                /** @psalm-suppress UnresolvableInclude */
                                include $dir . "/config" . $i . ".php";
                                $i++;
                            } while ($i < 3);
                            return $config["db"] ?? null;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'hoist_constants' => false,
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableWrittenByAnIncludeInALoopIsCheckedAgain' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        $x = 1;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        function f(): void {
                            $x = null;

                            for (;;) {
                                if ($x !== null) {
                                    echo "again";
                                }

                                include "file1.php";
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'appendingToAnEmptyArrayAfterAnUnresolvableIncludeInAWhileBuildsAList' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /**
                         * @param list<non-empty-string> $files
                         * @return list<string>
                         */
                        function loadAll(array $files): array {
                            $loaded = [];
                            while (($file = array_shift($files)) !== null) {
                                /** @psalm-suppress UnresolvableInclude */
                                require $file;
                                $loaded[] = $file;
                            }
                            return $loaded;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'otherVariablesKeepTheirTypeAfterAnUnresolvableInclude' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @param non-empty-list<string> $names */
                        function load(string $dir, array $names): int {
                            $loaded = ["first"];
                            /** @psalm-suppress UnresolvableInclude */
                            require $dir . "/config.php";
                            return strlen($dir) + strlen($names[0]) + strlen($loaded[0]);
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
            ],
            'nestedParentFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b' . DIRECTORY_SEPARATOR . 'c' . DIRECTORY_SEPARATOR . 'd' . DIRECTORY_SEPARATOR . 'script.php' => '<?php
                        require_once __DIR__ . "/../../../../e/begin.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'e' . DIRECTORY_SEPARATOR . 'begin.php' => '<?php
                        echo "hello";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b' . DIRECTORY_SEPARATOR . 'c' . DIRECTORY_SEPARATOR . 'd' . DIRECTORY_SEPARATOR . 'script.php',
                ],
            ],
            'undefinedMethodAfterInvalidRequire' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        /** @psalm-suppress MissingFile */
                        require("doesnotexist.php");
                        require("file1.php");

                        foo();
                        bar();
                        ',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-mutation-free */
                        function bar(): void {}
                        ',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'returnValue' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        $a = require("file1.php");
                        echo $a;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        return "hello";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
            ],
            'noCrash' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'classes.php' => '<?php
                        // one.php

                        if (true) {
                            class One {}
                        }
                        else {
                            class One {}
                        }

                        class Two {}',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'user.php' => '<?php
                        include("classes.php");

                        new Two();',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'user.php',
                ],
            ],
            'pathStartingWithDot' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'test_1.php' => '<?php
                        // direct usage
                        require "./include_1.php";
                        require "./a/include_2.php";

                        Class_1::foo();
                        Class_2::bar();
                        ',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'include_1.php' => '<?php
                        class Class_1 {
                            /** @psalm-mutation-free */
                            public static function foo(): void {
                                // empty;
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'include_2.php' => '<?php
                        class Class_2 {
                            /** @psalm-mutation-free */
                            public static function bar(): void {
                                // empty;
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'test_1.php',
                ],
            ],
            'namespaceConstantKeepsItsTypeAfterASubclassCallsTheParentConstructor' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php' => '<?php
                        namespace App;

                        const LIMIT = 5;

                        class Base {
                            public int $limit;

                            public function __construct() {
                                $this->limit = 1;
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php' => '<?php
                        namespace App;

                        final class Child extends Base {
                            public function __construct() {
                                parent::__construct();
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'limit.php' => '<?php
                        function limit(): int {
                            return \App\LIMIT;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'limit.php',
                ],
            ],
            'requireOfATernaryBetweenTwoFiles' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        require PHP_VERSION_ID < 80200 ? __DIR__ . "/old.php" : __DIR__ . "/new.php";
                        libfn();
                        echo $version;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'old.php' => '<?php
                        function libfn(): void {}
                        $version = "old";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'new.php' => '<?php
                        function libfn(): void {}
                        $version = "new";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'requireOfANestedTernary' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        require PHP_VERSION_ID < 80000
                            ? __DIR__ . "/old.php"
                            : (PHP_VERSION_ID < 80200 ? __DIR__ . "/mid.php" : __DIR__ . "/new.php");
                        echo $version;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'old.php' => '<?php
                        $version = "old";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'mid.php' => '<?php
                        $version = "mid";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'new.php' => '<?php
                        $version = "new";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
            'requireOfAShortTernary' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        $file = PHP_VERSION_ID < 80200 ? __DIR__ . "/old.php" : "";
                        require $file ?: __DIR__ . "/new.php";
                        echo $version;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'old.php' => '<?php
                        $version = "old";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'new.php' => '<?php
                        $version = "new";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'old.php',
                ],
            ],
            'requireOfATernaryWithABranchCheckedByFileExists' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        $file = (string) getenv("CONFIG_FILE");
                        require file_exists($file) ? $file : __DIR__ . "/default.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'default.php' => '<?php
                        echo "default";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
            ],
        ];
    }

    /**
     * @return array<string,array{
     *     files: array<string,string>,
     *     files_to_check: array<int,string>,
     *     error_message: string,
     *     directories?: list<string>
     * }>
     */
    public static function providerTestInvalidIncludes(): array
    {
        return [
            'emptyArrayAssignedAgainAfterAnUnresolvableIncludeIsEmpty' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        function config(string $dir): void {
                            $cfg = [];
                            /** @psalm-suppress UnresolvableInclude */
                            require $dir . "/config.php";
                            $cfg = [];
                            echo (string) $cfg["app"];
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'error_message' => 'EmptyArrayAccess',
            ],
            'includedFileUnsetsAPropertyTheConstructorAssignedFirst' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        final class A {
                            private int $p;

                            public function __construct() {
                                $this->p = 1;
                                require __DIR__ . "/file2.php";
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        unset($this->p);',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'relativePathMissingFromTheDirectoryOfOneOfTheEntryScripts' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'entry.php' => '<?php
                        define("DIR", "./");
                        require __DIR__ . "/../lib/sub/inner.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'other.php' => '<?php
                        define("DIR", "./");
                        require __DIR__ . "/lib/sub/inner.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'inner.php' => '<?php
                        function load(): void {
                            require_once DIR . "TemplateChecker.php";
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'examples' . DIRECTORY_SEPARATOR . 'entry.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'other.php',
                ],
                'error_message' => 'MissingFile',
            ],
            'requireGuardedByFileExistsOfAnotherFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php' => '<?php
                        if (file_exists(__DIR__ . "/../optional.php")) {
                            require __DIR__ . "/../other.php";
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php',
                ],
                'error_message' => 'MissingFile',
            ],
            'requireOfAPathCheckedThroughAVariableAssignedAnotherPath' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        $file = __DIR__ . "/optional.php";
                        if (is_file($file)) {
                            require __DIR__ . "/other.php";
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
                'error_message' => 'MissingFile',
            ],
            'requireOfAResolvedPathCheckedByANegatedFileExistsInAnAndCondition' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php' => '<?php
                        function load(bool $flag): void {
                            if ($flag && !is_file(__DIR__ . "/missing.php")) {
                                require __DIR__ . "/missing.php";
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'script.php',
                ],
                'error_message' => 'MissingFile',
            ],
            'undefinedMethodInRequire' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        class B {
                            public function foo(): void {
                                (new A)->fooFo();
                            }
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-suppress MissingPureAnnotation */
                        class A{
                            public function fooFoo(): void {

                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'error_message' => 'UndefinedMethod',
            ],
            'requireFunctionWithStrictTypes' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-suppress MissingPureAnnotation */
                        function fooFoo(int $bar): void {

                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php declare(strict_types=1);
                        require("file1.php");

                        fooFoo("hello");',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'error_message' => 'InvalidArgument',
            ],
            'requireFunctionWithStrictTypesInClass' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-suppress MissingPureAnnotation */
                        function fooFoo(int $bar): void {

                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php declare(strict_types=1);
                        require("file1.php");

                        class A {
                            public function foo() {
                                fooFoo("hello");
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'error_message' => 'InvalidArgument',
            ],
            'requireFunctionWithWeakTypes' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-suppress MissingPureAnnotation */
                        function fooFoo(int $bar): void {

                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        fooFoo("hello");',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'error_message' => 'InvalidScalarArgument',
            ],
            'requireFunctionWithStrictTypesButDocblockType' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /**
                         * @param int $bar
                         * @psalm-suppress MissingPureAnnotation
                         */
                        function fooFoo($bar): void {

                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php declare(strict_types=1);
                        require("file1.php");

                        fooFoo("hello");',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'error_message' => 'InvalidArgument',
            ],
            'namespacedRequireFunction' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-suppress MissingPureAnnotation */
                        function fooFoo(): void {

                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        namespace Foo;

                        require("file1.php");

                        \Foo\fooFoo();',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'error_message' => 'UndefinedFunction',
            ],
            'globalIncludedIncorrectVar' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        $a = 5;
                        require_once("file2.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require_once("file3.php");',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php' => '<?php
                        function getGlobal() : void {
                            global $b;

                            echo $a;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'error_message' => 'UndefinedVariable',
            ],
            'invalidTraitFunctionReturnInUncheckedFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        require("file1.php");

                        class B {
                            use A;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-suppress MissingPureAnnotation */
                        trait A{
                            public function fooFoo(): string {
                                return 5;
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'error_message' => 'InvalidReturnType',
            ],
            'invalidDoubleNestedTraitFunctionReturnInUncheckedFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php' => '<?php
                        namespace Foo;

                        require("file2.php");

                        use Bar\B;

                        class C {
                            use B;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        namespace Bar;

                        require("file1.php");

                        use Bat\A;

                        trait B {
                            use A;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        namespace Bat;

                        /** @psalm-suppress MissingPureAnnotation */
                        trait A{
                            public function fooFoo(): string {
                                return 5;
                            }
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file3.php',
                ],
                'error_message' => 'InvalidReturnType',
            ],
            'invalidTraitFunctionMissingNestedUse' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                        trait A {
                            use C;
                        }',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                        require("A.php");

                        class B {
                            use A;
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'A.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'B.php',
                ],
                'error_message' => 'UndefinedTrait - A.php:3:33',
            ],
            'noHoistConstants' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        require_once("file2.php");
                        echo BAZ;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        function defineBaz(): void {
                            define("BAZ", 5);
                        }',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php',
                ],
                'error_message' => 'UndefinedConstant',
            ],
            'undefinedMethodAfterInvalidRequire' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php' => '<?php
                        /** @psalm-suppress MissingFile */
                        require("doesnotexist.php");
                        require("file1.php");

                        foo();
                        bar();
                        ',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php' => '<?php
                        /** @psalm-mutation-free */
                        function bar(): void {}
                        ',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php',
                ],
                'error_message' => 'UndefinedFunction',
            ],
            'pathStartingWithDot' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'test_1.php' => '<?php
                        // start with single dot
                        require "./doesnotexist.php";
                        ',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'test_2.php' => '<?php
                        // start with 2 dots
                        require "../doesnotexist.php";
                        ',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'test_1.php',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'test_2.php',
                ],
                'error_message' => 'MissingFile',
            ],
            'directoryPath' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'test.php' => '<?php
                        // empty require resolves to a directory
                        require "";
                        ',
                ],
                'files_to_check' => [(string) getcwd() . DIRECTORY_SEPARATOR . 'test.php'],
                'error_message' => 'MissingFile',
                'directories' => [(string) getcwd() . DIRECTORY_SEPARATOR],
            ],
            'requireOfATernaryAnalyzesTheIncludedFiles' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        require PHP_VERSION_ID < 80200 ? __DIR__ . "/old.php" : __DIR__ . "/new.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'old.php' => '<?php
                        echo $undefined;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'new.php' => '<?php
                        echo "new";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'requireOfATernaryReturnsWhatEitherFileReturns' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        function takesInt(int $i): void {}
                        $value = require PHP_VERSION_ID < 80200 ? __DIR__ . "/old.php" : __DIR__ . "/new.php";
                        takesInt($value);',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'old.php' => '<?php
                        return 1;',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'new.php' => '<?php
                        return "new";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
                'error_message' => 'InvalidScalarArgument - main.php:4:34 - Argument 1 of takesInt expects int, but \'new\'|1 provided',
            ],
            'requireOfATernaryWithABranchToAMissingFile' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        require PHP_VERSION_ID < 80200 ? __DIR__ . "/missing.php" : __DIR__ . "/new.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'new.php' => '<?php
                        echo "new";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
                'error_message' => 'MissingFile',
            ],
            'requireOfATernaryWithAnUnresolvableBranch' => [
                'files' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php' => '<?php
                        require (string) getenv("FILE") ?: __DIR__ . "/new.php";',
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'new.php' => '<?php
                        echo "new";',
                ],
                'files_to_check' => [
                    (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
                ],
                'error_message' => 'UnresolvableInclude',
            ],
        ];
    }

    public function testCallWhoseArgumentRequiresAFileThatReturnsIsStillReturned(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->reportUnusedVariables();
        $codebase->config->throw_exception = false;

        $main = (string) getcwd() . DIRECTORY_SEPARATOR . 'one.php';
        $included = (string) getcwd() . DIRECTORY_SEPARATOR . 'two.php';

        $this->addFile($main, '<?php
            function foo(): array {
                return array_merge([1], require __DIR__ . "/two.php");
            }');
        $this->addFile($included, '<?php
            return [2];');

        $codebase->scanner->addFilesToShallowScan([$included => $included]);
        $codebase->addFilesToAnalyze([$main => $main]);
        $codebase->scanFiles();

        $file_analyzer = new FileAnalyzer($this->project_analyzer, $main, $codebase->config->shortenFileName($main));
        $file_analyzer->analyze();

        $this->assertSame(
            [],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($main),
            ),
        );
    }

    public function testVariablesTheIncludedCodeMayReadAreUsed(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->reportUnusedVariables();
        $codebase->config->throw_exception = false;

        $main = (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php';
        $template = (string) getcwd() . DIRECTORY_SEPARATOR . 'template.php';
        $namespaced_template = (string) getcwd() . DIRECTORY_SEPARATOR . 'namespaced_template.php';

        $this->addFile($main, '<?php
            function render(string $title, array $items): void {
                $unused = 1;
                require __DIR__ . "/template.php";
            }

            function renderNamespaced(string $label): void {
                require __DIR__ . "/namespaced_template.php";
            }

            function renderAnything(string $path, int $page): void {
                /** @psalm-suppress UnresolvableInclude */
                require $path;
            }

            function renderMissing(int $page): void {
                /** @psalm-suppress MissingFile */
                require __DIR__ . "/missing.php";
            }');
        $this->addFile($template, '<?php
            echo $title;');
        $this->addFile($namespaced_template, '<?php
            namespace Templates;

            echo $label;');

        $codebase->scanner->addFilesToShallowScan([$template => $template, $namespaced_template => $namespaced_template]);
        $codebase->addFilesToAnalyze([$main => $main]);
        $codebase->scanFiles();

        $file_analyzer = new FileAnalyzer($this->project_analyzer, $main, $codebase->config->shortenFileName($main));
        $file_analyzer->analyze();

        $this->assertSame(
            [
                'UnusedVariable: $unused is never referenced or the value is not used',
                'UnusedParam: Param items is never referenced in this method',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($main),
            ),
        );
    }

    public function testIssetAfterIncludingAFileThatIncludesAnUnanalyzedOneIsNotReported(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->config->skip_checks_on_unresolvable_includes = false;

        $main = (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php';
        $loader = (string) getcwd() . DIRECTORY_SEPARATOR . 'loader.php';

        $this->addFile($main, '<?php
            function settings(): mixed {
                include __DIR__ . "/loader.php";
                return $settings ?? null;
            }

            function plainRead(): void {
                include __DIR__ . "/loader.php";
                echo (string) $plain;
            }');
        $this->addFile($loader, '<?php
            /** @psalm-suppress MissingFile */
            include __DIR__ . "/settings.local.php";');

        $codebase->scanner->addFilesToShallowScan([$loader => $loader]);
        $codebase->addFilesToAnalyze([$main => $main]);
        $codebase->scanFiles();

        $file_analyzer = new FileAnalyzer($this->project_analyzer, $main, $codebase->config->shortenFileName($main));
        $file_analyzer->analyze();

        $this->assertSame(
            ['UndefinedVariable: Cannot find referenced variable $plain'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($main),
            ),
        );
    }

    /**
     * Regression test: InterfaceAnalyzer must not crash when storage was
     * overwritten by a class with the same FQCN (e.g. loaded via reflection
     * from vendor). The interface's methods are absent from the overwritten
     * storage, so InterfaceAnalyzer must skip them gracefully.
     */
    public function testInterfaceAnalysisDoesNotCrashWhenStorageOverwritten(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;

        $config->setCustomErrorLevel('DuplicateClass', Config::REPORT_SUPPRESS);
        $config->throw_exception = false;

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php';
        $this->addFile($file_path, '<?php
            namespace Foo;
            interface Bar {
                public function someMethod(): void;
            }
        ');

        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        // Simulate reflection overwriting the interface storage with a class
        // that lacks the interface's methods (this is what happens when a
        // vendor class with the same FQCN is loaded via reflection).
        $overwritten = new ClassLikeStorage('Foo\\Bar');
        $overwritten->is_interface = false;
        $overwritten->populated = true;

        $ref = new ReflectionProperty(ClassLikeStorageProvider::class, 'storage');
        /** @var array<string, ClassLikeStorage> $all */
        $all = $ref->getValue();
        $all['foo\\bar'] = $overwritten;
        $ref->setValue(null, $all);

        $file_analyzer = new FileAnalyzer(
            $this->project_analyzer,
            $file_path,
            $config->shortenFileName($file_path),
        );
        // This must not crash — previously threw UnexpectedValueException
        // from MethodAnalyzer when the method was missing from storage.
        $file_analyzer->analyze();
    }

    /**
     * Analysing a subclass follows the constructor it calls into the parent's file, and taint analysis analyses the
     * parent's body again for the subclass. The statements outside the parent's class are analysed with the parent's
     * file, which knows the functions its includes declare, not again for the subclass, whose file doesn't include
     * them.
     */
    #[DataProvider('providerTaintAnalysis')]
    public function testStatementsOutsideTheClassOfAFollowedFileAreNotAnalysedForTheSubclass(bool $taint): void
    {
        if ($taint) {
            $this->project_analyzer->trackTaintedInputs();
        }

        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;
        $config->throw_exception = false;

        $dir = self::$src_dir_path;
        $files = [
            $dir . 'bootstrap.php' => '<?php
                function first(): void {
                    second();
                }

                function second(): void {}',
            $dir . 'Base.php' => '<?php
                namespace App;

                require_once __DIR__ . "/bootstrap.php";

                class Base {
                    public string $name;

                    public function __construct() {
                        $this->name = "base";
                    }
                }',
            $dir . 'Child.php' => '<?php
                namespace App;

                final class Child extends Base {
                    public function __construct() {
                        parent::__construct();
                    }

                    public function report(): void {
                        missing();
                    }
                }',
        ];

        foreach ($files as $file_path => $contents) {
            $this->addFile($file_path, $contents);
        }

        $codebase->addFilesToAnalyze(array_combine(array_keys($files), array_keys($files)));
        $codebase->scanFiles();

        foreach (array_keys($files) as $file_path) {
            (new FileAnalyzer($this->project_analyzer, $file_path, $config->shortenFileName($file_path)))->analyze();
        }

        $issues = [];

        foreach (array_keys($files) as $file_path) {
            foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
                $issues[] = $issue->type . ' ' . $issue->file_name . ':' . $issue->line_from;
            }
        }

        // the issues of the files themselves are still reported
        $this->assertSame(['UndefinedFunction src' . DIRECTORY_SEPARATOR . 'Child.php:10'], $issues);
    }

    /**
     * @return iterable<string, array{bool}>
     * @psalm-pure
     */
    public static function providerTaintAnalysis(): iterable
    {
        yield 'without taint analysis' => [false];
        yield 'with taint analysis' => [true];
    }

    /**
     * The statements outside the class of a file are analysed once, with the file, however many subclasses follow
     * a method of the class.
     */
    #[DataProvider('providerTaintAnalysis')]
    public function testStatementsOutsideTheClassOfAFollowedFileAreAnalysedOnce(bool $taint): void
    {
        $hook = new class implements AfterExpressionAnalysisInterface {
            public static int $count = 0;

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof FuncCall && $expr->name instanceof Name && $expr->name->toString() === 'strlen') {
                    self::$count++;
                }

                return null;
            }
        };

        $hook::$count = 0;

        if ($taint) {
            $this->project_analyzer->trackTaintedInputs();
        }

        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;
        $config->throw_exception = false;
        $config->eventDispatcher->after_expression_checks[] = $hook::class;

        $dir = self::$src_dir_path;
        $files = [
            $dir . 'Base.php' => '<?php
                namespace App;

                \strlen("namespace level");

                class Base {
                    public string $name;

                    public function __construct() {
                        $this->name = "base";
                    }
                }',
            $dir . 'Children.php' => '<?php
                namespace App;

                final class FirstChild extends Base {
                    public function __construct() {
                        parent::__construct();
                    }
                }

                final class SecondChild extends Base {
                    public function __construct() {
                        parent::__construct();
                    }
                }',
        ];

        foreach ($files as $file_path => $contents) {
            $this->addFile($file_path, $contents);
        }

        $codebase->addFilesToAnalyze(array_combine(array_keys($files), array_keys($files)));
        $codebase->scanFiles();

        foreach (array_keys($files) as $file_path) {
            (new FileAnalyzer($this->project_analyzer, $file_path, $config->shortenFileName($file_path)))->analyze();
        }

        $this->assertSame(1, $hook::$count);
    }

    /**
     * The body of a function of an included file is analysed with its file, and at most once for all the files
     * including it when it reads the same from each of them
     *
     * @param list<string> $file_names
     * @param array<string, int> $counts
     */
    #[DataProvider('providerIncludersInFileOrders')]
    public function testBodiesOfAnIncludedFileAreAnalysedOnceForTheFilesIncludingIt(
        array $file_names,
        array $counts,
        bool $taint,
        string $include = 'require_once __DIR__ . "/library.php";',
        ?string $last_include = null,
    ): void {
        if ($taint) {
            $this->project_analyzer->trackTaintedInputs();
        }

        $hook = new class implements AfterExpressionAnalysisInterface {
            /** @var array<string, int> */
            public static array $counts = [];

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof FuncCall && $expr->name instanceof Name) {
                    self::$counts[$expr->name->toString()] = (self::$counts[$expr->name->toString()] ?? 0) + 1;
                }

                return null;
            }
        };

        $hook::$counts = [];
        $this->project_analyzer->getCodebase()->config->eventDispatcher->after_expression_checks[] = $hook::class;
        // it analyses again the bodies that are not
        IncludedBodies::$check = null;

        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'clean.php', '<?php
            ' . (in_array('clean.php', $file_names, true) ? $include : '') . '

            function clean(string $s): string {
                return $s;
            }
        ');
        $this->addFile($directory . 'library.php', '<?php
            require_once __DIR__ . "/clean.php";

            const LIMIT = 5 * 2;

            function shorten(string $s): string {
                global $prefix;

                return $prefix . substr($s, 0, LIMIT) . SUFFIX;
            }

            final class Text {
                public function getLength(string $s): int {
                    // the word constant, as required, in a comment or in a string reads none
                    return strlen(shorten(clean($s))) + ($s === "required" ? 1 : 0);
                }
            }
        ');

        foreach (['first', 'second', 'third'] as $name) {
            $this->addFile($directory . $name . '.php', '<?php
                const SUFFIX = "...";
                const NAME = "' . $name . '";
                $prefix = "' . $name . '";
                ' . ($name === 'third' ? $last_include ?? $include : $include) . '
                echo (new Text())->getLength($prefix);
            ');
        }

        $this->analyzeFilesInOrder($file_names);

        ksort($hook::$counts);
        $this->assertSame($counts, $hook::$counts);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: array<string, int>, 2: bool, 3?: string, 4?: string}>
     * @psalm-pure
     */
    public static function providerIncludersInFileOrders(): iterable
    {
        // only shorten() reads a variable of the files including it
        foreach (['' => false, ', with taints' => true] as $suffix => $taint) {
            yield 'included file first' . $suffix => [
                ['library.php', 'first.php', 'second.php', 'third.php'],
                ['clean' => 1, 'shorten' => 1, 'strlen' => 1, 'substr' => 2],
                $taint,
            ];
            yield 'included file last' . $suffix => [
                ['first.php', 'second.php', 'third.php', 'library.php'],
                ['clean' => 2, 'shorten' => 2, 'strlen' => 2, 'substr' => 2],
                $taint,
            ];
        }

        yield 'file declaring a function it calls last' => [
            ['library.php', 'first.php', 'clean.php'],
            ['clean' => 1, 'shorten' => 1, 'strlen' => 1, 'substr' => 2],
            false,
        ];

        // the scan doesn't know that the library is included: its own analysis is not kept
        yield 'path only the analysis knows' => [
            ['library.php', 'first.php', 'second.php', 'third.php'],
            ['clean' => 2, 'shorten' => 2, 'strlen' => 2, 'substr' => 2],
            false,
            '$library = "library.php"; require_once $library;',
        ];

        // which doesn't know either that clean() is declared for that file
        yield 'path only the analysis knows for one file' => [
            ['library.php', 'first.php', 'second.php', 'third.php'],
            ['clean' => 1, 'shorten' => 1, 'strlen' => 1, 'substr' => 2],
            false,
            'require_once __DIR__ . "/library.php";',
            '$library = "library.php"; require_once $library;',
        ];
    }

    /**
     * @param list<string> $file_names
     */
    #[DataProvider('providerIncludersGivingOtherThingsToAFunction')]
    public function testBodyOfAnIncludedFunctionIsAnalysedAgainWhenItReadsSomethingElse(
        string $body,
        string $includer,
        string $other_includer,
        string $expected_issue,
        array $file_names,
    ): void {
        $this->project_analyzer->getCodebase()->config->respect_include_once = true;

        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'title.php', '<?php $title = TITLE;');
        $this->addFile($directory . 'title_value.php', '<?php return TITLE;');
        $this->addFile($directory . 'constant.php', '<?php define("TITLE", $title);');
        $this->addFile($directory . 'library.php', '<?php
            function read(): void {
                ' . $body . '
            }
        ');
        $this->addFile($directory . 'includer.php', '<?php ' . $includer);
        $this->addFile($directory . 'other_includer.php', '<?php ' . $other_includer);

        $this->analyzeFilesInOrder($file_names);

        $this->assertContains($expected_issue, array_map(
            static fn(IssueData $issue): string => $issue->message,
            IssueBuffer::getIssuesDataForFile($directory . 'library.php'),
        ));
    }

    /**
     * @return iterable<string, array{string, string, string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerIncludersGivingOtherThingsToAFunction(): iterable
    {
        $cases = [
            'function' => [
                'echo strlen(getTitle());',
                'require_once __DIR__ . "/library.php"; function getTitle(): string { return "a"; }',
                'require_once __DIR__ . "/library.php"; /** @return list<int> */ function getTitle(): array { return []; }',
                'Argument 1 of strlen expects string, but list<int> provided',
            ],
            'constant' => [
                'echo strlen(TITLE);',
                'const TITLE = "a"; require_once __DIR__ . "/library.php";',
                'const TITLE = ["a"]; require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant read in a closure' => [
                '(static function (): void { echo strlen(TITLE); })();',
                'const TITLE = "a"; require_once __DIR__ . "/library.php";',
                'const TITLE = ["a"]; require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant read by its name' => [
                'echo strlen(constant("TITLE"));',
                'const TITLE = "a"; require_once __DIR__ . "/library.php";',
                'const TITLE = ["a"]; require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant read by the value of a class constant' => [
                'echo strlen((Names::READER)("TIT" . "LE")); } final class Names { public const READER = "constant";',
                '$name = "TITLE"; define($name, "a"); require_once __DIR__ . "/library.php";',
                '$name = "TITLE"; define($name, ["a"]); require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant read by a concatenated name' => [
                '$read = "const" . "ant"; echo strlen($read("TIT" . "LE"));',
                '$name = "TITLE"; define($name, "a"); require_once __DIR__ . "/library.php";',
                '$name = "TITLE"; define($name, ["a"]); require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant read by call_user_func()' => [
                'echo strlen(call_user_func("const" . "ant", "TIT" . "LE"));',
                '$name = "TITLE"; define($name, "a"); require_once __DIR__ . "/library.php";',
                '$name = "TITLE"; define($name, ["a"]); require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant read by a callback' => [
                'echo strlen(array_map("const" . "ant", ["TIT" . "LE"])[0]);',
                '$name = "TITLE"; define($name, "a"); require_once __DIR__ . "/library.php";',
                '$name = "TITLE"; define($name, ["a"]); require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'function called by a computed name' => [
                '$get = "get" . "Title"; echo strlen($get());',
                'require_once __DIR__ . "/library.php"; function getTitle(): string { return "a"; }',
                'require_once __DIR__ . "/library.php"; /** @return list<int> */ function getTitle(): array { return []; }',
                'Argument 1 of strlen expects string, but list<int> provided',
            ],
            'file included before, by a computed path' => [
                '$file = "/ti" . "tle.php"; require_once __DIR__ . $file; echo strlen($title);',
                'const TITLE = ["a"]; require_once __DIR__ . "/title.php"; require_once __DIR__ . "/library.php";',
                'const TITLE = ["a"]; require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant read by a file the body includes' => [
                'echo strlen(require __DIR__ . "/title_value.php");',
                'const TITLE = "a"; require_once __DIR__ . "/library.php";',
                'const TITLE = ["a"]; require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant the body may define too' => [
                'if (random_int(0, 1)) { define("TITLE", "b"); } echo strlen(constant("TITLE"));',
                'const TITLE = "a"; require_once __DIR__ . "/library.php";',
                'const TITLE = ["a"]; require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but possibly different type 'b'|list{'a'} provided",
            ],
            'constant declared after the include' => [
                'echo strlen(TITLE);',
                'require_once __DIR__ . "/library.php"; const TITLE = "a";',
                'require_once __DIR__ . "/library.php"; const TITLE = ["a"];',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'constant defined with a variable' => [
                'echo strlen(TITLE);',
                '$title = "a"; require_once __DIR__ . "/constant.php"; require_once __DIR__ . "/library.php";',
                '$title = ["a"]; require_once __DIR__ . "/constant.php"; require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
            'global' => [
                'global $title; echo strlen($title);',
                '$title = "a"; require_once __DIR__ . "/library.php";',
                '$title = new stdClass(); require_once __DIR__ . "/library.php";',
                'Argument 1 of strlen expects string, but stdClass provided',
            ],
            'class whose method includes the file' => [
                'echo (new Exception("a"))->message;',
                'final class Problem extends Exception {
                    public function load(): void { require_once __DIR__ . "/library.php"; }
                }',
                'final class Reader {
                    public function load(): void { require_once __DIR__ . "/library.php"; }
                }',
                'Cannot access protected property Exception::$message from context Reader',
            ],
            'file included before' => [
                'require_once __DIR__ . "/title.php"; echo strlen($title);',
                'const TITLE = ["a"]; require_once __DIR__ . "/title.php"; require_once __DIR__ . "/library.php";',
                'const TITLE = ["a"]; require_once __DIR__ . "/library.php";',
                "Argument 1 of strlen expects string, but list{'a'} provided",
            ],
        ];

        foreach ($cases as $name => $case) {
            yield $name => [...$case, ['library.php', 'includer.php', 'other_includer.php']];
            yield $name . ', other includer first' => [...$case, ['library.php', 'other_includer.php', 'includer.php']];
        }
    }

    /**
     * The issues of a file are the same whether or not the bodies it has are analysed again for the files including it
     *
     * @param list<string> $file_names
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerLibrariesOfOtherFiles')]
    public function testIssuesOfAnIncludedFile(string $library, array $file_names, array $expected_issues): void
    {
        // it analyses again the bodies that are not
        IncludedBodies::$check = null;

        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'library.php', '<?php ' . $library);
        foreach (['first', 'second'] as $name) {
            $file_path = $directory . $name . '.php';
            $this->addFile($file_path, '<?php require_once __DIR__ . "/library.php";');
            $this->project_analyzer->getCodebase()->scanner->addFilesToDeepScan([$file_path => $file_path]);
        }

        $this->assertSame($expected_issues, $this->analyzeFilesInOrder($file_names));
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     * @psalm-pure
     */
    public static function providerLibrariesOfOtherFiles(): iterable
    {
        yield 'type suggested by the methods for a property' => [
            'final class A {
                /** @var int */
                private $id = 0;
                public $x;
                public $y;
                public function setX(int $x): void { $this->x = $x; }
                public function setY(string $y): void { $this->y = $y; }
                public function getId(): int { return $this->id; }
            }',
            ['library.php', 'first.php', 'second.php'],
            [
                'library.php: MissingPropertyType@4',
                'library.php: MissingPropertyType@5',
            ],
        ];

        yield 'function of a later PHP version that a called function calls' => [
            'function a(): string { b(); return preg_last_error_msg(); }
            function b(): void { echo preg_last_error_msg(); }',
            ['library.php'],
            [
                'library.php: UndefinedFunction@1',
                'library.php: UndefinedFunction@2',
            ],
        ];
    }

    /**
     * What a body analysed for one file adds to the graph is kept when it is analysed for another
     *
     * @param list<string> $file_names
     */
    #[DataProvider('providerIncludersOfABodyWithTaints')]
    public function testTaintsOfABodyAreKeptForEachFileIncludingIt(array $file_names): void
    {
        $this->project_analyzer->trackTaintedInputs();

        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'library.php', '<?php
            function getCount(): string {
                global $count;

                return (string) $count;
            }

            function isKnown(array $request): bool {
                global $names;

                return in_array($request["name"], $names, true);
            }
        ');
        $include = 'require_once __DIR__ . "/library.php";';
        $this->addFile($directory . 'typed.php', '<?php $count = 1; $names = [(string) getenv("NAME")]; ' . $include);
        $this->addFile($directory . 'untyped.php', '<?php ' . $include);
        $this->addFile($directory . 'other_untyped.php', '<?php ' . $include);

        // IncludedBodies::$check fails for what is not in the graph
        $this->assertInstanceOf(Closure::class, IncludedBodies::$check);
        $this->analyzeFilesInOrder($file_names);
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function providerIncludersOfABodyWithTaints(): iterable
    {
        yield 'typed between' => [['untyped.php', 'typed.php', 'other_untyped.php']];
        yield 'typed first' => [['typed.php', 'untyped.php', 'other_untyped.php']];
    }

    public function testBodyReadsAConstantThroughAnAliasOfConstant(): void
    {
        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'library.php', '<?php
            use function constant as read_constant;

            $name = "TITLE";
            define($name, "ok");

            function read(): void {
                echo strlen(read_constant("TITLE"));
            }
        ');
        $this->addFile($directory . 'includer.php', '<?php require_once __DIR__ . "/library.php";');

        $this->assertSame([], $this->analyzeFilesInOrder(['library.php', 'includer.php']));
    }

    public function testBodyReadsAConstantWithoutNamingWhatReadsIt(): void
    {
        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'library.php', '<?php
            $name = "TITLE";
            define($name, "ok");

            final class Reader {
                private const READER = "constant";

                public function read(): int {
                    return strlen((self::READER)("TIT" . "LE"));
                }
            }
        ');
        $this->addFile($directory . 'includer.php', '<?php require_once __DIR__ . "/library.php";');

        $this->assertSame([], $this->analyzeFilesInOrder(['library.php', 'includer.php']));
    }

    public function testBodyOfAReloadedFileIsAnalysedAgain(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $library = (string) getcwd() . DIRECTORY_SEPARATOR . 'library.php';
        $includer = (string) getcwd() . DIRECTORY_SEPARATOR . 'includer.php';
        $this->addFile($library, '<?php function read(): void {}');
        $this->addFile($includer, '<?php $title = new stdClass(); require_once __DIR__ . "/library.php";');
        $this->assertSame([], $this->analyzeFilesInOrder(['library.php', 'includer.php']));

        $this->addFile($library, '<?php function read(): void { global $title; echo strlen($title); }');
        $codebase->reloadFiles($this->project_analyzer, [$library], true);

        $this->analyzeFilesInOrder(['includer.php']);
        $this->assertSame(['InvalidArgument'], array_map(
            static fn(IssueData $issue): string => $issue->type,
            IssueBuffer::getIssuesDataForFile($library),
        ));
    }

    /**
     * What reads the file including the code without IncludedBodies knowing it, as a plugin may, has the body analysed
     * for each file
     *
     * @param Closure(StatementsAnalyzer): string $read
     */
    #[DataProvider('providerReadsOfTheIncluder')]
    public function testBodyReadingItsIncluderDirectlyIsAnalysedForEachIncluder(Closure $read): void
    {
        $hook = new class implements AfterExpressionAnalysisInterface {
            /** @var ?Closure(StatementsAnalyzer): string */
            public static ?Closure $read = null;

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $source = $event->getStatementsSource();

                if (self::$read !== null
                    && $source instanceof StatementsAnalyzer
                    && $event->getExpr() instanceof FuncCall
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidArgument((self::$read)($source), new CodeLocation($source, $event->getExpr())),
                    );
                }

                return null;
            }
        };

        $hook::$read = $read;
        $this->project_analyzer->getCodebase()->config->eventDispatcher->after_expression_checks[] = $hook::class;

        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'library.php', '<?php
            function read(): int {
                return time();
            }
        ');

        foreach (['first', 'second', 'third'] as $name) {
            $this->addFile($directory . $name . '.php', '<?php
                $' . $name . ' = 1;
                require_once __DIR__ . "/library.php";
            ');
        }

        $this->analyzeFilesInOrder(['library.php', 'first.php', 'second.php', 'third.php']);

        $messages = array_map(
            static fn(IssueData $issue): string => $issue->message,
            IssueBuffer::getIssuesDataForFile($directory . 'library.php'),
        );
        $this->assertCount(4, $messages);
        $this->assertStringContainsString('first', $messages[1]);
        $this->assertStringContainsString('second', $messages[2]);
        $this->assertStringContainsString('third', $messages[3]);
    }

    /**
     * @return iterable<string, array{Closure(StatementsAnalyzer): string}>
     * @psalm-pure
     */
    public static function providerReadsOfTheIncluder(): iterable
    {
        yield 'path' => [static fn(StatementsAnalyzer $source): string => $source->getRootFilePath()];

        yield 'variables' => [
            static fn(StatementsAnalyzer $source): string => implode(
                ' ',
                array_keys($source->getFileAnalyzer()->context->vars_in_scope ?? []),
            ),
        ];

        yield 'variables of a copy of the scope' => [
            static function (StatementsAnalyzer $source): string {
                $context = $source->getFileAnalyzer()->context;

                return $context === null ? '' : implode(' ', array_keys((clone $context)->vars_in_scope));
            },
        ];

        yield 'path, while answering a question' => [
            static fn(StatementsAnalyzer $source): string => IncludedBodies::ask(
                'path',
                $source->getFileAnalyzer(),
                static fn(FileAnalyzer $_): string => $source->getRootFilePath(),
            ),
        ];
    }

    /**
     * The constructor of the parent reads the constants its file declares: they are known when a subclass follows
     * it, whichever file is analysed first.
     *
     * @param list<string> $file_names
     */
    #[DataProvider('providerParentAndChildOrders')]
    public function testConstantsOfAFollowedFileAreKnownWhicheverFileIsAnalysedFirst(array $file_names): void
    {
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'Base.php', '<?php
            namespace Shop;

            const MAX_ITEMS = 5;
            define("DEFAULT_CURRENCY", "EUR");

            class Base {
                public int $max_items;
                public string $currency;

                public function __construct() {
                    $this->max_items = MAX_ITEMS;
                    $this->currency = DEFAULT_CURRENCY;
                }
            }
        ');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php', '<?php
            namespace Shop;

            final class Child extends Base {
                public function __construct() {
                    parent::__construct();
                }
            }
        ');

        $this->assertSame([], $this->analyzeFilesInOrder($file_names));
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function providerParentAndChildOrders(): iterable
    {
        yield 'parent first' => [['Base.php', 'Child.php']];
        yield 'child first' => [['Child.php', 'Base.php']];
    }

    /**
     * A file that doesn't include the one declaring a constant only knows what the scan found: either value here, not
     * the one the analysis of the declaring file set last
     *
     * @param list<string> $file_names
     */
    #[DataProvider('providerConstantFileOrders')]
    public function testNamespaceConstantOfAnotherFileHasOneTypeWhicheverFileIsAnalysedFirst(array $file_names): void
    {
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'constants.php', '<?php
            namespace Settings;

            if (rand(0, 1) === 1) {
                define("Settings\\LIMIT", 10);
            } else {
                define("Settings\\LIMIT", "none");
            }
        ');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'reader.php', '<?php
            namespace App;

            function getLength(): int {
                return strlen(\Settings\LIMIT);
            }
        ');

        $this->assertSame(['reader.php: InvalidScalarArgument@5'], $this->analyzeFilesInOrder($file_names));
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function providerConstantFileOrders(): iterable
    {
        yield 'declaring file first' => [['constants.php', 'reader.php']];
        yield 'reading file first' => [['reader.php', 'constants.php']];
    }

    /**
     * PHP ignores the case of the namespace of a constant, not that of its own name
     *
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerConstantsReadInADifferentlyCasedNamespace')]
    public function testConstantReadInADifferentlyCasedNamespaceIsKnownWhicheverFileIsAnalysedFirst(
        string $constants,
        string $reader,
        array $expected_issues,
    ): void {
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'constants.php', $constants);
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'reader.php', $reader);

        foreach (self::providerConstantFileOrders() as $order => [$file_names]) {
            IssueBuffer::clear();
            NamespaceAnalyzer::clearCache();

            $this->assertSame($expected_issues, $this->analyzeFilesInOrder($file_names), $order);
        }
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerConstantsReadInADifferentlyCasedNamespace(): iterable
    {
        $declaration = '<?php
            namespace Foo;
            const VALUE = 1;';

        yield 'in a function' => [
            $declaration,
            '<?php
                namespace Bar;
                function f(): int { return \foo\VALUE; }',
            [],
        ];
        yield 'in top-level code' => [
            $declaration,
            '<?php
                namespace Bar;
                /** @psalm-check-type-exact $value = 1 */
                $value = \foo\VALUE;',
            [],
        ];
        yield 'with the wrong type' => [
            $declaration,
            '<?php
                namespace Bar;
                echo strlen(\foo\VALUE);',
            ['reader.php: InvalidScalarArgument@3'],
        ];
        yield 'imported' => [
            $declaration,
            '<?php
                namespace Bar;
                use const foo\VALUE;
                /** @psalm-check-type-exact $value = 1 */
                $value = VALUE;',
            [],
        ];
        yield 'given to constant()' => [
            $declaration,
            '<?php
                namespace Bar;
                /** @psalm-check-type-exact $value = 1 */
                $value = constant("foo\\\\VALUE");',
            [],
        ];
        yield 'defined with define()' => [
            '<?php
                define("Foo\\\\VALUE", 1);',
            '<?php
                namespace Bar;
                /** @psalm-check-type-exact $value = 1 */
                $value = \foo\VALUE;',
            [],
        ];
        yield 'instead of the global constant of that name' => [
            '<?php
                namespace Foo { const VALUE = 1; }
                namespace { const VALUE = "global"; }',
            '<?php
                namespace foo;
                /** @psalm-check-type-exact $value = 1 */
                $value = VALUE;',
            [],
        ];
        yield 'by the value of a class constant' => [
            $declaration,
            '<?php
                namespace Bar;
                final class C { public const VALUES = [\foo\VALUE]; }
                /** @psalm-check-type-exact $value = 1 */
                $value = C::VALUES[0];',
            [],
        ];
        yield 'by the value of a constant' => [
            $declaration,
            '<?php
                namespace Bar;
                const COPY = \foo\VALUE;
                function f(): int { return COPY; }',
            [],
        ];
        yield 'whose value is the constant of a class scanned later' => [
            '<?php
                namespace Foo;
                const VALUE = \Bar\Later::ONE;',
            '<?php
                namespace Bar;
                final class Later { public const ONE = 1; }
                function f(): int { return \foo\VALUE; }',
            [],
        ];
        yield 'before the global constant of that name is declared' => [
            $declaration,
            '<?php
                namespace foo { echo VALUE; }
                namespace { const VALUE = 2; }',
            [],
        ];
        yield 'deprecated' => [
            '<?php
                namespace Foo;
                /** @deprecated */
                const VALUE = 1;',
            '<?php
                namespace Bar;
                echo \foo\VALUE;',
            ['reader.php: DeprecatedConstant@3'],
        ];
        yield 'in docblock types' => [
            $declaration,
            '<?php
                namespace Bar;
                /**
                 * @param \FOO\VALUE $value
                 * @param \FOO\VAL* $wildcard
                 */
                function f(int $value, int $wildcard): void {
                    /** @psalm-check-type-exact $value = 1 */
                    /** @psalm-check-type-exact $wildcard = 1 */
                }',
            [],
        ];
        yield 'before the file itself defines it if needed' => [
            $declaration,
            '<?php
                echo \foo\VALUE;
                if (!defined("Foo\\\\VALUE")) {
                    define("Foo\\\\VALUE", 1);
                }',
            [],
        ];
        yield 'checked with defined() before the file defines it' => [
            '<?php',
            '<?php
                if (defined("foo\\\\ONE")) { echo \Foo\ONE; }
                if (defined("Foo\\\\TWO")) { echo \foo\TWO; }
                echo \foo\THREE;
                define("Foo\\\\ONE", 1);
                define("Foo\\\\TWO", 1);
                define("Foo\\\\THREE", 1);',
            ['reader.php: UndefinedConstant@4'],
        ];
        yield 'by the value of a constant in a docblock type' => [
            $declaration,
            '<?php
                namespace Bar;
                const COPY = \foo\VALUE;
                /** @param COPY $value */
                function f(int $value): void {
                    /** @psalm-check-type-exact $value = 1 */
                }',
            [],
        ];
        yield 'checked with defined()' => [
            $declaration,
            '<?php
                namespace Bar;
                function f(): int { return defined("foo\\\\VALUE") ? \foo\VALUE : 2; }',
            [],
        ];
        yield 'by another name in another case' => [
            $declaration,
            '<?php
                namespace Bar;
                echo \foo\Value;',
            ['reader.php: UndefinedConstant@3', 'reader.php: MixedArgument@3'],
        ];
        yield 'defined with a leading backslash, which no fetch reads' => [
            '<?php
                define("\\\\Foo\\\\VALUE", 1);',
            '<?php
                namespace Bar;
                echo \foo\VALUE;',
            ['reader.php: UndefinedConstant@3', 'reader.php: MixedArgument@3'],
        ];
    }

    public function testConstantOfAStubReadInADifferentlyCasedNamespace(): void
    {
        $stub = (string) getcwd() . DIRECTORY_SEPARATOR . 'constants.phpstub';
        $this->addFile($stub, '<?php
            namespace Foo;
            const VALUE = 1;');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'reader.php', '<?php
            namespace Bar;
            function f(): int { return \foo\VALUE; }');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->addStubFile($stub);
        $codebase->config->visitStubFiles($codebase);

        $this->assertSame([], $this->analyzeFilesInOrder(['reader.php']));
    }

    public function testNamespaceConstantThatOnlyTheAnalysisOfAnotherFileFindsStaysKnown(): void
    {
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'constants.php', '<?php
            namespace Settings;

            $name = "Settings\\\\LIMIT";
            define($name, 10);
        ');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'reader.php', '<?php
            namespace App;

            function getLimit(): int {
                return \Settings\LIMIT;
            }
        ');

        $this->assertSame([], $this->analyzeFilesInOrder(['constants.php', 'reader.php']));
    }

    /**
     * A method with a parameter whose native type names an unknown class is not analyzed, and it must not be the first
     * analysis of it only: a class analyzed again (when another file includes it) has to be skipped the same way, or
     * the issues depend on which files a process analyzed before. An unknown class in a docblock type skips nothing,
     * in both analyses too.
     */
    #[DataProvider('providerMethodWithUnknownClassInType')]
    public function testMethodWithUnknownClassInTypeIsAnalyzedTheSameWayAgain(
        string $method_header,
        string $return,
        string $type_issue,
        string $body_issue,
    ): void {
        $class_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'file1.php';
        $includer_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile($class_file, '<?php
            class Foo {
                ' . $method_header . ' {
                    missing_function();
                    ' . $return . '
                }
            }
        ');
        $this->addFile($includer_file, '<?php
            require_once __DIR__ . "/file1.php";
        ');

        $this->assertSame(
            [$type_issue, $body_issue],
            $this->analyzeFilesInOrder(['file1.php', 'file2.php']),
        );
    }

    /**
     * @return array<string, array{string, string, string, string}>
     * @psalm-pure
     */
    public static function providerMethodWithUnknownClassInType(): array
    {
        return [
            'nativeParamType' => [
                'public function bar(Unknown $a): void',
                '',
                'file1.php: UndefinedClass@3',
                'file1.php: UnanalyzedCode@4',
            ],
            'docblockParamType' => [
                '/** @param Unknown $a */ public function bar($a): void',
                '',
                'file1.php: UndefinedDocblockClass@3',
                'file1.php: UndefinedFunction@4',
            ],
            'returnType' => [
                '/** @return list<Unknown> */ public function bar(): array',
                'return [];',
                'file1.php: UndefinedDocblockClass@3',
                'file1.php: UndefinedFunction@4',
            ],
        ];
    }

    /**
     * A type declared outside the project is checked at each call, and each of its issues is reported once, at the
     * earliest call, whichever file is analysed first
     *
     * @param Config::REPORT_ERROR|Config::REPORT_INFO $reporting_level
     * @param list<string> $file_names
     */
    #[DataProvider('providerReportingLevelsInFileOrders')]
    public function testUnknownClassInExternalReturnTypeIsReportedAtTheEarliestCall(
        string $reporting_level,
        array $file_names,
    ): void {
        $this->project_analyzer->getCodebase()->config->setCustomErrorLevel('UndefinedDocblockClass', $reporting_level);
        $this->addLibrary();
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'first_caller.php', '<?php
            function first(Library $library): void {
                Library::staticMethod();
                Library::staticMethod();
                $library->method();
                $library->method();
                func();
                func();
                missing_function();
                missing_function();
            }
        ');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'second_caller.php', '<?php
            function second(Library $library): void {
                Library::staticMethod();
                $library->method();
                func();
            }
        ');

        $this->assertSame(
            [
                'first_caller.php: UndefinedDocblockClass@3',
                'first_caller.php: UndefinedDocblockClass@5',
                'first_caller.php: UndefinedDocblockClass@7',
                'first_caller.php: UndefinedFunction@9',
                'first_caller.php: UndefinedFunction@10',
            ],
            $this->analyzeFilesInOrder($file_names),
        );
        $this->assertSame($reporting_level === Config::REPORT_ERROR ? 5 : 2, IssueBuffer::getErrorCount());
    }

    /**
     * A call whose issue is suppressed, or that a class_exists() check guards, doesn't take part: the earliest of
     * the other calls reports it, whichever file is analysed first
     *
     * @param list<string> $file_names
     */
    #[DataProvider('providerExcludedCallsInFileOrders')]
    public function testExcludedCallDoesNotHideTheUnknownClassAtTheOtherCalls(string $excluded_call, array $file_names): void
    {
        $this->addLibrary();
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'first_caller.php', '<?php
            ' . $excluded_call . '
        ');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'second_caller.php', '<?php
            function second(): void {
                Library::staticMethod();
            }
        ');

        $this->assertSame(
            ['second_caller.php: UndefinedDocblockClass@3'],
            $this->analyzeFilesInOrder($file_names),
        );
    }

    /**
     * The autoloader loads the functions of a package: the guarded ones of the project are not declared
     */
    public function testGuardedFunctionThatTheAutoloaderDefined(): void
    {
        $name = 'psalm_test_function_of_a_package';
        self::loadCodeOfAPackage(
            '<?php
                function ' . $name . '(): int { return 1; }
                function ' . $name . '_2(): int { return 1; }
                function ' . $name . '_3(): int { return 1; }',
        );
        $this->project_analyzer->getCodebase()->config->collectPredefinedFunctions();

        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile(
            $directory . 'guarded.php',
            '<?php
                if (!function_exists("' . $name . '")) {
                    function ' . $name . '(): string { return "a"; }
                }
                if (function_exists("\\\\' . strtoupper($name) . '_2")) {
                } else {
                    function ' . $name . '_2(): string { return "a"; }
                }
                if (!function_exists("' . $name . '_3") && PHP_VERSION_ID >= 70000) {
                    function ' . $name . '_3(): string { return "a"; }
                }',
        );
        $this->addFile($directory . 'unguarded.php', '<?php function ' . $name . '(): int { return 2; }');

        $this->assertSame(
            ['unguarded.php: DuplicateFunction@1'],
            $this->analyzeFilesInOrder(['guarded.php', 'unguarded.php']),
        );
    }

    /**
     * The guarded function is the one the autoloader loaded
     */
    public function testGuardedFunctionOfTheFileThatTheAutoloaderLoaded(): void
    {
        $code = '<?php
            if (!function_exists("psalm_test_guarded_function_of_the_project")) {
                function psalm_test_guarded_function_of_the_project(): int { return "a"; }
            }';
        $path = self::loadCodeOfAPackage($code);
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->collectPredefinedFunctions();

        $this->addFile($path, $code);
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidReturnStatement');
        $this->analyzeFile($path, new Context());
    }

    /**
     * Psalm runs with the function of a package that the project doesn't require (see
     * Config::collectPredefinedFunctions()): the project declares its own
     */
    public function testGuardedFunctionThatOnlyPsalmHas(): void
    {
        $name = 'psalm_test_function_that_only_psalm_has';
        self::loadCodeOfAPackage('<?php function ' . $name . '(): int { return 1; }');

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'guarded.php',
            '<?php
                if (!function_exists("' . $name . '")) {
                    function ' . $name . '(): string { return 1; }
                }',
        );

        $this->assertSame(
            ['guarded.php: InvalidReturnStatement@3', 'guarded.php: InvalidReturnType@3'],
            $this->analyzeFilesInOrder(['guarded.php']),
        );
    }

    /**
     * An edit of the file that the function was loaded from may remove it (see Config::forgetPredefinedFunctions())
     */
    public function testGuardedFunctionThatAnotherFileOfTheProjectDefined(): void
    {
        $name = 'psalm_test_function_of_another_file_of_the_project';
        self::loadCode((string) tempnam(sys_get_temp_dir(), 'psalm'), '<?php function ' . $name . '(): void {}');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->collectPredefinedFunctions();

        $path = (string) getcwd() . DIRECTORY_SEPARATOR . 'guarded.php';
        $this->addFile(
            $path,
            '<?php if (!function_exists("' . $name . '")) { function ' . $name . '(): void {} }',
        );
        $this->analyzeFilesInOrder(['guarded.php']);

        $this->assertArrayHasKey($name, $codebase->file_storage_provider->get($path)->functions);
    }

    public function testGuardedFunctionOfAStubThatTheAutoloaderDefined(): void
    {
        $name = 'psalm_test_function_that_a_stub_describes';
        self::loadCodeOfAPackage('<?php function ' . $name . '(): array { return []; }');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->collectPredefinedFunctions();

        $path = (string) getcwd() . DIRECTORY_SEPARATOR . 'helpers.phpstub';
        $this->addFile(
            $path,
            '<?php
                if (!function_exists("' . $name . '")) {
                    /** @return list<int> */
                    function ' . $name . '(): array {}
                }',
        );
        $codebase->register_stub_files = true;
        $codebase->scanner->addFilesToDeepScan([$path => $path]);
        $codebase->scanFiles();
        $codebase->register_stub_files = false;

        $this->assertSame(
            'list<int>',
            $codebase->file_storage_provider->get($path)->functions[$name]->return_type?->getId(),
        );
    }

    /**
     * @return string the path the code was loaded from
     */
    private static function loadCodeOfAPackage(string $code): string
    {
        $directory = (string) tempnam(sys_get_temp_dir(), 'psalm');
        unlink($directory);
        mkdir($directory . '/vendor', 0777, true);

        try {
            return self::loadCode($directory . '/vendor/functions.php', $code);
        } finally {
            rmdir($directory . '/vendor');
            rmdir($directory);
        }
    }

    /**
     * @return string the path the code was loaded from
     */
    private static function loadCode(string $path, string $code): string
    {
        file_put_contents($path, $code);
        $path = (string) realpath($path);

        try {
            /** @psalm-suppress UnresolvableInclude */
            require_once $path;
        } finally {
            unlink($path);
        }

        return $path;
    }

    /**
     * The caller can't fix a type declared outside the project, so its issues say where it is written
     */
    public function testIssueOfAnExternalReturnTypeNamesWhereTheTypeIsDeclared(): void
    {
        $library_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'models.php';
        $this->addFile($library_file, '<?php
            class Model {}

            /**
             * @template TKey of array-key
             * @template TModel of Model
             */
            final class Models {
                /** @return Models<TKey, int> */
                public function ids(): Models {
                    return new Models();
                }

                /** @return Models<int, string> */
                public static function allNames(): Models {
                    return new Models();
                }
            }

            /** @return Unknown */
            function findUnknown() { return 1; }
        ');
        $this->project_analyzer->getCodebase()->scanner->addFilesToDeepScan([$library_file => $library_file]);
        $caller_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'caller.php';
        $this->addFile($caller_file, '<?php
            /** @param Models<int, Model> $models */
            function f(Models $models): void {
                $models->ids();
                Models::allNames();
                findUnknown();
            }
        ');

        $this->analyzeFilesInOrder(['caller.php']);

        $this->assertSame(
            [
                'InvalidTemplateParam: Extended template param TModel of Models<int, int> expects type Model, type int'
                    . ' given (the return type of Models::ids(), declared in models.php:9:29)',
                'InvalidTemplateParam: Extended template param TModel of Models<int, string> expects type Model,'
                    . ' type string given (the return type of Models::allNames(), declared in models.php:14:29)',
                'UndefinedDocblockClass: Docblock-defined class, interface or enum named Unknown does not exist'
                    . ' (the return type of findUnknown(), declared in models.php:20:25)',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($caller_file),
            ),
        );
    }

    /**
     * The issue of a return type declared outside the project is reported once, whichever class the method is called
     * on: the note names the method the type belongs to
     */
    public function testIssueOfAnInheritedExternalReturnTypeIsReportedOnceAndNamesTheMethodDeclaringIt(): void
    {
        $library_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'library.php';
        $this->addFile($library_file, '<?php
            abstract class Base {
                /** @return Unknown */
                public function get() { return 1; }
            }
            final class ChildA extends Base {}
            final class ChildB extends Base {}

            interface Getter {
                /** @return Unknown2 */
                public function fetch();
            }
            final class Impl implements Getter {
                public function fetch() { return 1; }
            }

            trait Shared {
                /** @return Unknown3 */
                public function shared() { return 1; }
            }
            final class UsesA { use Shared; }
            final class UsesB { use Shared; }
        ');
        $this->project_analyzer->getCodebase()->scanner->addFilesToDeepScan([$library_file => $library_file]);
        $caller_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'caller.php';
        $this->addFile($caller_file, '<?php
            function f(ChildA $a, ChildB $b, Getter $g, Impl $i, UsesA $ua, UsesB $ub): void {
                $a->get();
                $b->get();
                $g->fetch();
                $i->fetch();
                $ua->shared();
                $ub->shared();
            }

            final class Mine extends Base {
                public function m(): void {
                    $this->get();
                    parent::get();
                }
            }
        ');

        $this->analyzeFilesInOrder(['caller.php']);

        $this->assertSame(
            [
                'UndefinedDocblockClass: Docblock-defined class, interface or enum named Unknown does not exist'
                    . ' (the return type of Base::get(), declared in library.php:3:29)',
                'UndefinedDocblockClass: Docblock-defined class, interface or enum named Unknown2 does not exist'
                    . ' (the return type of Getter::fetch(), declared in library.php:10:29)',
                'UndefinedDocblockClass: Docblock-defined class, interface or enum named Unknown3 does not exist'
                    . ' (the return type of Shared::shared(), declared in library.php:18:29)',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($caller_file),
            ),
        );
    }

    /**
     * The body of a polyfill is checked against its own signature, whether or not another file used the native
     * function before. The file that includes it calls the native function if the analysed version has it.
     *
     * @param list<string> $file_names
     */
    #[DataProvider('providerPolyfillsInFileOrders')]
    public function testPolyfillOfANativeFunctionInAnIncludedFile(
        string $polyfill,
        string $first_caller,
        string $second_caller,
        string $php_version,
        array $file_names,
    ): void {
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $this->project_analyzer->getCodebase()->config->setCustomErrorLevel(
            'DuplicateFunction',
            Config::REPORT_SUPPRESS,
        );
        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'polyfill.php', '<?php ' . $polyfill);
        $this->addFile($directory . 'first_caller.php', '<?php
            require_once __DIR__ . "/polyfill.php";
            ' . $first_caller);
        $this->addFile($directory . 'second_caller.php', '<?php ' . $second_caller);

        $this->analyzeFilesInOrder($file_names);

        foreach (['polyfill.php', 'first_caller.php'] as $file_name) {
            $this->assertSame([], array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($directory . $file_name),
            ));
        }
    }

    /**
     * @return iterable<string, array{string, string, string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerPolyfillsInFileOrders(): iterable
    {
        $polyfills = [
            'function of the analysed version' => [
                'if (!is_callable("ctype_alpha")) {
                    /**
                     * @param string $s
                     * @return string|bool
                     */
                    function ctype_alpha($s) { return $s; }
                }',
                'function isAlpha(string $s): bool { return (ctype_alpha(...))($s); }',
                '$b = ctype_alpha("a");',
                '8.1',
            ],
            'function of a later version' => [
                'if (!function_exists("array_last")) {
                    /**
                     * @template T
                     * @param non-empty-list<T> $items
                     * @return T
                     */
                    function array_last(array $items) { return $items[count($items) - 1]; }
                }',
                'function lastItem(): int { return array_last([1, 2]); }',
                '$b = array_last([1]);',
                '8.1',
            ],
            'conditional type in the body' => [
                'if (!is_callable("ctype_alpha")) {
                    /**
                     * @param string|int $mine
                     * @return ($mine is string ? string : int)
                     */
                    function ctype_alpha($mine) {
                        /** @var ($mine is string ? string : int) $result */
                        $result = $mine;
                        return $result;
                    }
                }',
                'function isAlpha(string $s): bool { return ctype_alpha($s); }',
                '$b = ctype_alpha("a");',
                '8.1',
            ],
            'function the including file declares too' => [
                'if (!is_callable("ctype_alpha")) {
                    /**
                     * @param string $s
                     * @return string
                     */
                    function ctype_alpha($s) { return $s; }
                }',
                'if (!is_callable("ctype_alpha")) {
                    /**
                     * @param string $s
                     * @return int
                     */
                    function ctype_alpha($s) { return strlen($s); }
                }',
                '$b = ctype_alpha("a");',
                '8.1',
            ],
        ];

        foreach ($polyfills as $name => $polyfill) {
            foreach (self::providerFileOrders() as $order => [$file_names]) {
                yield $name . ', ' . $order => [...$polyfill, $file_names];
            }
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function providerFileOrders(): iterable
    {
        yield 'first caller first' => [['first_caller.php', 'second_caller.php']];
        yield 'second caller first' => [['second_caller.php', 'first_caller.php']];
    }

    /**
     * @return iterable<string, array{Config::REPORT_ERROR|Config::REPORT_INFO, list<string>}>
     * @psalm-pure
     */
    public static function providerReportingLevelsInFileOrders(): iterable
    {
        foreach ([Config::REPORT_ERROR, Config::REPORT_INFO] as $reporting_level) {
            foreach (self::providerFileOrders() as $order => [$file_names]) {
                yield $reporting_level . ', ' . $order => [$reporting_level, $file_names];
            }
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerExcludedCallsInFileOrders(): iterable
    {
        $excluded_calls = [
            'suppressed' => '/** @psalm-suppress UndefinedDocblockClass */
                function first(): void {
                    Library::staticMethod();
                }',
            'class_exists' => 'function first(): void {
                    if (class_exists(Unknown::class)) {
                        Library::staticMethod();
                    }
                }',
        ];

        foreach ($excluded_calls as $name => $excluded_call) {
            foreach (self::providerFileOrders() as $order => [$file_names]) {
                yield $name . ', ' . $order => [$excluded_call, $file_names];
            }
        }
    }

    /**
     * Adds a file outside the analysed ones, as the code in vendor/ is
     */
    private function addLibrary(): void
    {
        $library_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'library.php';

        $this->addFile($library_file, '<?php
            class Library {
                /** @return Unknown */
                public static function staticMethod() { return 1; }

                /** @return Unknown */
                public function method() { return 1; }
            }

            /** @return Unknown */
            function func() { return 1; }
        ');
        $this->project_analyzer->getCodebase()->scanner->addFilesToDeepScan([$library_file => $library_file]);
    }

    /**
     * @param list<string> $file_names the files of the working directory to analyse, in that order
     * @return list<string> the issues of the analysis, as "file: type@line", by file
     */
    private function analyzeFilesInOrder(array $file_names): array
    {
        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;
        $config->throw_exception = false;

        foreach ($file_names as $file_name) {
            $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . $file_name;
            $codebase->scanner->addFilesToDeepScan([$file_path => $file_path]);
            $codebase->addFilesToAnalyze([$file_path => $file_path]);
        }

        $codebase->scanFiles();

        foreach ($file_names as $file_name) {
            $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . $file_name;
            (new FileAnalyzer($this->project_analyzer, $file_path, $config->shortenFileName($file_path)))->analyze();
        }

        $sorted_file_names = $file_names;
        sort($sorted_file_names);
        $issues = [];

        foreach ($sorted_file_names as $file_name) {
            foreach (IssueBuffer::getIssuesDataForFile((string) getcwd() . DIRECTORY_SEPARATOR . $file_name) as $issue) {
                $issues[] = $file_name . ': ' . $issue->type . '@' . $issue->line_from;
            }
        }

        return $issues;
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerStrictTypesOfIncludedFiles')]
    public function testStrictTypesAppliesPerFile(string $includer, string $included, array $expected_issues): void
    {
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php', $includer);
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php', $included);

        $this->assertSame($expected_issues, $this->analyzeFilesInOrder(['main.php', 'inc.php']));
    }

    /**
     * @return iterable<string, array{includer: string, included: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerStrictTypesOfIncludedFiles(): iterable
    {
        yield 'strict includer, non-strict included file' => [
            'includer' => '<?php
                declare(strict_types=1);

                require __DIR__ . "/inc.php";',
            'included' => '<?php
                strlen(5);',
            'expected_issues' => ['inc.php: InvalidScalarArgument@2'],
        ];

        yield 'non-strict includer, strict included file' => [
            'includer' => '<?php
                require __DIR__ . "/inc.php";',
            'included' => '<?php
                declare(strict_types=1);

                strlen(5);',
            'expected_issues' => ['inc.php: InvalidArgument@4'],
        ];

        yield 'non-strict includer stays non-strict after a strict included file' => [
            'includer' => '<?php
                require __DIR__ . "/inc.php";

                strlen(5);',
            'included' => '<?php
                declare(strict_types=1);',
            'expected_issues' => ['main.php: InvalidScalarArgument@4'],
        ];

        yield 'strict includer stays strict after a non-strict included file' => [
            'includer' => '<?php
                declare(strict_types=1);

                require __DIR__ . "/inc.php";

                strlen(5);',
            'included' => '<?php
                echo 1;',
            'expected_issues' => ['main.php: InvalidArgument@6'],
        ];
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerIncludedFileInTheScopeOfItsIncluder')]
    public function testIncludedFileRunsInTheScopeOfItsIncluder(
        string $includer,
        string $included,
        array $expected_issues,
    ): void {
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php', $includer);
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php', $included);

        $this->assertSame($expected_issues, $this->analyzeIncluder());
    }

    /**
     * @return iterable<string, array{includer: string, included: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerIncludedFileInTheScopeOfItsIncluder(): iterable
    {
        yield 'type returned from a namespace' => [
            'includer' => '<?php
                $x = require __DIR__ . "/inc.php";
                strlen($x);',
            'included' => '<?php
                namespace A;

                return 1;',
            'expected_issues' => ['main.php: InvalidScalarArgument@3'],
        ];

        yield 'type returned from a namespace with braces' => [
            'includer' => '<?php
                $x = require __DIR__ . "/inc.php";
                strlen($x);',
            'included' => '<?php
                namespace A {
                    return 1;
                }',
            'expected_issues' => ['main.php: InvalidScalarArgument@3'],
        ];

        yield 'types returned from the branches of a file' => [
            'includer' => '<?php
                $x = require __DIR__ . "/inc.php";
                if ($x === false) {
                    exit;
                }
                echo count($x);',
            'included' => '<?php
                if (rand(0, 1)) {
                    return false;
                }

                return [1];',
            'expected_issues' => [],
        ];

        yield 'every branch of the file returns' => [
            'includer' => '<?php
                echo (require __DIR__ . "/inc.php") . "!";',
            'included' => '<?php
                if (rand(0, 1)) {
                    return "a";
                } else {
                    return "b";
                }',
            'expected_issues' => [],
        ];

        yield 'file whose end is reached after a return' => [
            'includer' => '<?php
                $x = require __DIR__ . "/inc.php";',
            'included' => '<?php
                if (rand(0, 1)) {
                    return "a";
                }',
            'expected_issues' => ['main.php: MixedAssignment@2'],
        ];

        yield 'return after an exit is not reached' => [
            'includer' => '<?php
                $x = require __DIR__ . "/inc.php";',
            'included' => '<?php
                exit;
                return 1;',
            'expected_issues' => ['main.php: MixedAssignment@2'],
        ];

        yield 'a return that is not analysed gives mixed' => [
            'includer' => '<?php
                $x = require __DIR__ . "/inc.php";
                echo is_object($x) ? 1 : 2;',
            'included' => '<?php
                if (rand(0, 1)) {
                    return Missing::create();
                }

                return "a";',
            'expected_issues' => ['main.php: MixedAssignment@2', 'inc.php: UndefinedClass@3'],
        ];

        yield 'return discarded by a finally that throws' => [
            'includer' => '<?php
                echo strlen(require __DIR__ . "/inc.php");',
            'included' => '<?php
                try {
                    try {
                        return [];
                    } finally {
                        throw new RuntimeException();
                    }
                } catch (RuntimeException $e) {
                }

                return "ok";',
            'expected_issues' => [],
        ];

        yield 'return replaced by the one of a finally' => [
            'includer' => '<?php
                echo strlen(require __DIR__ . "/inc.php");',
            'included' => '<?php
                try {
                    return [];
                } finally {
                    return "ok";
                }',
            'expected_issues' => ['inc.php: DeprecatedSyntax@5'],
        ];

        yield 'return kept by a finally that does not leave' => [
            'includer' => '<?php
                echo strlen(require __DIR__ . "/inc.php");',
            'included' => '<?php
                try {
                    return [];
                } finally {
                    echo 1;
                }',
            'expected_issues' => ['main.php: InvalidArgument@2'],
        ];

        yield 'types returned from two namespaces' => [
            'includer' => '<?php
                echo strlen(require __DIR__ . "/inc.php");',
            'included' => '<?php
                namespace A {
                    if (rand(0, 1)) {
                        return "a";
                    }
                }

                namespace B {
                    return "b";
                }',
            'expected_issues' => [],
        ];

        yield 'type of the @var of a return' => [
            'includer' => '<?php
                echo implode("", require __DIR__ . "/inc.php");',
            'included' => '<?php
                /** @var list<string> */
                return json_decode("[]", true);',
            'expected_issues' => [],
        ];

        yield 'return without a value gives null' => [
            'includer' => '<?php
                $x = require __DIR__ . "/inc.php";
                echo $x ?? "a";',
            'included' => '<?php
                return;',
            'expected_issues' => ['main.php: TypeDoesNotContainType@3'],
        ];

        yield 'variables are unknown after an included namespace is not analysed' => [
            'includer' => '<?php
                require __DIR__ . "/inc.php";
                print_r($a);',
            'included' => '<?php
                namespace A;

                $b = Missing::create();
                $a = 1;',
            'expected_issues' => ['inc.php: UndefinedClass@4', 'inc.php: UnanalyzedCode@5'],
        ];

        yield 'global in a namespace included from a function' => [
            'includer' => '<?php
                $g = 1;
                function f(): void {
                    require __DIR__ . "/inc.php";
                }',
            'included' => '<?php
                namespace A;

                global $g;
                print_r($g);',
            'expected_issues' => [],
        ];

        yield 'global used by a file whose value a function returns' => [
            'includer' => '<?php
                $db = "x";
                function f(): int {
                    return require __DIR__ . "/inc.php";
                }',
            'included' => '<?php
                global $db;
                return $db;',
            'expected_issues' => ['main.php: InvalidReturnStatement@4', 'main.php: InvalidReturnType@3'],
        ];

        yield 'global used by a file a ternary includes in a function' => [
            'includer' => '<?php
                function f(bool $b): void {
                    require $b ? __DIR__ . "/inc.php" : __DIR__ . "/inc.php";
                }',
            'included' => '<?php
                global $g;
                print_r($g);',
            'expected_issues' => [],
        ];

        yield 'variable of a file with a method declared twice' => [
            'includer' => '<?php
                $rows = [];
                require __DIR__ . "/inc.php";
                print_r($x);
                print_r($rows["a"]);',
            'included' => '<?php
                class A {
                    public function m(): void {}
                    public function m(): void {}
                }
                $x = 1;',
            'expected_issues' => ['inc.php: DuplicateMethod@4'],
        ];

        yield 'function of a file named by a concatenated relative path' => [
            'includer' => '<?php
                require "inc" . ".php";
                foo();',
            'included' => '<?php
                function foo(): void {}',
            'expected_issues' => [],
        ];

        yield 'function of a file whose path is built with dirname() in another case' => [
            'includer' => '<?php
                require DirName(__FILE__, 1) . "/inc.php";
                foo();',
            'included' => '<?php
                function foo(): void {}',
            'expected_issues' => [],
        ];

        yield 'parameter named like a global' => [
            'includer' => '<?php
                function f(string $argv): int {
                    require __DIR__ . "/inc.php";
                    return strlen($argv);
                }',
            'included' => '<?php
                echo 1;',
            'expected_issues' => [],
        ];

        yield 'variable named like a global' => [
            'includer' => '<?php
                $argv = "a";
                require __DIR__ . "/inc.php";
                echo strlen($argv);',
            'included' => '<?php
                echo 1;',
            'expected_issues' => [],
        ];

        yield 'globals are not in the scope of a function' => [
            'includer' => '<?php
                function f(): void {
                    require __DIR__ . "/inc.php";
                }',
            'included' => '<?php
                print_r($argv);',
            'expected_issues' => ['inc.php: UndefinedVariable@2'],
        ];
    }

    /**
     * Psalm knows neither what a file it doesn't analyse reads in the scope including it, nor what it writes there
     *
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerIncludesOfCodeThatIsNotAnalysed')]
    public function testCodeThatIsNotAnalysedMayUseTheScopeOfItsIncluder(
        string $includer,
        string $included,
        array $expected_issues,
        bool $ignore_include_side_effects = false,
        bool $included_is_analysed = true,
    ): void {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->reportUnusedVariables();
        $codebase->config->ignore_include_side_effects = $ignore_include_side_effects;

        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php', $includer);
        $included_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php';
        $this->addFile($included_path, $included);

        if (!$included_is_analysed) {
            $codebase->scanner->addFilesToShallowScan([$included_path => $included_path]);
        }

        $this->assertSame($expected_issues, $this->analyzeIncluder($included_is_analysed));
    }

    /**
     * @return iterable<string, array{
     *     includer: string,
     *     included: string,
     *     expected_issues: list<string>,
     *     ignore_include_side_effects?: bool,
     *     included_is_analysed?: bool,
     * }>
     * @psalm-pure
     */
    public static function providerIncludesOfCodeThatIsNotAnalysed(): iterable
    {
        yield 'ignored side effects' => [
            'includer' => '<?php
                function f(): void {
                    $title = "a";
                    $rows = [];
                    require __DIR__ . "/inc.php";
                    print_r($rows["a"]);
                }',
            'included' => '<?php
                $rows["a"] = $title;',
            'expected_issues' => [],
            'ignore_include_side_effects' => true,
        ];

        yield 'file whose code was not scanned' => [
            'includer' => '<?php
                function f(): void {
                    $dir = __DIR__;
                    $title = "a";
                    $rows = [];
                    require $dir . "/inc.php";
                    print_r($rows["a"]);
                }',
            'included' => '<?php
                $rows["a"] = $title;',
            'expected_issues' => [],
            'ignore_include_side_effects' => false,
            'included_is_analysed' => false,
        ];

        yield 'file Psalm runs itself' => [
            'includer' => '<?php
                function f(): void {
                    $title = "a";
                    $rows = [];
                    require __DIR__ . "/vendor/autoload.php";
                    print_r($rows["a"]);
                }',
            'included' => '<?php',
            'expected_issues' => [],
        ];

        yield 'template including itself' => [
            'includer' => '<?php
                function f(int $depth): void {
                    require __DIR__ . "/inc.php";
                }',
            'included' => '<?php
                echo $depth;
                if ($depth < 3) {
                    $depth = $depth + 1;
                    include __DIR__ . "/inc.php";
                }',
            'expected_issues' => [],
        ];

        yield 'file including itself once does not run again' => [
            'includer' => '<?php
                function f(int $depth): void {
                    require __DIR__ . "/inc.php";
                }',
            'included' => '<?php
                echo $depth;
                if ($depth < 3) {
                    $depth = $depth + 1;
                    include_once __DIR__ . "/inc.php";
                }',
            'expected_issues' => ['inc.php: UnusedVariable@4'],
        ];
    }

    /**
     * @param array<string, string> $files the first one is the included one
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerVariablesLeftToTheIncluder')]
    public function testVariablesAnIncludedFileLeavesMayBeUsed(array $files, array $expected_issues): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->reportUnusedVariables();
        $codebase->config->throw_exception = false;
        $file_paths = [];

        foreach ($files as $file_name => $contents) {
            $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . $file_name;
            $this->addFile($file_path, $contents);
            $file_paths[$file_path] = $file_path;
        }

        $codebase->addFilesToAnalyze($file_paths);
        $codebase->scanFiles();

        foreach ($file_paths as $file_path) {
            $file_name = $codebase->config->shortenFileName($file_path);
            (new FileAnalyzer($this->project_analyzer, $file_path, $file_name))->analyze();
        }

        $issues = [];

        foreach ($files as $file_name => $_) {
            foreach (IssueBuffer::getIssuesDataForFile((string) getcwd() . DIRECTORY_SEPARATOR . $file_name) as $issue) {
                if (str_starts_with($issue->type, 'Unused')) {
                    $issues[$file_name . ': ' . $issue->type . '@' . $issue->line_from] = true;
                }
            }
        }

        $this->assertSame($expected_issues, array_keys($issues));
    }

    /**
     * @return iterable<string, array{files: array<string, string>, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerVariablesLeftToTheIncluder(): iterable
    {
        yield 'read by the including file' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";
                    $unused = "b";',
                'main.php' => '<?php
                    $other = 1;
                    require __DIR__ . "/inc.php";
                    echo $title;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@3', 'main.php: UnusedVariable@2'],
        ];

        yield 'only the last value is left' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";
                    $title = "b";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    echo $title;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@2'],
        ];

        yield 'only written by the including file' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    $title = "b";
                    echo "c";',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@2', 'main.php: UnusedVariable@3'],
        ];

        yield 'value the one left is made of' => [
            'files' => [
                'inc.php' => '<?php
                    $name = "a";
                    $title = [$name];',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    print_r($title);',
            ],
            'expected_issues' => [],
        ];

        yield 'assigned in a branch' => [
            'files' => [
                'inc.php' => '<?php
                    if (rand(0, 1)) {
                        $title = "a";
                        $unused = "b";
                    }',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    echo $title ?? "";',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@4'],
        ];

        yield 'item of an array' => [
            'files' => [
                'inc.php' => '<?php
                    $config = [];
                    $config["a"] = 1;',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    print_r($config);',
            ],
            'expected_issues' => [],
        ];

        yield 'left by a return' => [
            'files' => [
                'inc.php' => '<?php
                    if (rand(0, 1)) {
                        $title = "a";
                        $unused = "b";
                        return;
                    }
                    $title = "c";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    echo $title;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@4'],
        ];

        yield 'nothing is left by an exit' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";
                    exit;',
                'main.php' => '<?php
                    if (rand(0, 1)) {
                        require __DIR__ . "/inc.php";
                    }
                    $title = "b";
                    echo $title;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@2'],
        ];

        yield 'included in a namespace' => [
            'files' => [
                'inc.php' => '<?php
                    namespace Config;
                    $title = "a";
                    $unused = "b";',
                'main.php' => '<?php
                    namespace App;
                    require __DIR__ . "/inc.php";
                    echo $title;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@4'],
        ];

        yield 'read by the function including it' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";
                    $local = "b";',
                'main.php' => '<?php
                    final class Page {
                        public function load(): void {
                            require __DIR__ . "/inc.php";
                            echo $title;
                        }
                        public function other(string $local): void {
                            echo $local;
                        }
                    }',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@3'],
        ];

        yield 'read by a function as a global' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";
                    $subtitle = "b";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    function title(): void {
                        global $title;
                        echo $title;
                        echo $GLOBALS["subtitle"];
                    }',
            ],
            'expected_issues' => [],
        ];

        yield 'read by another file the including one includes' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";
                    $unused = "b";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    require __DIR__ . "/template.php";',
                'template.php' => '<?php
                    echo $title;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@3'],
        ];

        yield 'read by a file including the including one' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";
                    $unused = "b";',
                'main.php' => '<?php
                    require_once __DIR__ . "/inc.php";',
                'page.php' => '<?php
                    require __DIR__ . "/main.php";
                    echo $title;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@3'],
        ];

        yield 'read by one of the including files' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";',
                'page.php' => '<?php
                    require __DIR__ . "/inc.php";
                    echo $title;',
            ],
            'expected_issues' => [],
        ];

        yield 'may be read by any code' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    print_r(get_defined_vars());',
            ],
            'expected_issues' => [],
        ];

        yield 'may be read by a file psalm does not know' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    require (string) getenv("TEMPLATE");',
            ],
            'expected_issues' => [],
        ];

        yield 'read by the file itself in a loop' => [
            'files' => [
                'inc.php' => '<?php
                    echo $previous ?? "";
                    $previous = "a";',
                'main.php' => '<?php
                    foreach ([1, 2] as $_) {
                        require __DIR__ . "/inc.php";
                    }',
            ],
            'expected_issues' => [],
        ];

        yield 'read by the file itself included twice' => [
            'files' => [
                'inc.php' => '<?php
                    echo $previous ?? "";
                    $previous = "a";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    require __DIR__ . "/inc.php";',
            ],
            'expected_issues' => [],
        ];

        yield 'read by the file itself included by two files' => [
            'files' => [
                'inc.php' => '<?php
                    echo $previous ?? "";
                    $previous = "a";',
                'main.php' => '<?php
                    require __DIR__ . "/header.php";
                    require __DIR__ . "/footer.php";',
                'header.php' => '<?php
                    require __DIR__ . "/inc.php";',
                'footer.php' => '<?php
                    require __DIR__ . "/inc.php";',
            ],
            'expected_issues' => [],
        ];

        yield 'read by the file itself included by two files included once' => [
            'files' => [
                'inc.php' => '<?php
                    echo $previous ?? "";
                    $previous = "a";',
                'main.php' => '<?php
                    require_once __DIR__ . "/header.php";
                    require_once __DIR__ . "/footer.php";',
                'header.php' => '<?php
                    require __DIR__ . "/inc.php";',
                'footer.php' => '<?php
                    require __DIR__ . "/inc.php";',
            ],
            'expected_issues' => [],
        ];

        yield 'read by the file itself included once, then again' => [
            'files' => [
                'inc.php' => '<?php
                    echo $previous ?? "";
                    $previous = "a";',
                'main.php' => '<?php
                    require_once __DIR__ . "/inc.php";
                    require __DIR__ . "/inc.php";',
            ],
            'expected_issues' => [],
        ];

        yield 'not read again by a file two files include once' => [
            'files' => [
                'inc.php' => '<?php
                    echo $previous ?? "";
                    $previous = "a";',
                'main.php' => '<?php
                    require __DIR__ . "/header.php";
                    require __DIR__ . "/footer.php";',
                'header.php' => '<?php
                    require_once __DIR__ . "/inc.php";',
                'footer.php' => '<?php
                    require_once __DIR__ . "/inc.php";',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@3'],
        ];

        yield 'not read again by a file included once' => [
            'files' => [
                'inc.php' => '<?php
                    echo $previous ?? "";
                    $previous = "a";',
                'main.php' => '<?php
                    foreach ([1, 2] as $_) {
                        require_once __DIR__ . "/inc.php";
                    }',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@3'],
        ];

        yield 'may be read by a missing file' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    if (is_file(__DIR__ . "/generated.php")) {
                        require __DIR__ . "/generated.php";
                    }',
            ],
            'expected_issues' => [],
        ];

        yield 'read by a branch of a ternary include' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";
                    $unused = "b";',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    require rand(0, 1) ? __DIR__ . "/a.php" : __DIR__ . "/b.php";',
                'a.php' => '<?php
                    echo $title;',
                'b.php' => '<?php
                    echo "b";',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@3'],
        ];

        yield 'read by a function including another file' => [
            'files' => [
                'inc.php' => '<?php
                    $title = "a";',
                'main.php' => '<?php
                    function load(): void {
                        require __DIR__ . "/inc.php";
                    }
                    function render(string $title, string $file): void {
                        echo $title;
                        require $file;
                    }',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@2'],
        ];

        yield 'left by a throw' => [
            'files' => [
                'inc.php' => '<?php
                    if (rand(0, 1)) {
                        $error = "a";
                        $unused = "b";
                        throw new Exception();
                    }',
                'main.php' => '<?php
                    try {
                        require __DIR__ . "/inc.php";
                    } catch (Exception) {
                        echo $error ?? "";
                    }',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@4'],
        ];

        yield 'assigned by a finally after a return' => [
            'files' => [
                'inc.php' => '<?php
                    try {
                        echo "a";
                        return;
                    } finally {
                        $done = "b";
                        $unused = "c";
                    }',
                'main.php' => '<?php
                    require __DIR__ . "/inc.php";
                    echo $done;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@7'],
        ];

        yield 'read by a file that only uses the class' => [
            'files' => [
                'inc.php' => '<?php
                    class A {}
                    $title = "a";',
                'main.php' => '<?php
                    final class B extends A {}
                    $title = "b";
                    echo $title;',
            ],
            'expected_issues' => ['inc.php: UnusedVariable@3'],
        ];
    }

    public function testVariableIsUnusedOnceTheReloadedIncluderNoLongerReadsIt(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->reportUnusedVariables();
        $codebase->config->throw_exception = false;
        $included = (string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php';
        $includer = (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php';
        $this->addFile($included, '<?php $title = "a";');
        $this->addFile($includer, '<?php require __DIR__ . "/inc.php"; echo $title;');
        $this->analyzeFilesInOrder(['inc.php', 'main.php']);
        $this->assertSame([], IssueBuffer::getIssuesDataForFile($included));

        $this->addFile($includer, '<?php require __DIR__ . "/inc.php";');
        $codebase->reloadFiles($this->project_analyzer, [$includer], true);

        $this->analyzeFilesInOrder(['inc.php']);
        $this->assertSame(['UnusedVariable'], array_map(
            static fn(IssueData $issue): string => $issue->type,
            IssueBuffer::getIssuesDataForFile($included),
        ));
    }

    public function testFileFoundInARelativeDirectoryOfTheIncludePathIsTheOneScanned(): void
    {
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php', '<?php
            require "announce-release.php";
            strlen($directory);');
        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'ci' . DIRECTORY_SEPARATOR . 'announce-release.php',
            '<?php
                $directory = __DIR__ === "' . addslashes((string) getcwd() . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'ci') . '" ? 1 : "a";',
        );

        $include_path = (string) set_include_path('bin/ci');

        try {
            $issues = $this->analyzeIncluder();
        } finally {
            set_include_path($include_path);
        }

        $this->assertSame(['main.php: InvalidScalarArgument@3'], $issues);
    }

    public function testDirnameOfAFileOutsideOfTheProjectIsItsDirectory(): void
    {
        $file_path = (string) tempnam(sys_get_temp_dir(), 'psalm');
        $this->addFile($file_path, '<?php
            $directory = dirname(__FILE__);');

        $context = new Context();

        try {
            $this->analyzeFile($file_path, $context);
        } finally {
            unlink($file_path);
        }

        $this->assertSame(dirname($file_path), $context->vars_in_scope['$directory']->getSingleStringLiteral()->value);
    }

    public function testUnusedCallInAFileATernaryIncludesIsReported(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedVariables();

        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php', '<?php
            require rand(0, 1) ? __DIR__ . "/inc.php" : __DIR__ . "/inc.php";');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php', '<?php
            strlen("a");');

        $this->assertSame(['inc.php: UnusedFunctionCall@2'], $this->analyzeIncluder());
    }

    public function testRequireOfAPathNamedByANamespacedConstantPsalmKnows(): void
    {
        define('Psalm\Tests\INCLUDED_DIRECTORY', (string) getcwd());

        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php', '<?php
            require \Psalm\Tests\INCLUDED_DIRECTORY . "/inc.php";
            foo();');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php', '<?php
            function foo(): void {}');

        $this->assertSame(['main.php: UndefinedConstant@2'], $this->analyzeIncluder());
    }

    public function testTaintReturnedByAnIncludedNamespaceReachesTheIncluder(): void
    {
        $this->project_analyzer->trackTaintedInputs();
        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php',
            '<?php echo require __DIR__ . "/inc.php";',
        );
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php', '<?php
            namespace A;

            if (rand(0, 1)) {
                return (string) $_GET["a"];
            }

            return "b";');

        $this->analyzeIncluder();

        $codebase = $this->project_analyzer->getCodebase();
        $this->assertInstanceOf(TaintFlowGraph::class, $codebase->taint_flow_graph);
        $codebase->taint_flow_graph->connectSinksAndSources($codebase->progress);

        $this->assertContains(
            'TaintedHtml',
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php'),
            ),
        );
    }

    public function testFunctionsOfAFileRequiredThroughAVariableAreKnownToItsAnalysisFromTheIncluder(): void
    {
        $this->project_analyzer->trackTaintedInputs();
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php', '<?php
            function load(): void {
                $file = __DIR__ . "/inc.php";
                require $file;
            }');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php', '<?php
            /** @psalm-flow ($value) -> Store::$data[$key] */
            function store_set(string $key, string $value): void {}

            /** @psalm-flow Store::$data[$key] -> return */
            function store_get(string $key): string {
                return "";
            }

            function data_key(string $id): string {
                return "data_" . $id;
            }

            /** @var string $input */
            $input = $_GET["x"];
            store_set("other", $input);

            function read(string $id): void {
                echo store_get(data_key($id));
            }');

        $this->assertSame([], $this->analyzeIncluder());

        $codebase = $this->project_analyzer->getCodebase();
        $this->assertInstanceOf(TaintFlowGraph::class, $codebase->taint_flow_graph);
        $codebase->taint_flow_graph->connectSinksAndSources($codebase->progress);

        // the key data_key() returns starts with "data_", so it is not the key the tainted value is stored under
        $this->assertSame(
            [],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile((string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php'),
            ),
        );
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerThrowsAroundAnInclude')]
    public function testThrowsAroundAnInclude(
        string $includer,
        string $included,
        bool $check_global_scope,
        array $expected_issues,
    ): void {
        $config = $this->project_analyzer->getCodebase()->config;
        $config->check_for_throws_docblock = true;
        $config->check_for_throws_in_global_scope = $check_global_scope;

        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'main.php', '<?php
            /** @throws RuntimeException */
            function mayThrow(): void {
                throw new RuntimeException();
            }
            ' . $includer);
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'inc.php', $included);

        $this->assertSame($expected_issues, $this->analyzeIncluder());
    }

    /**
     * @return iterable<string, array{
     *     includer: string,
     *     included: string,
     *     check_global_scope: bool,
     *     expected_issues: list<string>
     * }>
     * @psalm-pure
     */
    public static function providerThrowsAroundAnInclude(): iterable
    {
        yield 'thrown by the function after the include' => [
            'includer' => 'function f(): void { require __DIR__ . "/inc.php"; mayThrow(); }',
            'included' => '<?php echo 1;',
            'check_global_scope' => false,
            'expected_issues' => ['main.php: MissingThrowsDocblock@6'],
        ];

        yield 'thrown by a file included from a function' => [
            'includer' => 'function f(): void { require __DIR__ . "/inc.php"; }',
            'included' => '<?php mayThrow();',
            'check_global_scope' => false,
            'expected_issues' => ['inc.php: MissingThrowsDocblock@1'],
        ];

        yield 'thrown by a function that documents it, which includes a file' => [
            'includer' => '/** @throws RuntimeException */ function f(): void { mayThrow(); require __DIR__ . "/inc.php"; }',
            'included' => '<?php echo 1;',
            'check_global_scope' => true,
            'expected_issues' => [],
        ];

        yield 'caught by the includer, thrown before the include' => [
            'includer' => 'try { mayThrow(); require __DIR__ . "/inc.php"; } catch (RuntimeException $e) {}',
            'included' => '<?php echo 1;',
            'check_global_scope' => true,
            'expected_issues' => [],
        ];

        yield 'caught by the includer, thrown by the included file' => [
            'includer' => 'try { require __DIR__ . "/inc.php"; } catch (RuntimeException $e) {}',
            'included' => '<?php mayThrow();',
            'check_global_scope' => true,
            'expected_issues' => [],
        ];

        yield 'not caught, thrown by the included file' => [
            'includer' => 'require __DIR__ . "/inc.php";',
            'included' => '<?php mayThrow();',
            'check_global_scope' => true,
            'expected_issues' => ['inc.php: UncaughtThrowInGlobalScope@1'],
        ];
    }

    /**
     * Analyses main.php only, with the files it includes
     *
     * @return list<string> the issues of the analysis, as "file: type@line"
     */
    private function analyzeIncluder(bool $scan_included_file = true): array
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;

        foreach ($scan_included_file ? ['main.php', 'inc.php'] : ['main.php'] as $file_name) {
            $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . $file_name;
            $codebase->addFilesToAnalyze([$file_path => $file_path]);
        }

        $codebase->scanFiles();

        $main = (string) getcwd() . DIRECTORY_SEPARATOR . 'main.php';
        (new FileAnalyzer($this->project_analyzer, $main, $codebase->config->shortenFileName($main)))->analyze();

        $issues = [];

        foreach (['main.php', 'inc.php'] as $file_name) {
            foreach (IssueBuffer::getIssuesDataForFile((string) getcwd() . DIRECTORY_SEPARATOR . $file_name) as $issue) {
                $issues[] = $file_name . ': ' . $issue->type . '@' . $issue->line_from;
            }
        }

        return $issues;
    }

    /**
     * Psalm scans the files that a dependency's file requires, including each branch of a ternary. A class
     * declared in several of them, or also in the project, has one declaration and its subclasses are analysed.
     *
     * @param array<string, string> $required_files the files beside the dependency's file
     * @param 'before'|'after'|null $project_base whether the project declares the class too, before or after the
     *                                           dependency is registered
     */
    #[DataProvider('providerFilesRequiredByADependency')]
    public function testFilesRequiredByADependencyAreScanned(
        string $require,
        array $required_files,
        ?string $project_base = null,
    ): void {
        $dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR;
        $src = 'src' . DIRECTORY_SEPARATOR;
        $files_to_analyze = [$src . 'Mine.php'];

        if ($project_base !== null) {
            $files_to_analyze[] = $src . 'Base.php';
        }

        $add_project_base = function () use ($src): void {
            $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . $src . 'Base.php', '<?php
                namespace Lib;
                class Base { public function both(): void {} }');
        };

        if ($project_base === 'before') {
            $add_project_base();
        }

        foreach ($required_files as $file_name => $contents) {
            $this->file_provider->registerFile($dir . $file_name, $contents);
        }

        $this->addFile($dir . 'A.php', '<?php
            namespace Lib;
            ' . $require . '
            class A extends Base {}');
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Mine.php', '<?php
            final class Mine extends Lib\A {
                public function f(): int {
                    $this->both();
                    return "not an int";
                }
            }');

        if ($project_base === 'after') {
            $add_project_base();
        }

        $this->assertSame(
            [$src . 'Mine.php: InvalidReturnStatement@5', $src . 'Mine.php: InvalidReturnType@3'],
            $this->analyzeFilesInOrder($files_to_analyze),
        );
    }

    /**
     * @return iterable<string, array{
     *     require: string,
     *     required_files: array<string, string>,
     *     project_base?: 'before'|'after',
     * }>
     * @psalm-pure
     */
    public static function providerFilesRequiredByADependency(): iterable
    {
        $base = '<?php
            namespace Lib;
            if (!class_exists(Base::class, false)) {
                class Base { public function both(): void {} }
            }';

        yield 'ternary' => [
            'require' => 'require PHP_VERSION_ID < 80200 ? __DIR__ . "/Old.php" : __DIR__ . "/New.php";',
            'required_files' => ['Old.php' => $base, 'New.php' => $base],
        ];

        yield 'short ternary' => [
            'require' => 'require getenv("BASE_FILE") ?: __DIR__ . "/New.php";',
            'required_files' => ['New.php' => $base],
        ];

        yield 'nested ternary' => [
            'require' => 'require PHP_VERSION_ID < 80000
                ? __DIR__ . "/Old.php"
                : (PHP_VERSION_ID < 80200 ? __DIR__ . "/Mid.php" : __DIR__ . "/New.php");',
            'required_files' => ['Old.php' => $base, 'Mid.php' => $base, 'New.php' => $base],
        ];

        yield 'ternary with a branch to a missing file' => [
            'require' => 'require PHP_VERSION_ID < 80200 ? __DIR__ . "/Missing.php" : __DIR__ . "/New.php";',
            'required_files' => ['New.php' => $base],
        ];

        yield 'if and else requiring a file each' => [
            'require' => 'if (PHP_VERSION_ID < 80200) {
                require __DIR__ . "/Old.php";
            } else {
                require __DIR__ . "/New.php";
            }',
            'required_files' => ['Old.php' => $base, 'New.php' => $base],
        ];

        yield 'a bootstrap returning the file it requires per PHP version' => [
            'require' => 'require __DIR__ . "/bootstrap.php";',
            'required_files' => [
                'bootstrap.php' => '<?php
                    if (\PHP_VERSION_ID >= 80000) {
                        return require __DIR__ . "/New.php";
                    }

                    return require __DIR__ . "/Old.php";',
                'Old.php' => $base,
                // not required at the analysed PHP version 7.4
                'New.php' => '<?php
                    namespace Lib;
                    class Base {}',
            ],
        ];

        yield 'one file' => [
            'require' => 'require __DIR__ . "/New.php";',
            'required_files' => ['New.php' => $base],
        ];

        foreach (['before', 'after'] as $project_base) {
            yield "ternary, and the project declaring the class $project_base" => [
                'require' => 'require PHP_VERSION_ID < 80200 ? __DIR__ . "/Old.php" : __DIR__ . "/New.php";',
                'required_files' => ['Old.php' => $base, 'New.php' => $base],
                'project_base' => $project_base,
            ];
        }
    }

    /**
     * The constructor of the parent initializes its property through a helper, in a file that requires the
     * child's file: collecting what the helper does must not be cut short by the include cycle.
     */
    public function testInitializationsAreCollectedAcrossFilesRequiringEachOther(): void
    {
        set_time_limit(30);

        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;
        $config->throw_exception = true;

        $child_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php';
        $parent_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'ParentClass.php';

        $this->addFile($child_path, '<?php
            namespace Foo;

            class Child extends ParentClass {
                public function __construct() {
                    parent::__construct();
                }
            }
        ');
        $this->addFile($parent_path, '<?php
            namespace Foo;

            require_once __DIR__ . "/Child.php";

            class ParentClass {
                protected int $prop;

                public function __construct() {
                    $this->init();
                }

                private function init(): void {
                    $this->prop = 1;
                }
            }
        ');

        foreach ([$child_path, $parent_path] as $file_path) {
            $codebase->scanner->addFilesToShallowScan([$file_path => $file_path]);
            $codebase->addFilesToAnalyze([$file_path => $file_path]);
        }

        $codebase->scanFiles();

        foreach ([$child_path, $parent_path] as $file_path) {
            $file_analyzer = new FileAnalyzer(
                $this->project_analyzer,
                $file_path,
                $config->shortenFileName($file_path),
            );
            $file_analyzer->analyze();
        }

        self::assertTrue(true);
    }

    /**
     * A class whose parent's file requires the class's file made the analysis of the constructor call
     * collect the parent's file again and again. A hang shows as the time limit being hit.
     */
    public function testTaintAnalysisOfFilesRequiringEachOtherTerminates(): void
    {
        set_time_limit(30);

        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;
        $config->throw_exception = false;

        $child_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'Child.php';
        $parent_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'ParentClass.php';

        $this->addFile($child_path, '<?php
            namespace Foo;

            class Child extends ParentClass {
                public $prop;
            }
        ');
        $this->addFile($parent_path, '<?php
            namespace Foo;

            require_once __DIR__ . "/Child.php";

            class ParentClass {
                public function __construct() {}
            }
        ');

        $this->project_analyzer->trackTaintedInputs();

        foreach ([$child_path, $parent_path] as $file_path) {
            $codebase->scanner->addFilesToShallowScan([$file_path => $file_path]);
            $codebase->addFilesToAnalyze([$file_path => $file_path]);
        }

        $codebase->scanFiles();

        $file_analyzer = new FileAnalyzer(
            $this->project_analyzer,
            $child_path,
            $config->shortenFileName($child_path),
        );
        $file_analyzer->analyze();

        self::assertTrue(true);
    }
}
