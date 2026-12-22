<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class PropertiesOfTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'propertiesOfAClassWithoutProperties' => [
                'code' => '<?php
                    class Open {
                        public function __construct() {}
                    }

                    final class Sealed {
                        public function __construct() {}
                    }

                    final class Untyped {
                        public $a = 1;
                    }

                    /**
                     * @param properties-of<Open> $open
                     * @param properties-of<Sealed> $sealed
                     */
                    function f(array $open, array $sealed): void {
                        echo count($open) + count($sealed);
                    }

                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return properties-of<Open>
                     */
                    function open() {}

                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return properties-of<Sealed>
                     */
                    function sealed() {}

                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return properties-of<Untyped>
                     */
                    function untyped() {}

                    $open = open();
                    $sealed = sealed();
                    $untyped = untyped();',
                'assertions' => [
                    '$open===' => 'array<string, mixed>',
                    '$sealed===' => 'array<never, never>',
                    '$untyped===' => 'array{a: mixed}',
                ],
                'ignored_issues' => ['MissingPropertyType'],
            ],
            'propertiesOfAClassWithTraitProperties' => [
                'code' => '<?php
                    trait Inner {
                        public string $name = "";
                    }

                    trait Outer {
                        use Inner;

                        public bool $flag = false;
                    }

                    final class A {
                        use Outer;

                        public int $own = 1;
                    }

                    /**
                     * @param properties-of<A> $properties
                     * @return array{own: int, flag: bool, name: string}
                     */
                    function f(array $properties): array {
                        return $properties;
                    }',
            ],
            'keyOfPropertiesOfAClassWithTraitProperties' => [
                'code' => '<?php
                    trait T {
                        public int $foo = 0;
                    }

                    final class A {
                        use T;

                        public int $bar = 0;
                    }

                    /**
                     * @param key-of<properties-of<A>> $key
                     */
                    function f(string $key): void {
                        echo $key;
                    }

                    f("foo");
                    f("bar");',
            ],
            'propertiesOfAClassWithTheSamePropertyInItsTrait' => [
                'code' => '<?php
                    trait T {
                        public int $foo = 0;
                    }

                    final class A {
                        use T;

                        public int $foo = 0;
                    }

                    /**
                     * @param properties-of<A> $properties
                     * @return array{foo: int}
                     */
                    function f(array $properties): array {
                        return $properties;
                    }',
            ],
            'propertiesOfIntersection' => [
                'code' => '<?php

                interface i {
                }
                class b {
                    public int $a = 123;
                }


                /**
                 * @psalm-suppress InvalidReturnType
                 * @return properties-of<$a>
                 */
                function test1($a) {}
                /**
                 * @psalm-suppress InvalidReturnType
                 * @return properties-of<i&b>
                 */
                function test2() {}
                /**
                 * @psalm-suppress InvalidReturnType
                 * @return properties-of<b&i>
                 */
                function test3() {}

                /** @var i $i */
                assert($i instanceof b);
                $result1 = test1($i);
                $result2 = test2();
                $result3 = test3();
                ',
                'assertions' => [
                    '$result1===' => 'array{a: int, ...<string, mixed>}',
                    '$result2===' => 'array{a: int, ...<string, mixed>}',
                    '$result3===' => 'array{a: int, ...<string, mixed>}',
                ],
            ],
            'publicPropertiesOf' => [
                'code' => '<?php
                    class A {
                        /** @var bool */
                        public $foo = false;
                        /** @var string */
                        private $bar = "";
                        /** @var int */
                        protected $adams = 42;
                    }

                    /** @return public-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["foo" => true];
                    }
                ',
            ],
            'protectedPropertiesOf' => [
                'code' => '<?php
                    class A {
                        /** @var bool */
                        public $foo = false;
                        /** @var string */
                        private $bar = "";
                        /** @var int */
                        protected $adams = 42;
                    }

                    /** @return protected-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["adams" => 42];
                    }
                ',
            ],
            'privatePropertiesOf' => [
                'code' => '<?php
                    class A {
                        /** @var bool */
                        public $foo = false;
                        /** @var string */
                        private $bar = "";
                        /** @var int */
                        protected $adams = 42;
                    }

                    /** @return private-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["bar" => "foo"];
                    }
                ',
            ],
            'allPropertiesOf' => [
                'code' => '<?php
                    class A {
                        /** @var bool */
                        public $foo = false;
                        /** @var string */
                        private $bar = "";
                        /** @var int */
                        protected $adams = 42;
                    }

                    /** @return properties-of<A> */
                    function returnPropertyOfA(int $visibility) {
                        return [
                            "foo" => true,
                            "bar" => "foo",
                            "adams" => 1
                        ];
                    }
                ',
            ],
            'finalPropertiesOf' => [
                'code' => '<?php
                    class A {
                        /** @var bool */
                        public $foo = false;
                    }

                    /** @return properties-of<A> */
                    function returnPropertyOfA() {
                        return ["foo" => true];
                    }
                ',
            ],
            'propertiesOfAFinalClassWithAParentIsSealed' => [
                'code' => '<?php
                    class A {
                        public string $foo = "";
                    }

                    final class B extends A {
                        public int $bar = 0;
                    }

                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return properties-of<B>
                     */
                    function b() {}

                    $b = b();',
                'assertions' => [
                    '$b===' => 'array{bar: int, foo: string}',
                ],
            ],
            'propertiesOfAFinalClassWithAMissingParentIsUnsealed' => [
                'code' => '<?php
                    final class B extends Missing {
                        public int $bar = 0;
                    }

                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return properties-of<B>
                     */
                    function b() {}

                    $b = b();',
                'assertions' => [
                    '$b===' => 'array{bar: int, ...<string, mixed>}',
                ],
                'ignored_issues' => ['UndefinedClass', 'UnanalyzedCode'],
            ],
            'propertiesOfAFinalClassWithAMissingTraitIsUnsealed' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedTrait */
                    final class B {
                        use MissingTrait;

                        public int $bar = 0;
                    }

                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return properties-of<B>
                     */
                    function b() {}

                    $b = b();',
                'assertions' => [
                    '$b===' => 'array{bar: int, ...<string, mixed>}',
                ],
            ],
            'allPropertiesOfContainsNoStatic' => [
                'code' => '<?php
                    class A {
                        /** @var bool */
                        public static $imStatic = true;

                        /** @var bool */
                        public $foo = false;
                        /** @var string */
                        private $bar = "";
                        /** @var int */
                        protected $adams = 42;
                    }

                    /** @return properties-of<A> */
                    function returnPropertyOfA(int $visibility) {
                        return [
                            "foo" => true,
                            "bar" => "foo",
                            "adams" => 1
                        ];
                    }
                ',
            ],
            'usePropertiesOfSelfAsArrayKey' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a = 1;
                        /** @var int */
                        public $b = 2;

                        /** @return properties-of<self> */
                        public function asArray() {
                            return [
                                "a" => $this->a,
                                "b" => $this->b
                            ];
                        }
                    }
                ',
            ],
            'usePropertiesOfStaticAsArrayKey' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a = 1;
                        /** @var int */
                        public $b = 2;

                        /** @return properties-of<static> */
                        public function asArray() {
                            return [
                                "a" => $this->a,
                                "b" => $this->b
                            ];
                        }
                    }

                    class B extends A {
                        /** @var int */
                        public $c = 3;

                        public function asArray() {
                            return [
                                "a" => $this->a,
                                "b" => $this->b,
                                "c" => $this->c,
                            ];
                        }
                    }
                ',
            ],
            'propertiesOfMultipleInheritanceStaticAsArrayKey' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a = 1;
                        /** @var int */
                        public $b = 2;

                        /** @return properties-of<static> */
                        public function asArray() {
                            return [
                                "a" => $this->a,
                                "b" => $this->b
                            ];
                        }
                    }

                    class B extends A {
                        /** @var int */
                        public $c = 3;
                    }

                    class C extends B {
                        /** @var int */
                        public $d = 4;

                        public function asArray() {
                            return [
                                "a" => $this->a,
                                "b" => $this->b,
                                "c" => $this->c,
                                "d" => $this->d,
                            ];
                        }
                    }
                ',
            ],
            'propertiesOfAClassWithOnlyUntypedPropertiesIsAShape' => [
                'code' => '<?php
                    final class OnlyUntyped {
                        public $b = 1;
                    }

                    final class Both {
                        public int $a = 1;
                        public $b = 1;
                    }

                    /**
                     * @param properties-of<OnlyUntyped> $u
                     * @param properties-of<Both> $m
                     */
                    function f(array $u, array $m): void {
                        /** @psalm-check-type-exact $u = array{b: mixed} */
                        /** @psalm-check-type-exact $m = array{a: int, b: mixed} */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPropertyType'],
                'php_version' => '8.1',
            ],
            'propertiesOfAnOpenClassWithOnlyStaticOrPrivatePropertiesIsAnArrayOfMixed' => [
                'code' => '<?php
                    class OnlyStatic {
                        /** @var mixed */
                        public static $foo;
                    }

                    class OnlyPrivate {
                        private int $p = 1;
                    }

                    /**
                     * @param properties-of<OnlyStatic> $s
                     * @param public-properties-of<OnlyPrivate> $p
                     */
                    function f(array $s, array $p): void {
                        /** @psalm-check-type-exact $s = array<string, mixed> */
                        /** @psalm-check-type-exact $p = array<string, mixed> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedProperty', 'PossiblyUnusedProperty'],
                'php_version' => '8.1',
            ],
            'propertiesOfAPropertyThatIsItselfPropertiesOf' => [
                'code' => '<?php
                    final class LoginInfo {
                        public function __construct(public string $host) {}
                    }

                    final class ConnectInfo {
                        /** @param properties-of<LoginInfo> $read */
                        public function __construct(public array $read) {}
                    }

                    /** @param properties-of<ConnectInfo> $info */
                    function getHost(array $info): string {
                        return $info["read"]["host"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesOfClassesNamingEachOtherStopAtTheCycle' => [
                'code' => '<?php
                    final class A {
                        /** @var properties-of<B>|null */
                        public ?array $b = null;
                    }

                    final class B {
                        /** @var properties-of<A>|null */
                        public ?array $a = null;
                        public string $s = "";
                    }

                    /** @param properties-of<A> $a */
                    function getS(array $a): string {
                        return $a["b"]["s"] ?? "";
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
            'keyOfPropertiesOfAClassWithTraitPropertiesRejectsUnknownKeys' => [
                'code' => '<?php
                    trait T {
                        public int $foo = 0;
                    }

                    final class A {
                        use T;
                    }

                    /**
                     * @param key-of<properties-of<A>> $key
                     */
                    function f(string $key): void {
                        echo $key;
                    }

                    f("x");',
                'error_message' => 'InvalidArgument',
            ],
            'onlyOneTemplateParam' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @var properties-of<A, B> */
                    $test = "foobar";
                ',
                'error_message' => 'InvalidDocblock',
            ],
            'propertiesOfPicksNoStatic' => [
                'code' => '<?php
                    final class A {
                        /** @var mixed */
                        public static $foo;
                    }

                    /** @return properties-of<A> */
                    function returnPropertyOfA() {
                        return ["foo" => true];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'publicPropertiesOfPicksNoPrivate' => [
                'code' => '<?php
                    class A {
                        /** @var mixed */
                        public $foo;
                        /** @var mixed */
                        private $bar;
                        /** @var mixed */
                        protected $adams;
                    }

                    /** @return public-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["bar" => true];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'publicPropertiesOfPicksNoProtected' => [
                'code' => '<?php
                    class A {
                        /** @var mixed */
                        public $foo;
                        /** @var mixed */
                        private $bar;
                        /** @var mixed */
                        protected $adams;
                    }

                    /** @return public-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["adams" => true];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'protectedPropertiesOfPicksNoPublic' => [
                'code' => '<?php
                    class A {
                        /** @var mixed */
                        public $foo;
                        /** @var mixed */
                        private $bar;
                        /** @var mixed */
                        protected $adams;
                    }

                    /** @return protected-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["foo" => true];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'protectedPropertiesOfPicksNoPrivate' => [
                'code' => '<?php
                    class A {
                        /** @var mixed */
                        public $foo;
                        /** @var mixed */
                        private $bar;
                        /** @var mixed */
                        protected $adams;
                    }

                    /** @return protected-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["bar" => true];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'privatePropertiesOfPicksNoPublic' => [
                'code' => '<?php
                    class A {
                        /** @var mixed */
                        public $foo;
                        /** @var mixed */
                        private $bar;
                        /** @var mixed */
                        protected $adams;
                    }

                    /** @return private-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["foo" => true];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'privatePropertiesOfPicksNoProtected' => [
                'code' => '<?php
                    class A {
                        /** @var mixed */
                        public $foo;
                        /** @var mixed */
                        private $bar;
                        /** @var mixed */
                        protected $adams;
                    }

                    /** @return private-properties-of<A> */
                    function returnPropertyOfA() {
                        return ["adams" => true];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'finalPropertiesOfInexact' => [
                'code' => '<?php
                    final class A {
                        /** @var bool */
                        public $foo = false;
                        /** @var string */
                        private $bar = "";
                        /** @var int */
                        protected $adams = 42;
                    }

                    /** @return properties-of<A> */
                    function returnPropertyOfA() {
                        return ["foo" => true];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
        ];
    }
}
