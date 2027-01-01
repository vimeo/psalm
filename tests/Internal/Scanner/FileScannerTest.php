<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Scanner;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;

final class FileScannerTest extends TestCase
{
    #[DataProvider('providerScan')]
    public function testScan(
        Config $config,
        string $file_contents,
        FileStorage $expected_file_storage,
    ): void {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            $config,
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', $file_contents);

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', true);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan(
            $codebase,
            $file_storage,
        );

        // Reset properties that are difficult to mock
        foreach ($file_storage->functions as $function_storage) {
            $function_storage->location = null;
            $function_storage->stmt_location = null;
        }

        self::assertEquals($expected_file_storage, $file_storage);
    }

    /**
     * The references of the bodies stay among the others, in the order of the code and with their last spelling
     */
    public function testReferencesOfBodies(): void
    {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(new TestConfig(), new Providers($file_provider));
        $file_provider->registerFile('/dir/file.php', <<<'PHP'
            <?php

            function first(): void
            {
                is_a("", "only\body");
                new Both();
            }

            function second(both $both): void
            {
                new Only\Body();
                new Last();
            }

            new AtFileLevel();
            PHP);

        $file_storage = new FileStorage('/dir/file.php');
        (new FileScanner('/dir/file.php', 'file.php', true))->scan($codebase, $file_storage);

        self::assertSame(
            ['only\body' => 'Only\Body', 'both' => 'both', 'last' => 'Last', 'atfilelevel' => 'AtFileLevel'],
            $file_storage->referenced_classlikes,
        );
        self::assertSame(['only\body' => 'Only\Body', 'last' => 'Last'], $file_storage->references_of_bodies);
    }

    public function testGlobalDocblockClassesAreQueuedForScanning(): void
    {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            new TestConfig(),
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', '<?php
            namespace Foo;

            /**
             * @global Bar\\GlobalDocClass $dep
             */
            function some_function() {
                global $dep;
            }');

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', true);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan($codebase, $file_storage);

        self::assertArrayHasKey('foo\\bar\\globaldocclass', $file_storage->referenced_classlikes);
    }

    public function testSelfOutAndIfThisIsDocblockClassesAreQueuedForScanning(): void
    {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            new TestConfig(),
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', '<?php
            namespace Foo;

            /** @template T */
            class SomeClass {
                /**
                 * @psalm-if-this-is self<Bar\IfThisIsClass>
                 * @psalm-self-out self<Bar\SelfOutClass>
                 */
                public function run(): void {}
            }');

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', true);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan($codebase, $file_storage);

        self::assertArrayHasKey('foo\\bar\\ifthisisclass', $file_storage->referenced_classlikes);
        self::assertArrayHasKey('foo\\bar\\selfoutclass', $file_storage->referenced_classlikes);
    }

    public function testDocblockClassesOfAPromotedPropertyAreQueuedForScanningInAFileNotAnalyzed(): void
    {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            new TestConfig(),
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', '<?php
            namespace Foo;

            class SomeClass {
                public function __construct(
                    /** @var list<Bar\Item> */
                    public array $items,
                ) {}
            }');

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', false);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan($codebase, $file_storage);

        self::assertArrayHasKey('foo\\bar\\item', $file_storage->referenced_classlikes);
    }

    #[DataProvider('providerFunctionsReadingTheirArguments')]
    public function testFunctionReadingItsArgumentsTakesAnyNumberOfThem(string $body, bool $is_variadic): void
    {
        // the bodies of a file that is not analyzed are not scanned
        foreach ([true, false] as $will_analyze) {
            $file_provider = new FakeFileProvider();
            $codebase = new Codebase(
                new TestConfig(),
                new Providers($file_provider),
            );

            $file_provider->registerFile('/dir/file.php', '<?php
                namespace Foo;

                function some_function() {' . $body . '}');

            $file_scanner = new FileScanner('/dir/file.php', 'file.php', $will_analyze);
            $file_storage = new FileStorage('/dir/file.php');
            $file_scanner->scan($codebase, $file_storage);

            self::assertSame($is_variadic, $file_storage->functions['foo\\some_function']->variadic);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     * @psalm-pure
     */
    public static function providerFunctionsReadingTheirArguments(): iterable
    {
        return [
            'assigned' => ['$args = func_get_args();', true],
            'compared' => ['if (func_num_args() == 2 && true) {}', true],
            'returned' => ['return array_sum(\func_get_args());', true],
            'nested' => ['foreach ([1] as $i) { if ($i) { echo func_get_arg($i); } }', true],
            'inUpperCase' => ['return FUNC_NUM_ARGS();', true],
            'inAnArgumentOfAnAnonymousClass' => ['return new class(func_get_args()) {};', true],
            'inAnArrowFunction' => ['return fn() => func_get_args();', false],
            'inAClosure' => ['return function () { return func_get_args(); };', false],
            'inAMethod' => ['return new class { function run() { return func_get_args(); } };', false],
            'inAString' => ['return "func_get_args()";', false],
        ];
    }

    public function testClosureAssignmentDocblockInNamedClassDoesNotSeeOuterFunctionTemplates(): void
    {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            new TestConfig(),
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', '<?php
            namespace Foo;

            /**
             * @template TF
             */
            function some_function(): void {
                class SomeClass {
                    public function run(): void {
                        /** @var TF $f */
                        $f = fn() => 1;
                    }
                }
            }');

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', true);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan($codebase, $file_storage);

        self::assertArrayHasKey('foo\\tf', $file_storage->referenced_classlikes);
    }

    public function testClassAliasesDefinesAndGlobalsOfOneFile(): void
    {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            new TestConfig(),
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', '<?php
            namespace Foo;

            class A {}

            class_alias(A::class, "Foo\\\\B");
            define("FIRST", 1);
            \define("SECOND", 2);

            function f(): void {
                global $declared;
                $GLOBALS["fetched"] = 1;
                class_alias("Foo\\\\A", "Foo\\\\C");
                define("THIRD", 3);
            }');

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', true);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan($codebase, $file_storage);

        self::assertSame(['foo\\b' => true, 'foo\\c' => true], $file_storage->possible_class_aliases);
        self::assertFalse($file_storage->has_dynamic_class_alias);
        self::assertSame(['FIRST' => 1, 'SECOND' => 1, 'THIRD' => 1], $file_storage->declared_constants);
        self::assertFalse($file_storage->has_dynamic_define);
        self::assertSame(['declared' => true, 'fetched' => true], $file_storage->global_variables);
        self::assertFalse($file_storage->has_dynamic_global);
    }

    public function testDefineImportedAsClassAlias(): void
    {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            new TestConfig(),
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', '<?php
            namespace Foo;

            use function define as class_alias;

            class_alias("BAR", 1);');

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', true);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan($codebase, $file_storage);

        self::assertSame(['BAR' => 1], $file_storage->declared_constants);
    }

    public function testDynamicClassAliasDefineAndGlobalsOfOneFile(): void
    {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            new TestConfig(),
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', '<?php
            $alias = "class_alias";
            $definer = define(...);
            extract($GLOBALS);');

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', true);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan($codebase, $file_storage);

        self::assertTrue($file_storage->has_dynamic_class_alias);
        self::assertTrue($file_storage->has_dynamic_define);
        self::assertTrue($file_storage->has_dynamic_global);
    }

    #[DataProvider('providerDynamicDeclarations')]
    public function testUnusualSpellingsOfDefineAndGlobals(
        string $file_contents,
        bool $has_dynamic_define,
        array $global_variables,
    ): void {
        $file_provider = new FakeFileProvider();
        $codebase = new Codebase(
            new TestConfig(),
            new Providers($file_provider),
        );

        $file_provider->registerFile('/dir/file.php', $file_contents);

        $file_scanner = new FileScanner('/dir/file.php', 'file.php', true);
        $file_storage = new FileStorage('/dir/file.php');
        $file_scanner->scan($codebase, $file_storage);

        self::assertSame($has_dynamic_define, $file_storage->has_dynamic_define);
        self::assertSame($global_variables, $file_storage->global_variables);
    }

    /**
     * @return iterable<string, list{string, bool, array<string, true>}>
     * @psalm-pure
     */
    public static function providerDynamicDeclarations(): iterable
    {
        yield 'defineAfterAnEscapedBackslash' => ['<?php $definer = "\x5cdefine";', true, []];
        yield 'uppercaseDefine' => ['<?php $definer = "DEFINE";', true, []];
        yield 'defined' => ['<?php $definer = "defined"; defined("A");', false, []];
        yield 'globalSplitByABlockComment' => ['<?php function f(): void { global/* a */$a; }', false, ['a' => true]];
        yield 'globalSplitByALineComment' => ["<?php function f(): void { GLOBAL # a\n\$a; }", false, ['a' => true]];
        yield 'globalsInAString' => ['<?php echo "$GLOBALS[a]";', false, ['a' => true]];
        yield 'globalsInBracesInAString' => ['<?php echo "{$GLOBALS["a"]} ${GLOBALS["b"]}";', false, ['a' => true, 'b' => true]];
    }

    /**
     * @return iterable<string, list{Config, string, FileStorage}>
     */
    public static function providerScan(): iterable
    {
        $config = new TestConfig();
        $config->globals['$global'] = 'GlobalClass';

        $function_storage_some_function = new FunctionStorage();
        $function_storage_some_function->cased_name = 'some_function';
        $function_storage_some_function->required_param_count = 0;
        $function_storage_some_function->global_variables = [
            '$global' => true,
        ];

        $file_storage = new FileStorage('/dir/file.php');
        $file_storage->deep_scan = true;
        $file_storage->only_includes = [];
        $file_storage->aliases = new Aliases();
        $file_storage->functions = [
            'some_function' => $function_storage_some_function,
        ];
        $file_storage->declaring_function_ids = [
            'some_function' => '/dir/file.php',
        ];
        $file_storage->referenced_classlikes = [
            'globalclass' => 'GlobalClass',
        ];
        $file_storage->references_of_bodies = [
            'globalclass' => 'GlobalClass',
        ];
        $file_storage->global_variables = [
            'global' => true,
        ];
        yield 'referenceConfiguredGlobalClass' => [
            $config,
            <<<'PHP'
            <?php

            function some_function()
            {
                global $global;
            }
            PHP,
            $file_storage,
        ];
    }
}
