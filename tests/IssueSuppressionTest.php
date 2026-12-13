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
