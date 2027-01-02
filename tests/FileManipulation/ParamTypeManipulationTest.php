<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

use function dirname;

final class ParamTypeManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'fixMismatchingDocblockParamType70' => [
                'input' => '<?php
                    /**
                     * @param int $s
                     */
                    function foo(string $s): string {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @param string $s
                     */
                    function foo(string $s): string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'dontFixMismatchingDocblockParamTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    /**
                     * @param int $s
                     */
                    function foo(string $s): string {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @param int $s
                     */
                    function foo(string $s): string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('MismatchingDocblockParamType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'fixMismatchingDocblockWithDescriptionParamType70' => [
                'input' => '<?php
                    /**
                     * @param int $s the string
                     */
                    function foo(string $s): string {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @param string $s the string
                     */
                    function foo(string $s): string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'fixListDocblockTypeOfVariadicParam' => [
                'input' => '<?php
                    /**
                     * @param list<string> $s the strings
                     */
                    function foo(string ...$s): string {
                        return implode(",", $s);
                    }',
                'output' => '<?php
                    /**
                     * @param string[] $s the strings
                     *
                     * @psalm-param array<string> $s
                     */
                    function foo(string ...$s): string {
                        return implode(",", $s);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'fixDocblockTypeOfVariadicAndReferenceParams' => [
                'input' => '<?php
                    /**
                     * @param int ...$s the strings:
                     *                  - one
                     *                  - two
                     */
                    function foo(string ...$s): void {}

                    /**
                     * @param int &$s the string
                     */
                    function bar(string &$s): void {}',
                'output' => '<?php
                    /**
                     * @param string ...$s the strings:
                     *                  - one
                     *                  - two
                     */
                    function foo(string ...$s): void {}

                    /**
                     * @param string &$s the string
                     */
                    function bar(string &$s): void {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'fixMismatchingPrefixedDocblockParamType' => [
                'input' => '<?php
                    /**
                     * @param string $s the string
                     * @psalm-param int $s
                     * @psalm-param int $i
                     */
                    function foo(string $s, int $i): void {}

                    /**
                     * @phpstan-param int $s the string
                     */
                    function bar(string $s): void {}',
                'output' => '<?php
                    /**
                     * @param string $s the string
                     *
                     * @psalm-param int $i
                     */
                    function foo(string $s, int $i): void {}

                    /**
                     * @param string $s the string
                     */
                    function bar(string $s): void {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'keepTheDescriptionOfAPrefixedDocblockParam' => [
                'input' => '<?php
                    /**
                     * @param string $s
                     * @psalm-param int $s the string:
                     *
                     *
                     *  first
                     *
                     * second
                     */
                    function foo(string $s): void {}',
                'output' => '<?php
                    /**
                     * @param string $s the string:
                     *
                     *
                     *  first
                     *
                     * second
                     */
                    function foo(string $s): void {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'fixPrefixedListTypeOfVariadicParam' => [
                'input' => '<?php
                    /**
                     * @phpstan-param list<string> $s
                     */
                    function foo(string ...$s): void {}',
                'output' => '<?php
                    /**
                     * @phpstan-param list<string> $s
                     *
                     * @param string[] $s
                     *
                     * @psalm-param array<string> $s
                     */
                    function foo(string ...$s): void {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'fixDocblockTypeOfReferenceParamAfterASpace' => [
                'input' => '<?php
                    /**
                     * @param int & $s the string
                     */
                    function foo(string &$s): void {}',
                'output' => '<?php
                    /**
                     * @param string & $s the string
                     */
                    function foo(string &$s): void {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'fixMismatchingDocblockParamTypeNextToAMalformedOne' => [
                'input' => '<?php
                    /**
                     * @param int> $a
                     * @param int $s
                     */
                    function foo(int $a, string $s): void {}',
                'output' => '<?php
                    /**
                     * @param int> $a
                     * @param string $s
                     */
                    function foo(int $a, string $s): void {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'keepDeclaredFalseWhenFixingMismatchingDocblockParamType82' => [
                'input' => '<?php
                    /**
                     * @param int $a
                     */
                    function foo(false $a): void {}',
                'output' => '<?php
                    /**
                     * @param false $a
                     */
                    function foo(false $a): void {}',
                'php_version' => '8.2',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'fixNamespacedMismatchingDocblockParamsType70' => [
                'input' => '<?php
                    namespace Foo\Bar {
                        class A {
                            /**
                             * @param \B $b
                             * @param \C $c
                             */
                            function foo(B $b, C $c): string {
                                return "hello";
                            }
                        }
                        class B {}
                        class C {}
                    }',
                'output' => '<?php
                    namespace Foo\Bar {
                        class A {
                            /**
                             * @param B $b
                             * @param C $c
                             */
                            function foo(B $b, C $c): string {
                                return "hello";
                            }
                        }
                        class B {}
                        class C {}
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MismatchingDocblockParamType'],
                'safe_types' => true,
            ],
            'noStringParamType' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    (new C)->fooFoo("hello");',
                'output' => '<?php
                    class C {
                        /**
                         * @psalm-param \'hello\' $a
                         */
                        public function fooFoo(string $a): void {}
                    }

                    (new C)->fooFoo("hello");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noNativeParamTypeWhenAParentIsCalledByAVariableName' => [
                'input' => '<?php
                    abstract class Base {}

                    class C extends Base {
                        public function fooFoo($a): void {}
                    }

                    function call(Base $base, string $method): void {
                        $base->$method(1);
                    }

                    (new C)->fooFoo("hello");',
                'output' => '<?php
                    abstract class Base {}

                    class C extends Base {
                        /**
                         * @param string $a
                         *
                         * @psalm-param \'hello\' $a
                         */
                        public function fooFoo($a): void {}
                    }

                    function call(Base $base, string $method): void {
                        $base->$method(1);
                    }

                    (new C)->fooFoo("hello");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'dontAddMissingParamTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    (new C)->fooFoo("hello");',
                'output' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    (new C)->fooFoo("hello");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('MissingParamType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'noParamTypeWhenAMixedArgumentIsPassed' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /** @var mixed */
                    $m = null;

                    (new C)->fooFoo($m);
                    (new C)->fooFoo("hello");',
                'output' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /** @var mixed */
                    $m = null;

                    (new C)->fooFoo($m);
                    (new C)->fooFoo("hello");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'addMissingParamTypeWithTheBoundOfAConditionalParam' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? true : bool)
                     */
                    function pass(array $values): bool {
                        (new C)->fooFoo($values);
                        return $values !== [];
                    }',
                'output' => '<?php
                    class C {
                        /**
                         * @param int[] $a
                         *
                         * @psalm-param list<int> $a
                         */
                        public function fooFoo(array $a): void {}
                    }

                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? true : bool)
                     */
                    function pass(array $values): bool {
                        (new C)->fooFoo($values);
                        return $values !== [];
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'boolParamTypeFromTheBoundOfAConditionalParam80' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /**
                     * @return ($x is false ? true : bool)
                     */
                    function pass(string|false $x): bool {
                        (new C)->fooFoo($x);
                        return $x === false;
                    }',
                'output' => '<?php
                    class C {
                        public function fooFoo(string|bool $a): void {}
                    }

                    /**
                     * @return ($x is false ? true : bool)
                     */
                    function pass(string|false $x): bool {
                        (new C)->fooFoo($x);
                        return $x === false;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addMissingParamTypeWithTheBoundOfTheUnderscorePurity' => [
                'input' => '<?php
                    class C {
                        public function call($a): void {}

                        public function accept($a): void {}
                    }

                    /**
                     * @param Closure[_](): int $f
                     * @param Closure(Closure[_](): int): int $g
                     */
                    function pass(Closure $f, Closure $g): void {
                        (new C)->call($f);
                        (new C)->accept($g);
                    }',
                'output' => '<?php
                    class C {
                        /**
                         * @psalm-param Closure[impure]():int $a
                         */
                        public function call(Closure $a): void {}

                        public function accept($a): void {}
                    }

                    /**
                     * @param Closure[_](): int $f
                     * @param Closure(Closure[_](): int): int $g
                     */
                    function pass(Closure $f, Closure $g): void {
                        (new C)->call($f);
                        (new C)->accept($g);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenAMixedConditionalParamIsPassed' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /**
                     * @return ($x is int ? true : bool)
                     */
                    function pass(mixed $x): bool {
                        (new C)->fooFoo($x);
                        return is_int($x);
                    }',
                'output' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /**
                     * @return ($x is int ? true : bool)
                     */
                    function pass(mixed $x): bool {
                        (new C)->fooFoo($x);
                        return is_int($x);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenAMixedArgumentIsPassedBetweenOthers' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /** @var mixed */
                    $m = null;

                    (new C)->fooFoo("hello");
                    (new C)->fooFoo($m);
                    (new C)->fooFoo(5);',
                'output' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /** @var mixed */
                    $m = null;

                    (new C)->fooFoo("hello");
                    (new C)->fooFoo($m);
                    (new C)->fooFoo(5);',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noParamTypeWhenAFirstClassCallableIsCreated' => [
                'input' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            self::bar("hello");
                            array_map($this->foo(...), [1]);
                            array_map(self::bar(...), [1]);
                        }

                        private function foo($a): void {}

                        private static function bar($a): void {}
                    }',
                'output' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            self::bar("hello");
                            array_map($this->foo(...), [1]);
                            array_map(self::bar(...), [1]);
                        }

                        private function foo($a): void {}

                        private static function bar($a): void {}
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenACallableOfADocumentedStaticMethodIsCreated' => [
                'input' => '<?php
                    /** @method static void foo($a) */
                    final class C {
                        public static function foo($a): void {}
                    }

                    C::foo("hello");
                    array_map(C::foo(...), [1]);',
                'output' => '<?php
                    /** @method static void foo($a) */
                    final class C {
                        public static function foo($a): void {}
                    }

                    C::foo("hello");
                    array_map(C::foo(...), [1]);',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenACallableOfAParentMethodIsCreated' => [
                'input' => '<?php
                    class A {
                        protected function foo($a): void {}
                    }

                    final class B extends A {
                        public function test(): void {
                            $this->foo("hello");
                            array_map(parent::foo(...), [1]);
                        }
                    }',
                'output' => '<?php
                    class A {
                        protected function foo($a): void {}
                    }

                    final class B extends A {
                        public function test(): void {
                            $this->foo("hello");
                            array_map(parent::foo(...), [1]);
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenAPartialApplicationIsCreated' => [
                'input' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            self::bar("hello");
                            array_map($this->foo(?), [1]);
                            array_map(self::bar(?), [1]);
                        }

                        private function foo($a): void {}

                        private static function bar($a): void {}
                    }',
                'output' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            self::bar("hello");
                            array_map($this->foo(?), [1]);
                            array_map(self::bar(?), [1]);
                        }

                        private function foo($a): void {}

                        private static function bar($a): void {}
                    }',
                'php_version' => '8.6',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenACallableArrayIsPassed' => [
                'input' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            self::bar("hello");
                            call_user_func([$this, "foo"], 1);
                            call_user_func([self::class, "bar"], 1);
                        }

                        private function foo($a): void {}

                        private static function bar($a): void {}
                    }',
                'output' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            self::bar("hello");
                            call_user_func([$this, "foo"], 1);
                            call_user_func([self::class, "bar"], 1);
                        }

                        private function foo($a): void {}

                        private static function bar($a): void {}
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenACallableArrayIsPassedToANullableCallable' => [
                'input' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            self::bar("hello");
                            array_filter([1], [$this, "foo"]);
                            array_filter([1], [self::class, "bar"]);
                        }

                        private function foo($a): void {}

                        private static function bar($a): void {}
                    }',
                'output' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            self::bar("hello");
                            array_filter([1], [$this, "foo"]);
                            array_filter([1], [self::class, "bar"]);
                        }

                        private function foo($a): void {}

                        private static function bar($a): void {}
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenACallableArrayIsAssigned' => [
                'input' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            $callback = [$this, "foo"];
                            $callback(1);
                        }

                        private function foo($a): void {}
                    }',
                'output' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            $callback = [$this, "foo"];
                            $callback(1);
                        }

                        private function foo($a): void {}
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenACallableStringIsPassed' => [
                'input' => '<?php
                    final class C {
                        public static function foo($a): void {}
                    }

                    C::foo("hello");
                    call_user_func("C::foo", 1);',
                'output' => '<?php
                    final class C {
                        public static function foo($a): void {}
                    }

                    C::foo("hello");
                    call_user_func("C::foo", 1);',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeWhenACallableStringIsConcatenated' => [
                'input' => '<?php
                    class C {
                        public static function test(): void {
                            self::foo("hello");
                            call_user_func(static::class . "::foo", 1);
                        }

                        public static function foo($a): void {}
                    }',
                'output' => '<?php
                    class C {
                        public static function test(): void {
                            self::foo("hello");
                            call_user_func(static::class . "::foo", 1);
                        }

                        public static function foo($a): void {}
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeWhenAValueIsPipedToTheMethod' => [
                'input' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            1 |> $this->foo(...);
                        }

                        private function foo($a): void {}
                    }',
                'output' => '<?php
                    final class C {
                        public function test(): void {
                            $this->foo("hello");
                            1 |> $this->foo(...);
                        }

                        /**
                         * @psalm-param \'hello\'|1 $a
                         */
                        private function foo(string|int $a): void {}
                    }',
                'php_version' => '8.5',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noStringParamTypeWithVariableCall' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /** @var mixed */
                    $c = null;
                    $c->fooFoo("hello");

                    (new C)->fooFoo("hello");',
                'output' => '<?php
                    class C {
                        /**
                         * @param string $a
                         *
                         * @psalm-param \'hello\' $a
                         */
                        public function fooFoo($a): void {}
                    }

                    /** @var mixed */
                    $c = null;
                    $c->fooFoo("hello");

                    (new C)->fooFoo("hello");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noStringParamTypeWithDocblockCall' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    /**
                     * @param string $a
                     */
                    function callsWithString($a): void {
                        (new C)->fooFoo($a);
                    }',
                'output' => '<?php
                    class C {
                        /**
                         * @param string $a
                         */
                        public function fooFoo($a): void {}
                    }

                    /**
                     * @param string $a
                     */
                    function callsWithString($a): void {
                        (new C)->fooFoo($a);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noStringParamTypeWithDocblockAndDescriptionCall' => [
                'input' => '<?php
                    class C {
                        /**
                         * @param $ab the string you pass in
                         */
                        public function fooFoo($ab): void {}
                    }

                    /**
                     * @param string $ab
                     */
                    function callsWithString($ab): void {
                        (new C)->fooFoo($ab);
                    }',
                'output' => '<?php
                    class C {
                        /**
                         * @param string $ab the string you pass in
                         */
                        public function fooFoo($ab): void {}
                    }

                    /**
                     * @param string $ab
                     */
                    function callsWithString($ab): void {
                        (new C)->fooFoo($ab);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noStringParamType56' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    (new C)->fooFoo("hello");',
                'output' => '<?php
                    class C {
                        /**
                         * @param string $a
                         *
                         * @psalm-param \'hello\' $a
                         */
                        public function fooFoo($a): void {}
                    }

                    (new C)->fooFoo("hello");',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noBoolParamTypeWithDefault' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a = true): void {}
                    }

                    (new C)->fooFoo(false);',
                'output' => '<?php
                    class C {
                        public function fooFoo(bool $a = true): void {}
                    }

                    (new C)->fooFoo(false);',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'nullOrTrueParamTypeWithDefault82' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a = null): void {}
                    }

                    (new C)->fooFoo(true);',
                'output' => '<?php
                    class C {
                        public function fooFoo(bool|null $a = null): void {}
                    }

                    (new C)->fooFoo(true);',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'boolParamTypeWithFalseDefault82' => [
                'input' => '<?php
                    final class Config {
                        public function get(string $key, $default = false): mixed {
                            return $default;
                        }
                    }

                    (new Config())->get("a", false);',
                'output' => '<?php
                    final class Config {
                        public function get(string $key, bool $default = false): mixed {
                            return $default;
                        }
                    }

                    (new Config())->get("a", false);',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'boolParamTypeWhenOnlyTrueOrOnlyFalseIsPassed81' => [
                'input' => '<?php
                    final class C {
                        public function foo($a): void {}
                        public function bar($b): void {}
                    }

                    (new C)->foo(true);
                    (new C)->bar(false);',
                'output' => '<?php
                    final class C {
                        public function foo(bool $a): void {}
                        public function bar(bool $b): void {}
                    }

                    (new C)->foo(true);
                    (new C)->bar(false);',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'boolParamTypeInAUnionWhenFalseIsPassed80' => [
                'input' => '<?php
                    final class C {
                        public function foo($a): void {}
                    }

                    (new C)->foo("a");
                    (new C)->foo(false);',
                'output' => '<?php
                    final class C {
                        /**
                         * @psalm-param \'a\'|bool $a
                         */
                        public function foo(string|bool $a): void {}
                    }

                    (new C)->foo("a");
                    (new C)->foo(false);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noScalarParamTypeWhenStringIntFloatAndFalseArePassed80' => [
                'input' => '<?php
                    final class C {
                        public function foo($a): void {}
                    }

                    function pass(string|int|float|false $x): void {
                        (new C)->foo($x);
                    }',
                'output' => '<?php
                    final class C {
                        public function foo(float|int|string|bool $a): void {}
                    }

                    function pass(string|int|float|false $x): void {
                        (new C)->foo($x);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'boolDocblockParamTypeWhenFalseIsPassed56' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    (new C)->fooFoo(false);',
                'output' => '<?php
                    class C {
                        /**
                         * @param bool $a
                         */
                        public function fooFoo($a): void {}
                    }

                    (new C)->fooFoo(false);',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'nullOrObjectParamTypeWithDefault80' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a = null): void {}
                    }

                    function bar(object $o): void {
                        (new C)->fooFoo($o);
                    }',
                'output' => '<?php
                    class C {
                        public function fooFoo(object|null $a = null): void {}
                    }

                    function bar(object $o): void {
                        (new C)->fooFoo($o);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'objectParamTypeWhenAnObjectShapeAndAClassArePassed80' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    (new C)->fooFoo(new stdClass());
                    (new C)->fooFoo((object) ["a" => 1]);',
                'output' => '<?php
                    class C {
                        /**
                         * @param object|stdClass $a
                         *
                         * @psalm-param object{a:1}&stdClass|stdClass $a
                         */
                        public function fooFoo(object $a): void {}
                    }

                    (new C)->fooFoo(new stdClass());
                    (new C)->fooFoo((object) ["a" => 1]);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addOnlyTheDocblockOfAMissingClassPassed80' => [
                'input' => '<?php
                    final class Form
                    {
                        public function setValue($value): void
                        {
                        }
                    }

                    (new Form())->setValue(new Missing());',
                'output' => '<?php
                    final class Form
                    {
                        /**
                         * @param Missing $value
                         */
                        public function setValue($value): void
                        {
                        }
                    }

                    (new Form())->setValue(new Missing());',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addOnlyTheDocblockOfADocblockWordPassed80' => [
                'input' => '<?php
                    final class Pager
                    {
                        /** @var Missing */
                        private $size = 10;

                        /** @var Return */
                        private $mode = "a";

                        public function run(): int
                        {
                            return $this->page($this->size) + $this->mode($this->mode);
                        }

                        private function page($number): int
                        {
                            return (int) $number;
                        }

                        private function mode($mode): int
                        {
                            return strlen((string) $mode);
                        }
                    }',
                'output' => '<?php
                    final class Pager
                    {
                        /** @var Missing */
                        private $size = 10;

                        /** @var Return */
                        private $mode = "a";

                        public function run(): int
                        {
                            return $this->page($this->size) + $this->mode($this->mode);
                        }

                        /**
                         * @param Missing $number
                         */
                        private function page($number): int
                        {
                            return (int) $number;
                        }

                        /**
                         * @param Return $mode
                         */
                        private function mode($mode): int
                        {
                            return strlen((string) $mode);
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noStringParamTypeParent' => [
                'input' => '<?php
                    class C {
                        public function fooFoo($a): void {}
                    }

                    class D extends C {}

                    (new D)->fooFoo("hello");',
                'output' => '<?php
                    class C {
                        /**
                         * @psalm-param \'hello\' $a
                         */
                        public function fooFoo(string $a): void {}
                    }

                    class D extends C {}

                    (new D)->fooFoo("hello");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'dontAddAParamTypeTheParentDoesNotAllow' => [
                'input' => '<?php
                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        public function foo($a): void {}
                    }

                    class Z extends A {
                        public function foo($z): void {}
                    }

                    (new A)->foo(1);
                    (new P)->foo("a");',
                'output' => '<?php
                    class P {
                        /**
                         * @psalm-param \'a\' $p
                         */
                        public function foo(string $p): void {}
                    }

                    class A extends P {
                        public function foo($a): void {}
                    }

                    class Z extends A {
                        public function foo($z): void {}
                    }

                    (new A)->foo(1);
                    (new P)->foo("a");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeTheInterfaceDoesNotAllow' => [
                'input' => '<?php
                    interface I {
                        public function foo($a): void;
                    }

                    final class A implements I {
                        public function foo($a): void {}
                    }

                    (new A)->foo(1);',
                'output' => '<?php
                    interface I {
                        public function foo($a): void;
                    }

                    final class A implements I {
                        public function foo($a): void {}
                    }

                    (new A)->foo(1);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeTheInterfaceOfAChildDoesNotAllow' => [
                'input' => '<?php
                    interface I {
                        public function foo($a): void;
                    }

                    class P {
                        public function foo($a): void {}
                    }

                    class A extends P implements I {}

                    (new P)->foo(1);',
                'output' => '<?php
                    interface I {
                        public function foo($a): void;
                    }

                    class P {
                        public function foo($a): void {}
                    }

                    class A extends P implements I {}

                    (new P)->foo(1);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeTheAbstractMethodOfATraitDoesNotAllow' => [
                'input' => '<?php
                    trait T {
                        abstract public function foo($a): void;
                    }

                    final class A {
                        use T;

                        public function foo($a): void {}
                    }

                    (new A)->foo(1);',
                'output' => '<?php
                    trait T {
                        abstract public function foo($a): void;
                    }

                    final class A {
                        use T;

                        public function foo($a): void {}
                    }

                    (new A)->foo(1);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeNarrowerThanTheSelfOfTheInterface' => [
                'input' => '<?php
                    interface I {
                        public function foo(self $i): void;
                    }

                    final class A implements I {
                        public function foo($a): void {}
                    }

                    (new A)->foo(new A);',
                'output' => '<?php
                    interface I {
                        public function foo(self $i): void;
                    }

                    final class A implements I {
                        public function foo($a): void {}
                    }

                    (new A)->foo(new A);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addAParamTypeWiderThanTheOneOfTheInterface' => [
                'input' => '<?php
                    interface I {
                        public function foo(int $i): void;
                    }

                    final class A implements I {
                        public function foo($a, $b = true): void {}
                    }

                    (new A)->foo(1, false);
                    (new A)->foo("a");',
                'output' => '<?php
                    interface I {
                        public function foo(int $i): void;
                    }

                    final class A implements I {
                        /**
                         * @psalm-param \'a\'|1 $a
                         */
                        public function foo(string|int $a, bool $b = true): void {}
                    }

                    (new A)->foo(1, false);
                    (new A)->foo("a");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeWiderThanTheOneOfTheInterface73' => [
                'input' => '<?php
                    interface I {
                        public function foo(ArrayIterator $i): void;
                    }

                    final class A implements I {
                        public function foo($a): void {}
                    }

                    function f(Iterator $i): void {
                        (new A)->foo($i);
                    }',
                'output' => '<?php
                    interface I {
                        public function foo(ArrayIterator $i): void;
                    }

                    final class A implements I {
                        public function foo($a): void {}
                    }

                    function f(Iterator $i): void {
                        (new A)->foo($i);
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeAnOverrideDoesNotAllow' => [
                'input' => '<?php
                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        public function foo(int $a): void {}
                    }

                    (new P)->foo("a");',
                'output' => '<?php
                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        public function foo(int $a): void {}
                    }

                    (new P)->foo("a");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeAnOverrideFromATraitDoesNotAllow' => [
                'input' => '<?php
                    trait T {
                        public function foo(int $a): void {}
                    }

                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        use T;
                    }

                    (new P)->foo("a");',
                'output' => '<?php
                    trait T {
                        public function foo(int $a): void {}
                    }

                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        use T;
                    }

                    (new P)->foo("a");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addAParamTypeAnOverrideAllows' => [
                'input' => '<?php
                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        public function foo(int|string $a): void {}
                    }

                    (new P)->foo("a");',
                'output' => '<?php
                    class P {
                        /**
                         * @psalm-param \'a\' $p
                         */
                        public function foo(string $p): void {}
                    }

                    class A extends P {
                        public function foo(int|string $a): void {}
                    }

                    (new P)->foo("a");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeAnOverrideLeavesOut71' => [
                'input' => '<?php
                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        public function foo($a): void {}
                    }

                    (new P)->foo("a");',
                'output' => '<?php
                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        public function foo($a): void {}
                    }

                    (new P)->foo("a");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addAParamTypeAnOverrideLeavesOut72' => [
                'input' => '<?php
                    class P {
                        public function foo($p): void {}
                    }

                    class A extends P {
                        public function foo($a): void {}
                    }

                    (new P)->foo("a");',
                'output' => '<?php
                    class P {
                        /**
                         * @psalm-param \'a\' $p
                         */
                        public function foo(string $p): void {}
                    }

                    class A extends P {
                        public function foo($a): void {}
                    }

                    (new P)->foo("a");',
                'php_version' => '7.2',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeANativeParentDoesNotAllow' => [
                'input' => '<?php
                    final class Date extends DateTime {
                        public function format($f): string {
                            return "";
                        }
                    }

                    (new Date)->format(1);',
                'output' => '<?php
                    final class Date extends DateTime {
                        public function format($f): string {
                            return "";
                        }
                    }

                    (new Date)->format(1);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeANativeParentDoesNotDeclare74' => [
                'input' => '<?php
                    final class Date extends DateTime {
                        public function format($f): string {
                            return "";
                        }
                    }

                    (new Date)->format("a");',
                'output' => '<?php
                    final class Date extends DateTime {
                        public function format($f): string {
                            return "";
                        }
                    }

                    (new Date)->format("a");',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addAParamTypeANativeParentAllows' => [
                'input' => '<?php
                    final class Date extends DateTime {
                        public function format($f): string {
                            return "";
                        }
                    }

                    (new Date)->format("a");',
                'output' => '<?php
                    final class Date extends DateTime {
                        /**
                         * @psalm-param \'a\' $f
                         */
                        public function format(string $f): string {
                            return "";
                        }
                    }

                    (new Date)->format("a");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addOnlyTheParamTypeAStubbedInterfaceAllows' => [
                'input' => '<?php
                    final class A implements StubRunner {
                        public function run($a): void {}
                    }

                    final class B implements StubRunner {
                        public function run($b): void {}
                    }

                    (new A)->run("a");
                    (new B)->run(1);',
                'output' => '<?php
                    final class A implements StubRunner {
                        /**
                         * @psalm-param \'a\' $a
                         */
                        public function run(string $a): void {}
                    }

                    final class B implements StubRunner {
                        public function run($b): void {}
                    }

                    (new A)->run("a");
                    (new B)->run(1);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->addStubFile(dirname(__DIR__) . '/fixtures/stubs/interface_and_trait_with_sinks.phpstub');
                },
            ],
            'dontAddAVariadicParamTypeAllTheParentParamsDoNotAllow' => [
                'input' => '<?php
                    class P {
                        public function foo(string $a, int $b): void {}
                    }

                    class A extends P {
                        public function foo(...$a): void {}
                    }

                    (new A)->foo("a");',
                'output' => '<?php
                    class P {
                        public function foo(string $a, int $b): void {}
                    }

                    class A extends P {
                        public function foo(...$a): void {}
                    }

                    (new A)->foo("a");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAParamTypeTheVariadicParamOfTheParentDoesNotAllow' => [
                'input' => '<?php
                    class P {
                        public function foo(string ...$p): void {}
                    }

                    class A extends P {
                        public function foo(string $a = "", $b = 1, string ...$c): void {}
                    }

                    (new A)->foo("a", 1);',
                'output' => '<?php
                    class P {
                        public function foo(string ...$p): void {}
                    }

                    class A extends P {
                        public function foo(string $a = "", $b = 1, string ...$c): void {}
                    }

                    (new A)->foo("a", 1);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontAddAVariadicParamTypeTheParamsOfAnOverrideDoNotAllow' => [
                'input' => '<?php
                    class P {
                        public function foo(...$p): void {}
                    }

                    class A extends P {
                        public function foo(string $a = "", int $b = 1, string ...$c): void {}
                    }

                    (new P)->foo("a");',
                'output' => '<?php
                    class P {
                        public function foo(...$p): void {}
                    }

                    class A extends P {
                        public function foo(string $a = "", int $b = 1, string ...$c): void {}
                    }

                    (new P)->foo("a");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addParamTypesToPrivateMethodsOfTheSameName' => [
                'input' => '<?php
                    class P {
                        private function foo($p): void {}

                        public function callP(): void {
                            $this->foo("a");
                        }
                    }

                    class A extends P {
                        private function foo($a): void {}

                        public function callA(): void {
                            $this->foo(1);
                        }
                    }',
                'output' => '<?php
                    class P {
                        /**
                         * @psalm-param \'a\' $p
                         */
                        private function foo(string $p): void {}

                        public function callP(): void {
                            $this->foo("a");
                        }
                    }

                    class A extends P {
                        /**
                         * @psalm-param 1 $a
                         */
                        private function foo(int $a): void {}

                        public function callA(): void {
                            $this->foo(1);
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addAParamTypeToAMethodTheInterfaceOnlyDocuments' => [
                'input' => '<?php
                    /** @method void foo($a) */
                    interface I {}

                    final class A implements I {
                        public function foo($a): void {}
                    }

                    (new A)->foo(1);',
                'output' => '<?php
                    /** @method void foo($a) */
                    interface I {}

                    final class A implements I {
                        /**
                         * @psalm-param 1 $a
                         */
                        public function foo(int $a): void {}
                    }

                    (new A)->foo(1);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'addADocblockStaticParamTypeToAnOverridingMethod' => [
                'input' => '<?php
                    interface I {
                        public function foo($a): void;
                    }

                    class A implements I {
                        public function foo($a): void {}

                        public function bar(): static {
                            return $this;
                        }

                        public function baz(): void {
                            $this->foo($this->bar());
                        }
                    }',
                'output' => '<?php
                    interface I {
                        public function foo($a): void;
                    }

                    class A implements I {
                        /**
                         * @param static $a
                         */
                        public function foo($a): void {}

                        public function bar(): static {
                            return $this;
                        }

                        public function baz(): void {
                            $this->foo($this->bar());
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'stringParamTypeNoOp' => [
                'input' => '<?php
                    class C {
                        public function fooFoo(string $a): void {}
                    }

                    (new C)->fooFoo("hello");',
                'output' => '<?php
                    class C {
                        public function fooFoo(string $a): void {}
                    }

                    (new C)->fooFoo("hello");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'addMissingByRefParamType' => [
                'input' => '<?php
                    class C {
                        public function foo(&$bar) : void {
                            $bar .= " me";
                        }
                    }

                    $a = "hello";
                    (new C)->foo($a);',
                'output' => '<?php
                    class C {
                        /**
                         * @psalm-param \'hello\' $bar
                         */
                        public function foo(string &$bar) : void {
                            $bar .= " me";
                        }
                    }

                    $a = "hello";
                    (new C)->foo($a);',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'boolTypeOfVariadicAndByRefParamsPassedFalse82' => [
                'input' => '<?php
                    final class C {
                        public function foo(&$a): void {}
                        public function bar(...$a): void {}
                    }

                    $b = false;
                    (new C)->foo($b);
                    (new C)->bar(false);',
                'output' => '<?php
                    final class C {
                        public function foo(bool &$a): void {}
                        public function bar(bool ...$a): void {}
                    }

                    $b = false;
                    (new C)->foo($b);
                    (new C)->bar(false);',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'variadicParamTypeFromAllArguments' => [
                'input' => '<?php
                    final class Logger
                    {
                        public function log(...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    echo (new Logger())->log([\'total\'], \'a\');',
                'output' => '<?php
                    final class Logger
                    {
                        /**
                         * @param string|string[] ...$parts
                         *
                         * @psalm-param \'a\'|list{\'total\'} ...$parts
                         */
                        public function log(array|string ...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    echo (new Logger())->log([\'total\'], \'a\');',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'variadicParamTypeFromLiteralArguments' => [
                'input' => '<?php
                    final class Logger
                    {
                        public function log(...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    echo (new Logger())->log(\'a\', \'b\');',
                'output' => '<?php
                    final class Logger
                    {
                        /**
                         * @psalm-param \'a\'|\'b\' ...$parts
                         */
                        public function log(string ...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    echo (new Logger())->log(\'a\', \'b\');',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'variadicParamTypeFromNamedArgumentAfterAPositionalOne' => [
                'input' => '<?php
                    final class Logger
                    {
                        public function log(...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    echo (new Logger())->log(\'a\', parts: 5);',
                'output' => '<?php
                    final class Logger
                    {
                        /**
                         * @psalm-param \'a\'|5 ...$parts
                         */
                        public function log(string|int ...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    echo (new Logger())->log(\'a\', parts: 5);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'variadicParamTypeFromUnpackedArgumentAfterAPositionalOne' => [
                'input' => '<?php
                    final class Logger
                    {
                        public function log(...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    echo (new Logger())->log(\'a\', ...[5, \'b\']);',
                'output' => '<?php
                    final class Logger
                    {
                        /**
                         * @psalm-param \'a\'|\'b\'|5 ...$parts
                         */
                        public function log(string|int ...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    echo (new Logger())->log(\'a\', ...[5, \'b\']);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'variadicParamTypeFromArgumentsOfSeveralCalls' => [
                'input' => '<?php
                    final class Logger
                    {
                        public function log(...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    $l = new Logger();
                    echo $l->log(\'a\');
                    echo $l->log(5, 6.5);',
                'output' => '<?php
                    final class Logger
                    {
                        /**
                         * @psalm-param \'a\'|5|float ...$parts
                         */
                        public function log(string|int|float ...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    $l = new Logger();
                    echo $l->log(\'a\');
                    echo $l->log(5, 6.5);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noVariadicParamTypeWhenALaterArgumentIsMixed' => [
                'input' => '<?php
                    final class Logger
                    {
                        public function log(...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    function f(mixed $m): void { (new Logger())->log(\'a\', $m); }',
                'output' => '<?php
                    final class Logger
                    {
                        public function log(...$parts): string
                        {
                            return json_encode($parts);
                        }
                    }

                    function f(mixed $m): void { (new Logger())->log(\'a\', $m); }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'variadicParamTypeAfterATypedParam' => [
                'input' => '<?php
                    final class Logger
                    {
                        public function log(string $level, ...$parts): string
                        {
                            return $level . json_encode($parts);
                        }
                    }

                    echo (new Logger())->log(\'info\', \'a\', 5);',
                'output' => '<?php
                    final class Logger
                    {
                        /**
                         * @psalm-param \'a\'|5 ...$parts
                         */
                        public function log(string $level, string|int ...$parts): string
                        {
                            return $level . json_encode($parts);
                        }
                    }

                    echo (new Logger())->log(\'info\', \'a\', 5);',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'addMissingParamTypeAfterTheAttributes' => [
                'input' => '<?php
                    class C {
                        public function foo(#[SensitiveParameter] $bar, #[SensitiveParameter] &$baz) : void {
                            echo $bar;
                            $baz .= " me";
                        }
                    }

                    $a = "hello";
                    (new C)->foo("hi", $a);',
                'output' => '<?php
                    class C {
                        /**
                         * @psalm-param \'hi\' $bar
                         * @psalm-param \'hello\' $baz
                         */
                        public function foo(#[SensitiveParameter] string $bar, #[SensitiveParameter] string &$baz) : void {
                            echo $bar;
                            $baz .= " me";
                        }
                    }

                    $a = "hello";
                    (new C)->foo("hi", $a);',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'addMissingParamTypeNextToACommentWithAnAmpersandOrAnEllipsis' => [
                'input' => '<?php
                    class C {
                        public function foo(/* read & write */ &$bar) : void {
                            $bar .= " me";
                        }

                        public function baz(/* a & b */ ... /* the ... rest */ $rest) : void {
                        }
                    }

                    $a = "hello";
                    (new C)->foo($a);
                    (new C)->baz("hi");',
                'output' => '<?php
                    class C {
                        /**
                         * @psalm-param \'hello\' $bar
                         */
                        public function foo(/* read & write */ string &$bar) : void {
                            $bar .= " me";
                        }

                        /**
                         * @psalm-param \'hi\' ...$rest
                         */
                        public function baz(/* a & b */ string ... /* the ... rest */ $rest) : void {
                        }
                    }

                    $a = "hello";
                    (new C)->foo($a);
                    (new C)->baz("hi");',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'addMissingArrayTypeOfVariadicParam' => [
                'input' => '<?php
                    class C {
                        public function foo(...$bar) : void {}
                    }

                    (new C)->foo(["hello"]);',
                'output' => '<?php
                    class C {
                        /**
                         * @param string[] ...$bar
                         *
                         * @psalm-param list{\'hello\'} ...$bar
                         */
                        public function foo(array ...$bar) : void {}
                    }

                    (new C)->foo(["hello"]);',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'keepFalseNestedInAListParamType82' => [
                'input' => '<?php
                    final class C {
                        public function foo($a): void {}
                    }

                    (new C)->foo([false]);',
                'output' => '<?php
                    final class C {
                        /**
                         * @param false[] $a
                         *
                         * @psalm-param list{false} $a
                         */
                        public function foo(array $a): void {}
                    }

                    (new C)->foo([false]);',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'addMissingArrayTypeOfDescribedVariadicParam' => [
                'input' => '<?php
                    class C {
                        /**
                         * @param $bar the bars
                         */
                        public function foo(...$bar) {}
                    }

                    (new C)->foo(["hello"]);',
                'output' => '<?php
                    class C {
                        /**
                         * @param string[] ...$bar the bars
                         *
                         * @psalm-param list{\'hello\'} ...$bar
                         */
                        public function foo(...$bar) {}
                    }

                    (new C)->foo(["hello"]);',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'addMissingParamAndReturnTypesWithTheDocblockOfTheParam' => [
                'input' => '<?php
                    final class C {
                        public function foo($bar) {
                            return 5;
                        }
                    }

                    (new C)->foo("hello");',
                'output' => '<?php
                    final class C {
                        /**
                         * @psalm-param \'hello\' $bar
                         *
                         * @psalm-return 5
                         */
                        public function foo(string $bar): int {
                            return 5;
                        }
                    }

                    (new C)->foo("hello");',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType', 'MissingReturnType'],
                'safe_types' => true,
            ],
            'NamespacedParamNeeded' => [
                'input' => '<?php
                    class C {
                        public function foo($bar) : void {
                            echo $bar;
                        }
                    }

                    $a = stdClass::class;
                    (new C)->foo($a);',
                'output' => '<?php
                    class C {
                        /**
                         * @psalm-param stdClass::class $bar
                         */
                        public function foo(string $bar) : void {
                            echo $bar;
                        }
                    }

                    $a = stdClass::class;
                    (new C)->foo($a);',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'paramTypeOfAGenericCallableInAClassOfATemplateOfTheSameName' => [
                'input' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function id(mixed $x): mixed {
                        return $x;
                    }

                    /**
                     * @template T
                     */
                    final class Box {
                        public function run(): void {
                            $this->m(id(...));
                        }

                        private function m($g): void {}
                    }

                    (new Box())->run();',
                'output' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function id(mixed $x): mixed {
                        return $x;
                    }

                    /**
                     * @template T
                     */
                    final class Box {
                        public function run(): void {
                            $this->m(id(...));
                        }

                        /**
                         * @psalm-param Closure[impure]<T>(T):T $g
                         */
                        private function m(Closure $g): void {}
                    }

                    (new Box())->run();',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromATemplateOfTheCallingFunctionIsItsBound' => [
                'input' => '<?php
                    final class Logger {
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T of string|int
                     * @param T $value
                     * @return T
                     */
                    function tap(string|int $value): string|int {
                        (new Logger())->log($value);

                        return $value;
                    }',
                'output' => '<?php
                    final class Logger {
                        public function log(string|int $value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T of string|int
                     * @param T $value
                     * @return T
                     */
                    function tap(string|int $value): string|int {
                        (new Logger())->log($value);

                        return $value;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromATemplateOfTheCallingFunctionIsItsBoundWithSafeTypes' => [
                'input' => '<?php
                    final class Logger {
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T of string|int
                     * @param T $value
                     * @return T
                     */
                    function tap(string|int $value): string|int {
                        (new Logger())->log($value);

                        return $value;
                    }',
                'output' => '<?php
                    final class Logger {
                        /**
                         * @param int|string $value
                         */
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T of string|int
                     * @param T $value
                     * @return T
                     */
                    function tap(string|int $value): string|int {
                        (new Logger())->log($value);

                        return $value;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'paramTypeFromATemplateOfASubclassIsItsBound' => [
                'input' => '<?php
                    class Base {
                        public function keep($v): void {}

                        public function keepList($l): void {}
                    }

                    /**
                     * @template T of int
                     */
                    final class Child extends Base {
                        /** @param T $t */
                        public function put(int $t): void {
                            $this->keep($t);
                            $this->keepList([$t]);
                        }
                    }',
                'output' => '<?php
                    class Base {
                        public function keep(int $v): void {}

                        /**
                         * @param int[] $l
                         *
                         * @psalm-param list{int} $l
                         */
                        public function keepList(array $l): void {}
                    }

                    /**
                     * @template T of int
                     */
                    final class Child extends Base {
                        /** @param T $t */
                        public function put(int $t): void {
                            $this->keep($t);
                            $this->keepList([$t]);
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromATemplateOfTheClassOfTheMethodStaysTheTemplate' => [
                'input' => '<?php
                    /**
                     * @template T of object
                     */
                    final class Box {
                        /** @param T $t */
                        public function put(object $t): void {
                            $this->set($t);
                        }

                        private function set($v): void {}
                    }',
                'output' => '<?php
                    /**
                     * @template T of object
                     */
                    final class Box {
                        /** @param T $t */
                        public function put(object $t): void {
                            $this->set($t);
                        }

                        /**
                         * @param object $v
                         *
                         * @psalm-param T $v
                         */
                        private function set($v): void {}
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromAClassStringOfATemplateOfTheCallingFunctionIsTheClassStringOfItsBound' => [
                'input' => '<?php
                    final class Logger {
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T of object
                     * @param class-string<T> $class
                     */
                    function f(string $class): void {
                        (new Logger())->log($class);
                    }',
                'output' => '<?php
                    final class Logger {
                        /**
                         * @param class-string $value
                         */
                        public function log(string $value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T of object
                     * @param class-string<T> $class
                     */
                    function f(string $class): void {
                        (new Logger())->log($class);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromAKeyOfATemplateOfTheCallingFunctionIsTheKeyOfItsBound' => [
                'input' => '<?php
                    final class Logger {
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T of array<string, int>
                     * @param key-of<T> $key
                     */
                    function f(string $key): void {
                        (new Logger())->log($key);
                    }',
                'output' => '<?php
                    final class Logger {
                        public function log(string $value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T of array<string, int>
                     * @param key-of<T> $key
                     */
                    function f(string $key): void {
                        (new Logger())->log($key);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromAnUnboundedTemplateOfTheCallingFunctionIsNotWritten' => [
                'input' => '<?php
                    final class Logger {
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T
                     * @param T $value
                     */
                    function f($value): void {
                        (new Logger())->log($value);
                    }',
                'output' => '<?php
                    final class Logger {
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T
                     * @param T $value
                     */
                    function f($value): void {
                        (new Logger())->log($value);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromAnInvariantTypeOfATemplateOfTheCallingFunctionIsNotWritten' => [
                'input' => '<?php
                    final class Logger {
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T
                     */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T of string
                     * @param Box<T> $box
                     */
                    function f(Box $box): void {
                        (new Logger())->log($box);
                    }',
                'output' => '<?php
                    final class Logger {
                        public function log($value): void {
                            echo json_encode($value);
                        }
                    }

                    /**
                     * @template T
                     */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T of string
                     * @param Box<T> $box
                     */
                    function f(Box $box): void {
                        (new Logger())->log($box);
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromATemplateOfTheCallingMethodNextToOneOfTheClassOfTheMethodKeepsTheTemplateOfTheClass' => [
                'input' => '<?php
                    /**
                     * @template T of string
                     */
                    final class Pair {
                        /** @param T $first */
                        public function __construct(private string $first) {}

                        /**
                         * @template U of int
                         * @param U $second
                         */
                        public function with(int $second): void {
                            $this->take([$this->first, $second]);
                        }

                        private function take($pair): void {}
                    }',
                'output' => '<?php
                    /**
                     * @template T of string
                     */
                    final class Pair {
                        /** @param T $first */
                        public function __construct(private string $first) {}

                        /**
                         * @template U of int
                         * @param U $second
                         */
                        public function with(int $second): void {
                            $this->take([$this->first, $second]);
                        }

                        /**
                         * @param (int|string)[] $pair
                         *
                         * @psalm-param list{T, int} $pair
                         */
                        private function take(array $pair): void {}
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'paramTypeFromATemplateOfTheMethodInARecursiveCallStaysTheTemplate' => [
                'input' => '<?php
                    final class Counter {
                        /**
                         * @template U of int
                         * @param U $count
                         */
                        public function add(int $count, $previous = null): void {
                            if ($previous === null) {
                                $this->add($count, $count);
                            }
                        }
                    }',
                'output' => '<?php
                    final class Counter {
                        /**
                         * @template U of int
                         *
                         * @param U $count
                         * @param int|null $previous
                         *
                         * @psalm-param U|null $previous
                         */
                        public function add(int $count, $previous = null): void {
                            if ($previous === null) {
                                $this->add($count, $count);
                            }
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'StaticParamForbidden' => [
                'input' => '<?php
                    class A {
                        private function foo($bar) : void {
                        }
                        public function test(): void {
                            $this->foo($this->ret());
                        }
                        public function ret(): static {
                            return $this;
                        }
                    }
                    class B extends A {
                    }

                    (new A)->test();
                    (new A)->test();
                ',
                'output' => '<?php
                    class A {
                        /**
                         * @param static $bar
                         */
                        private function foo($bar) : void {
                        }
                        public function test(): void {
                            $this->foo($this->ret());
                        }
                        public function ret(): static {
                            return $this;
                        }
                    }
                    class B extends A {
                    }

                    (new A)->test();
                    (new A)->test();
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => true,
            ],
            'noParamTypeOfADeclaredMixedWhenAnotherParamHasNoType' => [
                'input' => '<?php
                    final class C {
                        public static function foo(mixed $a, $b): void {}
                    }

                    C::foo([1], "b");',
                'output' => '<?php
                    final class C {
                        /**
                         * @psalm-param \'b\' $b
                         */
                        public static function foo(mixed $a, string $b): void {}
                    }

                    C::foo([1], "b");',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'noParamTypeOfADeclaredMixedCalledThroughItsCallable' => [
                'input' => '<?php
                    final class Json {
                        /** @param array<string, mixed> $data */
                        public static function encode(array $data): string {
                            return (string) json_encode(self::scrub($data));
                        }

                        private static function scrub(mixed $data): mixed {
                            if (is_array($data)) {
                                return array_map(self::scrub(...), $data);
                            }

                            return is_string($data) ? strtoupper($data) : $data;
                        }
                    }

                    echo Json::encode(["a" => "b"]);',
                'output' => '<?php
                    final class Json {
                        /** @param array<string, mixed> $data */
                        public static function encode(array $data): string {
                            return (string) json_encode(self::scrub($data));
                        }

                        private static function scrub(mixed $data): mixed {
                            if (is_array($data)) {
                                return array_map(self::scrub(...), $data);
                            }

                            return is_string($data) ? strtoupper($data) : $data;
                        }
                    }

                    echo Json::encode(["a" => "b"]);',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
            'dontChangeTypeOfExplicitMixedParam' => [
                'input' => '<?php

                    class ConfigContainer
                    {

                        public function setValue(mixed $value): void
                        {
                        }


                    }

                    function foo(){
                        $config = new ConfigContainer();

                        $config->setValue([1,2,3,4]);

                    }
                    ',
                'output' => '<?php

                    class ConfigContainer
                    {

                        public function setValue(mixed $value): void
                        {
                        }


                    }

                    function foo(){
                        $config = new ConfigContainer();

                        $config->setValue([1,2,3,4]);

                    }
                    ',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingParamType'],
                'safe_types' => false,
            ],
        ];
    }
}
