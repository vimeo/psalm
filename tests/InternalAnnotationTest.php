<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function getcwd;

use const DIRECTORY_SEPARATOR;

final class InternalAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'firstClassCallableOfAnInternalMethodFromItsOwnNamespace' => [
                'code' => '<?php
                    namespace A {
                        final class M {
                            /** @internal */
                            public function run(): void {}

                            /** @internal */
                            public static function make(): void {}

                            public function again(): void {
                                $f = $this->run(...);
                                $g = self::make(...);
                                $g();
                                $f();
                            }
                        }

                        $f = (new M())->run(...);
                        $g = M::make(...);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInternalMethodUnderSuppress' => [
                'code' => '<?php
                    namespace A {
                        final class M {
                            /** @internal */
                            public function run(): void {}
                        }
                    }

                    namespace B {
                        /** @psalm-suppress InternalMethod */
                        $f = (new \\A\\M())->run(...);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitReachesTheInternalPropertiesOfTheClassUsingIt' => [
                'code' => '<?php
                    namespace App\\Greeting {
                        trait HasGreeting {
                            public function greet(): string {
                                $this->count = $this->count + 1;
                                return $this->name;
                            }
                        }
                    }

                    namespace App\\Internal {
                        /** @psalm-internal App\\Internal */
                        final class Greeter {
                            use \\App\\Greeting\\HasGreeting;

                            public string $name = "x";
                            public int $count = 0;
                        }
                    }',
            ],
            'traitReachesTheInternalStaticPropertyOfTheClassUsingIt' => [
                'code' => '<?php
                    namespace App\\Greeting {
                        trait HasGreeting {
                            public function greet(): string {
                                return self::$name;
                            }
                        }
                    }

                    namespace App\\Internal {
                        /** @psalm-internal App\\Internal */
                        final class Greeter {
                            use \\App\\Greeting\\HasGreeting;

                            public static string $name = "x";
                        }
                    }',
            ],
            'traitReachesTheInternalMembersOfTheClassUsingIt' => [
                'code' => '<?php
                    namespace App {
                        trait HasGreeting {
                            public function greet(): string {
                                return self::PREFIX . $this->name() . static::suffix() . (new self())->name();
                            }
                        }
                    }

                    namespace Tests {
                        /** @psalm-internal Tests */
                        final class Greeter {
                            use \App\HasGreeting;

                            public const PREFIX = "Hi ";

                            public function name(): string {
                                return "x";
                            }

                            public static function suffix(): string {
                                return "!";
                            }
                        }
                    }',
            ],
            'traitInstantiatesTheInternalClassUsingItThroughItsConstructor' => [
                'code' => '<?php
                    namespace App {
                        trait MakesSelf {
                            public static function makeStatic(): static {
                                return new static();
                            }

                            public static function makeSelf(): self {
                                return new self();
                            }
                        }
                    }

                    namespace Tests {
                        /** @psalm-internal Tests */
                        final class Greeter {
                            use \App\MakesSelf;

                            public function __construct() {}
                        }
                    }',
            ],
            'instancePropertyReadAsStaticIsOnlyUndefined' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /** @psalm-internal A\B */
                            public ?int $foo = null;
                        }
                    }

                    namespace A\C {
                        function f(): void {
                            if (\A\B\Foo::$foo !== null) {
                                echo \A\B\Foo::$foo;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedPropertyFetch'],
            ],
            'psalmInternalMethodCalledFromFunctionInSameNamespace' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /** @psalm-internal A\B */
                            public function __construct() {}

                            /** @psalm-internal A\B */
                            public static function barBar(): void {}
                        }

                        function f(): void {
                            Foo::barBar();
                            new Foo();
                        }
                    }',
            ],
            'internalMethodWithCall' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace A\B {
                        class Bat {
                            public function batBat() : void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
            ],
            'internalClassWithStaticCall' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo {
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace A\B {
                        class Bat {
                            public function batBat() : void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
            ],
            'internalClassWithInstanceCall' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo {
                            public function barBar(): void {
                            }
                        }

                        function getFoo(): Foo {
                            return new Foo();
                        }
                    }

                    namespace A\B {
                        class Bat {
                            public function batBat(): void {
                                \A\getFoo()->barBar();
                            }
                        }
                    }',
            ],
            'internalClassWithPropertyFetch' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @internal
                         */
                        class Foo {
                            public int $barBar = 0;
                        }

                        function getFoo(): Foo {
                            return new Foo();
                        }
                    }

                    namespace A\C {
                        class Bat {
                            public function batBat(\A\B\Foo $instance): void {
                                \A\B\getFoo()->barBar;
                            }
                        }
                    }',
            ],
            'internalClassExtendingNamespaceWithStaticCall' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo extends \B\Foo {
                            public function __construct() {
                                parent::__construct();
                            }
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace B {
                        class Foo {
                            public function __construct() {
                                static::barBar();
                            }

                            public static function barBar(): void {
                            }
                        }
                    }',
            ],
            'internalClassWithNew' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo { }
                    }

                    namespace A\B {
                        class Bat {
                            public function batBat() : void {
                                $a = new \A\Foo();
                            }
                        }
                    }',
            ],
            'internalClassWithExtends' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo { }
                    }

                    namespace A\B {
                        class Bar extends \A\Foo {}
                    }',
            ],
            'internalInterfaceAndTraitInTheirNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        interface Foo {}

                        /** @internal */
                        trait T {}
                    }

                    namespace A\B {
                        interface Child extends \A\Foo {}

                        class Bar implements \A\Foo {
                            use \A\T;
                        }
                    }',
            ],
            'internalInterfaceAndTraitReachedThroughTheirNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        interface InternalI {}

                        /** @internal */
                        trait InternalT {}

                        interface PublicI extends InternalI {}

                        trait PublicT {
                            use InternalT;
                        }
                    }

                    namespace B {
                        interface Child extends \A\PublicI {}

                        class Bar implements \A\PublicI {
                            use \A\PublicT;
                        }
                    }',
            ],
            'internalInterfaceAndTraitUnderSuppress' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        interface Foo {}

                        /** @internal */
                        trait T {}
                    }

                    namespace B {
                        /** @psalm-suppress InternalClass */
                        interface Child extends \A\Foo {}

                        /** @psalm-suppress InternalClass */
                        class Bar implements \A\Foo {
                            use \A\T;
                        }
                    }',
            ],
            'internalTraitUnderSuppressOfTheTraitUsingIt' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        trait InternalT {}
                    }

                    namespace B {
                        /** @psalm-suppress InternalClass */
                        trait T {
                            use \A\InternalT;
                        }

                        class Bar {
                            use T;
                        }
                    }',
            ],
            'internalPropertyGet' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             * @var ?int
                             */
                            public $foo;
                        }
                    }

                    namespace A\B {
                        class Bat {
                            public function batBat() : void {
                                echo (new \A\Foo)->foo;
                            }
                        }
                    }',
            ],
            'internalPropertySet' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             * @var ?int
                             */
                            public $foo;
                        }
                    }
                    namespace A\B {
                        class Bat {
                            public function batBat() : void {
                                $a = new \A\Foo;
                                $a->foo = 5;
                            }
                        }
                    }',
            ],
            'internalMethodInTraitWithCall' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        trait T {
                            public static function barBar(): void {
                            }
                        }

                        class Foo {
                            use T;

                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
            ],
            'magicPropertyGetInternalImplicit' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @property int $foo
                         */
                        class Foo {
                            /**
                             * @internal
                             */
                            public function __get(string $s): string {
                              return "hello";
                            }
                        }
                    }
                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                echo (new \A\Foo)->foo;
                            }
                        }
                    }',
            ],
            'constInternalClass' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo {
                            const AA = "a";
                        }

                        class Bat {
                            public function batBat() : void {
                                echo \A\Foo::AA;
                            }
                        }
                    }',
            ],
            'psalmInternalMethodWithCall' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace A\B\C {
                        class Bat {
                            public function batBat() : void {
                                \A\B\Foo::barBar();
                            }
                        }
                    }',
            ],
            'internalMethodWithCallWithCaseMisMatched' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace a\b\c {
                        class Bat {
                            public function batBat() : void {
                                \A\B\Foo::barBar();
                            }
                        }
                    }',
            ],
            'psalmInternalMethodWithTrailingWhitespace' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /** @psalm-internal A\B */
                            public static function barBar(): void {
                                self::barBar();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InfiniteRecursion'],
            ],
            'psalmInternalWithADescription' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-internal A\B
                         * Only for the cache.
                         */
                        final class Foo {
                            /** @psalm-internal A\B used by the cache */
                            public static function warm(): void {}
                        }
                    }

                    namespace A\B {
                        \A\Foo::warm();
                    }',
            ],
            'internalToClassMethodWithCallSameNamespace' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B
                             */
                            public static function barBar(): void {
                            }

                            public static function foo(): void {
                                self::barBar();
                            }
                        }
                    }',
            ],
            'psalmInternalClassWithStaticCall' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A
                         */
                        class Foo {
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace A\B\C {
                        class Bat {
                            public function batBat() : void {
                                \A\B\Foo::barBar();
                            }
                        }
                    }',
            ],
            'psalmInternalClassWithInstanceCall' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo {
                            public function barBar(): void {
                            }
                        }

                        function getFoo(): Foo {
                            return new Foo();
                        }
                    }

                    namespace A\B\C {
                        class Bat {
                            public function batBat(\A\B\Foo $instance): void {
                                \A\B\getFoo()->barBar();
                            }
                        }
                    }',
            ],
            'psalmInternalClassWithPropertyFetch' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo {
                            public int $barBar = 0;
                        }

                        function getFoo(): Foo {
                            return new Foo();
                        }
                    }

                    namespace A\B\C {
                        class Bat {
                            public function batBat(\A\B\Foo $instance): void {
                                \A\B\getFoo()->barBar;
                            }
                        }
                    }',
            ],
            'psalmInternalClassExtendingNamespaceWithStaticCall' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-internal A
                         */
                        class Foo extends \B\Foo {
                            public function __construct() {
                                parent::__construct();
                            }
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace B {
                        class Foo {
                            public function __construct() {
                                static::barBar();
                            }

                            public static function barBar(): void {
                            }
                        }
                    }',
            ],
            'psalmInternalClassWithNew' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo { }
                    }

                    namespace A\B\C {
                        class Bat {
                            public function batBat() : void {
                                $a = new \A\B\Foo();
                            }
                        }
                    }',
            ],
            'psalmInternalClassWithInstanceOf' => [
                'code' => '<?php
                    namespace A\B {
                        interface Bar {};

                        /**
                         * @psalm-internal A\B
                         */
                        class Foo { }
                    }

                    namespace A\B\C {
                        class Bat {
                            public function batBat(\A\B\Bar $bar) : void {
                                $bar instanceOf \A\B\Foo;
                            }
                        }
                    }',
            ],
            'psalmInternalClassWithExtends' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo { }
                    }

                    namespace A\B\C {
                        class Bar extends \A\B\Foo {}
                    }',
            ],
            'psalmInternalClassWithTrailingWhitespace' => [
                'code' => '<?php
                    namespace A\B {
                        /** @psalm-internal A\B */
                        class Foo {}
                        class Bar extends Foo {}
                    }',
            ],
            'internalPromotedPropertyIsUsableInsideItsNamespace' => [
                'code' => '<?php
                    namespace NsA {
                        final class A {
                            public function __construct(
                                /** @internal */
                                public int $promoted = 0,
                                /** @psalm-internal NsA */
                                public int $promotedNs = 0,
                                public int $plain = 0,
                            ) {}
                        }
                    }

                    namespace NsA\Sub {
                        $a = new \NsA\A();
                        echo $a->promoted . $a->promotedNs . $a->plain;
                    }

                    namespace NsB {
                        $a = new \NsA\A();
                        echo $a->plain;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmInternalPropertyGet' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B
                             * @var ?int
                             */
                            public $foo;
                        }
                    }

                    namespace A\B\C {
                        class Bat {
                            public function batBat() : void {
                                echo (new \A\B\Foo)->foo;
                            }
                        }
                    }',
            ],
            'psalmInternalPropertySet' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B
                             * @var ?int
                             */
                            public $foo;
                        }
                    }
                    namespace A\B\C {
                        class Bat {
                            public function batBat() : void {
                                $a = new \A\B\Foo;
                                $a->foo = 5;
                            }
                        }
                    }',
            ],
            'psalmInternalPropertyWithTrailingWhitespace' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /** @psalm-internal A\B */
                            public int $foo = 0;

                            public function barBar() : void {
                                $this->foo = 42;
                            }
                        }
                    }',
            ],
            'psalmInternalMethodInTraitWithCall' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-internal A
                         */
                        trait T {
                            public static function barBar(): void {
                            }
                        }

                        class Foo {
                            use T;

                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
            ],
            'psalmInternalMultipleNamespaces' => [
                'code' => '<?php
                    namespace A
                    {
                        class Foo
                        {
                            /**
                             * @psalm-internal \B
                             * @psalm-internal \C
                             */
                            public static function foobar(): void {}
                        }
                    }

                    namespace B
                    {
                        \A\Foo::foobar();
                    }

                    namespace C
                    {
                        \A\Foo::foobar();
                    }
                ',
            ],
            'psalmInternalToClass' => [
                'code' => '<?php
                    namespace A
                    {
                        class Foo
                        {
                            /** @psalm-internal B\Bar */
                            public static function foo(): void {}

                            /** @psalm-internal B\Bar */
                            public function bar(): void {}
                        }
                    }

                    namespace B
                    {
                        class Bar
                        {
                            public function baz(): void
                            {
                                \A\Foo::foo();
                                $foo = new \A\Foo();
                                $foo->bar();
                            }
                        }
                    }
                ',
            ],
            'psalmInternalClassWithCallClass' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-internal B\Bat
                         */
                        class Foo {
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
            ],
            'psalmInternalMethodWithCallClass' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @psalm-internal B\Bat
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
            ],
            'psalmInternalMethodWithMethod' => [
                'code' => '<?php
                    namespace X {
                        class Foo {
                            /**
                             * @psalm-internal Y\Bat::batBat
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace Y {
                        class Bat {
                            public function batBat() : void {
                                \X\Foo::barBar();
                            }
                        }
                    }',
            ],
            'callToInternalMethodFromAnonymousClass' => [
                'code' => <<<'PHP'
                <?php
                namespace X;

                /**
                 * @internal
                 * @psalm-internal X
                 */
                class A
                {
                    public function a(): void {}
                }

                new class (new A)
                {
                    public function __construct(
                        private A $a
                    ) {
                        $a->a();
                    }
                };
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'internalSymbolsUsedFromFunctionAndTopLevelCodeInSameNamespace' => [
                'code' => '<?php
                    namespace A\B {
                        /** @internal */
                        final class Inner {
                            public const C = 1;
                            public static function make(): self { return new self(); }
                        }
                        final class Box {
                            /** @internal */
                            public int $p = 1;
                        }
                    }

                    namespace A\C {
                        function f(\A\B\Box $b, \A\B\Inner $i): int {
                            new \A\B\Inner();
                            \A\B\Inner::make();
                            $b->p = 2;
                            return \A\B\Inner::C + $i::C + $b->p;
                        }

                        new \A\B\Inner();
                        $box = new \A\B\Box();
                        $box->p = 2;
                        echo \A\B\Inner::C + $box->p;
                    }',
            ],
            'psalmInternalSymbolsUsedFromFunctionAndTopLevelCodeInMatchingNamespace' => [
                'code' => '<?php
                    namespace A\B {
                        /** @psalm-internal A\B */
                        final class Inner {
                            public const C = 1;
                            public static function make(): self { return new self(); }
                        }
                        final class Box {
                            /** @psalm-internal A\B */
                            public int $p = 1;
                        }
                    }

                    namespace A\B\C {
                        function f(\A\B\Box $b): int {
                            new \A\B\Inner();
                            \A\B\Inner::make();
                            $b->p = 2;
                            return \A\B\Inner::C + $b->p;
                        }

                        new \A\B\Inner();
                        $box = new \A\B\Box();
                        $box->p = 2;
                        echo \A\B\Inner::C + $box->p;
                    }',
            ],
            'psalmInternalToClassUsedInItsClassLevelCode' => [
                'code' => '<?php
                    namespace A {
                        /** @psalm-internal A\Owner */
                        final class OwnerOnly {
                            public const C = 1;
                        }

                        final class Owner {
                            public const K = OwnerOnly::C;
                            public int $d = OwnerOnly::C;
                        }
                    }',
            ],
            'psalmInternalToClassUsedInClosureOfItsMethod' => [
                'code' => '<?php
                    namespace A {
                        final class Helper {
                            /** @psalm-internal A\Owner */
                            public static function make(): int { return 1; }
                        }

                        final class Owner {
                            public function run(): int {
                                $f = function (): int { return Helper::make(); };
                                $g = fn(): int => Helper::make();
                                return $f() + $g();
                            }
                        }
                    }',
            ],
            'psalmInternalToMethodClassUsedFromThatMethod' => [
                'code' => '<?php
                    namespace X {
                        /** @psalm-internal Y\Bat::batBat */
                        final class Foo {
                            public const C = 1;
                        }
                    }

                    namespace Y {
                        final class Bat {
                            public function batBat(): int {
                                new \X\Foo();
                                return \X\Foo::C;
                            }
                        }
                    }',
            ],
            'psalmInternalToClassCloneFromItsMethod' => [
                'code' => '<?php
                    namespace A {
                        final class Foo {
                            /** @psalm-internal A\Foo */
                            public function __clone() {}

                            public function copy(): self {
                                return clone $this;
                            }
                        }
                    }',
            ],
            'internalSymbolsUsedInTraitOfOwningNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public const C = 1;
                        }

                        trait T {
                            public function t(): int {
                                new Inner();
                                return Inner::C;
                            }
                        }
                    }

                    namespace Other {
                        final class User {
                            use \A\T;
                        }
                    }',
            ],
            'internalSymbolsUsedFromTopLevelCodeWithScopeThis' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public const C = 1;
                        }

                        final class View {}
                    }

                    namespace Other {
                        /** @psalm-scope-this \A\View */
                        echo \A\Inner::C;
                    }',
            ],
            'internalFunctionCalledFromSameRootNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        function foo(): void {}

                        foo();
                    }

                    namespace A\B {
                        function f(): void {
                            \A\foo();
                        }

                        final class C {
                            public function run(): void {
                                \A\foo();
                            }
                        }
                    }',
            ],
            'psalmInternalFunctionCalledFromItsNamespace' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         * @psalm-internal A\B
                         */
                        function foo(): void {}
                    }

                    namespace A\B\C {
                        \A\foo();
                    }',
            ],
            'internalFunctionOfGlobalNamespaceIsNotRestricted' => [
                'code' => '<?php
                    namespace {
                        /** @internal */
                        function foo(): void {}
                    }

                    namespace B {
                        \foo();
                    }',
            ],
            'internalPropertyOfGlobalTraitUsedByItsClass' => [
                'code' => '<?php
                    trait T {
                        /** @internal */
                        public int $p = 0;
                    }

                    final class C {
                        use T;

                        public function other(): int {
                            return $this->p;
                        }
                    }',
            ],
            'internalPromotedPropertyOfGlobalTraitUsedByItsClass' => [
                'code' => '<?php
                    namespace {
                        trait T {
                            #[\Psalm\Internal]
                            public int $declared = 0;

                            public function __construct(
                                /** @internal */
                                public int $promoted = 0,
                                #[\Psalm\Internal]
                                public int $promotedWithAttribute = 0,
                            ) {}
                        }
                    }

                    namespace A {
                        final class C {
                            use \T;

                            public function sum(): int {
                                return $this->declared + $this->promoted + $this->promotedWithAttribute;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedAttributeClass'],
                'php_version' => '8.1',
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
            'firstClassCallableOfAnInternalFunction' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        function inter(): void {}
                    }

                    namespace B {
                        $f = \\A\\inter(...);
                    }',
                'error_message' => 'InternalFunction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInternalMethod' => [
                'code' => '<?php
                    namespace A {
                        final class M {
                            /** @internal */
                            public function run(): void {}
                        }
                    }

                    namespace B {
                        $f = (new \\A\\M())->run(...);
                    }',
                'error_message' => 'InternalMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'traitInstantiatesTheClassUsingItThroughAnInternalConstructorOfItsParent' => [
                'code' => '<?php
                    namespace App {
                        trait MakesSelf {
                            public static function make(): static {
                                return new static();
                            }
                        }
                    }

                    namespace Tests {
                        class Base {
                            /** @psalm-internal Tests */
                            public function __construct() {}
                        }

                        final class Greeter extends Base {
                            use \App\MakesSelf;
                        }
                    }',
                'error_message' => 'InternalMethod',
            ],
            'internalStaticPropertyReadFromAnotherClass' => [
                'code' => '<?php
                    namespace A\\B {
                        class Foo {
                            /** @psalm-internal A\\B */
                            public static int $foo = 0;
                        }
                    }

                    namespace A\\C {
                        final class Bar {
                            public function f(): int {
                                return \\A\\B\\Foo::$foo;
                            }
                        }
                    }',
                'error_message' => 'InternalProperty',
            ],
            'internalMethodOfAParentCalledOnThisFromAnotherNamespaceIsReported' => [
                'code' => '<?php
                    namespace Lib {
                        abstract class Base {
                            /** @psalm-internal Lib */
                            public function secret(): int {
                                return 1;
                            }
                        }
                    }

                    namespace App {
                        final class Child extends \\Lib\\Base {
                            public function reveal(): int {
                                return $this->secret();
                            }
                        }
                    }',
                'error_message' => 'InternalMethod',
            ],
            'internalMembersOfAClassReachedFromAnotherNamespaceAreStillReported' => [
                'code' => '<?php
                    namespace Tests {
                        /** @psalm-internal Tests */
                        final class Greeter {
                            public function name(): string {
                                return "x";
                            }
                        }
                    }

                    namespace Other {
                        function greet(\Tests\Greeter $greeter): string {
                            return $greeter->name();
                        }
                    }',
                'error_message' => 'InternalMethod',
            ],
            'internalConstructorCalledFromNamespacedFunction' => [
                'code' => '<?php
                    namespace A\B {
                        final class Inner {
                            /** @internal */
                            public function __construct() {}
                        }
                    }

                    namespace Other {
                        function f(): void {
                            new \A\B\Inner();
                        }
                    }',
                'error_message' => 'Constructor A\B\Inner::__construct is internal to A but called from Other\f',
            ],
            'internalStaticMethodCalledFromNamespacedFunction' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /** @internal */
                            public static function barBar(): void {}
                        }
                    }

                    namespace B {
                        function f(): void {
                            \A\Foo::barBar();
                        }
                    }',
                'error_message' => 'The method A\Foo::barBar is internal to A but called from B\f',
            ],
            'internalInstanceMethodCalledFromNamespacedFunction' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /** @internal */
                            public function barBar(): void {}
                        }
                    }

                    namespace B {
                        function f(\A\Foo $foo): void {
                            $foo->barBar();
                        }
                    }',
                'error_message' => 'The method A\Foo::barBar is internal to A but called from B\f',
            ],
            'psalmInternalMethodCalledFromFunctionInParentNamespace' => [
                'code' => '<?php
                    namespace A\A {
                        class Foo {
                            /** @psalm-internal A\A */
                            public static function barBar(): void {}
                        }
                    }

                    namespace A {
                        function f(): void {
                            \A\A\Foo::barBar();
                        }
                    }',
                'error_message' => 'The method A\A\Foo::barBar is internal to A\A but called from A\f',
            ],
            'internalMethodWithCall' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat(): void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
                'error_message' => 'The method A\Foo::barBar is internal to A but called from B\Bat',
            ],
            'internalCloneMethodWithCall' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             */
                            public function __clone() {
                            }
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat(): void {
                                $a = new \A\Foo;
                                $aa = clone $a;
                            }
                        }
                    }',
                'error_message' => 'The method A\Foo::__clone is internal to A but called from B\Bat::batBat',
            ],
            'internalMethodWithCallFromRootNamespace' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace {
                        \A\Foo::barBar();
                    }',
                'error_message' => 'The method A\Foo::barBar is internal to A but called from root namespace',
            ],
            'internalClassWithStaticCall' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo {
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() {
                                \A\Foo::barBar();
                            }
                        }
                    }',
                'error_message' => 'A\Foo is internal to A but called from B\Bat::batBat',
            ],
            'internalClassWithInstanceCall' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo {
                            public function barBar(): void {
                            }
                        }

                        function getFoo(): Foo {
                            return new Foo();
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat(): void {
                                \A\getFoo()->barBar();
                            }
                        }
                    }',
                'error_message' => 'InternalMethod',
            ],
            'internalClassWithPropertyFetch' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @internal
                         */
                        class Foo {
                            public int $barBar = 0;
                        }

                        function getFoo(): Foo {
                            return new Foo();
                        }
                    }

                    namespace C {
                        class Bat {
                            public function batBat(): void {
                                \A\B\getFoo()->barBar;
                            }
                        }
                    }',
                'error_message' => 'A\B\Foo::$barBar is internal',
            ],
            'internalClassWithNew' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo { }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() {
                                $a = new \A\Foo();
                            }
                        }
                    }',
                'error_message' => 'A\Foo is internal to A but called from B\Bat::batBat',
            ],
            'internalClassWithExtends' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo { }
                    }

                    namespace B {
                        class Bar extends \A\Foo {}
                    }',
                'error_message' => 'InternalClass',
            ],
            'internalInterfaceWithImplements' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        interface Foo {}
                    }

                    namespace B {
                        class Bar implements \A\Foo {}
                    }',
                'error_message' => 'InternalClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:46 - A\Foo is internal to A but called from B\Bar',
            ],
            'internalInterfaceWithEnum' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        interface Foo {}
                    }

                    namespace B {
                        enum Bar implements \A\Foo {}
                    }',
                'error_message' => 'InternalClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'internalInterfaceWithAnonymousClass' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        interface Foo {}
                    }

                    namespace B {
                        new class implements \A\Foo {};
                    }',
                'error_message' => 'InternalClass',
            ],
            'internalInterfaceWithExtends' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        interface Foo {}
                    }

                    namespace B {
                        interface Bar extends \A\Foo {}
                    }',
                'error_message' => 'InternalClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:47 - A\Foo is internal to A but called from B\Bar',
            ],
            'psalmInternalInterfaceWithExtends' => [
                'code' => '<?php
                    namespace A\B {
                        /** @psalm-internal A\B */
                        interface Foo {}
                    }

                    namespace A\C {
                        interface Bar extends \A\B\Foo {}
                    }',
                'error_message' => 'A\B\Foo is internal to A\B but called from A\C\Bar',
            ],
            'internalInterfaceWithExtendsFromRootNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        interface Foo {}
                    }

                    namespace {
                        interface Bar extends \A\Foo {}
                    }',
                'error_message' => 'A\Foo is internal to A but called from Bar',
            ],
            'internalTraitWithUse' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        trait T {}
                    }

                    namespace B {
                        class Bar {
                            use \A\T;
                        }
                    }',
                'error_message' => 'InternalClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - A\T is internal to A but called from B\Bar',
            ],
            'internalPropertyGet' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             * @var ?int
                             */
                            public $foo;
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                echo (new \A\Foo)->foo;
                            }
                        }
                    }',
                'error_message' => 'A\Foo::$foo is internal to A but called from B\Bat::batBat',
            ],
            'internalPropertySet' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             * @var ?int
                             */
                            public $foo;
                        }
                    }
                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                $a = new \A\Foo;
                                $a->foo = 5;
                            }
                        }
                    }',
                'error_message' => 'A\Foo::$foo is internal to A but called from B\Bat::batBat',
            ],
            'magicPropertyGetInternalExplicit' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @internal
                             */
                            public function __get(string $s): string {
                              return "hello";
                            }
                        }
                    }
                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                echo (new \A\Foo)->__get("foo");
                            }
                        }
                    }',
                'error_message' => 'InternalMethod',
            ],
            'constInternalClass' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         */
                        class Foo {
                            const AA = "a";
                        }
                    }
                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                echo \A\Foo::AA;
                            }
                        }
                    }',
                'error_message' => 'A\Foo is internal to A but called from B\Bat::batBat',
            ],
            'psalmInternalMethodWithCall' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace A\C {
                        class Bat {
                            public function batBat(): void {
                                \A\B\Foo::barBar();
                            }
                        }
                    }',
                'error_message' => 'The method A\B\Foo::barBar is internal to A\B',
            ],
            'psalmInternalToClassMethodWithCall' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B\Foo
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace A\C {
                        class Bat {
                            public function batBat(): void {
                                \A\B\Foo::barBar();
                            }
                        }
                    }',
                'error_message' => 'The method A\B\Foo::barBar is internal to A\B\Foo',
            ],
            'psalmInternalClassWithStaticCall' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo {
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace A\C {
                        class Bat {
                            public function batBat(): void {
                                \A\B\Foo::barBar();
                            }
                        }
                    }',
                'error_message' => 'InternalClass',
            ],
            'psalmInternalClassWithPropertyFetch' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo {
                            public int $barBar = 0;
                        }

                        function getFoo(): Foo {
                            return new Foo();
                        }
                    }

                    namespace A\C {
                        class Bat {
                            public function batBat(): void {
                                \A\B\getFoo()->barBar;
                            }
                        }
                    }',
                'error_message' => 'A\B\Foo::$barBar is internal to A\B',
            ],
            'psalmInternalClassWithInstanceCall' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo {
                            public function barBar(): void {
                            }
                        }

                        function getFoo(): Foo {
                            return new Foo();
                        }
                    }

                    namespace A\C {
                        class Bat {
                            public function batBat(): void {
                                \A\B\getFoo()->barBar();
                            }
                        }
                    }',
                'error_message' => 'The method A\B\Foo::barBar is internal to A\B',
            ],
            'psalmInternalClassWithNew' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo { }
                    }

                    namespace A\C {
                        class Bat {
                            public function batBat(): void {
                                $a = new \A\B\Foo();
                            }
                        }
                    }',
                'error_message' => 'InternalClass',
            ],
            'psalmInternalClassWithExtends' => [
                'code' => '<?php
                    namespace A\B {
                        /**
                         * @psalm-internal A\B
                         */
                        class Foo { }
                    }

                    namespace A\C {
                        class Bar extends \A\B\Foo {}
                    }',
                'error_message' => 'A\B\Foo is internal to A\B',
            ],
            'internalOnAPromotedProperty' => [
                'code' => '<?php
                    namespace NsA {
                        final class A {
                            public function __construct(
                                /** @internal */
                                public int $promoted = 0,
                            ) {}
                        }
                    }

                    namespace NsB {
                        echo (new \NsA\A())->promoted;
                    }',
                'error_message' => 'InternalProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmInternalOnAPromotedProperty' => [
                'code' => '<?php
                    namespace NsA {
                        final class A {
                            public function __construct(
                                /** @psalm-internal NsA\Sub */
                                public int $promoted = 0,
                            ) {}
                        }
                    }

                    namespace NsA\Other {
                        echo (new \NsA\A())->promoted;
                    }',
                'error_message' => 'InternalProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmInternalAttributeOnAPromotedProperty' => [
                'code' => '<?php
                    namespace Psalm {
                        #[\Attribute]
                        final class Internal {}
                    }

                    namespace NsA {
                        final class A {
                            public function __construct(
                                #[\Psalm\Internal]
                                public int $promoted = 0,
                            ) {}
                        }
                    }

                    namespace NsB {
                        echo (new \NsA\A())->promoted;
                    }',
                'error_message' => 'InternalProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmInternalPropertyGet' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B
                             * @var ?int
                             */
                            public $foo;
                        }
                    }

                    namespace A\C {
                        class Bat {
                            public function batBat() : void {
                                echo (new \A\B\Foo)->foo;
                            }
                        }
                    }',
                'error_message' => 'A\B\Foo::$foo is internal to A\B',
            ],
            'psalmInternalPropertySet' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /**
                             * @psalm-internal A\B
                             * @var ?int
                             */
                            public $foo;
                        }
                    }
                    namespace A\C {
                        class Bat {
                            public function batBat() : void {
                                $a = new \A\B\Foo;
                                $a->foo = 5;
                            }
                        }
                    }',
                'error_message' => 'A\B\Foo::$foo is internal to A\B',
            ],
            'psalmInternalStaticPropertyGet' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /** @psalm-internal A\B */
                            public static ?int $foo = null;
                        }
                    }

                    namespace A\C {
                        echo \A\B\Foo::$foo;
                    }',
                'error_message' => 'InternalProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30 - A\B\Foo::$foo is internal to A\B',
            ],
            'psalmInternalStaticPropertySet' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /** @psalm-internal A\B */
                            public static ?int $foo = null;
                        }
                    }

                    namespace A\C {
                        \A\B\Foo::$foo = 5;
                    }',
                'error_message' => 'InternalProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25 - A\B\Foo::$foo is internal to A\B',
            ],
            'psalmInternalPropertyGetAfterNarrowing' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /** @psalm-internal A\B */
                            public ?int $foo = null;
                        }
                    }

                    namespace A\C {
                        function f(\A\B\Foo $o): void {
                            /** @psalm-suppress InternalProperty */
                            assert($o->foo !== null);
                            echo $o->foo;
                        }
                    }',
                'error_message' => 'InternalProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:34 - A\B\Foo::$foo is internal to A\B',
            ],
            'psalmInternalStaticPropertyGetAfterNarrowing' => [
                'code' => '<?php
                    namespace A\B {
                        class Foo {
                            /** @psalm-internal A\B */
                            public static ?int $foo = null;
                        }
                    }

                    namespace A\C {
                        function f(): void {
                            /** @psalm-suppress InternalProperty */
                            assert(\A\B\Foo::$foo !== null);
                            echo \A\B\Foo::$foo;
                        }
                    }',
                'error_message' => 'InternalProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:34 - A\B\Foo::$foo is internal to A\B',
            ],
            'psalmInternalClassMissingNamespace' => [
                    'code' => '<?php

                    /**
                      * @internal
                      * @psalm-internal
                      */
                    class Foo {}

                    ',
                    'error_message' => 'psalm-internal annotation used without specifying namespace',
            ],
            'psalmInternalPropertyMissingNamespace' => [
                'code' => '<?php
                    class Foo {
                        /**
                          * @var int
                          * @internal
                          * @psalm-internal
                          */
                        var $bar;
                    }
                    ',
                'error_message' => 'psalm-internal annotation used without specifying namespace',
            ],
            'psalmInternalMethodMissingNamespace' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @psalm-internal
                         */
                        function Bar(): void {}
                    }

                    ',
                'error_message' => 'psalm-internal annotation used without specifying namespace',
            ],
            'internalConstructor' => [
                'code' => '<?php
                    namespace A {
                        class C {
                            /** @internal */
                            public function __construct() {}
                        }
                    }
                    namespace B {
                        use A\C;
                        new C;
                    }
                ',
                'error_message' => 'InternalMethod',
            ],
            'psalmInternalClassWithCallClass' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-internal B\Bar
                         */
                        class Foo {
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
                'error_message' => 'InternalClass',
            ],
            'psalmInternalMethodWithCallClass' => [
                'code' => '<?php
                    namespace A {
                        class Foo {
                            /**
                             * @psalm-internal B\Bar
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace B {
                        class Bat {
                            public function batBat() : void {
                                \A\Foo::barBar();
                            }
                        }
                    }',
                'error_message' => 'InternalMethod',
            ],
            'psalmInternalMethodWithMethod' => [
                'code' => '<?php
                    namespace X {
                        class Foo {
                            /**
                             * @psalm-internal Y\Bat::batBat
                             */
                            public static function barBar(): void {
                            }
                        }
                    }

                    namespace Y {
                        class Bat {
                            public function fooFoo(): void {
                                \X\Foo::barBar();
                            }
                        }
                    }',
                'error_message' => 'InternalMethod',
            ],
            'internalClassWithNewFromFunction' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {}
                    }

                    namespace Other {
                        function f(): void {
                            new \A\Inner();
                        }
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other\f',
            ],
            'internalClassWithStaticCallFromFunction' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public static function make(): void {}
                        }
                    }

                    namespace Other {
                        function f(): void {
                            \A\Inner::make();
                        }
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other\f',
            ],
            'internalClassConstFromFunction' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public const C = 1;
                        }
                    }

                    namespace Other {
                        function f(): int {
                            return \A\Inner::C;
                        }
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other\f',
            ],
            'internalClassConstOnInstanceFromFunction' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public const C = 1;
                        }
                    }

                    namespace Other {
                        function f(\A\Inner $i): int {
                            return $i::C;
                        }
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other\f',
            ],
            'internalPropertyGetFromFunction' => [
                'code' => '<?php
                    namespace A {
                        final class Box {
                            /** @internal */
                            public int $p = 1;
                        }
                    }

                    namespace Other {
                        function f(\A\Box $b): int {
                            return $b->p;
                        }
                    }',
                'error_message' => 'A\Box::$p is internal to A but called from Other\f',
            ],
            'internalPropertySetFromFunction' => [
                'code' => '<?php
                    namespace A {
                        final class Box {
                            /** @internal */
                            public int $p = 1;
                        }
                    }

                    namespace Other {
                        function f(\A\Box $b): void {
                            $b->p = 2;
                        }
                    }',
                'error_message' => 'A\Box::$p is internal to A but called from Other\f',
            ],
            'internalClassWithNewFromClosureInFunction' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {}
                    }

                    namespace Other {
                        function f(): void {
                            $c = function (): void {
                                new \A\Inner();
                            };
                            $c();
                        }
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other\f',
            ],
            'internalClassWithNewFromTopLevelCode' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {}
                    }

                    namespace Other {
                        new \A\Inner();
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other',
            ],
            'internalClassWithStaticCallFromTopLevelCode' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public static function make(): void {}
                        }
                    }

                    namespace Other {
                        \A\Inner::make();
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other',
            ],
            'internalClassConstFromTopLevelCode' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public const C = 1;
                        }
                    }

                    namespace Other {
                        echo \A\Inner::C;
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other',
            ],
            'internalClassConstOnInstanceFromTopLevelCode' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public const C = 1;
                        }

                        function getInner(): Inner {
                            return new Inner();
                        }
                    }

                    namespace Other {
                        $i = \A\getInner();
                        echo $i::C;
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other',
            ],
            'internalPropertyGetFromTopLevelCode' => [
                'code' => '<?php
                    namespace A {
                        final class Box {
                            /** @internal */
                            public int $p = 1;
                        }
                    }

                    namespace Other {
                        echo (new \A\Box())->p;
                    }',
                'error_message' => 'A\Box::$p is internal to A but called from Other',
            ],
            'internalPropertySetFromTopLevelCode' => [
                'code' => '<?php
                    namespace A {
                        final class Box {
                            /** @internal */
                            public int $p = 1;
                        }
                    }

                    namespace Other {
                        $b = new \A\Box();
                        $b->p = 2;
                    }',
                'error_message' => 'A\Box::$p is internal to A but called from Other',
            ],
            'internalClassWithNewFromRootNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {}
                    }

                    namespace {
                        new \A\Inner();
                    }',
                'error_message' => 'A\Inner is internal to A but called from root namespace',
            ],
            'internalClassConstFromClassLevelCode' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {
                            public const C = 1;
                        }
                    }

                    namespace Other {
                        final class Consumer {
                            public const K = \A\Inner::C;
                        }
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other\Consumer',
            ],
            'internalAttributeConstructorOnClass' => [
                'code' => '<?php
                    namespace A {
                        #[\Attribute]
                        final class Attr {
                            /** @internal */
                            public function __construct() {}
                        }
                    }

                    namespace Other {
                        #[\A\Attr]
                        final class Consumer {}
                    }',
                'error_message' => 'Constructor A\Attr::__construct is internal to A but called from Other\Consumer',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'internalSymbolUsedInTraitOutsideOwningNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        final class Inner {}

                        final class User {
                            use \Other\T;
                        }
                    }

                    namespace Other {
                        trait T {
                            public function t(): void {
                                new \A\Inner();
                            }
                        }
                    }',
                'error_message' => 'A\Inner is internal to A but called from Other\T::t',
            ],
            'internalFunctionCalledFromTopLevelCode' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        function foo(): void {}
                    }

                    namespace Other {
                        \A\foo();
                    }',
                'error_message' => 'InternalFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - The function a\foo is internal to A but called from Other',
            ],
            'internalFunctionCalledFromRootNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        function foo(): void {}
                    }

                    namespace {
                        \A\foo();
                    }',
                'error_message' => 'The function a\foo is internal to A but called from root namespace',
            ],
            'internalFunctionCalledFromFunction' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        function foo(): void {}
                    }

                    namespace Other {
                        function f(): void {
                            \A\foo();
                        }
                    }',
                'error_message' => 'The function a\foo is internal to A but called from Other\f',
            ],
            'internalFunctionCalledFromMethod' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        function foo(): void {}
                    }

                    namespace Other {
                        final class C {
                            public function run(): void {
                                \A\foo();
                            }
                        }
                    }',
                'error_message' => 'The function a\foo is internal to A but called from Other\C::run',
            ],
            'internalFunctionCalledThroughCallableString' => [
                'code' => '<?php
                    namespace A {
                        /** @internal */
                        function foo(): void {}
                    }

                    namespace Other {
                        $f = "A\\\\foo";
                        $f();
                    }',
                'error_message' => 'The function a\foo is internal to A but called from Other',
            ],
            'functionInternalByItsAttribute' => [
                'code' => '<?php
                    namespace A {
                        #[\Psalm\Internal]
                        function foo(): void {}

                        foo();
                    }

                    namespace B {
                        \A\foo();
                    }',
                'error_message' => 'InternalFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25',
                'error_levels' => ['UndefinedAttributeClass'],
                'php_version' => '8.0',
            ],
            'psalmInternalFunctionCalledFromParentNamespace' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @internal
                         * @psalm-internal A\B
                         */
                        function foo(): void {}

                        function f(): void {
                            foo();
                        }
                    }',
                'error_message' => 'The function a\foo is internal to A\B but called from A\f',
            ],
        ];
    }

    /**
     * Taint analysis initializes a promoted property by a write in the constructor, which is no use of it.
     */
    public function testPromotedPropertyInternalToAnotherNamespaceWithTaintAnalysis(): void
    {
        $this->project_analyzer->trackTaintedInputs();
        $this->testValidCode(
            '<?php
                namespace NsA {
                    final class A {
                        public function __construct(
                            /** @psalm-internal NsA\Sub */
                            public string $promoted = "",
                        ) {}
                    }
                }

                namespace NsA\Sub {
                    echo (new \NsA\A("a"))->promoted;
                }',
            [],
            [],
            '8.1',
        );
    }

    public function testCodeTheProjectDoesNotShipIsInternal(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        // Psalm's composer.json autoloads Psalm\Tests\ from tests/ for development only, and its .gitattributes
        // leaves tests/ out of the package
        $test_file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $src_file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $test_file_path,
            '<?php
                namespace Psalm\Tests {
                    final class Helper {
                        public static function make(): void {}
                    }

                    /** @psalm-internal Psalm\Tests */
                    final class Annotated {}

                    final class UsesFixture {
                        public function run(): void {
                            new \Fixtures\Fixture();
                        }
                    }
                }

                namespace Fixtures {
                    final class Fixture {}
                }

                namespace {
                    final class GlobalHelper {}
                }',
        );
        $this->addFile(
            $src_file_path,
            '<?php
                namespace Lib {
                    final class Client {
                        public function run(): void {
                            new \Psalm\Tests\Helper();
                            \Psalm\Tests\Helper::make();
                            new \GlobalHelper();
                        }
                    }
                }

                namespace Psalm\Lib {
                    final class Client {
                        public function run(): void {
                            new \Psalm\Tests\Helper();
                            new \Psalm\Tests\Annotated();
                        }
                    }
                }',
        );
        $this->analyzeFile($test_file_path, new Context(), false);
        $this->analyzeFile($src_file_path, new Context(), false);

        $this->assertSame([], IssueBuffer::getIssuesDataForFile($test_file_path));
        $this->assertSame(
            [
                ['InternalClass', 5, 'Psalm\\Tests\\Helper is internal to Psalm and Fixtures but called from Lib\\Client::run'],
                ['InternalClass', 6, 'Psalm\\Tests\\Helper is internal to Psalm and Fixtures but called from Lib\\Client::run'],
                [
                    'InternalMethod',
                    6,
                    'The method Psalm\\Tests\\Helper::make is internal to Psalm and Fixtures but called from Lib\\Client::run',
                ],
                [
                    'InternalClass',
                    16,
                    'Psalm\\Tests\\Annotated is internal to Psalm\\Tests but called from Psalm\\Lib\\Client::run',
                ],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from, $issue->message],
                IssueBuffer::getIssuesDataForFile($src_file_path),
            ),
        );
    }

    public function testDeprecatedInternalClassIsReportedOnEveryReference(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace A {
                    /**
                     * @deprecated
                     * @internal
                     */
                    class Foo {
                        public static int $p = 0;
                        public const C = 1;
                        public static function m(): int {
                            return 1;
                        }
                    }

                    /**
                     * @deprecated
                     */
                    interface DeprecatedInterface {
                        public const C = 1;
                    }
                }

                namespace B {
                    use A\DeprecatedInterface;
                    use A\Foo;

                    echo Foo::$p;
                    echo Foo::C;
                    echo Foo::class;
                    Foo::m();
                    new Foo();
                    echo DeprecatedInterface::C;
                    echo DeprecatedInterface::class;

                    final class Bar {
                        private int $i;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $this->i = Foo::m();
                        }
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);

        $deprecated = 'Class A\Foo is marked as deprecated';
        $internal = 'A\Foo is internal to A but called from B';
        $deprecated_interface = 'Interface A\DeprecatedInterface is marked as deprecated';

        $this->assertSame(
            [
                ['DeprecatedClass', 27, $deprecated],
                ['InternalClass', 27, $internal],
                ['InternalProperty', 27, 'A\Foo::$p is internal to A but called from B'],
                ['DeprecatedClass', 28, $deprecated],
                ['InternalClass', 28, $internal],
                // naming the class does not use it, as in a type
                ['DeprecatedClass', 29, $deprecated],
                ['DeprecatedClass', 30, $deprecated],
                ['InternalClass', 30, $internal],
                ['InternalMethod', 30, 'The method A\Foo::m is internal to A but called from B'],
                ['DeprecatedClass', 31, $deprecated],
                ['InternalClass', 31, $internal],
                ['DeprecatedInterface', 32, $deprecated_interface],
                ['DeprecatedInterface', 33, $deprecated_interface],
                // once, though the initialization pass analyzes init() again
                ['DeprecatedClass', 43, $deprecated],
                ['InternalClass', 43, $internal . '\Bar::init'],
                ['InternalMethod', 43, 'The method A\Foo::m is internal to A but called from B\Bar::init'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from, $issue->message],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testInternalTraitUsedByATraitIsReportedOnceForThatTrait(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace A {
                    /** @internal */
                    trait InternalT {}
                }

                namespace B {
                    trait T {
                        use \A\InternalT;
                    }

                    final class First {
                        use T;
                    }

                    final class Second {
                        use T;
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            [
                ['InternalClass', 9, 'A\InternalT is internal to A but called from B\T'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from, $issue->message],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testDeprecatedInternalClassIsReportedThroughAnAliasAndParent(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $foo_file_path = self::$src_dir_path . 'foo.php';
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $foo_file_path,
            '<?php
                namespace A;

                /**
                 * @deprecated
                 * @internal
                 */
                class Foo {
                    public static int $p = 0;
                }

                \class_alias(Foo::class, \'A\FooAlias\');',
        );
        $this->addFile(
            $file_path,
            '<?php
                namespace B;

                use A\Foo;
                use A\FooAlias;

                echo FooAlias::$p;

                final class Child extends Foo {
                    public function f(): int {
                        return parent::$p;
                    }
                }',
        );
        $this->analyzeFile($foo_file_path, new Context(), false);
        $this->analyzeFile($file_path, new Context(), false);

        $deprecated = 'Class A\Foo is marked as deprecated';

        $this->assertSame(
            [
                ['DeprecatedClass', 7, $deprecated],
                ['InternalClass', 7, 'A\Foo is internal to A but called from B'],
                ['InternalProperty', 7, 'A\FooAlias::$p is internal to A but called from B'],
                ['DeprecatedClass', 9, $deprecated],
                ['InternalClass', 9, 'A\Foo is internal to A but called from B\Child'],
                ['DeprecatedClass', 11, $deprecated],
                ['InternalClass', 11, 'A\Foo is internal to A but called from B\Child::f'],
                ['InternalProperty', 11, 'A\Foo::$p is internal to A but called from B\Child::f'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from, $issue->message],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }
}
