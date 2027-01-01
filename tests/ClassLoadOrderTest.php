<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ClassLoadOrderTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testConstantOfAnotherFileDefinedInAFunctionOfTheFile(): void
    {
        $this->project_analyzer->getCodebase()->all_constants_global = true;

        $this->addFile(
            'config.php',
            '<?php
                const APP_ENV = "prod";',
        );
        $this->addFile(
            'main.php',
            '<?php
                echo APP_ENV;

                function fallbackEnv(): void {
                    define("APP_ENV", "dev");
                }',
        );

        $this->analyzeFile('main.php', new Context());
    }

    public function testHoistedConstantDefinedInAFunctionOfTheFile(): void
    {
        $this->project_analyzer->getCodebase()->config->hoist_constants = true;

        $this->addFile(
            'main.php',
            '<?php
                final class B {
                    public const C = A;
                }

                echo A;
                echo B::C;

                if (rand(0, 1)) {
                    define("D", 2);
                }

                function declareA(): void {
                    echo D;
                    define("A", 1);
                }',
        );

        $this->analyzeFile('main.php', new Context());
    }

    public function testConstantUsedBeforeItsDeclarationInAFileWithAnUppercasePath(): void
    {
        $this->addFile(
            'Src' . DIRECTORY_SEPARATOR . 'Main.php',
            '<?php
                echo A;

                const A = 5;',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('Const A is used before its declaration');

        $this->analyzeFile('Src' . DIRECTORY_SEPARATOR . 'Main.php', new Context());
    }

    public function testClassConstantResolvedWithTheAliasesOfItsFile(): void
    {
        $this->project_analyzer->getCodebase()->all_constants_global = true;

        $this->addFile(
            'other.php',
            '<?php
                namespace Other;

                const FOO = 1;',
        );
        $this->addFile(
            'lib.php',
            '<?php
                namespace Lib;

                use const Other\FOO;

                final class B {
                    public const C = FOO;
                }',
        );
        $this->addFile(
            'main.php',
            '<?php
                $c = \Lib\B::C;

                const FOO = 2;

                echo $c;',
        );

        $this->analyzeFile('main.php', new Context());
    }

    public function testClassConstantNeedingAnAliasedConstantDeclaredFurtherDown(): void
    {
        $this->addFile(
            'lib.php',
            '<?php
                namespace Lib;

                use const Other\FOO;

                final class B {
                    public const C = FOO;
                }',
        );
        $this->addFile(
            'main.php',
            '<?php
                namespace Main {
                    echo \Lib\B::C;
                }

                namespace Other {
                    const FOO = 2;
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('Const Other\FOO is used before its declaration, by class Lib\B');

        $this->analyzeFile('main.php', new Context());
    }

    public function testUnqualifiedConstantOfANamespaceAnotherFileDeclaresIsNotTheGlobalOneTheFileDefines(): void
    {
        $this->addFile(
            'lib.php',
            '<?php
                namespace Ns;

                const VALUE = 1;',
        );
        $this->addFile(
            'main.php',
            '<?php
                namespace Ns;

                define("VALUE", "global");

                /** @psalm-check-type-exact $value = 1 */
                $value = VALUE;',
        );

        $this->expectNotToPerformAssertions();
        $this->analyzeFile('main.php', new Context());
    }

    public function testUnqualifiedConstantOfANamespaceAnotherFileDeclaresIsNotTheGlobalOneDeclaredFurtherDown(): void
    {
        $this->addFile(
            'lib.php',
            '<?php
                namespace Ns;

                const VALUE = 1;',
        );
        $this->addFile(
            'main.php',
            '<?php
                namespace Ns {
                    echo VALUE;
                }

                namespace {
                    const VALUE = 2;
                }',
        );

        $this->analyzeFile('main.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'singleFileInheritance' => [
                'code' => '<?php
                    class A extends B {}

                    class B {
                        public function fooFoo(): void {
                            $a = new A();
                            $a->barBar();
                        }

                        protected function barBar(): void {
                            echo "hello";
                        }
                    }',
            ],
            'nativeConstantUsedBeforeItsPolyfill' => [
                'code' => '<?php
                    echo PHP_EOL;

                    if (!defined("PHP_EOL")) {
                        define("PHP_EOL", "\n");
                    }',
            ],
            'polyfillOfStringableWithoutToString' => [
                'code' => '<?php
                    interface Stringable {}

                    class RandomException extends Exception {}',
            ],
            'polyfillOfStringableWithoutToStringAndClassesOverridingIt' => [
                'code' => '<?php
                    interface Stringable {}

                    class A extends Exception {
                        public function __toString(): string {
                            return "a";
                        }
                    }

                    class B extends A {
                        public function __toString(): string {
                            return "b";
                        }
                    }

                    class C extends ReflectionMethod {
                        public function __toString(): string {
                            return "c";
                        }
                    }

                    $string = (string) new B() . (string) new Exception("a");',
                'assertions' => [
                    '$string' => 'string',
                ],
            ],
            'polyfillOfStringableWithoutToStringAndInterfaceExtendingThrowable' => [
                'code' => '<?php
                    interface Stringable {}

                    interface A extends Throwable {}

                    interface B extends A {
                        public function __toString(): string;
                    }',
            ],
            'constSandwich' => [
                'code' => '<?php
                    class A { const B = 42;}
                    $a = A::B;
                    class C {}',
            ],
            'deferredReference' => [
                'code' => '<?php
                    class B {
                        const C = A;
                    }

                    const A = 5;

                    $a = B::C;',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'deferredReferenceNotEvaluatedYet' => [
                'code' => '<?php
                    class B {
                        const C = A;
                        const D = 1;

                        public static function m(): int {
                            return A;
                        }
                    }

                    function f(): B {
                        return new B;
                    }

                    $d = B::D;
                    $class = B::class;
                    $f = fn(): int => B::C;
                    $is_b = $d instanceof B;
                    $is_five = defined("A") && A === 5;

                    const A = 5;

                    $m = B::m();',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'deferredReferenceFallsBackToGlobalConstant' => [
                'code' => '<?php
                    namespace Ns;

                    class B {
                        const C = PHP_EOL;
                    }

                    new B;

                    const PHP_EOL = "x";',
            ],
            'deferredReferenceFallsBackToTheGlobalConstantTheFileDeclared' => [
                'code' => '<?php
                    namespace App;

                    define("STATE", "global");

                    echo STATE;

                    const STATE = "app";',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'constantDefinedFurtherDownALoopBody' => [
                'code' => '<?php
                    /** @var list<string> $argv */
                    foreach ($argv as $k => $arg) {
                        if ($k > 0) {
                            echo FIRST_ARG;
                        }
                        if (!defined("FIRST_ARG")) {
                            define("FIRST_ARG", "x");
                        }
                    }',
            ],
            'constantDefinedFurtherDownADoWhileBody' => [
                'code' => '<?php
                    do {
                        if (rand(0, 1)) {
                            echo A;
                        }
                        define("A", "x");
                    } while (rand(0, 1));',
            ],
            'constantDefinedFurtherDownALoopReadInItsCondition' => [
                'code' => '<?php
                    while (rand(0, 1) && A) {
                        define("A", true);
                    }',
            ],
            'constantDefinedFurtherDownALoopReadInAnInnerLoop' => [
                'code' => '<?php
                    while (rand(0, 1)) {
                        while (rand(0, 1)) {
                            if (rand(0, 1)) {
                                echo A;
                            }
                        }
                        define("A", 1);
                    }',
            ],
            'constantDefinedFurtherDownALoopNeededByAClass' => [
                'code' => '<?php
                    class B {
                        const C = A;
                    }

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            new B;
                        }
                        define("A", 1);
                    }',
            ],
            'constantOfANamespaceWrittenInAnotherCase' => [
                'code' => '<?php
                    namespace App\Config;

                    const LIMIT = 1;

                    echo \APP\config\LIMIT;',
            ],
            'deferredReferenceDefinedWithDefine' => [
                'code' => '<?php
                    class B {
                        const C = A;
                    }

                    function init(): void {
                        define("A", 1);
                    }

                    init();
                    new B;
                    define("A", 2);',
            ],
            'deferredReferenceCheckedWithDefinedKeepsItsType' => [
                'code' => '<?php
                    if (defined("A")) {
                        $y = A;
                    }

                    const A = 5;',
                'assertions' => [
                    '$y===' => '5',
                ],
            ],
            'deferredReferenceCheckedWithLeadingBackslash' => [
                'code' => '<?php
                    if (defined("\\\\A")) {
                        $y = A;
                    }

                    const A = 5;',
                'assertions' => [
                    '$y===' => '5',
                ],
            ],
            'classNeedingDeferredConstantUsedWhereDefined' => [
                'code' => '<?php
                    class B {
                        const C = A;
                    }

                    if (defined("A")) {
                        new B;
                        $y = B::C;
                    }

                    const A = 5;',
            ],
            'deferredReferenceInConstructorDefaultPassed' => [
                'code' => '<?php
                    final class B {
                        public function __construct(int $x = A, int $y = A) {}
                    }

                    $b = new B(3, 4);
                    $c = new B(y: 4, x: 3);

                    const A = 5;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'deferredReferenceAfterDefinedOrExit' => [
                'code' => '<?php
                    defined("A") || exit;

                    $y = A;

                    const A = 5;',
                'assertions' => [
                    '$y===' => '5',
                ],
            ],
            'deferredReferenceToAnotherEnumCase' => [
                'code' => '<?php
                    enum E: int {
                        case X = 1;
                        case Y = A;
                    }

                    class B {
                        const C = E::X;
                    }

                    $c = B::C;

                    const A = 5;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'moreCyclicalReferences' => [
                'code' => '<?php
                    class B extends C {
                        public function d(): A {
                            return new A;
                        }
                    }
                    class C {
                        /** @var string */
                        public $p = A::class;
                        public static function e(): void {}
                    }
                    class A extends B {
                        private function f(): void {
                            self::e();
                        }
                    }',
            ],
            'referenceToSubclassInMethod' => [
                'code' => '<?php
                    class A {
                        public function b(B $b): void {

                        }

                        public function c(): void {

                        }
                    }

                    class B extends A {
                        public function d(): void {
                            $this->c();
                        }
                    }',
            ],
            'referenceToClassInMethod' => [
                'code' => '<?php
                    class A {
                        public function b(A $b): void {
                            $b->b(new A());
                        }
                    }',
            ],
            'classTraversal' => [
                'code' => '<?php
                    namespace Foo;

                    /** @psalm-no-seal-properties */
                    class A {
                        /** @var string */
                        protected $foo = C::DOPE;

                        /** @return string */
                        public function __get(string $s) {
                            return "foo";
                        }
                    }

                    class B extends A {
                        /** @return void */
                        public function foo() {
                            echo (new C)->bar;
                        }
                    }

                    class C extends B {
                        const DOPE = "dope";
                    }',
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
            'inheritanceLoopOne' => [
                'code' => '<?php
                    class C extends C {}',
                'error_message' => 'Circular reference',
            ],
            'inheritanceLoopTwo' => [
                'code' => '<?php
                    class E extends F {}
                    class F extends E {}',
                'error_message' => 'Circular reference',
            ],
            'inheritanceLoopThree' => [
                'code' => '<?php
                    class G extends H {}
                    class H extends I {}
                    class I extends G {}',
                'error_message' => 'Circular reference',
            ],
            'invalidDeferredReference' => [
                'code' => '<?php
                    class B {
                        const C = A;
                    }

                    $b = (new B);

                    const A = 5;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:27 - Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceInConstantFetch' => [
                'code' => '<?php
                    class B {
                        const C = A;
                    }

                    $c = B::C;

                    const A = 5;',
                'error_message' => 'Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceInPropertyDefault' => [
                'code' => '<?php
                    class B {
                        /** @var int */
                        public $p = A;
                    }

                    new B;

                    const A = 5;',
                'error_message' => 'Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceInConstructorDefault' => [
                'code' => '<?php
                    final class B {
                        public function __construct(int $x = 1, int $y = A) {}
                    }

                    $b = new B(3);

                    const A = 5;',
                'error_message' => 'Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceByAnotherConstantOfAClassUsedBefore' => [
                'code' => '<?php
                    class B {
                        const X = 1;
                        const Y = A;
                    }

                    $x = B::X;
                    $y = B::Y;

                    const A = 5;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26 - Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceInConstructorDefaultLeftOutAfterACallPassingIt' => [
                'code' => '<?php
                    final class B {
                        public function __construct(int $x = 1, int $y = A) {}
                    }

                    $b = new B(1, 2);
                    $c = new B(3);

                    const A = 5;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:26 - Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceDefinedInFunctionNotCalled' => [
                'code' => '<?php
                    function f(): void {
                        define("A", 1);
                    }

                    echo A;

                    const A = 5;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - Const A is used before its declaration',
            ],
            'invalidReferenceInLoopToConstantDeclaredAfterIt' => [
                'code' => '<?php
                    foreach ([1, 2] as $_) {
                        echo A;
                    }

                    define("A", 1);',
                'error_message' => 'Const A is used before its declaration',
            ],
            'invalidReferenceBeforeTheLoopThatDefinesTheConstant' => [
                'code' => '<?php
                    echo A;

                    foreach ([1, 2] as $_) {
                        define("A", 1);
                    }',
                'error_message' => 'Const A is used before its declaration',
            ],
            'invalidReferenceInTheIteratedExpressionOfTheLoopThatDefinesTheConstant' => [
                'code' => '<?php
                    foreach ([A] as $_) {
                        define("A", 1);
                    }',
                'error_message' => 'Const A is used before its declaration',
            ],
            'invalidReferenceAfterALoopInAFunctionDefiningTheConstant' => [
                'code' => '<?php
                    function f(): void {
                        foreach ([1, 2] as $_) {
                            define("A", 1);
                        }
                    }

                    echo A;

                    const A = 5;',
                'error_message' => 'Const A is used before its declaration',
            ],
            'invalidReferenceInLoopToConstantDefinedOnlyInAClosureOfTheLoop' => [
                'code' => '<?php
                    while (rand(0, 1)) {
                        echo A;
                        $f = function (): void {
                            define("A", 1);
                        };
                    }

                    const A = 5;',
                'error_message' => 'Const A is used before its declaration',
            ],
            'invalidDeferredReferenceCheckedWithDefinedInOtherBranch' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        if (defined("A")) {
                            echo "defined";
                        }
                    }

                    echo A;

                    const A = 5;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26 - Const A is used before its declaration',
            ],
            'invalidDeferredReferenceToAConstantAnotherNamespaceOfTheFileAlsoDeclares' => [
                'code' => '<?php
                    namespace A {
                        const VALUE = 1;
                    }

                    namespace B {
                        echo VALUE;

                        const VALUE = "b";
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30 - Const B\\VALUE is used before its declaration',
            ],
            'invalidDeferredReferenceToAGlobalConstantOfTheNameOfAnImportedOne' => [
                'code' => '<?php
                    namespace Lib {
                        const FOO = 1;
                    }

                    namespace App {
                        use const Lib\FOO;

                        echo FOO;
                        echo \FOO;
                    }

                    namespace {
                        const FOO = 2;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30 - Const FOO is used before its declaration',
            ],
            'invalidDeferredReferenceAfterTheOtherConstantsOfTheFile' => [
                'code' => '<?php
                    const A = 1;
                    echo A;
                    const B = 2;
                    echo B . C;
                    const C = 3;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Const C is used before its declaration',
            ],
            'invalidDeferredReferenceInStaticPropertyFetch' => [
                'code' => '<?php
                    class B {
                        const C = A;

                        /** @var int */
                        public static $s = 1;
                    }

                    $s = B::$s;

                    const A = 5;',
                'error_message' => 'Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceToClassDeclaredLater' => [
                'code' => '<?php
                    $b = new B;

                    const A = 5;

                    class B {
                        const C = A;
                    }',
                'error_message' => 'Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceInBranch' => [
                'code' => '<?php
                    class B {
                        const C = A;
                    }

                    if (rand(0, 1)) {
                        new B;
                    }

                    const A = 5;',
                'error_message' => 'Const A is used before its declaration, by class B',
            ],
            'invalidDeferredReferenceInNamespace' => [
                'code' => '<?php
                    namespace Ns;

                    class B {
                        const C = A;
                    }

                    new B;

                    const A = 5;',
                'error_message' => 'Const Ns\\A is used before its declaration, by class Ns\\B',
            ],
            'invalidUndefinedConstantAfterDefinedGuard' => [
                'code' => '<?php
                    if (defined("LIB_LOADED")) {
                        return;
                    }

                    const LIB_LOADED = true;

                    echo UNKNOWN_CONST;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26 - Const UNKNOWN_CONST is not defined',
            ],
            'invalidDeferredReferenceInEnumCase' => [
                'code' => '<?php
                    enum E: int {
                        case X = 1;
                        case Y = A;
                    }

                    $x = E::X;

                    const A = 5;',
                'error_message' => 'Const A is used before its declaration, by class E',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'invalidDeferredGlobalConstantFetch' => [
                'code' => '<?php
                    echo A;

                    const A = 5;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:26 - Const A is used before its declaration',
            ],
            'invalidDeferredFetchOfAConstantWhoseNameDiffersOnlyInCase' => [
                'code' => '<?php
                    const LIMIT = 1;

                    echo LIMIT;
                    echo limit;

                    const limit = 2;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:26 - Const limit is used before its declaration',
            ],
            'invalidDeferredFetchOfAConstantWhoseNameDiffersOnlyInCaseWithDefine' => [
                'code' => '<?php
                    define("LIMIT", 1);

                    echo LIMIT;
                    echo limit;

                    define("limit", 2);',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:26 - Const limit is used before its declaration',
            ],
            'invalidDeferredFetchOfAConstantDefinedInALoopUnderANameOfAnotherCase' => [
                'code' => '<?php
                    foreach ([1, 2] as $_) {
                        define("LIMIT", 1);
                        echo limit;
                    }

                    const limit = 2;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30 - Const limit is used before its declaration',
            ],
            'invalidDeferredGlobalConstantFetchFromNamespace' => [
                'code' => '<?php
                    namespace Ns {
                        echo A;
                    }

                    namespace {
                        const A = 5;
                    }',
                'error_message' => 'Const A is used before its declaration',
            ],
            'invalidDeferredNamespacedConstantFetch' => [
                'code' => '<?php
                    namespace Ns;

                    echo A;

                    const A = 5;',
                'error_message' => 'Const Ns\\A is used before its declaration',
            ],
        ];
    }
}
