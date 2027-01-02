<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function getcwd;
use function sort;
use function str_pad;
use function strpos;

use const DIRECTORY_SEPARATOR;

final class IssueSuppressionTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    #[Override]
    protected function makeConfig(): Config
    {
        $config = parent::makeConfig();
        $config->disable_suppress_all = false;

        return $config;
    }


    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->project_analyzer->getCodebase()->find_unused_variables = true;
    }

    public function testIssueSuppressedOnFunction(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                class A {
                    /**
                     * @psalm-suppress UndefinedClass
                     * @psalm-suppress MixedMethodCall
                     * @psalm-suppress MissingReturnType
                     * @psalm-suppress UnusedVariable
                     * @psalm-mutation-free
                     */
                    public function b() {
                        B::fooFoo()->barBar()->bat()->baz()->bam()->bas()->bee()->bet()->bes()->bis();
                    }
                }',
        );

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', new Context());
    }

    public function testSuppressionOfAnIssueThatAGroupOfSwitchTrueCasesNoLongerHas(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param mixed $m
                 * @psalm-suppress RedundantCondition
                 */
                function f($m): int {
                    switch (true) {
                        case is_int($m) && $m > 3:
                        case is_string($m) && $m !== "":
                        case is_array($m) && $m !== []:
                        case $m === null:
                            return 1;
                        default:
                            return 2;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testIssueSuppressedOnStatement(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                /** @psalm-suppress InvalidArgument */
                echo strlen("hello");',
        );

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', new Context());
    }

    public function testUnusedSuppressionAfterTwoOthersIsReportedWhereItsNameIs(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('somefile.php:2:73 - This suppression is never used');

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                /** @psalm-suppress UndefinedFunction, MixedAssignment, InvalidArgument */
                $a = undefined_function();
                echo (string) $a;',
        );

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', new Context());
    }

    #[DataProvider('providerGuardedMagicProperties')]
    public function testSuppressionOnAGuardedMagicPropertyIsUnused(string $statement, string $issue): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                class User {
                    public function __get(string $name): string { return $name; }
                    public function __set(string $name, string $value): void {}
                }

                $user = new User();
                if (property_exists($user, "name")) {
                    /** @psalm-suppress ' . $issue . ' */
                    ' . $statement . '
                }',
        );

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php', new Context());
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerGuardedMagicProperties(): iterable
    {
        yield 'readWithDefault' => ['echo $user->other ?? "";', 'UndefinedMagicPropertyFetch'];
        yield 'write' => ['$user->name = "a";', 'UndefinedMagicPropertyAssignment'];
    }

    public function testUnusedSuppressAllOnFunction(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');


        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                /** 
                 * @psalm-suppress all
                 * @psalm-mutation-free
                 */
                function foo(): string {
                    return "foo";
                }',
        );

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', new Context());
    }

    public function testUnusedSuppressAllOnStatement(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                /** @psalm-suppress all */
                print("foo");',
        );
        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', new Context());
    }

    public function testTheUnusedSuppressionsOfAFileFromEveryWorkerAreKept(): void
    {
        // two workers that analysed parts of the same file
        IssueBuffer::addUnusedSuppressions(['test.php' => [10 => 20]]);
        IssueBuffer::addUnusedSuppressions(['test.php' => [30 => 40]]);

        $this->assertSame([10 => 20, 30 => 40], IssueBuffer::getUnusedSuppressions()['test.php']);
    }

    #[DataProvider('providerSuppressedTaintedInput')]
    public function testSuppressedTaintedInputIsNotReportedUnused(string $code, bool $find_unused_variables): void
    {
        $this->project_analyzer->getCodebase()->find_unused_variables = $find_unused_variables;
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return iterable<string, array{string, bool}>
     * @psalm-pure
     */
    public static function providerSuppressedTaintedInput(): iterable
    {
        $cases = [
            'statement' => '<?php
                /** @psalm-suppress TaintedInput */
                echo (string) filter_input(INPUT_GET, "foo");',
            'function' => '<?php
                /** @psalm-suppress TaintedInput */
                function show(): void {
                    echo (string) filter_input(INPUT_GET, "foo");
                }',
            'class' => '<?php
                /** @psalm-suppress TaintedInput */
                final class Page {
                    public function show(): void {
                        echo (string) filter_input(INPUT_GET, "foo");
                    }
                }',
        ];

        foreach ($cases as $name => $code) {
            yield $name => [$code, false];
            yield $name . 'TrackingUnusedVariables' => [$code, true];
        }
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerSuppressedTaintIssues')]
    public function testTaintIssueIsSuppressedWhereItIsReported(
        string $code,
        array $expected_issues,
        bool $find_unused_variables,
    ): void {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getCodebase()->find_unused_variables = $find_unused_variables;
        $this->project_analyzer->setPhpVersion('8.2', 'tests');
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ':' . $issue->line_from;
        }
        sort($issues);

        $this->assertSame($expected_issues, $issues);
    }

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     * @psalm-pure
     */
    public static function providerSuppressedTaintIssues(): iterable
    {
        $cases = [
            'statement' => [
                '<?php
                /** @psalm-suppress TaintedHtml, TaintedTextWithQuotes */
                echo (string) filter_input(INPUT_GET, "foo");',
                [],
            ],
            'function' => [
                '<?php
                final class Box {
                    private const KEY = "48a65bd666f9add38175737dd8b815ac76ab28892ce7b8aeaf920f2983566853";

                    /** @psalm-suppress TaintedHardcodedSecret */
                    public static function seal(string $data, string $nonce): string {
                        return sodium_crypto_secretbox($data, $nonce, (string) hex2bin(self::KEY));
                    }

                    public static function sealWithNonce(string $data, string $nonce): string {
                        /** @psalm-suppress TaintedHardcodedSecret */
                        $sealed = sodium_crypto_secretbox($data, $nonce, (string) hex2bin(self::KEY));

                        return $nonce . $sealed;
                    }
                }',
                [],
            ],
            'class' => [
                '<?php
                /** @psalm-suppress TaintedHtml, TaintedTextWithQuotes */
                final class Page {
                    public function show(): void {
                        echo (string) filter_input(INPUT_GET, "foo");
                    }
                }',
                [],
            ],
            'closures' => [
                '<?php
                $show = /** @psalm-suppress TaintedHtml, TaintedTextWithQuotes */ static function (): void {
                    echo (string) filter_input(INPUT_GET, "foo");
                };
                $show();
                $print = /** @psalm-suppress TaintedHtml, TaintedTextWithQuotes */
                    static fn(): int => print (string) filter_input(INPUT_GET, "foo");
                $print();',
                [],
            ],
            'functionWithTheSink' => [
                '<?php
                /**
                 * @psalm-taint-sink header $value
                 * @psalm-suppress TaintedHeader
                 */
                function sendHeader(string $value): void {
                    header($value);
                }
                sendHeader((string) filter_input(INPUT_GET, "foo"));',
                [],
            ],
            'comparisons' => [
                '<?php
                const PATH_SECRET = "asd";
                function stored(): string { return ""; }
                /** @psalm-suppress WeakHash */
                function sign(string $path): string { return md5(PATH_SECRET . $path); }
                function check(): void {
                    /** @psalm-suppress TaintedTimingComparison, TaintedHardcodedSecret */
                    if (hash_hmac("sha256", "a", "key") === stored()) {}
                    /** @psalm-suppress TaintedHardcodedSecret */
                    if (hash_equals(sign("a"), (string) filter_input(INPUT_GET, "foo"))) {}
                }',
                [],
            ],
            'stackTrace' => [
                '<?php
                /** @psalm-taint-source user_secret */
                function password(): string { return ""; }
                /** @psalm-suppress TaintedStackTrace */
                function login(string $password): void { echo strlen($password); }
                login(password());',
                [],
            ],
            'personalData' => [
                '<?php
                /** @psalm-taint-source pii */
                function email(): string { return ""; }
                /** @psalm-suppress TaintedPii */
                function send(string $to): void { echo strlen($to); }
                send(email());
                function record(): void {
                    /** @psalm-suppress TaintedPii */
                    error_log(email());
                }',
                [],
            ],
            // only in the code the docblock covers
            'otherStatements' => [
                '<?php
                function show(): void {
                    if (rand(0, 1)) {
                        /** @psalm-suppress TaintedHtml, TaintedTextWithQuotes */
                        if (rand(0, 1)) {
                            echo (string) filter_input(INPUT_GET, "foo");
                        }
                        echo (string) filter_input(INPUT_GET, "bar");
                    }
                }
                /** @psalm-suppress TaintedHtml, TaintedTextWithQuotes */
                function suppressed(): void {
                    echo (string) filter_input(INPUT_GET, "foo");
                }
                function reported(): void {
                    echo (string) filter_input(INPUT_GET, "foo");
                }',
                ['TaintedHtml:16', 'TaintedHtml:8', 'TaintedTextWithQuotes:16', 'TaintedTextWithQuotes:8'],
            ],
            // only the issues it names
            'otherTaints' => [
                '<?php
                /** @psalm-suppress TaintedHtml, TaintedSql */
                echo (string) filter_input(INPUT_GET, "foo");',
                ['TaintedTextWithQuotes:3', 'UnusedPsalmSuppress:2'],
            ],
            // an issue is reported at the sink, which the call of a function with a sink of its own is not
            'callOfTheFunctionWithTheSink' => [
                '<?php
                /** @psalm-taint-sink header $value */
                function sendHeader(string $value): void {
                    echo strlen($value);
                }
                /** @psalm-suppress TaintedHeader */
                sendHeader((string) filter_input(INPUT_GET, "foo"));',
                ['TaintedHeader:3', 'UnusedPsalmSuppress:6'],
            ],
            'unused' => [
                '<?php
                /** @psalm-suppress TaintedHtml */
                final class Page {
                    /** @psalm-suppress TaintedHtml */
                    public function show(): void {
                        /** @psalm-suppress TaintedHtml */
                        echo "foo";
                    }
                }',
                ['UnusedPsalmSuppress:2', 'UnusedPsalmSuppress:4', 'UnusedPsalmSuppress:6'],
            ],
        ];

        foreach ($cases as $name => [$code, $expected_issues]) {
            yield $name => [$code, $expected_issues, false];
            yield $name . 'TrackingUnusedVariables' => [$code, $expected_issues, true];
        }
    }

    public function testMissingThrowsDocblockSuppressed(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                function example1 (): void {
                    /** @psalm-suppress MissingThrowsDocblock */
                    throw new Exception();
                }

                /** @psalm-suppress MissingThrowsDocblock */
                if (rand(0, 1)) {
                    /** @psalm-mutation-free */
                    function example2 (): void {
                        throw new Exception();
                    }
                }',
        );

        $context = new Context();

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', $context);
    }

    public function testMissingThrowsDocblockSuppressedWithoutThrow(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                /** @psalm-suppress MissingThrowsDocblock */
                if (rand(0, 1)) {
                    /** @psalm-mutation-free */
                    function example (): void {}
                }',
        );

        $context = new Context();

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', $context);
    }

    public function testMissingThrowsDocblockSuppressedDuplicate(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                /**
                 * @psalm-mutation-free 
                 * @psalm-suppress MissingThrowsDocblock 
                 */
                function example1 (): void {
                    /** @psalm-suppress MissingThrowsDocblock */
                    throw new Exception();
                }',
        );

        $context = new Context();

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', $context);
    }

    public function testUncaughtThrowInGlobalScopeSuppressed(): void
    {
        Config::getInstance()->check_for_throws_in_global_scope = true;

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php

                if (rand(0, 1)) {
                    /** @psalm-suppress UncaughtThrowInGlobalScope */
                    throw new Exception();
                }

                /** @psalm-suppress UncaughtThrowInGlobalScope */
                if (rand(0, 1)) {
                    throw new Exception();
                }

                /** @psalm-suppress UncaughtThrowInGlobalScope */
                throw new Exception();',
        );

        $context = new Context();

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', $context);
    }

    public function testUncaughtThrowInGlobalScopeSuppressedWithoutThrow(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');
        Config::getInstance()->check_for_throws_in_global_scope = true;

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                /** @psalm-suppress UncaughtThrowInGlobalScope */
                echo "hello";',
        );

        $context = new Context();

        $this->analyzeFile((string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php', $context);
    }

    public function testPossiblyUnusedPropertySuppressedOnClass(): void
    {
        $this->project_analyzer->getCodebase()->find_unused_code = "always";

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-suppress PossiblyUnusedProperty */
                final class Foo {
                    public string $bar = "baz";
                }

                $_foo = new Foo();
            ',
        );

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();
        IssueBuffer::processUnusedSuppressions($this->project_analyzer->getCodebase()->file_provider);
    }

    public function testPossiblyUnusedPropertySuppressedOnProperty(): void
    {
        $this->project_analyzer->getCodebase()->find_unused_code = "always";

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class Foo {
                    /** @psalm-suppress PossiblyUnusedProperty */
                    public string $bar = "baz";
                }

                $_foo = new Foo();
            ',
        );

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();
        IssueBuffer::processUnusedSuppressions($this->project_analyzer->getCodebase()->file_provider);
    }

    public function testSuppressionOfAPropertyWithoutDocblockTypes(): void
    {
        $this->project_analyzer->getCodebase()->config->use_docblock_types = false;

        $this->assertSame([], $this->getIssueTypes([
            'somefile.php' => '<?php
                final class A {
                    /** @psalm-suppress UndefinedClass */
                    public ?Missing $item = null;

                    /** @psalm-suppress MissingPropertyType */
                    public $count = 1;
                }',
        ]));
    }

    public function testSuppressionOfAPropertyWithAnInvalidType(): void
    {
        $this->assertSame(['InvalidDocblock'], $this->getIssueTypes([
            'somefile.php' => '<?php
                final class A {
                    /**
                     * @psalm-suppress UndefinedClass
                     * @var array<int
                     */
                    public ?Missing $item = null;
                }',
        ]));
    }

    public function testSuppressionOfAPropertyAtTheOffsetOfOneOfTheChildClass(): void
    {
        $this->assertSame([], $this->getIssueTypes([
            'parent.php' => '<?php class A { /** @psalm-suppress UndefinedDocblockClass
                    * @var list<Missing>
                    */
                    public array $items = [];
                }',
            'child.php' => '<?php           /** @psalm-suppress MissingConstructor */
                final class B extends A { public int $id; }',
        ]));
    }

    public function testSuppressionOfATraitUseStatementAppliesToItOnly(): void
    {
        $this->assertSame(['DeprecatedTrait', 'UnusedPsalmSuppress'], $this->getIssueTypes([
            'somefile.php' => '<?php
                /** @deprecated */
                trait Old {}

                /** @deprecated */
                trait Older {}

                trait Current {}

                final class A {
                    /** @psalm-suppress DeprecatedTrait */
                    use Old;
                    use Older;

                    /** @psalm-suppress DeprecatedTrait */
                    use Current;
                }',
        ]));
    }

    public function testEachIssueOfATraitUseStatementUsesItsSuppression(): void
    {
        $this->assertSame(['InvalidDocblock', 'UnusedPsalmSuppress'], $this->getIssueTypes([
            'somefile.php' => '<?php
                trait Greeter {
                    public function hello(): void {}
                }

                /** @template T */
                trait Holder {
                    /** @var T|null */
                    public $value = null;
                }

                final class A {
                    /** @psalm-suppress UndefinedMethod */
                    use Greeter {
                        missing as bye;
                    }
                }

                final class B {
                    /** @psalm-suppress MissingTemplateParam */
                    use Holder;
                }

                final class C {
                    /**
                     * @use Greeter<int>
                     * @psalm-suppress InvalidDocblock, MissingTemplateParam
                     */
                    use Holder;
                }

                final class D {
                    /**
                     * @use Holder<int>
                     * @use Greeter<int>
                     */
                    use Holder;

                    /** @psalm-suppress UndefinedMethod */
                    public int $id = 1;
                }',
        ]));
    }

    public function testSuppressionsOfATraitUseStatementAndOfAClassAtTheSameOffsetOfTwoFiles(): void
    {
        $trait = '<?php
            /** @deprecated */
            trait Old {}

            trait Outer {
                /** @psalm-suppress DeprecatedTrait */
                use Old, Missing;
            }';
        $suppression = '/** @psalm-suppress ';
        $offset = (int) strpos($trait, $suppression);

        $this->assertNotContains('UndefinedTrait', $this->getIssueTypes([
            'outer.php' => $trait,
            'somefile.php' => str_pad('<?php', $offset) . $suppression . 'UndefinedTrait */
                final class A {
                    use Outer;
                }',
        ]));
    }

    public function testSuppressionOfAMethodDoesNotApplyToAPropertyBecauseOfAClosure(): void
    {
        $this->assertSame(['UndefinedDocblockClass', 'UnusedPsalmSuppress'], $this->getIssueTypes([
            'somefile.php' => '<?php
                final class A {
                    /** @var list<Missing> */
                    public array $items = [];

                    /** @psalm-suppress UndefinedDocblockClass */
                    public function one(): int {
                        return (fn(): int => 1)();
                    }
                }',
        ]));
    }

    public function testPluginAppendedClassSuppressionIsNotReportedAsUnused(): void
    {
        $this->analyzeWithPluginSuppression(
            '<?php
                /**
                 * @psalm-suppress UndefinedClass
                 */
                final class Foo {
                    public function foo(): void {
                        new Missing();
                    }
                }
            ',
            static function (ClassLikeStorage $storage): void {
                $storage->suppressed_issues[] = 'MissingConstructor';
            },
        );
    }

    public function testUnusedClassSuppressionIsReportedDespitePluginAppendedOne(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress - tests/somefile.php:3:36');

        $this->analyzeWithPluginSuppression(
            '<?php
                /**
                 * @psalm-suppress UndefinedClass
                 */
                final class Foo {}
            ',
            static function (ClassLikeStorage $storage): void {
                $storage->suppressed_issues[] = 'MissingConstructor';
            },
        );
    }

    public function testLoneUnusedPsalmSuppressOnClassIsReportedDespitePluginAppendedOne(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');

        $this->analyzeWithPluginSuppression(
            '<?php
                /**
                 * @psalm-suppress UnusedPsalmSuppress
                 */
                final class Foo {}
            ',
            static function (ClassLikeStorage $storage): void {
                $storage->suppressed_issues[] = 'MissingConstructor';
            },
        );
    }

    public function testPluginAppendedMethodSuppressionIsNotReportedAsUnused(): void
    {
        $this->analyzeWithPluginSuppression(
            '<?php
                final class Foo {
                    /**
                     * @psalm-suppress UndefinedClass
                     */
                    public function foo(): void {
                        new Missing();
                    }
                }
            ',
            static function (ClassLikeStorage $storage): void {
                $storage->methods['foo']->suppressed_issues[] = 'PossiblyUnusedMethod';
            },
        );
    }

    public function testUnusedMethodSuppressionIsReportedDespitePluginAppendedOne(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress - tests/somefile.php:4:40');

        $this->analyzeWithPluginSuppression(
            '<?php
                final class Foo {
                    /**
                     * @psalm-suppress UndefinedClass
                     */
                    public function foo(): void {}
                }
            ',
            static function (ClassLikeStorage $storage): void {
                $storage->methods['foo']->suppressed_issues[] = 'PossiblyUnusedMethod';
            },
        );
    }

    public function testLoneUnusedPsalmSuppressOnMethodIsReportedDespitePluginAppendedOne(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');

        $this->analyzeWithPluginSuppression(
            '<?php
                final class Foo {
                    /**
                     * @psalm-suppress UnusedPsalmSuppress
                     */
                    public function foo(): void {}
                }
            ',
            static function (ClassLikeStorage $storage): void {
                $storage->methods['foo']->suppressed_issues[] = 'PossiblyUnusedMethod';
            },
        );
    }

    /**
     * Scans $code, lets $append_suppression edit the storage of class Foo the way a plugin does in
     * afterCodebasePopulated() (psalm/plugin-phpunit's TestCaseHandler, psalm/plugin-laravel's
     * SuppressHandler), then analyzes it. analyzeFile() throws a CodeException for any issue left,
     * UnusedPsalmSuppress included.
     *
     * @param Closure(ClassLikeStorage): void $append_suppression
     */
    private function analyzeWithPluginSuppression(string $code, Closure $append_suppression): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $append_suppression($codebase->classlike_storage_provider->get('Foo'));

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @param array<string, string> $files
     * @return list<string>
     */
    private function getIssueTypes(array $files): array
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $file_paths = [];

        foreach ($files as $name => $code) {
            $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $name;
            $this->addFile($file_path, $code);
            $file_paths[$file_path] = $file_path;
        }

        $codebase->addFilesToAnalyze($file_paths);
        $codebase->scanFiles();

        $issue_types = [];

        foreach ($file_paths as $file_path) {
            $this->analyzeFile($file_path, new Context());
        }

        foreach ($file_paths as $file_path) {
            foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
                $issue_types[] = $issue->type;
            }
        }

        return $issue_types;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'suppressionBeforeTheExpressionOfAShortEcho' => [
                'code' => '<?php
                    function render(): void {
                        ?>
                        <?=/** @psalm-suppress UndefinedVariable, MixedArgument */$title?>
                        <?php
                        echo /** @psalm-suppress UndefinedVariable, MixedArgument */ $body;
                    }',
            ],
            'undefinedClassSimple' => [
                'code' => '<?php
                    class A {
                        /**
                         * @psalm-suppress UndefinedClass
                         * @psalm-suppress MixedMethodCall
                         * @psalm-suppress MissingReturnType
                         */
                        public function b() {
                            B::fooFoo()->barBar()->bat()->baz()->bam()->bas()->bee()->bet()->bes()->bis();
                        }
                    }',
            ],
            'multipleIssues' => [
                'code' => '<?php
                    class A {
                        /**
                         * @psalm-suppress UndefinedClass, MixedMethodCall,MissingReturnType because reasons
                         */
                        public function b() {
                            B::fooFoo()->barBar()->bat()->baz()->bam()->bas()->bee()->bet()->bes()->bis();
                        }
                    }',
            ],
            'undefinedClassOneLine' => [
                'code' => '<?php
                    class A {
                        public function b(): void {
                            /**
                             * @psalm-suppress UndefinedClass
                             */
                            new B();
                        }
                    }',
            ],
            'arrayOffsetBeyondTheMaximumAtStatementLevel' => [
                'code' => '<?php
                    function f(): void {
                        /** @psalm-suppress InvalidArrayOffset */
                        $_a = [9223372036854775807 => 1, 2];
                    }',
            ],
            'staticVariableDefaultAtStatementLevel' => [
                'code' => '<?php
                    function f(): void {
                        /**
                         * @var int $a
                         * @psalm-suppress ReferenceConstraintViolation
                         */
                        static $a = "a";
                    }',
            ],
            'continueOutsideOfALoopInASwitchAtFunctionLevel' => [
                'code' => '<?php
                    /** @psalm-suppress ContinueOutsideLoop */
                    function f(int $i): void {
                        switch ($i) {
                            case 2:
                                echo "two";
                                continue 2;
                        }
                    }',
            ],
            'undefinedScopeThisClassAtStatementLevel' => [
                'code' => '<?php
                    /**
                     * @psalm-scope-this Missing
                     * @psalm-suppress UndefinedDocblockClass
                     */
                    echo "a";',
            ],
            'undefinedClassOneLineInFile' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedClass
                     */
                    new B();',
            ],
            'excludeIssue' => [
                'code' => '<?php
                    fooFoo();',
                'assertions' => [],
                'ignored_issues' => ['UndefinedFunction'],
            ],
            'suppressWithNewlineAfterComment' => [
                'code' => '<?php
                    function foo() : void {
                        /**
                         * @psalm-suppress TooManyArguments
                         * here
                         */
                        echo strlen("a", "b");
                    }',
            ],
            'suppressUndefinedFunction' => [
                'code' => '<?php
                    function verify_return_type(): DateTime {
                        /** @psalm-suppress UndefinedFunction */
                        unknown_function_call();

                        return new DateTime();
                    }',
            ],
            'suppressOnArgumentNextToAnUnknownAnnotation' => [
                'code' => '<?php
                    function takesMixed(mixed $_a): void {}

                    takesMixed(
                        /**
                         * @psalm-unknown-annotation
                         * @psalm-suppress UndefinedFunction
                         */
                        unknown_function_call()
                    );',
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock', 'MixedArgument'],
                'php_version' => '8.0',
            ],
            'suppressAllStatementIssues' => [
                'code' => '<?php
                    /** @psalm-suppress all */
                    echo strlen(123, 456, 789);',
            ],
            'suppressAllFunctionIssues' => [
                'code' => '<?php
                    /** @psalm-suppress all */
                    function foo($a)
                    {
                        echo strlen(123, 456, 789);
                    }',
            ],
            'possiblyNullSuppressedAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress PossiblyNullReference */
                    class C {
                        private ?DateTime $mightBeNull = null;

                        public function m(): string {
                            return $this->mightBeNull->format("");
                        }
                    }
                ',
            ],
            'declaredTypesOfAMethodAtClassLevel' => [
                'code' => '<?php
                    /** @template T of int */
                    final class IntBox {}

                    /** @psalm-suppress InvalidTemplateParam, UndefinedDocblockClass */
                    abstract class C {
                        /** @param IntBox<string> $box */
                        public function a(IntBox $box): void {}

                        /** @return IntBox<string> */
                        abstract public function b(): IntBox;

                        /** @param Missing $missing */
                        public function c($missing): void {}
                    }',
            ],
            'varianceOfAPropertyTypeAtPropertyLevel' => [
                'code' => '<?php
                    /** @template-contravariant T */
                    final class Box {
                        /**
                         * @var T
                         * @psalm-suppress InvalidTemplateParam
                         */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }',
            ],
            'methodSignatureMismatchSuppressedAtClassLevel' => [
                'code' => '<?php
                    class ParentClass {
                        public function func(): ?string {
                            return null;
                        }
                    }

                    /** @psalm-suppress MethodSignatureMismatch */
                    class MismatchMethod extends ParentClass {
                        public function func(): void {}
                    }
                ',
            ],
            'namedArgumentsMismatchAtMethodLevel' => [
                'code' => '<?php
                    interface A {
                        public function f(int $x): void;
                    }

                    final class B implements A {
                        /**
                         * @no-named-arguments
                         * @psalm-suppress MethodSignatureMismatch
                         */
                        public function f(int $x): void {}
                    }',
            ],
            'returnTypeOfAConstructorAtMethodLevel' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-suppress MethodSignatureMustOmitReturnType */
                        public function __construct(): void {}
                    }',
            ],
            'docblockIssuesAtFunctionLevel' => [
                'code' => '<?php
                    /**
                     * @param string[] $bar
                     * @psalm-suppress InvalidDocblockParamName
                     */
                    function f(array $barb): void {}

                    /**
                     * @return array<
                     * @psalm-suppress InvalidDocblock
                     */
                    function g(): array { return []; }

                    /** @psalm-suppress InvalidDocblock */
                    final class A {
                        /** @var array< */
                        public array $a = [];
                    }

                    trait T {
                        /**
                         * @return array<
                         * @psalm-suppress InvalidDocblock
                         */
                        abstract public function h(): array;
                    }

                    final class B {
                        use T;

                        public function h(): array { return []; }
                    }

                    trait U {
                        /** @return array< */
                        abstract public function h(): array;
                    }

                    /** @psalm-suppress InvalidDocblock */
                    final class C {
                        use U;

                        public function h(): array { return []; }
                    }',
            ],
            'invalidOverrideAtMethodAndClassLevel' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-suppress InvalidOverride */
                        #[Override]
                        public function f(): void {}
                    }

                    /** @psalm-suppress InvalidOverride */
                    final class B {
                        #[Override]
                        public function f(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'interfaceImplementationsAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidTraversableImplementation, MissingTemplateParam */
                    final class A implements Traversable {}

                    /** @psalm-suppress InvalidInterfaceImplementation, UnimplementedInterfaceMethod */
                    final class B implements Throwable {}',
            ],
            'undefinedInterfaceAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    class A implements Missing {}',
            ],
            'forbiddenInheritorAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-inheritors Allowed */
                    class Base {}

                    class Allowed extends Base {}

                    /** @psalm-suppress InheritorViolation */
                    class Other extends Base {}',
            ],
            'forbiddenInheritorAtInterfaceLevel' => [
                'code' => '<?php
                    /** @psalm-inheritors Allowed */
                    interface Base {}

                    interface Allowed extends Base {}

                    /** @psalm-suppress InheritorViolation */
                    interface Other extends Base {}',
            ],
            'extendingAClassAtInterfaceLevel' => [
                'code' => '<?php
                    class A {}

                    /** @psalm-suppress UndefinedInterface */
                    interface B extends A {}',
            ],
            'undefinedMixinAtClassLevel' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedDocblockClass
                     * @mixin Missing
                     */
                    class A {}',
            ],
            'enumInterfaceImplementedByAClassAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidInterfaceImplementation, UnimplementedInterfaceMethod */
                    final class A implements UnitEnum {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constantNamedClassAtClassAndConstantLevel' => [
                'code' => '<?php
                    /** @psalm-suppress ReservedWord */
                    final class A {
                        public const CLASS = 1;
                    }

                    final class B {
                        /** @psalm-suppress ReservedWord */
                        public const CLASS = 1;
                    }',
            ],
            'enumIssuesAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidEnumCaseValue */
                    enum NotBacked {
                        case A = 1;
                    }

                    /** @psalm-suppress InvalidEnumCaseValue */
                    enum WithoutValue: int {
                        case A;
                    }

                    /** @psalm-suppress InvalidEnumCaseValue */
                    enum WrongType: int {
                        case A = "a";
                    }

                    /** @psalm-suppress InvalidEnumCaseValue */
                    enum WrongUnknownType: string {
                        case A = PHP_VERSION_ID;
                    }

                    /** @psalm-suppress DuplicateEnumCaseValue */
                    enum Duplicated: int {
                        case A = 1;
                        case B = 1;
                    }

                    /** @psalm-suppress CircularReference */
                    enum Circular: int {
                        case A = Limits::MIN + 1;
                    }

                    final class Limits {
                        public const MIN = Circular::A->value;
                    }

                    /** @psalm-suppress NoEnumProperties */
                    enum WithProperty {
                        case A;
                        public int $a = 1;
                    }

                    enum WithSuppressedProperty {
                        case A;
                        /** @psalm-suppress NoEnumProperties */
                        public int $a = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'forbiddenEnumMethodsAtMethodLevel' => [
                'code' => '<?php
                    enum A: int {
                        case One = 1;

                        /** @psalm-suppress InvalidEnumMethod */
                        public function __get(string $_name): void {}

                        /** @psalm-suppress InvalidEnumMethod */
                        public static function cases(): array { return []; }

                        /** @psalm-suppress InvalidEnumMethod */
                        public static function from(int $_value): self { return self::One; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyOverridesAtPropertyAndClassLevel' => [
                'code' => '<?php
                    class A {
                        public int $access = 1;
                        public int $set = 1;
                        final public int $final = 1;
                    }

                    final class OnProperties extends A {
                        /** @psalm-suppress OverriddenPropertyAccess */
                        protected int $access = 1;
                        /** @psalm-suppress OverriddenPropertyAccess */
                        public protected(set) int $set = 1;
                        /** @psalm-suppress OverriddenFinalProperty */
                        public int $final = 1;
                    }

                    /** @psalm-suppress OverriddenPropertyAccess, OverriddenFinalProperty */
                    final class OnClass extends A {
                        protected int $access = 1;
                        public protected(set) int $set = 1;
                        public int $final = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyTypesNotInvariantAtClassLevel' => [
                'code' => '<?php
                    class A {
                        public int $native = 1;
                        /** @var int */
                        public $docblock = 1;
                    }

                    /** @psalm-suppress NonInvariantPropertyType, NonInvariantDocblockPropertyType */
                    final class B extends A {
                        public int|string $native = 1;
                        /** @var int|string */
                        public $docblock = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'abstractPropertyWithoutItsSetHookAtClassLevelOfATrait' => [
                'code' => '<?php
                    abstract class A {
                        abstract public int $x { get; set; }
                    }

                    /** @psalm-suppress OverriddenPropertyAccess */
                    trait T {
                        public int $x { get => 1; }
                    }

                    final class B extends A {
                        use T;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'overrideOfAMissingPropertyAtClassLevelOfATrait' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidOverride */
                    trait T {
                        #[Override]
                        public int $x = 1;
                    }

                    final class A {
                        use T;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'readonlyPropertyRedeclaredAtClassLevel' => [
                'code' => '<?php
                    class A {
                        public function __construct(public readonly int $x) {}
                    }

                    /** @psalm-suppress OverriddenPropertyAccess */
                    final class B extends A {
                        public int $x = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyWithoutNativeTypeAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress MissingPropertyType */
                    final class A {
                        /** @var int */
                        public readonly $x;

                        public function __construct() {
                            $this->x = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'implicitSetVisibilityOfAReadonlyPropertyAtPropertyLevel' => [
                'code' => '<?php
                    class A {
                        public function __construct(public public(set) readonly int $x) {}
                    }

                    final class B extends A {
                        /** @psalm-suppress OverriddenPropertyAccess */
                        public readonly int $x;

                        public function __construct() {
                            $this->x = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'readonlyPropertyDefaultAtPropertyLevel' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-suppress InvalidPropertyAssignment */
                        public readonly int $x = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'missingPropertyTypeAtPropertyLevel' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @psalm-suppress MissingPropertyType
                         */
                        public $bar = "baz";
                    }
                ',
            ],
            'missingPropertyTypeAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress MissingPropertyType */
                    final class A {
                        public $first = 1;
                        public $second = 2, $third = 3;
                    }',
            ],
            'valuesOfTheMembersAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedConstant, InvalidPropertyAssignmentValue */
                    final class A {
                        const FIRST = MISSING;
                        public int $second = "two";
                    }',
            ],
            'valueOfAConstantAtInterfaceLevel' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedConstant */
                    interface A {
                        const FIRST = MISSING;
                    }',
            ],
            'propertyHooksAtClassLevel' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidReturnType, InvalidReturnStatement */
                    final class A {
                        public int $foo {
                            get => "five";
                        }

                        public function __construct(
                            public int $bar {
                                get => "six";
                            },
                        ) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHooksAtClassLevelOfATrait' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidReturnType, InvalidReturnStatement */
                    trait T {
                        public int $foo {
                            get => "five";
                        }
                    }

                    final class A {
                        use T;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'missingPropertyTypeAtClassLevelOfATrait' => [
                'code' => '<?php
                    /** @psalm-suppress MissingPropertyType */
                    trait T {
                        public $first = 1;
                    }

                    final class A {
                        use T;
                    }',
            ],
            'undefinedDocblockClassAtPropertyLevelOfAClassWithAClosure' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-suppress UndefinedDocblockClass
                         * @var list<Missing>
                         */
                        public array $items = [];

                        public function one(): int {
                            return (fn(): int => 1)();
                        }
                    }',
            ],
            'undefinedDocblockClassAtPropertyLevelOfAParentClass' => [
                'code' => '<?php
                    class A {
                        /**
                         * @psalm-suppress UndefinedDocblockClass
                         * @var list<Missing>
                         */
                        public array $items = [];
                    }

                    final class B extends A {}',
            ],
            'undefinedDocblockClassAtPropertyLevelOfATrait' => [
                'code' => '<?php
                    trait T {
                        /**
                         * @psalm-suppress UndefinedDocblockClass
                         * @var list<Missing>
                         */
                        public array $items = [];
                    }

                    final class A {
                        use T;
                    }',
            ],
            'undefinedDocblockClassAtClassLevelOfAParentClass' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedDocblockClass */
                    class A {
                        /** @var list<Missing> */
                        public array $items = [];
                    }

                    final class B extends A {}',
            ],
            'undefinedDocblockClassAtClassLevelOfATrait' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedDocblockClass */
                    trait T {
                        /** @var list<Missing> */
                        public array $items = [];
                    }

                    final class A {
                        use T;
                    }',
            ],
            'undefinedDocblockClassOfATraitAtClassLevelOfTheClassUsingIt' => [
                'code' => '<?php
                    trait T {
                        /** @var list<Missing> */
                        public array $items = [];
                    }

                    /** @psalm-suppress UndefinedDocblockClass */
                    final class A {
                        use T;
                    }',
            ],
            'issuesOfTheTraitsOfAUseStatement' => [
                'code' => '<?php
                    trait Counter {
                        public int $count = 0;

                        public function increment(): void {
                            $this->count++;
                        }
                    }

                    /** @deprecated */
                    trait Old {}

                    /** @psalm-require-extends Exception */
                    trait ForExceptions {}

                    /** @psalm-require-implements Countable */
                    trait ForCountables {}

                    trait UsesOld {
                        /** @psalm-suppress DeprecatedTrait */
                        use Old;
                    }

                    /** @psalm-immutable */
                    final class A {
                        /** @psalm-suppress MutableDependency Counts on purpose */
                        use Counter;
                    }

                    final class B {
                        use UsesOld;

                        /** @psalm-suppress ExtensionRequirementViolation, ImplementationRequirementViolation */
                        use ForExceptions, ForCountables;

                        /** @psalm-suppress UndefinedTrait */
                        use Missing;
                    }',
            ],
            'issuesOfTheAdaptationsAndTypeArgumentsOfAUseStatement' => [
                'code' => '<?php
                    trait Greeter {
                        public function hello(): void {}
                    }

                    /** @template T of array-key */
                    trait Holder {
                        /** @var T|null */
                        public $key = null;
                    }

                    trait UsesGreeter {
                        /** @psalm-suppress UndefinedMethod */
                        use Greeter {
                            missing as private;
                        }
                    }

                    final class Aliases {
                        /** @psalm-suppress UndefinedMethod */
                        use Greeter {
                            missing as bye;
                        }
                        use UsesGreeter;
                    }

                    final class MissesAnArgument {
                        /** @psalm-suppress MissingTemplateParam */
                        use Holder;
                    }

                    final class GivesTwoArguments {
                        /**
                         * @use Holder<int, string>
                         * @psalm-suppress TooManyTemplateParams
                         */
                        use Holder;
                    }

                    final class IsOutOfTheBound {
                        /**
                         * @use Holder<float>
                         * @psalm-suppress InvalidTemplateParam
                         */
                        use Holder;
                    }

                    final class NamesAnotherTrait {
                        /**
                         * @use Greeter<int>
                         * @psalm-suppress InvalidDocblock, MissingTemplateParam
                         */
                        use Holder;
                    }

                    trait UsesHolder {
                        /**
                         * @use Holder<
                         * @psalm-suppress InvalidDocblock
                         */
                        use Holder;
                    }

                    final class UsesUsesHolder {
                        use UsesHolder;
                    }',
            ],
            'undefinedDocblockClassAtPropertyLevelOfAPromotedProperty' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-suppress UndefinedDocblockClass */
                        public function __construct(
                            /**
                             * @psalm-suppress UndefinedDocblockClass
                             * @var list<Missing>
                             */
                            public array $items,
                        ) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'severalIssuesAtPropertyLevel' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-suppress MissingTemplateParam, InvalidTemplateParam because reasons
                         * @var ArrayObject<stdClass|string>|null
                         */
                        public ?ArrayObject $items = null;
                    }',
            ],
            'mismatchingDocblockPropertyTypeAtPropertyLevel' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-suppress MismatchingDocblockPropertyType
                         * @var string
                         */
                        public ?int $value = null;
                    }',
            ],
            'undefinedNativeClassAtPropertyLevel' => [
                'code' => '<?php
                    class A {
                        /** @psalm-suppress UndefinedClass */
                        public ?Missing $item = null;
                    }

                    final class B extends A {
                        /** @return Closure(): int */
                        public function one(): Closure {
                            return fn(): int => 1;
                        }
                    }',
            ],
            'suppressUnusedSuppression' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @psalm-suppress UnusedPsalmSuppress, MissingPropertyType
                         */
                        public string $bar = "baz";

                        /**
                         * @psalm-suppress UnusedPsalmSuppress, MissingReturnType
                         */
                        public function foobar(): string
                        {
                            return "foobar";
                        }
                    }
                ',
            ],
            'suppressUnevaluatedCode' => [
                'code' => '<?php
                    die();
                    /**
                     * @psalm-suppress UnevaluatedCode
                     */
                    break;
                ',
            ],
            'usedInaccessibleMethodSuppressionIsNotReported' => [
                'code' => '<?php
                    final class A {
                        private function f(): void {}
                    }

                    function g(A $a): void {
                        /** @psalm-suppress InaccessibleMethod */
                        $a->f();
                    }',
            ],
            'suppressionOfADeclarationThatNeverRunsReplacedByAClassAlias' => [
                'code' => '<?php
                    /** @psalm-suppress TypeDoesNotContainType */
                    if (false) {
                        /** @psalm-suppress MissingConstructor */
                        class OldName {
                            public int $count;
                        }
                    }
                    class NewName {}
                    class_alias(NewName::class, OldName::class);',
            ],
            'classInheritingAPrivateConstructorThatInitialisesItsProperties' => [
                'code' => '<?php
                    class Base {
                        protected int $a;

                        private function __construct() {
                            $this->a = 5;
                        }
                    }

                    final class Concrete extends Base {}',
            ],
            'classInheritingAPrivateConstructorOfATraitThatInitialisesItsProperties' => [
                'code' => '<?php
                    trait T {
                        protected int $a;

                        private function __construct() {
                            $this->a = 5;
                        }
                    }

                    class Base {
                        use T;
                    }

                    final class Concrete extends Base {}',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'suppressionsOfSeveralEchoedExpressionsEndWithTheEcho' => [
                'code' => '<?php
                    function render(): void {
                        echo /** @psalm-suppress UndefinedVariable */ $a, /** @psalm-suppress MixedArgument */ $b;
                        echo $c;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30',
            ],
            'undefinedClassOneLineWithLineAfter' => [
                'code' => '<?php
                    class A {
                        public function b() {
                            /**
                             * @psalm-suppress UndefinedClass
                             */
                            new B();
                            new C();
                        }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33 - Class, interface or enum named C',
            ],
            'undefinedClassOneLineInFileAfter' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedClass
                     */
                    new B();
                    new C();',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - Class, interface or enum named C',
            ],
            'missingParamTypeShouldntPreventUndefinedClassError' => [
                'code' => '<?php
                    /** @psalm-suppress MissingParamType */
                    function foo($s = Foo::BAR) : void {}',
                'error_message' => 'UndefinedClass',
            ],
            'suppressionOfAClassEndsWithItsMembers' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    final class A {
                        const FIRST = 1;
                        public int $second = 2;
                        public int $third {
                            get => 3;
                        }
                    }

                    final class B {
                        public function get(): object {
                            return new Missing();
                        }
                    }',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'suppressUnusedSuppressionByItselfIsNotSuppressed' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @psalm-suppress UnusedPsalmSuppress
                         */
                        public string $bar = "baz";
                    }
                ',
                'error_message' => 'UnusedPsalmSuppress',
            ],
            'suppressionOfAPropertyDoesNotApplyToTheNextOne' => [
                'code' => '<?php
                    class A {
                        /**
                         * @psalm-suppress UndefinedDocblockClass
                         * @var list<Missing>
                         */
                        public array $items = [];

                        /** @var list<Missing> */
                        public array $others = [];
                    }

                    final class B extends A {
                        public function one(): int {
                            return (fn(): int => 1)();
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'unusedInaccessibleMethodSuppressionIsReported' => [
                'code' => '<?php
                    final class A {
                        public function f(): void {}
                    }

                    function g(A $a): void {
                        /** @psalm-suppress InaccessibleMethod */
                        $a->f();
                    }',
                'error_message' => 'UnusedPsalmSuppress - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:45',
            ],
            'explicitCallOfAPrivateParentConstructorIsInaccessible' => [
                'code' => '<?php
                    class Base {
                        private function __construct() {}
                    }

                    final class Concrete extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
        ];
    }
}
