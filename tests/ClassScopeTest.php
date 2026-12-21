<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class ClassScopeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testInaccessiblePrivateMethodFromTheGlobalScopeHasNoContext(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/InaccessibleMethod - .*Cannot access private method A::__construct$/');

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    private function __construct() {}
                }

                new A();',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMethodDeniedByAProviderFromTheGlobalScopeHasNoContext(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/InaccessibleMethod - .*Cannot access method VisibilityDenied::foo$/');

        $this->project_analyzer->getCodebase()->methods->visibility_provider->registerClosure(
            'VisibilityDenied',
            static fn(): bool => false,
        );

        $this->addFile(
            'somefile.php',
            '<?php
                class VisibilityDenied {
                    public function foo(): void {}
                }

                (new VisibilityDenied())->foo();',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testArgumentsOfACallAProviderMakesVisibleAreChecked(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->getCodebase()->methods->visibility_provider->registerClosure(
            'A',
            static fn(): bool => true,
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    private function __construct(int $i) { echo $i; }
                    private static function s(int $i): void { echo $i; }
                    private function m(int $i): void { echo $i; }
                }
                $a = new A("a");
                A::s("a");
                $a->m("a");',
        );
        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['InvalidScalarArgument 7', 'InvalidScalarArgument 8', 'InvalidScalarArgument 9'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testNewOfAConstructorAProviderMakesVisibleInfersTheTemplates(): void
    {
        $this->project_analyzer->getCodebase()->methods->visibility_provider->registerClosure(
            'A',
            static fn(): bool => true,
        );

        $context = new Context();
        $this->addFile(
            'somefile.php',
            '<?php
                /** @template T */
                final class A {
                    /** @param T $t */
                    private function __construct(public $t) {}
                }
                $a = new A("a");
                $t = $a->t;',
        );
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile('somefile.php', $context);

        self::assertSame("'a'", $context->vars_in_scope['$t']->getId());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'accessiblePrivateMethodFromSubclass' => [
                'code' => '<?php
                    class A {
                        private function fooFoo(): void {

                        }

                        private function barBar(): void {
                            $this->fooFoo();
                        }
                    }',
            ],
            'accessibleProtectedMethodFromSubclass' => [
                'code' => '<?php
                    class A {
                        protected function fooFoo(): void {
                        }
                    }

                    class B extends A {
                        public function doFoo(): void {
                            $this->fooFoo();
                        }
                    }',
            ],
            'accessibleProtectedMethodFromOtherSubclass' => [
                'code' => '<?php
                    class A {
                        protected function fooFoo(): void {
                        }
                    }

                    class B extends A { }

                    class C extends A {
                        public function doFoo(): void {
                            (new B)->fooFoo();
                        }
                    }',
            ],
            'protectedMethodOverriddenInOtherSubclassIsNotHiddenByMagicCall' => [
                'code' => '<?php
                    class A {
                        protected function fooFoo(): int {
                            return 1;
                        }

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string {
                            return $name;
                        }
                    }

                    class B extends A {
                        protected function fooFoo(): int {
                            return 2;
                        }
                    }

                    class C extends A {
                        public function doFoo(B $b): int {
                            return $b->fooFoo();
                        }
                    }

                    $result = (new C)->doFoo(new B);',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'protectedStaticMethodOverriddenInOtherSubclassIsNotHiddenByMagicCallStatic' => [
                'code' => '<?php
                    class A {
                        protected static function fooFoo(): int {
                            return 1;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): string {
                            return $name;
                        }
                    }

                    class B extends A {
                        protected static function fooFoo(): int {
                            return 2;
                        }
                    }

                    class C extends A {
                        public static function doFoo(): int {
                            return B::fooFoo();
                        }
                    }

                    $result = C::doFoo();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'protectedMethodOfAGrandparentOverriddenInOtherSubclassIsNotHiddenByMagicCall' => [
                'code' => '<?php
                    class G {
                        protected function fooFoo(): int {
                            return 1;
                        }

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string {
                            return $name;
                        }
                    }

                    class A extends G {}

                    class B extends A {
                        protected function fooFoo(): int {
                            return 2;
                        }
                    }

                    class C extends G {
                        public function doFoo(B $b): int {
                            return $b->fooFoo();
                        }
                    }',
            ],
            'protectedMethodOfTheClassOverriddenByTheTraitOfASubclassIsAccessible' => [
                'code' => '<?php
                    trait T {
                        protected function fooFoo(): int {
                            return 2;
                        }
                    }

                    class A {
                        protected function fooFoo(): int {
                            return 1;
                        }

                        public function doFoo(B $b): int {
                            return $b->fooFoo();
                        }
                    }

                    class B extends A {
                        use T;
                    }',
            ],
            'accessibleProtectedPropertyFromSubclass' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        protected $fooFoo = "";
                    }

                    class B extends A {
                        public function doFoo(): void {
                            echo $this->fooFoo;
                        }
                    }',
            ],
            'accessibleProtectedPropertyFromGreatGrandparent' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        protected $fooFoo = "";
                    }

                    class B extends A { }

                    class C extends B { }

                    class D extends C {
                        public function doFoo(): void {
                            echo $this->fooFoo;
                        }
                    }',
            ],
            'accessibleProtectedPropertyFromOtherSubclass' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        protected $fooFoo = "";
                    }

                    class B extends A {
                    }

                    class C extends A {
                        public function fooFoo(): void {
                            $b = new B();
                            $b->fooFoo = "hello";
                        }
                    }',
            ],
            'accessibleStaticPropertyFromSubclass' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        protected static $fooFoo = "";

                        public function barBar(): void {
                            echo self::$fooFoo;
                        }
                    }

                    class B extends A {
                        public function doFoo(): void {
                            echo A::$fooFoo;
                        }
                    }',
            ],
            'definedPrivateMethod' => [
                'code' => '<?php
                    class A {
                        public function foo(): void {
                            if ($this instanceof B) {
                                $this->boop();
                            }
                        }

                        private function boop(): void {}
                    }

                    class B extends A {
                        private function boop(): void {}
                    }',
            ],
            'allowMethodCallToProtectedFromParent' => [
                'code' => '<?php
                    class A {
                        public function __construct() {
                            B::foo();
                        }
                    }

                    class B extends A {
                        protected static function foo(): void {
                            echo "here";
                        }
                    }',
            ],
            'internalObjectsWithAPrivateConstructorComeFromTheirFactories' => [
                'code' => '<?php
                    function gen(): Generator {
                        yield 1;
                    }

                    $g = gen();
                    $c = Closure::fromCallable("strlen");
                    $h = hash_init("sha256");
                    $w = WeakReference::create(new stdClass());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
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
            'inaccessiblePrivateMethod' => [
                'code' => '<?php
                    class A {
                        private function fooFoo(): void {

                        }
                    }

                    (new A())->fooFoo();',
                'error_message' => 'InaccessibleMethod',
            ],
            'inaccessibleProtectMethod' => [
                'code' => '<?php
                    class A {
                        protected function fooFoo(): void {

                        }
                    }

                    (new A())->fooFoo();',
                'error_message' => 'InaccessibleMethod',
            ],
            'inaccessiblePrivateMethodFromSubclass' => [
                'code' => '<?php
                    class A {
                        private function fooFoo(): void {

                        }
                    }

                    class B extends A {
                        public function doFoo(): void {
                            $this->fooFoo();
                        }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'inaccessibleProtectredMethodFromOtherSubclass' => [
                'code' => '<?php
                    trait T {
                        protected function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;
                    }

                    class C {
                        use T;

                        public function doFoo(): void {
                            (new B)->fooFoo();
                        }
                    }',
                'error_message' => 'InaccessibleMethod',
            ],
            'inaccessiblePrivateProperty' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        private $fooFoo;
                    }

                    echo (new A())->fooFoo;',
                'error_message' => 'InaccessibleProperty',
            ],
            'inaccessibleProtectedProperty' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        protected $fooFoo;
                    }

                    echo (new A())->fooFoo;',
                'error_message' => 'InaccessibleProperty',
            ],
            'inaccessiblePrivatePropertyFromSubclass' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        private $fooFoo = "";
                    }

                    class B extends A {
                        public function doFoo(): void {
                            echo $this->fooFoo;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'inaccessibleStaticPrivateProperty' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        private static $fooFoo;
                    }

                    echo A::$fooFoo;',
                'error_message' => 'InaccessibleProperty',
            ],
            'inaccessibleStaticProtectedProperty' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        protected static $fooFoo;
                    }

                    echo A::$fooFoo;',
                'error_message' => 'InaccessibleProperty',
            ],
            'inaccessibleStaticPrivatePropertyFromSubclass' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        private static $fooFoo;
                    }

                    class B extends A {
                        public function doFoo(): void {
                            echo A::$fooFoo;
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'privateConstructorInheritanceNoCall' => [
                'code' => '<?php
                    class A {
                        private function __construct() { }
                    }
                    class B extends A {}
                    new B();',
                'error_message' => 'InaccessibleMethod',
            ],
            'privateConstructorInheritanceCall' => [
                'code' => '<?php
                    class A {
                        private function __construct() { }
                    }
                    class B extends A {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
                'error_message' => 'InaccessibleMethod',
            ],
            'noSelfInFunctionConstant' => [
                'code' => '<?php
                    function foo() : void {
                        echo self::SOMETHING;
                    }',
                'error_message' => 'NonStaticSelfCall',
            ],
            'noSelfInFunctionCall' => [
                'code' => '<?php
                    function foo() : void {
                        echo self::bar();
                    }',
                'error_message' => 'NonStaticSelfCall',
            ],
            'generatorCannotBeInstantiated' => [
                'code' => '<?php
                    function gen(): Generator {
                        return new Generator();
                    }',
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Cannot access private method Generator::__construct',
            ],
            'weakReferenceCannotBeInstantiated' => [
                'code' => '<?php
                    $w = new WeakReference();',
                'error_message' => 'Cannot access private method WeakReference::__construct',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureCannotBeInstantiated' => [
                'code' => '<?php
                    $c = new Closure();',
                'error_message' => 'Cannot access private method Closure::__construct',
            ],
            'hashContextCannotBeInstantiated' => [
                'code' => '<?php
                    $h = new HashContext();',
                'error_message' => 'Cannot access private method HashContext::__construct',
            ],
        ];
    }
}
