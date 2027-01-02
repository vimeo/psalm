<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

final class MissingReturnTypeTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'objectShapeKeepsItsIntersectionInTheReturnTypeAndWritesNoMethods' => [
                'input' => '<?php
                    interface I {}

                    /** @param object{a: int}&I $o */
                    function k(object $o) {
                        return $o;
                    }

                    function g(object $o) {
                        if (method_exists($o, "foo")) {
                            return $o;
                        }

                        throw new Exception();
                    }',
                'output' => '<?php
                    interface I {}

                    /**
                     * @param object{a: int}&I $o
                     *
                     * @psalm-return object{a:int}&I
                     */
                    function k(object $o): object {
                        return $o;
                    }

                    /**
                     * @psalm-return object{}
                     */
                    function g(object $o): object {
                        if (method_exists($o, "foo")) {
                            return $o;
                        }

                        throw new Exception();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingReturnTypeOfARecursiveType' => [
                'input' => '<?php
                    function item() {
                        return $_REQUEST["new"];
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return array<int|non-empty-string, mixed>|string
                     */
                    function item(): array|string {
                        return $_REQUEST["new"];
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeOfARecursiveShapeWithANamedObject' => [
                'input' => '<?php
                    /** @psalm-type DateTree = array{node: DateTimeImmutable, children: list<DateTree>} */
                    final class A {
                        /**
                         * @param DateTree $tree
                         */
                        public function child($tree) {
                            return $tree["children"][0];
                        }
                    }',
                'output' => '<?php
                    /** @psalm-type DateTree = array{node: DateTimeImmutable, children: list<DateTree>} */
                    final class A {
                        /**
                         * @param DateTree $tree
                         *
                         * @return (DateTimeImmutable|array)[]
                         *
                         * @psalm-return array{node: DateTimeImmutable, children: list<mixed>}
                         */
                        public function child($tree) {
                            return $tree["children"][0];
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeOfARecursiveShapeWithMixed' => [
                'input' => '<?php
                    /** @psalm-type MixedTree = array{data: mixed, children: list<MixedTree>} */
                    final class A {
                        /**
                         * @param MixedTree $tree
                         */
                        public function child($tree) {
                            return $tree["children"][0];
                        }
                    }',
                'output' => '<?php
                    /** @psalm-type MixedTree = array{data: mixed, children: list<MixedTree>} */
                    final class A {
                        /**
                         * @param MixedTree $tree
                         *
                         * @return (array|mixed)[]
                         *
                         * @psalm-return array{data: mixed, children: list<mixed>}
                         */
                        public function child($tree) {
                            return $tree["children"][0];
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeOfARecursiveShapeWithAnOpenShape' => [
                'input' => '<?php
                    /** @psalm-type OpenTree = array{data: array{name: string, ...}, children: list<OpenTree>} */
                    final class A {
                        /**
                         * @param OpenTree $tree
                         */
                        public function child($tree) {
                            return $tree["children"][0];
                        }
                    }',
                'output' => '<?php
                    /** @psalm-type OpenTree = array{data: array{name: string, ...}, children: list<OpenTree>} */
                    final class A {
                        /**
                         * @param OpenTree $tree
                         *
                         * @return (mixed|string)[][]
                         *
                         * @psalm-return array{data: array{name: string, ...}, children: list<mixed>}
                         */
                        public function child($tree) {
                            return $tree["children"][0];
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMixedReturnTypeOfARecursiveShapeWithAGenericObject' => [
                'input' => '<?php
                    /** @psalm-type GenericTree = array{children: ArrayObject<int, GenericTree>} */
                    final class A {
                        /**
                         * @param GenericTree $tree
                         */
                        public function child($tree) {
                            return $tree["children"][0];
                        }
                    }',
                'output' => '<?php
                    /** @psalm-type GenericTree = array{children: ArrayObject<int, GenericTree>} */
                    final class A {
                        /**
                         * @param GenericTree $tree
                         *
                         * @return mixed
                         */
                        public function child($tree) {
                            return $tree["children"][0];
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMixedReturnTypeOfARecursiveClosure' => [
                'input' => '<?php
                    /** @psalm-type F = Closure(F):F */
                    final class A {
                        /**
                         * @param F $f
                         */
                        public function call($f) {
                            return $f($f);
                        }
                    }',
                'output' => '<?php
                    /** @psalm-type F = Closure(F):F */
                    final class A {
                        /**
                         * @param F $f
                         *
                         * @return mixed
                         */
                        public function call($f) {
                            return $f($f);
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMixedReturnTypeOfARecursiveShapeWithACallable' => [
                'input' => '<?php
                    /** @psalm-type C = array{cb: callable(C):void, children: list<C>} */
                    final class A {
                        /**
                         * @param C $f
                         */
                        public function call($f) {
                            return $f["children"][0];
                        }
                    }',
                'output' => '<?php
                    /** @psalm-type C = array{cb: callable(C):void, children: list<C>} */
                    final class A {
                        /**
                         * @param C $f
                         *
                         * @return mixed
                         */
                        public function call($f) {
                            return $f["children"][0];
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'returnTypeWithInvalidReturnTypeSuppressed' => [
                'input' => '<?php
                    function foo() {
                        return "hello";
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'configure' => static function (TestConfig $config): void {
                    $config->setCustomErrorLevel('InvalidReturnType', TestConfig::REPORT_SUPPRESS);
                },
            ],
            'returnTypeWritesInFullAClassOfTheNamespaceNamedLikeAnImport' => [
                'input' => '<?php
                    namespace App\\Entity {
                        final class User {}
                    }

                    namespace App\\Service {
                        final class User {}
                    }

                    namespace App\\Service {
                        use App\\Entity\\User;

                        function makeServiceUser() {
                            return new \\App\\Service\\User();
                        }

                        function makeEntityUser() {
                            return new User();
                        }

                        function serviceUserClass() {
                            return \\App\\Service\\User::class;
                        }
                    }',
                'output' => '<?php
                    namespace App\\Entity {
                        final class User {}
                    }

                    namespace App\\Service {
                        final class User {}
                    }

                    namespace App\\Service {
                        use App\\Entity\\User;

                        function makeServiceUser(): \\App\\Service\\User {
                            return new \\App\\Service\\User();
                        }

                        function makeEntityUser(): User {
                            return new User();
                        }

                        /**
                         * @psalm-return \\App\\Service\\User::class
                         */
                        function serviceUserClass(): string {
                            return \\App\\Service\\User::class;
                        }
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnTypeWritesInFullAGlobalClassNamedLikeAnImport' => [
                'input' => '<?php
                    namespace Vendor {
                        final class DateTime {}
                    }

                    namespace {
                        use Vendor\\DateTime;

                        function makeNativeDateTime() {
                            return new \\DateTime();
                        }
                    }',
                'output' => '<?php
                    namespace Vendor {
                        final class DateTime {}
                    }

                    namespace {
                        use Vendor\\DateTime;

                        function makeNativeDateTime(): \\DateTime {
                            return new \\DateTime();
                        }
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnTypeOfAGenericCallableWritesInFullAClassNamedLikeItsTemplate' => [
                'input' => '<?php
                    namespace N;

                    final class T {}

                    /** @return \\Closure<T>(T): \\N\\T */
                    function make(): \\Closure {
                        return fn(mixed $x): T => new T();
                    }

                    function wrap() {
                        return make();
                    }',
                'output' => '<?php
                    namespace N;

                    final class T {}

                    /** @return \\Closure<T>(T): \\N\\T */
                    function make(): \\Closure {
                        return fn(mixed $x): T => new T();
                    }

                    /**
                     * @psalm-return \\Closure[impure]<T>(T):\\N\\T
                     */
                    function wrap(): \\Closure {
                        return make();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnTypeOfAGenericCallableInAFunctionOfATemplateOfTheSameName' => [
                'input' => '<?php
                    /** @return Closure<T>(T): T */
                    function make(): Closure {
                        return fn(mixed $x): mixed => $x;
                    }

                    /**
                     * @template T
                     * @param T $t
                     */
                    function makeFor(mixed $t) {
                        return make();
                    }',
                'output' => '<?php
                    /** @return Closure<T>(T): T */
                    function make(): Closure {
                        return fn(mixed $x): mixed => $x;
                    }

                    /**
                     * @template T
                     *
                     * @param T $t
                     *
                     * @psalm-return Closure[impure]<T>(T):T
                     */
                    function makeFor(mixed $t): Closure {
                        return make();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnTypeOfAGenericConstructedFromValuesDoesNotNameATypeVariable' => [
                'input' => '<?php
                    /**
                     * @template T
                     */
                    final class I {
                        /** @param T $t */
                        public function __construct(public $t) {}
                    }

                    function a() {
                        return new I(5);
                    }

                    function b(bool $c) {
                        return $c ? new I("x") : new I(1);
                    }',
                'output' => '<?php
                    /**
                     * @template T
                     */
                    final class I {
                        /** @param T $t */
                        public function __construct(public $t) {}
                    }

                    /**
                     * @psalm-return I<5>
                     */
                    function a(): I {
                        return new I(5);
                    }

                    /**
                     * @psalm-return I<\'x\'>|I<1>
                     */
                    function b(bool $c): I {
                        return $c ? new I("x") : new I(1);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnTypeOfAGenericHoldingItselfDoesNotRecurse' => [
                'input' => '<?php
                    /**
                     * @template T
                     */
                    final class Box {
                        /** @param T $t */
                        public function __construct(public $t) {}

                        /** @param T $t */
                        public function set($t): void {
                            $this->t = $t;
                        }
                    }

                    function a() {
                        $b = new Box(5);
                        $b->set($b);
                        return $b;
                    }',
                'output' => '<?php
                    /**
                     * @template T
                     */
                    final class Box {
                        /** @param T $t */
                        public function __construct(public $t) {}

                        /** @param T $t */
                        public function set($t): void {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @psalm-return Box<5|Box<mixed>>
                     */
                    function a(): Box {
                        $b = new Box(5);
                        $b->set($b);
                        return $b;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingVoidReturnType56' => [
                'input' => '<?php
                    function foo() { }',
                'output' => '<?php
                    /**
                     * @return void
                     */
                    function foo() { }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingVoidReturnType70' => [
                'input' => '<?php
                    function foo() { }',
                'output' => '<?php
                    /**
                     * @return void
                     */
                    function foo() { }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'dontAddMissingReturnTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    function foo() { }',
                'output' => '<?php
                    function foo() { }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('MissingReturnType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'addMissingVoidReturnType71' => [
                'input' => '<?php
                    function foo() { }',
                'output' => '<?php
                    function foo(): void { }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeOfAGeneratorWhoseYieldIsUnreachable' => [
                'input' => '<?php
                    function gen() {
                        return;
                        yield 1;
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return Generator<never, never, mixed, null>
                     */
                    function gen(): Generator {
                        return;
                        yield 1;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeObjectShape72' => [
                'input' => '<?php
                    /**
                     * @param object{a: int} $o
                     */
                    function foo($o) {
                        return $o;
                    }',
                'output' => '<?php
                    /**
                     * @param object{a: int} $o
                     *
                     * @psalm-return object{a:int}
                     */
                    function foo($o): object {
                        return $o;
                    }',
                'php_version' => '7.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingReturnTypeObjectShape71' => [
                'input' => '<?php
                    /**
                     * @param object{a: int} $o
                     */
                    function foo($o) {
                        return $o;
                    }',
                'output' => '<?php
                    /**
                     * @param object{a: int} $o
                     *
                     * @return object
                     *
                     * @psalm-return object{a:int}
                     */
                    function foo($o) {
                        return $o;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'arrayKeyReturn80' => [
                'input' => '<?php
                    function scope(array $array) {
                        return (array_keys($array))[0] ?? null;
                    }',
                'output' => '<?php
                    function scope(array $array): int|string|null {
                        return (array_keys($array))[0] ?? null;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingReturnTypeWritesTheStringRefinementWithoutADocblock' => [
                'input' => '<?php
                    function foo(string $s) {
                        if ($s === "") {
                            throw new Exception();
                        }
                        return $s;
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return non-empty-string
                     */
                    function foo(string $s): string {
                        if ($s === "") {
                            throw new Exception();
                        }
                        return $s;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeNamesTheEnumOfACaseRelativeToTheNamespace' => [
                'input' => '<?php
                    namespace Foo;

                    enum Suit {
                        case Hearts;
                    }

                    function foo() {
                        return Suit::Hearts;
                    }',
                'output' => '<?php
                    namespace Foo;

                    enum Suit {
                        case Hearts;
                    }

                    /**
                     * @return Suit::Hearts
                     */
                    function foo(): Suit {
                        return Suit::Hearts;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeOfAClosureWithAnOptionalByReferenceVariadicParam' => [
                'input' => '<?php
                    namespace Foo;

                    function foo() {
                        return \array_multisort(...);
                    }',
                'output' => '<?php
                    namespace Foo;

                    /**
                     * @psalm-return \Closure[pure](array &$_, array|int &...$_):bool
                     */
                    function foo(): \Closure {
                        return \array_multisort(...);
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeOfAClosureWithAnOptionalVariadicParam' => [
                'input' => '<?php
                    namespace Foo;

                    function foo() {
                        return \array_merge(...);
                    }',
                'output' => '<?php
                    namespace Foo;

                    /**
                     * @psalm-return \Closure[pure]<TKey of array-key, TValue>(array<TKey, TValue>...):array<TKey, TValue>
                     */
                    function foo(): \Closure {
                        return \array_merge(...);
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'dontAddTheReturnTypeOfAClosureOnlyTheFirstLoopPassInfers' => [
                'input' => '<?php
                    function f(mixed $next): void {
                        $x = 1;
                        foreach ([1, 2] as $_) {
                            $f = function () use ($x) { return $x; };
                            var_dump($f());
                            $x = $next;
                        }
                    }',
                'output' => '<?php
                    function f(mixed $next): void {
                        $x = 1;
                        foreach ([1, 2] as $_) {
                            $f = function () use ($x) { return $x; };
                            var_dump($f());
                            $x = $next;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => true,
            ],
            'addTheReturnTypeOfAClosureOfAFinallyWithTheTypesOfAnException' => [
                'input' => '<?php
                    function g(): void {}
                    function f(): void {
                        $x = 1;
                        try {
                            g();
                            $x = "a";
                        } finally {
                            $f = function () use ($x) { return $x; };
                            var_dump($f());
                        }
                    }',
                'output' => '<?php
                    function g(): void {}
                    function f(): void {
                        $x = 1;
                        try {
                            g();
                            $x = "a";
                        } finally {
                            $f = function () use ($x): string|int { return $x; };
                            var_dump($f());
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => true,
            ],
            'dontAddTheReturnTypeOfAClosureOfALoopThatIteratesNothing' => [
                'input' => '<?php
                    function f(): void {
                        foreach ([] as $x) {
                            $f = function () use ($x) { return $x; };
                            echo $f();
                        }
                    }',
                'output' => '<?php
                    function f(): void {
                        foreach ([] as $x) {
                            $f = function () use ($x) { return $x; };
                            echo $f();
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => true,
            ],
            'addTheReturnTypeOfAClosureTheLastLoopPassInfers' => [
                'input' => '<?php
                    function f(): void {
                        $x = 1;
                        foreach ([1, 2] as $_) {
                            $f = function () use ($x) { return $x; };
                            var_dump($f());
                            $x = "a";
                        }
                    }',
                'output' => '<?php
                    function f(): void {
                        $x = 1;
                        foreach ([1, 2] as $_) {
                            $f = function () use ($x): string|int { return $x; };
                            var_dump($f());
                            $x = "a";
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeWithTheBoundOfTheUnderscorePurity' => [
                'input' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return Box<T>
                     */
                    function make(mixed $value): Box {
                        return new Box($value);
                    }

                    /**
                     * @param Closure[_](): int $f
                     */
                    function same(Closure $f) {
                        return $f;
                    }

                    /**
                     * @param Closure[_](): int $f
                     */
                    function box(Closure $f) {
                        return new Box($f);
                    }

                    /**
                     * @param Closure[_](): int $f
                     */
                    function viaCall(Closure $f) {
                        return make($f);
                    }

                    /**
                     * @param Box<Closure[_](): int> $box
                     */
                    function keep(Box $box) {
                        return $box;
                    }',
                'output' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return Box<T>
                     */
                    function make(mixed $value): Box {
                        return new Box($value);
                    }

                    /**
                     * @param Closure[_](): int $f
                     *
                     * @psalm-return Closure[impure]():int
                     */
                    function same(Closure $f): Closure {
                        return $f;
                    }

                    /**
                     * @param Closure[_](): int $f
                     *
                     * @psalm-return Box<Closure[impure]():int>
                     */
                    function box(Closure $f): Box {
                        return new Box($f);
                    }

                    /**
                     * @param Closure[_](): int $f
                     *
                     * @psalm-return Box<Closure[impure]():int>
                     */
                    function viaCall(Closure $f): Box {
                        return make($f);
                    }

                    /**
                     * @param Box<Closure[_](): int> $box
                     */
                    function keep(Box $box) {
                        return $box;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingReturnTypeWritesTheClosureClassOfANamespace' => [
                'input' => '<?php
                    namespace Foo;

                    function foo(bool $b) {
                        return $b ? function (): void {} : null;
                    }',
                'output' => '<?php
                    namespace Foo;

                    /**
                     * @return \Closure|null
                     *
                     * @psalm-return \Closure[pure]():void|null
                     */
                    function foo(bool $b) {
                        return $b ? function (): void {} : null;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeWritesAnImportedClosureClassAsImported' => [
                'input' => '<?php
                    namespace Foo;

                    use Closure;

                    function foo(bool $b) {
                        return $b ? function (): void {} : null;
                    }',
                'output' => '<?php
                    namespace Foo;

                    use Closure;

                    /**
                     * @return Closure|null
                     *
                     * @psalm-return Closure[pure]():void|null
                     */
                    function foo(bool $b) {
                        return $b ? function (): void {} : null;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeWritesTheClosureClassOfTheGlobalNamespace' => [
                'input' => '<?php
                    function foo(bool $b) {
                        return $b ? function (): void {} : null;
                    }',
                'output' => '<?php
                    /**
                     * @return Closure|null
                     *
                     * @psalm-return Closure[pure]():void|null
                     */
                    function foo(bool $b) {
                        return $b ? function (): void {} : null;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeOfACallableObjectWithASignature' => [
                'input' => '<?php
                    namespace Foo;

                    final class A {}
                    interface I {}

                    /** @param callable(A):A|array $c */
                    function foo($c) {
                        if (!is_array($c)) {
                            return $c;
                        }
                        return null;
                    }

                    /** @param I&callable(A):A $c */
                    function bar($c) {
                        return $c;
                    }',
                'output' => '<?php
                    namespace Foo;

                    final class A {}
                    interface I {}

                    /**
                     * @param callable(A):A|array $c
                     *
                     * @return callable-object|callable-string|null
                     *
                     * @psalm-return callable-object(A):A|callable-string|null
                     */
                    function foo($c) {
                        if (!is_array($c)) {
                            return $c;
                        }
                        return null;
                    }

                    /**
                     * @param I&callable(A):A $c
                     *
                     * @return I&callable-object
                     *
                     * @psalm-return I&(callable-object(A):A)
                     */
                    function bar($c) {
                        return $c;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeNamesTheParentOfAnAnonymousClassFromAnotherNamespace' => [
                'input' => '<?php
                    namespace Bar {
                        class Base {}
                    }

                    namespace Foo {
                        function foo() {
                            return new class extends \Bar\Base {};
                        }
                    }',
                'output' => '<?php
                    namespace Bar {
                        class Base {}
                    }

                    namespace Foo {
                        function foo(): \Bar\Base {
                            return new class extends \Bar\Base {};
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeKeepsTheStringRefinement' => [
                'input' => '<?php
                    /**
                     * @param non-empty-string $s
                     */
                    function foo(string $s) {
                        return $s;
                    }',
                'output' => '<?php
                    /**
                     * @param non-empty-string $s
                     *
                     * @psalm-return non-empty-string
                     */
                    function foo(string $s): string {
                        return $s;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeKeepsTheRefinementOfListValues' => [
                'input' => '<?php
                    /**
                     * @param list<lowercase-string> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    /**
                     * @param list<lowercase-string> $s
                     *
                     * @return lowercase-string[]
                     *
                     * @psalm-return list<lowercase-string>
                     */
                    function foo(array $s): array {
                        return $s;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeWritesACompoundStringRefinementOfListValuesAsStringInPhpdoc' => [
                'input' => '<?php
                    /**
                     * @param list<non-falsy-string&numeric-string> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    /**
                     * @param list<non-falsy-string&numeric-string> $s
                     *
                     * @return string[]
                     *
                     * @psalm-return list<non-falsy-string&numeric-string>
                     */
                    function foo(array $s): array {
                        return $s;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesAnIntersectionOfListValues' => [
                'input' => '<?php
                    interface Foo {}
                    interface Bar {}
                    /**
                     * @param list<Foo&Bar> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    interface Foo {}
                    interface Bar {}
                    /**
                     * @param list<Foo&Bar> $s
                     *
                     * @return (Foo&Bar)[]
                     *
                     * @psalm-return list<Foo&Bar>
                     */
                    function foo(array $s): array {
                        return $s;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesAUnionTemplateBoundOfListValues' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz|Qux
                     * @param list<T> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz|Qux
                     *
                     * @param list<T> $s
                     *
                     * @return (Baz|Qux)[]
                     *
                     * @psalm-return list<T>
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesAUnionTemplateBoundOfNullableListValues' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz|Qux
                     * @param list<T>|null $s
                     */
                    function foo(?array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz|Qux
                     *
                     * @param list<T>|null $s
                     *
                     * @return (Baz|Qux)[]|null
                     *
                     * @psalm-return list<T>|null
                     */
                    function foo(?array $s) {
                        return $s;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesAUnionTemplateBoundOfNonEmptyListValues' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz|Qux
                     * @param non-empty-list<T> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz|Qux
                     *
                     * @param non-empty-list<T> $s
                     *
                     * @return (Baz|Qux)[]
                     *
                     * @psalm-return non-empty-list<T>
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesAUnionTemplateBoundOfShapeValues' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz|Qux
                     * @param T $s
                     */
                    function foo($s) {
                        return [$s];
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz|Qux
                     *
                     * @param T $s
                     *
                     * @return (Baz|Qux)[]
                     *
                     * @psalm-return list{T}
                     */
                    function foo($s): array {
                        return [$s];
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesANullableTemplateBoundOfListValues' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as ?Baz
                     * @param list<T> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as ?Baz
                     *
                     * @param list<T> $s
                     *
                     * @return (Baz|null)[]
                     *
                     * @psalm-return list<T>
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeKeepsASingleTemplateBoundOfListValuesBare' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz
                     * @param list<T> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz
                     *
                     * @param list<T> $s
                     *
                     * @return Baz[]
                     *
                     * @psalm-return list<T>
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesAnIntersectionOnlyOnceInNestedLists' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz
                     * @param list<list<Baz&Qux>> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    /**
                     * @template T as Baz
                     *
                     * @param list<list<Baz&Qux>> $s
                     *
                     * @return (Baz&Qux)[][]
                     *
                     * @psalm-return list<list<Baz&Qux>>
                     */
                    function foo(array $s): array {
                        return $s;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesAUnionTemplateBoundInAnIntersection' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    interface Quux {}
                    /**
                     * @template T as Baz|Qux
                     * @param Quux&T $s
                     */
                    function foo($s) {
                        return $s;
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    interface Quux {}
                    /**
                     * @template T as Baz|Qux
                     *
                     * @param Quux&T $s
                     *
                     * @return Quux&(Baz|Qux)
                     *
                     * @psalm-return Quux&T
                     */
                    function foo($s) {
                        return $s;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeParenthesisesAUnionTemplateBoundInAnIntersectionOfListValues' => [
                'input' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    interface Quux {}
                    /**
                     * @template T as Baz|Qux
                     * @param list<Quux&T> $s
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'output' => '<?php
                    namespace Foo;
                    interface Baz {}
                    interface Qux {}
                    interface Quux {}
                    /**
                     * @template T as Baz|Qux
                     *
                     * @param list<Quux&T> $s
                     *
                     * @return (Quux&(Baz|Qux))[]
                     *
                     * @psalm-return list<Quux&T>
                     */
                    function foo(array $s) {
                        return $s;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeWritesEmptyNumericAsNumeric' => [
                'input' => '<?php
                    /**
                     * @param numeric $m
                     */
                    function foo($m) {
                        if (!$m) {
                            return $m;
                        }
                        return null;
                    }',
                'output' => '<?php
                    /**
                     * @param numeric $m
                     *
                     * @return null|numeric
                     */
                    function foo($m) {
                        if (!$m) {
                            return $m;
                        }
                        return null;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingStringReturnType56' => [
                'input' => '<?php
                    function foo() {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @return string
                     *
                     * @psalm-return \'hello\'
                     */
                    function foo() {
                        return "hello";
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingIntersectionReturnTypeBeforePhp81' => [
                'input' => '<?php
                    interface Foo {}

                    function foo(Foo $f) {
                        if ($f instanceof Countable) {
                            return $f;
                        }
                        throw new Exception();
                    }',
                'output' => '<?php
                    interface Foo {}

                    /**
                     * @return Foo&Countable
                     */
                    function foo(Foo $f): Countable {
                        if ($f instanceof Countable) {
                            return $f;
                        }
                        throw new Exception();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingStringReturnType70' => [
                'input' => '<?php
                    function foo() {
                        return "hello";
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeEscapesAQuoteInAStringLiteral' => [
                'input' => '<?php
                    function foo() {
                        return "it\'s";
                    }',
                'output' => '<?php
                    /**
                     * @return string
                     *
                     * @psalm-return \'it\\\'s\'
                     */
                    function foo() {
                        return "it\'s";
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeKeepsMoreThanThreeLiterals' => [
                'input' => '<?php
                    /**
                     * @param "a"|"b"|"c"|"d" $mode
                     * @param 1|2|3|4 $level
                     */
                    function foo($mode, $level) {
                        return ["mode" => $mode, "level" => $level];
                    }',
                'output' => '<?php
                    /**
                     * @param "a"|"b"|"c"|"d" $mode
                     * @param 1|2|3|4 $level
                     *
                     * @return (int|string)[]
                     *
                     * @psalm-return array{mode: \'a\'|\'b\'|\'c\'|\'d\', level: 1|2|3|4}
                     */
                    function foo($mode, $level) {
                        return ["mode" => $mode, "level" => $level];
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingNullableStringReturnType56' => [
                'input' => '<?php
                    function foo() {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'output' => '<?php
                    /**
                     * @return null|string
                     *
                     * @psalm-return \'hello\'|null
                     */
                    function foo() {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingNullableStringReturnType70' => [
                'input' => '<?php
                    function foo() {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'output' => '<?php
                    /**
                     * @return null|string
                     *
                     * @psalm-return \'hello\'|null
                     */
                    function foo() {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingStringReturnType71' => [
                'input' => '<?php
                    function foo() {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'output' => '<?php
                    function foo(): ?string {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingStringReturnTypeWithComment71' => [
                'input' => '<?php
                    function foo() /** : ?string */ {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'output' => '<?php
                    function foo(): ?string /** : ?string */ {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingStringReturnTypeWithSingleLineComment71' => [
                'input' => '<?php
                    function foo()// cool
                    {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'output' => '<?php
                    function foo(): ?string// cool
                    {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingStringArrayReturnType56' => [
                'input' => '<?php
                    function foo() {
                        return ["hello"];
                    }',
                'output' => '<?php
                    /**
                     * @return string[]
                     *
                     * @psalm-return list{\'hello\'}
                     */
                    function foo() {
                        return ["hello"];
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingStringArrayReturnType70' => [
                'input' => '<?php
                    function foo() {
                        return ["hello"];
                    }',
                'output' => '<?php
                    /**
                     * @return string[]
                     *
                     * @psalm-return list{\'hello\'}
                     */
                    function foo(): array {
                        return ["hello"];
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingTKeyedArrayReturnType70' => [
                'input' => '<?php
                    function foo() {
                        return rand(0, 1) ? ["a" => "hello"] : ["a" => "goodbye", "b" => "hello again"];
                    }',
                'output' => '<?php
                    /**
                     * @return string[]
                     *
                     * @psalm-return array{a: \'goodbye\', b: \'hello again\'}|array{a: \'hello\'}
                     */
                    function foo(): array {
                        return rand(0, 1) ? ["a" => "hello"] : ["a" => "goodbye", "b" => "hello again"];
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingTKeyedArrayReturnTypeWithEmptyArray' => [
                'input' => '<?php
                    function foo() {
                        if (rand(0, 1)) {
                            return [];
                        }

                        return [
                            "a" => 1,
                            "b" => 2,
                        ];
                    }',
                'output' => '<?php
                    /**
                     * @return int[]
                     *
                     * @psalm-return array<never, never>|array{a: 1, b: 2}
                     */
                    function foo(): array {
                        if (rand(0, 1)) {
                            return [];
                        }

                        return [
                            "a" => 1,
                            "b" => 2,
                        ];
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingUnsealedTKeyedArrayReturnType' => [
                'input' => '<?php
                    /**
                     * @param array{a: int, ...<string, string>} $a
                     * @param list{int, ...<string>} $l
                     */
                    function foo(array $a, array $l) {
                        return [$a, $l];
                    }',
                'output' => '<?php
                    /**
                     * @param array{a: int, ...<string, string>} $a
                     * @param list{int, ...<string>} $l
                     *
                     * @return (int|string)[][]
                     *
                     * @psalm-return list{array{a: int, ...<string, string>}, list{int, ...<string>}}
                     */
                    function foo(array $a, array $l): array {
                        return [$a, $l];
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingTKeyedArrayReturnTypeWithNestedArrays' => [
                'input' => '<?php
                    function foo() {
                        return [
                            "a" => 1,
                            "b" => 2,
                            "c" => [
                                "a" => 1,
                                "b" => 2,
                                "c" => [
                                    "a" => 1,
                                    "b" => 2,
                                    "c" => 3,
                                ],
                            ],
                        ];
                    }',
                'output' => '<?php
                    /**
                     * @return ((int|int[])[]|int)[]
                     *
                     * @psalm-return array{a: 1, b: 2, c: array{a: 1, b: 2, c: array{a: 1, b: 2, c: 3}}}
                     */
                    function foo(): array {
                        return [
                            "a" => 1,
                            "b" => 2,
                            "c" => [
                                "a" => 1,
                                "b" => 2,
                                "c" => [
                                    "a" => 1,
                                    "b" => 2,
                                    "c" => 3,
                                ],
                            ],
                        ];
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingTKeyedArrayReturnTypeSeparateStatements70' => [
                'input' => '<?php
                    function foo() {
                        if (rand(0, 1)) {
                            return ["a" => "hello", "b" => "hello again"];
                        }

                        if (rand(0, 1)) {
                            return ["a" => "hello", "b" => "hello again"];
                        }

                        return ["a" => "goodbye"];
                    }',
                'output' => '<?php
                    /**
                     * @return string[]
                     *
                     * @psalm-return array{a: \'goodbye\'}|array{a: \'hello\', b: \'hello again\'}
                     */
                    function foo(): array {
                        if (rand(0, 1)) {
                            return ["a" => "hello", "b" => "hello again"];
                        }

                        if (rand(0, 1)) {
                            return ["a" => "hello", "b" => "hello again"];
                        }

                        return ["a" => "goodbye"];
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingStringArrayReturnTypeFromCall71' => [
                'input' => '<?php
                    /** @return string[] */
                    function foo(): array {
                        return ["hello"];
                    }

                    function bar() {
                        return foo();
                    }',
                'output' => '<?php
                    /** @return string[] */
                    function foo(): array {
                        return ["hello"];
                    }

                    /**
                     * @return string[]
                     *
                     * @psalm-return array<string>
                     */
                    function bar(): array {
                        return foo();
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingNonEmptyArrayReturnTypeFromCall71' => [
                'input' => '<?php
                    /** @return non-empty-array<string, int> */
                    function foo(): array {
                        return ["a" => 1];
                    }

                    function bar() {
                        return foo();
                    }',
                'output' => '<?php
                    /** @return non-empty-array<string, int> */
                    function foo(): array {
                        return ["a" => 1];
                    }

                    /**
                     * @return int[]
                     *
                     * @psalm-return non-empty-array<string, int>
                     */
                    function bar(): array {
                        return foo();
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingDocblockStringArrayReturnTypeFromCall71' => [
                'input' => '<?php
                    /** @return string[] */
                    function foo() {
                        return ["hello"];
                    }

                    function bar() {
                        return foo();
                    }',
                'output' => '<?php
                    /** @return string[] */
                    function foo() {
                        return ["hello"];
                    }

                    /**
                     * @return string[]
                     *
                     * @psalm-return array<string>
                     */
                    function bar() {
                        return foo();
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingNullableStringReturnType71' => [
                'input' => '<?php
                    /** @return string[] */
                    function foo(): array {
                        return ["hello"];
                    }

                    function bar() {
                        foreach (foo() as $f) {
                            return $f;
                        }
                        return null;
                    }',
                'output' => '<?php
                    /** @return string[] */
                    function foo(): array {
                        return ["hello"];
                    }

                    /**
                     * @return null|string
                     */
                    function bar() {
                        foreach (foo() as $f) {
                            return $f;
                        }
                        return null;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingNullableStringReturnTypeWithMaybeReturn71' => [
                'input' => '<?php
                    function foo() {
                      if (rand(0, 1)) return new stdClass;
                    }',
                'output' => '<?php
                    /**
                     * @return null|stdClass
                     */
                    function foo() {
                      if (rand(0, 1)) return new stdClass;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingUnsafeNullableStringReturnType71' => [
                'input' => '<?php
                    /** @return string[] */
                    function foo(): array {
                        return ["hello"];
                    }

                    function bar() {
                        foreach (foo() as $f) {
                            return $f;
                        }
                        return null;
                    }',
                'output' => '<?php
                    /** @return string[] */
                    function foo(): array {
                        return ["hello"];
                    }

                    function bar(): ?string {
                        foreach (foo() as $f) {
                            return $f;
                        }
                        return null;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addSelfReturnType' => [
                'input' => '<?php
                    class A {
                        public function foo() {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return static
                         */
                        public function foo(): self {
                            return $this;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addIterableReturnType' => [
                'input' => '<?php
                    function foo() {
                        return bar();
                    }

                    function bar(): iterable {
                        return [1, 2, 3];
                    }',
                'output' => '<?php
                    function foo(): iterable {
                        return bar();
                    }

                    function bar(): iterable {
                        return [1, 2, 3];
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addGenericIterableReturnType' => [
                'input' => '<?php
                    function foo() {
                        return bar();
                    }

                    /** @return iterable<int> */
                    function bar(): iterable {
                        return [1, 2, 3];
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return iterable<mixed, int>
                     */
                    function foo(): iterable {
                        return bar();
                    }

                    /** @return iterable<int> */
                    function bar(): iterable {
                        return [1, 2, 3];
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingNullableReturnTypeInDocblockOnly71' => [
                'input' => '<?php
                    function foo() {
                      if (rand(0, 1)) {
                        return;
                      }

                      return "hello";
                    }

                    function bar() {
                      if (rand(0, 1)) {
                        return;
                      }

                      if (rand(0, 1)) {
                        return null;
                      }

                      return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @return null|string
                     *
                     * @psalm-return \'hello\'|null
                     */
                    function foo() {
                      if (rand(0, 1)) {
                        return;
                      }

                      return "hello";
                    }

                    /**
                     * @return null|string
                     *
                     * @psalm-return \'hello\'|null
                     */
                    function bar() {
                      if (rand(0, 1)) {
                        return;
                      }

                      if (rand(0, 1)) {
                        return null;
                      }

                      return "hello";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingReturnTypeInDocblockOnlyWithAnUnreachableReturnWithoutValue' => [
                'input' => '<?php
                    function check(int $n)
                    {
                        if ($n > 1) {
                            throw new Exception("no");
                            return;
                        }

                        return "ok";
                    }',
                'output' => '<?php
                    /**
                     * @return string
                     *
                     * @psalm-return \'ok\'
                     */
                    function check(int $n)
                    {
                        if ($n > 1) {
                            throw new Exception("no");
                            return;
                        }

                        return "ok";
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'dontAddMissingNeverReturnTypeWithAnUnreachableReturnOfAValue' => [
                'input' => '<?php
                    function foo()
                    {
                        throw new Exception();
                        return 1;
                    }',
                'output' => '<?php
                    function foo()
                    {
                        throw new Exception();
                        return 1;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingVoidReturnTypeWithAReturnWithoutValue' => [
                'input' => '<?php
                    function foo(int $n)
                    {
                        echo $n;
                        return;
                    }',
                'output' => '<?php
                    function foo(int $n): void
                    {
                        echo $n;
                        return;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingReturnTypeOfAGeneratorWithAReturnWithoutValue' => [
                'input' => '<?php
                    /** @return never */
                    function stop() { exit; }

                    function foo()
                    {
                        yield 1;
                        stop();
                        return;
                    }',
                'output' => '<?php
                    /** @return never */
                    function stop() { exit; }

                    /**
                     * @psalm-return Generator<int, 1, mixed, never>
                     */
                    function foo(): Generator
                    {
                        yield 1;
                        stop();
                        return;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'addMissingVoidReturnTypeToOldArray71' => [
                'input' => '<?php
                    function foo(array $a = array()) {}
                    function bar(array $a = array() )  {}',
                'output' => '<?php
                    function foo(array $a = array()): void {}
                    function bar(array $a = array() ): void  {}',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'dontAddMissingVoidReturnType56' => [
                'input' => '<?php
                    /** @return void */
                    function foo() { }

                    function bar() {
                        return foo();
                    }',
                'output' => '<?php
                    /** @return void */
                    function foo() { }

                    function bar() {
                        return foo();
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'dontAddMissingVoidReturnTypehintForSubclass71' => [
                'input' => '<?php
                    class A {
                        public function foo() {}
                    }

                    class B extends A {
                        public function foo() {}
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return void
                         */
                        public function foo() {}
                    }

                    class B extends A {
                        /**
                         * @return void
                         */
                        public function foo() {}
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'dontAddMissingVoidReturnTypehintForPrivateMethodInSubclass71' => [
                'input' => '<?php
                    class A {
                        private function foo() {}
                    }

                    class B extends A {
                        private function foo() {}
                    }',
                'output' => '<?php
                    class A {
                        private function foo(): void {}
                    }

                    class B extends A {
                        private function foo(): void {}
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'dontAddMissingClassReturnTypehintForSubclass71' => [
                'input' => '<?php
                    class A {
                        public function foo() {
                            return $this;
                        }
                    }

                    class B extends A {
                        public function foo() {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return static
                         */
                        public function foo() {
                            return $this;
                        }
                    }

                    class B extends A {
                        /**
                         * @return static
                         */
                        public function foo() {
                            return $this;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'dontAddMissingClassReturnTypehintForSubSubclass71' => [
                'input' => '<?php
                    class A {
                        public function foo() {
                            return $this;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        public function foo() {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return static
                         */
                        public function foo() {
                            return $this;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        /**
                         * @return static
                         */
                        public function foo() {
                            return $this;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingTemplateReturnType' => [
                'input' => '<?php
                    /**
                     * @template T as object
                     *
                     * @param object $t Flabble
                     *
                     * @psalm-param T $t
                     */
                    function foo($t) {
                        return $t;
                    }',
                'output' => '<?php
                    /**
                     * @template T as object
                     *
                     * @param object $t Flabble
                     *
                     * @psalm-param T $t
                     *
                     * @return object
                     *
                     * @psalm-return T
                     */
                    function foo($t) {
                        return $t;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'missingReturnTypeAnonymousClass' => [
                'input' => '<?php
                    function logger() {
                        return new class {};
                    }',
                'output' => '<?php
                    function logger(): object {
                        return new class {};
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'missingReturnTypeAnonymousClassPre72' => [
                'input' => '<?php
                    function logger() {
                        return new class {};
                    }',
                'output' => '<?php
                    /**
                     * @return object
                     */
                    function logger() {
                        return new class {};
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeWhenParentHasNone' => [
                'input' => '<?php
                    class A {
                        /** @psalm-suppress MissingReturnType */
                        public function foo() {
                            return;
                        }
                    }

                    class B extends A {
                        public function foo() {
                            return;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /** @psalm-suppress MissingReturnType */
                        public function foo() {
                            return;
                        }
                    }

                    class B extends A {
                        /**
                         * @return void
                         */
                        public function foo() {
                            return;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'dontAddMissingReturnTypeWhenChildHasNone' => [
                'input' => '<?php
                    class A {
                        public function foo() {}
                    }

                    class B extends A {
                        /** @psalm-suppress MissingReturnType */
                        public function foo() {}
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return void
                         */
                        public function foo() {}
                    }

                    class B extends A {
                        /** @psalm-suppress MissingReturnType */
                        public function foo() {}
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'noEmptyArrayAnnotation' => [
                'input' => '<?php
                    function foo() {
                        return [];
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return array<never, never>
                     */
                    function foo(): array {
                        return [];
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'noReturnNullButReturnTrue' => [
                'input' => '<?php
                    function a() {
                        if (rand(0,1)){
                            return true;
                        }
                    }',
                'output' => '<?php
                    /**
                     * @return null|true
                     */
                    function a() {
                        if (rand(0,1)){
                            return true;
                        }
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnNullAndReturnTrue' => [
                'input' => '<?php
                    function a() {
                        if (rand(0,1)){
                            return true;
                        }

                        return null;
                    }',
                'output' => '<?php
                    /**
                     * @return null|true
                     */
                    function a(): ?bool {
                        if (rand(0,1)){
                            return true;
                        }

                        return null;
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnNullAndReturnTrue82' => [
                'input' => '<?php
                    function a() {
                        if (rand(0,1)){
                            return true;
                        }

                        return null;
                    }',
                'output' => '<?php
                    function a(): true|null {
                        if (rand(0,1)){
                            return true;
                        }

                        return null;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnTrue82' => [
                'input' => '<?php
                    function a() {
                        return true;
                    }',
                'output' => '<?php
                    function a(): true {
                        return true;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnTrue81' => [
                'input' => '<?php
                    function a() {
                        return true;
                    }',
                'output' => '<?php
                    /**
                     * @return true
                     */
                    function a(): bool {
                        return true;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnFalse82' => [
                'input' => '<?php
                    function a() {
                        return false;
                    }',
                'output' => '<?php
                    function a(): false {
                        return false;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnIntOrFalse80' => [
                'input' => '<?php
                    function a() {
                        return rand(0, 1) ? (int) uniqid() : false;
                    }',
                'output' => '<?php
                    function a(): int|false {
                        return rand(0, 1) ? (int) uniqid() : false;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'returnNullAndReturnTrueWithDocblock82' => [
                'input' => '<?php
                    /**
                     * Does a.
                     */
                    function a() {
                        return rand(0, 1) ? true : null;
                    }',
                'output' => '<?php
                    /**
                     * Does a.
                     */
                    function a(): true|null {
                        return rand(0, 1) ? true : null;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'staticReturn5.6' => [
                'input' => '<?php
                    class HelloWorld
                    {
                        public function sayHello()
                        {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    class HelloWorld
                    {
                        /**
                         * @return static
                         */
                        public function sayHello()
                        {
                            return $this;
                        }
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'staticReturn7.0' => [
                'input' => '<?php
                    class HelloWorld
                    {
                        public function sayHello()
                        {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    class HelloWorld
                    {
                        /**
                         * @return static
                         */
                        public function sayHello(): self
                        {
                            return $this;
                        }
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'staticReturn8.0' => [
                'input' => '<?php
                    class HelloWorld
                    {
                        public function sayHello()
                        {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    class HelloWorld
                    {
                        public function sayHello(): static
                        {
                            return $this;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'arrayKeyReturn' => [
                'input' => '<?php
                    function scope(array $array) {
                        return (array_keys($array))[0] ?? null;
                    }',
                'output' => '<?php
                    /**
                     * @return (int|string)|null
                     *
                     * @psalm-return array-key|null
                     */
                    function scope(array $array) {
                        return (array_keys($array))[0] ?? null;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'returnIntOrString' => [
                'input' => '<?php
                    function scope(int $i, string $s) {
                        return rand(0, 1) ? $i : $s;
                    }',
                'output' => '<?php
                    function scope(int $i, string $s): int|string {
                        return rand(0, 1) ? $i : $s;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'returnIntOrString80' => [
                'input' => '<?php
                    function scope(int $i, string $s) {
                        return rand(0, 1) ? $i : $s;
                    }',
                'output' => '<?php
                    function scope(int $i, string $s): int|string {
                        return rand(0, 1) ? $i : $s;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'returnExtendedAnonymClass' => [
                'input' => '<?php
                    class A {}

                    function f()
                    {
                        $a = new class extends A {};
                        /** @psalm-trace $a */;
                        return $a;
                    }',
                'output' => '<?php
                    class A {}

                    function f(): A
                    {
                        $a = new class extends A {};
                        /** @psalm-trace $a */;
                        return $a;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'returnExtendedAnonymClassOld' => [
                'input' => '<?php
                    class A {}

                    function f()
                    {
                        return new class extends A {};
                    }',
                'output' => '<?php
                    class A {}

                    function f(): A
                    {
                        return new class extends A {};
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'returnAnonymClassOld' => [
                'input' => '<?php
                    function f()
                    {
                        return new class {};
                    }',
                'output' => '<?php
                    /**
                     * @return object
                     */
                    function f()
                    {
                        return new class {};
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'never' => [
                'input' => '<?php
                    function f() {
                        exit(1);
                    }
                ',
                'output' => '<?php
                    /**
                     * @return never
                     */
                    function f() {
                        exit(1);
                    }
                ',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'neverNative81' => [
                'input' => '<?php
                    function f() {
                        exit(1);
                    }

                    class A {
                        public function g() {
                            throw new Exception("x");
                        }
                    }
                ',
                'output' => '<?php
                    function f(): never {
                        exit(1);
                    }

                    class A {
                        public function g(): never {
                            throw new Exception("x");
                        }
                    }
                ',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'WithAttributes' => [
                'input' => '<?php

                    class A
                    {
                        #[Foo()]
                        public function bar()
                        {
                        }
                    }
                    ',
                'output' => '<?php

                    class A
                    {
                        #[Foo()]
                        public function bar(): void
                        {
                        }
                    }
                    ',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
            ],
            'keepTheCommentAfterTheDocblock' => [
                'input' => '<?php
                    /** Does it */
                    // phpcs:ignore
                    function foo() {
                        return ["a"];
                    }',
                'output' => '<?php
                    /**
                     * Does it
                     *
                     * @return string[]
                     *
                     * @psalm-return list{\'a\'}
                     */
                    // phpcs:ignore
                    function foo(): array {
                        return ["a"];
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeAfterACommentWithAParenthesis' => [
                'input' => '<?php
                    function foo(
                        string $s, // the name (or the id)
                    ) {
                        echo $s;
                    }

                    function bar(/* the (old) name */) {
                        echo "a";
                    }

                    $a = 1;
                    $f = function () use ($a /* (unused) */) {
                        echo $a;
                    };',
                'output' => '<?php
                    function foo(
                        string $s, // the name (or the id)
                    ): void {
                        echo $s;
                    }

                    function bar(/* the (old) name */): void {
                        echo "a";
                    }

                    $a = 1;
                    $f = function () use ($a /* (unused) */): void {
                        echo $a;
                    };',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType', 'MissingClosureReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeAfterAParenthesisInACommentBeforeTheParams' => [
                'input' => '<?php
                    function foo /* (none) */ () {
                        return rand() ? "a" : 1.5;
                    }',
                'output' => '<?php
                    function foo /* (none) */ (): string|float {
                        return rand() ? "a" : 1.5;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeNextToAnUnknownAnnotation' => [
                'input' => '<?php
                    /**
                     * @psalm-foo
                     */
                    function foo() {
                        return new stdClass();
                    }',
                'output' => '<?php
                    /**
                     * @psalm-foo
                     */
                    function foo(): stdClass {
                        return new stdClass();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'staticPropertyFetch' => [
                'input' => '<?php
                    final class Holder
                    {
                        public static int $count = 0;
                    }

                    function fromStatic()
                    {
                        return Holder::$count;
                    }
                    ',
                'output' => '<?php
                    final class Holder
                    {
                        public static int $count = 0;
                    }

                    function fromStatic(): int
                    {
                        return Holder::$count;
                    }
                    ',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
            ],
            'inheritedStaticPropertyFetch' => [
                'input' => '<?php
                    class ParentHolder
                    {
                        public static ?string $name = null;
                    }

                    final class Holder extends ParentHolder {}

                    function fromInherited()
                    {
                        return Holder::$name;
                    }
                    ',
                'output' => '<?php
                    class ParentHolder
                    {
                        public static ?string $name = null;
                    }

                    final class Holder extends ParentHolder {}

                    function fromInherited(): ?string
                    {
                        return Holder::$name;
                    }
                    ',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
            ],
            'propertiesOfTemplateReturn' => [
                'input' => '<?php
                    /**
                     * @template T of object
                     * @param T $o
                     * @return properties-of<T>
                     */
                    function p($o) { return []; }

                    /**
                     * @template T of object
                     * @param T $o
                     */
                    function q($o) { return p($o); }
                    ',
                'output' => '<?php
                    /**
                     * @template T of object
                     * @param T $o
                     * @return properties-of<T>
                     */
                    function p($o) { return []; }

                    /**
                     * @template T of object
                     *
                     * @param T $o
                     *
                     * @return properties-of<T>
                     */
                    function q($o): array { return p($o); }
                    ',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'nullablePropertiesOfTemplateReturn' => [
                'input' => '<?php
                    /**
                     * @template T of object
                     * @param T $o
                     * @return properties-of<T>
                     */
                    function p($o) { return []; }

                    /**
                     * @template T of object
                     * @param T $o
                     */
                    function q($o, bool $b) { return $b ? p($o) : null; }
                    ',
                'output' => '<?php
                    /**
                     * @template T of object
                     * @param T $o
                     * @return properties-of<T>
                     */
                    function p($o) { return []; }

                    /**
                     * @template T of object
                     *
                     * @param T $o
                     *
                     * @return null|properties-of<T>
                     */
                    function q($o, bool $b): array|null { return $b ? p($o) : null; }
                    ',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
        ];
    }
}
