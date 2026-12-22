<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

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
            'propertiesOfAClassWhosePropertiesNameSelf' => [
                'code' => '<?php
                    final class Q {
                        /** @var ?self */
                        public $next = null;

                        public function hi(): int {
                            return 1;
                        }
                    }

                    /** @param properties-of<Q> $p */
                    function getHi(array $p): int {
                        return $p["next"] ? $p["next"]->hi() : 0;
                    }',
            ],
            'propertiesOfAClassWhosePropertiesNameConstantsParentAndAliases' => [
                'code' => '<?php
                    class Base {}

                    /** @psalm-type Point = array{x: int} */
                    final class Col extends Base {
                        const RED = 1;
                        const BLUE = 2;
                        const NAMES = ["r" => self::RED];

                        /** @var self::RED|self::BLUE */
                        public $color = 1;
                        /** @var key-of<self::NAMES> */
                        public $name = "r";
                        /** @var ?parent */
                        public $base = null;
                        /** @var Point */
                        public $point = ["x" => 1];
                    }

                    /** @return properties-of<Col> */
                    function get(): array {
                        return ["color" => Col::BLUE, "name" => "r", "base" => null, "point" => ["x" => 2]];
                    }

                    $color = get()["color"];
                    $name = get()["name"];
                    $base = get()["base"];
                    $point = get()["point"];',
                'assertions' => [
                    '$color===' => '1|2',
                    '$name===' => "'r'",
                    '$base===' => 'Base|null',
                    '$point===' => 'array{x: int}',
                ],
            ],
            'propertiesOfAPropertyHeldInAList' => [
                'code' => '<?php
                    final class B {
                        public string $s = "";
                    }

                    final class A {
                        /** @var list<properties-of<B>> */
                        public array $l = [];
                        /** @var list<properties-of<self>> */
                        public array $me = [];
                    }

                    /** @param properties-of<A> $a */
                    function getS(array $a): string {
                        return $a["l"][0]["s"] ?? "";
                    }',
            ],
            'propertiesOfStaticAreThoseOfTheObject' => [
                'code' => '<?php
                    class A {
                        public int $a = 1;

                        /** @return properties-of<static> */
                        public function asArray(): array {
                            throw new Exception();
                        }
                    }

                    final class B extends A {
                        public string $b = "";
                    }

                    $b = (new B())->asArray();',
                'assertions' => [
                    '$b===' => 'array{a: int, b: string}',
                ],
            ],
            'staticInThePropertiesOfAGenericClassHasItsTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var T */
                        public $v;
                        /** @var ?static */
                        public $next = null;

                        /** @param T $v */
                        public function __construct($v) {
                            $this->v = $v;
                        }
                    }

                    /**
                     * @template U
                     * @extends Box<list<U>>
                     */
                    final class ListBox extends Box {}

                    /** @param properties-of<ListBox<int>> $props */
                    function get(array $props): void {
                        /** @psalm-check-type-exact $props = array{v: list<int>, next: ListBox<int>|null} */;
                    }',
            ],
            'propertiesOfStaticHaveTheTypeArgumentsTheObjectPassesToTheParent' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var ?T */
                        public $v = null;

                        /** @return properties-of<static> */
                        public function props(): array {
                            throw new Exception();
                        }

                        /** @return properties-of<static> */
                        public static function make(): array {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template U
                     * @extends Box<list<U>>
                     */
                    final class ListBox extends Box {}

                    /** @extends Box<int> */
                    final class IntBox extends Box {}

                    /**
                     * @template G of Box<int>
                     * @param ListBox<int> $l
                     * @param G $g
                     */
                    function get(ListBox $l, Box $g): void {
                        $list = $l->props();
                        $called = [$l, "props"]();
                        $int = (new IntBox())->props();
                        $static = IntBox::make();
                        $template = $g->props()["v"];
                        /** @psalm-check-type-exact $list = array{v: list<int>|null} */;
                        /** @psalm-check-type-exact $called = array{v: list<int>|null} */;
                        /** @psalm-check-type-exact $int = array{v: int|null} */;
                        /** @psalm-check-type-exact $static = array{v: int|null} */;
                        /** @psalm-check-type-exact $template = int|null */;
                    }',
            ],
            'propertiesOfStaticInAMethodOfAMixinAreThoseOfTheMixin' => [
                'code' => '<?php
                    class Plain {
                        public int $p = 1;

                        /** @return properties-of<static> */
                        public function props(): array {
                            throw new Exception();
                        }
                    }

                    /** @template T */
                    class Box {
                        /** @var ?T */
                        public $v = null;

                        /** @return properties-of<static> */
                        public function props(): array {
                            throw new Exception();
                        }
                    }

                    interface HasProps {
                        /** @return properties-of<static> */
                        public function props();
                    }

                    /** @mixin HasProps */
                    final class MixInterface {
                        public int $other = 1;

                        public function __call(string $n, array $a): mixed {
                            return null;
                        }
                    }

                    /** @mixin Plain */
                    final class MixPlain {
                        public function __call(string $n, array $a): mixed {
                            return null;
                        }
                    }

                    /** @mixin Box<int> */
                    final class MixBox {
                        public function __call(string $n, array $a): mixed {
                            return null;
                        }
                    }

                    $p = (new MixPlain())->props()["p"];
                    $v = (new MixBox())->props()["v"];
                    $i = (new MixInterface())->props();',
                'assertions' => [
                    '$p===' => 'int',
                    '$v===' => 'int|null',
                    '$i===' => 'properties-of<HasProps>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesInheritedFromAGenericClassHaveTheTypeArgumentsPassedToIt' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var ?T */
                        public $v = null;
                    }

                    /** @template X */
                    trait Tr {
                        /** @var ?X */
                        public $x = null;
                    }

                    /** @extends Box<int> */
                    final class IntBox extends Box {
                        /** @use Tr<string> */
                        use Tr;
                    }

                    /**
                     * @template U
                     * @extends Box<list<U>>
                     */
                    final class ListBox extends Box {
                        /** @use Tr<array<string, U>> */
                        use Tr;

                        /** @return properties-of<self> */
                        public function props(): array {
                            return ["v" => $this->v, "x" => $this->x];
                        }
                    }

                    /**
                     * @param properties-of<IntBox> $int
                     * @param properties-of<ListBox<int>> $list
                     * @param ListBox<int> $box
                     */
                    function get(array $int, array $list, ListBox $box): void {
                        $props = $box->props();
                        /** @psalm-check-type-exact $int = array{x: string|null, v: int|null} */;
                        /** @psalm-check-type-exact $list = array{x: array<string, int>|null, v: list<int>|null} */;
                        /** @psalm-check-type-exact $props = array{x: array<string, int>|null, v: list<int>|null} */;
                    }',
            ],
            'typeArgumentsOfTheClassOfPropertiesOfAreExpanded' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var ?T */
                        public $v = null;
                        /** @var ?static */
                        public $next = null;
                    }

                    /** @psalm-type Id = array{id: int} */
                    final class Z {
                        /** @param properties-of<Box<Id>> $p */
                        public function id(array $p): int {
                            return $p["next"]->v["id"] ?? 0;
                        }

                        /** @param properties-of<Box<properties-of<Box<int>>>> $p */
                        public function nested(array $p): int {
                            return $p["v"]["v"] ?? 0;
                        }
                    }',
            ],
            'propertiesOfTheSameClassInAPropertyAreAnArray' => [
                'code' => '<?php
                    class A {
                        public int $n = 1;
                        /** @var ?properties-of<static> */
                        public ?array $snap = null;
                    }

                    final class B extends A {
                        public string $s = "";
                    }

                    /** @param properties-of<B> $p */
                    function get(array $p): void {
                        /** @psalm-check-type-exact $p = array{s: string, n: int, snap: array<string, mixed>|null} */;
                    }',
            ],
            'staticInThePropertiesOfAClassIsThatClass' => [
                'code' => '<?php
                    class A {
                        const array K = ["a" => 1];
                        /** @var ?static */
                        public $next = null;
                        /** @var key-of<static::K> */
                        public $k = "a";
                    }

                    final class B extends A {
                        const array K = ["b" => 1];

                        public function hi(): int {
                            return 1;
                        }
                    }

                    /** @param properties-of<B> $p */
                    function hi(array $p): int {
                        return $p["next"]?->hi() ?? 0;
                    }

                    /** @return properties-of<B> */
                    function get(B $b): array {
                        return ["next" => $b->next, "k" => $b->k];
                    }

                    $k = get(new B())["k"];
                    hi(["next" => new B(), "k" => "b"]);',
                'assertions' => [
                    '$k===' => "'b'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertiesOfAClassInARecursiveAliasOfOneOfThem' => [
                'code' => '<?php
                    /** @psalm-type Tree = array{props?: properties-of<A>, kids?: list<Tree>} */
                    final class A {
                        public int $n = 1;
                        /** @var Tree */
                        public array $tree = [];
                    }

                    /** @param properties-of<A> $p */
                    function first(array $p): void {
                        echo count($p["tree"]);
                    }

                    /** @psalm-import-type Tree from A */
                    final class U {
                        /** @param Tree $t */
                        public function f(array $t): int {
                            $x = $t["props"] ?? null;
                            return $x === null ? 0 : $x["n"];
                        }
                    }',
            ],
            'propertiesOfParentInATrait' => [
                'code' => '<?php
                    trait T {
                        /** @return properties-of<parent> */
                        public function parentProperties(): array {
                            throw new Exception();
                        }
                    }

                    class A {
                        public int $a = 1;
                    }

                    final class B extends A {
                        use T;
                        public string $b = "";
                    }

                    $a = (new B())->parentProperties()["a"];',
                'assertions' => [
                    '$a===' => 'int',
                ],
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
            'propertiesOfAClassWithAConstantPropertyRejectsAnotherValue' => [
                'code' => '<?php
                    final class Col {
                        const RED = 1;
                        /** @var self::* */
                        public int $c = 1;
                    }

                    /** @param properties-of<Col> $p */
                    function make(array $p): void {}

                    make(["c" => Col::RED]);
                    make(["c" => 5]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:26',
            ],
        ];
    }
}
