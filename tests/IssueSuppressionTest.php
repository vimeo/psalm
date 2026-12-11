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
     * A suppression of a taint issue in front of a statement drops the flows of its taints through the statement,
     * wherever the issue would be reported, and is used if it drops one that reaches a sink of its taints
     */
    #[DataProvider('providerSuppressedTaints')]
    public function testSuppressedTaintIsNotReportedAndTheSuppressionIsUsed(string $code): void
    {
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerSuppressedTaints(): iterable
    {
        $sink = '<?php
                /** @psalm-taint-sink html $html */
                function render(string $html): void {}
                ';

        yield 'atTheSink' => [$sink . '
                /** @psalm-suppress TaintedHtml */
                render((string) filter_input(INPUT_GET, "foo"));'];
        yield 'beforeTheSink' => [$sink . '
                function show(string $html): void {
                    render($html);
                }

                $a = (string) filter_input(INPUT_GET, "foo");
                /** @psalm-suppress TaintedHtml the flow is dropped here, the issue would be in show() */
                $b = $a;
                show($b);'];
        yield 'inAFunction' => [$sink . '
                /** @psalm-suppress TaintedHtml */
                function show(): void {
                    $a = (string) filter_input(INPUT_GET, "foo");
                    render($a);
                }'];
        yield 'inASpecializedFunction' => [$sink . '
                /** @psalm-taint-specialize */
                function pass(string $s): string {
                    /** @psalm-suppress TaintedHtml */
                    $t = $s;
                    return $t;
                }

                render(pass((string) filter_input(INPUT_GET, "foo")));'];
        yield 'onAPathMadeOfSteps' => [$sink . '
                /**
                 * @param array<string, array<string, string>> $a
                 * @psalm-flow ($a) -(arrayvalue-fetch+arrayvalue-fetch)-> return
                 */
                function inner(array $a): string {
                    return "";
                }

                /** @psalm-suppress TaintedHtml */
                $s = inner(["k" => ["k" => (string) filter_input(INPUT_GET, "foo")]]);
                render($s);'];
        yield 'aKeyWrittenInTheCode' => ['<?php
                final class Token {
                    private const LEGACY_KEY = "0123456789abcdef";

                    public static function check(string $data, string $mac): bool {
                        /** @psalm-suppress TaintedHardcodedSecret the legacy key is accepted until the tokens expire */
                        return hash_equals(self::sign($data, self::LEGACY_KEY), $mac);
                    }

                    private static function sign(string $data, string $key): string {
                        return hash_hmac("sha256", $data, $key);
                    }
                }'];
    }

    #[DataProvider('providerUnusedTaintSuppressions')]
    public function testUnusedTaintSuppressionIsReported(string $code): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^UnusedPsalmSuppress/');

        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerUnusedTaintSuppressions(): iterable
    {
        $sink = '<?php
                /** @psalm-taint-sink html $html */
                function render(string $html): void {}
                ';

        yield 'noSinkOfTheTaint' => [$sink . '
                /** @psalm-suppress TaintedHtml, TaintedSql */
                render((string) filter_input(INPUT_GET, "foo"));'];
        yield 'escapedBeforeTheSink' => [$sink . '
                /** @psalm-taint-escape html */
                function escape(string $s): string {
                    return $s;
                }

                /** @psalm-suppress TaintedHtml */
                $a = (string) filter_input(INPUT_GET, "foo");
                render(escape($a));'];
        yield 'aStringWrittenInTheCodeNoKeyTakes' => ['<?php
                /** @psalm-suppress TaintedHardcodedSecret */
                $iv = "0123456789abcdef";
                echo $iv;'];
        yield 'noTaint' => [$sink . '
                /** @psalm-suppress TaintedHtml */
                render("foo");'];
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
        ];
    }
}
