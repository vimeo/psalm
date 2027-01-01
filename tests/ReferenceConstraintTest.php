<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ReferenceConstraintTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testReferenceToPropertyForgottenAfterCallHoldsItsDeclaredType(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');

        $this->addFile(
            'somefile.php',
            '<?php
                final class A {
                    public ?int $n = null;
                }

                function writeAnything(): void {}

                function f(A $a): int {
                    $a->n = 5;
                    $n = &$a->n;
                    writeAnything();
                    return $n;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'paramOutOfATemplateInheritedByAnOverride' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     */
                    abstract class X {
                        /**
                         * @param-out T $s
                         */
                        abstract public function addFoo(string &$s): void;
                    }

                    /**
                     * @extends X<int>
                     */
                    final class Y extends X {
                        public function addFoo(string &$s): void {
                            $s = 42;
                        }
                    }',
            ],
            'paramOutInheritedByAnOverrideIsTheTypeAfterACall' => [
                'code' => '<?php
                    interface Filler {
                        /**
                         * @param-out int $s
                         */
                        public function fill(string &$s): void;
                    }

                    final class Y implements Filler {
                        public function fill(string &$s): void {
                            $s = 42;
                        }
                    }

                    $a = "x";
                    (new Y())->fill($a);',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'paramOutOfAnOverrideWinsOverTheInheritedOne' => [
                'code' => '<?php
                    abstract class X {
                        /**
                         * @param-out int $s
                         */
                        abstract public function fill(string &$s): void;
                    }

                    final class Y extends X {
                        /**
                         * @param-out 42 $s
                         */
                        public function fill(string &$s): void {
                            $s = 42;
                        }
                    }

                    $a = "x";
                    (new Y())->fill($a);',
                'assertions' => [
                    '$a===' => '42',
                ],
            ],
            'inheritedParamOutOfAMixedParamThatIsOnlyNarrowed' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_numeric($value)) {
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutOfANarrowedMixedParamPassedByValueOrUsedAsAKey' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_int($value)) {
                                $names = [];
                                $names[$value] = "a";
                                return abs($value) + count($names);
                            }
                            return 3;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutOfAMixedParamThatIsWrittenAfterTheReturn' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_int($value)) {
                                return 1;
                            }
                            if (is_array($value)) {
                                sort($value);
                            }
                            $value = "a";
                            return 3;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutOfAMixedParamWrittenInABranchThatReturns' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_string($value)) {
                                $value = substr($value, 1);
                                return 2;
                            }
                            if (is_numeric($value)) {
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutOfAMixedParamWrittenInABranchThatLeavesAVoidMethod' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): void;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): void {
                            if (rand(0, 1)) {
                                $value = "a";
                                return;
                            }
                            assert(is_int($value));
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutOfAMixedParamWhoseNameAClosureWrites' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            $sorted = static function (array $value): array {
                                sort($value);
                                return $value;
                            };
                            if (is_int($value)) {
                                return count($sorted([2, 1]));
                            }
                            return 3;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'foreachByReferenceOverAPropertyMayWriteItsItemType' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public array $ints = [];

                        /** @param list<string> $strings */
                        public function f(array $strings): array {
                            foreach ($this->ints as &$v) {
                                $v = $v + 1;
                            }
                            foreach ($strings as &$v) {
                                $v = "s";
                            }
                            return $strings;
                        }
                    }',
            ],
            'paramOutOfAByRefParamBindsTheTemplateOfAVariableThatIsNotDefinedYetToNull' => [
                'code' => '<?php
                    exec("ls", $output);
                    $lines = $output;',
                'assertions' => [
                    '$lines===' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramOutOfAByRefParamWhoseTemplateItsOwnArgumentBindsIsNotHandledAgain' => [
                'code' => '<?php
                    function run(string $command): string {
                        exec($command, $output, $exitCode);

                        return implode(" ", $output) . $exitCode;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramOutOfAByRefParamBeforeTheArgumentThatBindsItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template TFlags as int
                     * @param TFlags $flags
                     * @param-out (TFlags is 256 ? "M256" : "M0") $matches
                     */
                    function before(mixed &$matches = [], int $flags = 0): void {}

                    before($m, 256);',
                'assertions' => [
                    '$m===' => "'M256'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullAssignedToAByRefParamWithAConditionalParamOutThatAllowsNull' => [
                'code' => '<?php
                    /**
                     * @template T of int|null
                     * @param T $t
                     * @param-out (T is null ? null : int) $foo
                     */
                    function f($t, ?int &$foo): void {
                        if ($t === null) {
                            $foo = null;
                        } else {
                            $foo = $t * 2;
                        }
                    }

                    f(null, $null);
                    f(2, $int);',
                'assertions' => [
                    '$null===' => 'null',
                    '$int===' => 'int',
                ],
            ],
            'byRefParamLeftNullOrAppendedToWithAConditionalParamOutOnItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of string|null
                     * @param T $arg
                     * @param-out (T is null ? null : non-empty-string) $arg
                     */
                    function maybeAppendSomething(?string &$arg): void {
                        if ($arg !== null) {
                            $arg .= "bar";
                        }
                    }

                    $s = "a";
                    maybeAppendSomething($s);
                    $n = null;
                    maybeAppendSomething($n);',
                'assertions' => [
                    '$s===' => 'non-empty-string',
                    '$n===' => 'null',
                ],
            ],
            'byRefParamOfATemplateThatALaterArgumentBindsToo' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $list
                     * @param T $item
                     */
                    function push(array &$list, $item): void {
                        $list[] = $item;
                    }

                    /**
                     * @template T
                     * @param T $a
                     * @param T $b
                     */
                    function swap(&$a, &$b): void {
                        $c = $a;
                        $a = $b;
                        $b = $c;
                    }

                    /**
                     * @template T
                     * @param T ...$items
                     */
                    function rotate(&...$items): void {}

                    /**
                     * @template T
                     * @param T $item
                     * @param-out list<T> $item
                     * @param T $other
                     */
                    function wrap(&$item, $other): void {
                        $item = [$item, $other];
                    }

                    $positional = ["a"];
                    push($positional, 1);
                    $named = ["a"];
                    push(list: $named, item: 1);
                    $reordered = ["a"];
                    push(item: 1, list: $reordered);
                    $a = "a";
                    $b = 1;
                    swap($a, $b);
                    $c = "c";
                    $d = 2;
                    rotate($c, $d);
                    $wrapped = "a";
                    wrap($wrapped, 1);',
                'assertions' => [
                    '$positional===' => "list<'a'|1>",
                    '$named===' => "list<'a'|1>",
                    '$reordered===' => "list<'a'|1>",
                    '$a===' => "'a'|1",
                    '$b===' => "'a'|1",
                    '$c===' => "'c'|2",
                    '$d===' => "'c'|2",
                    '$wrapped===' => "list<'a'|1>",
                ],
            ],
            'paramOutOfAByRefParamOfAStaticMethodBeforeTheArgumentThatBindsItsTemplate' => [
                'code' => '<?php
                    final class C {
                        /**
                         * @template T
                         * @param mixed $out
                         * @param T $v
                         * @param-out list<T> $out
                         */
                        public static function s(&$out, $v): void {
                            $out = [$v];
                        }

                        /**
                         * @template T
                         * @param mixed $out
                         * @param T $v
                         * @param-out list<T> $out
                         */
                        public function m(&$out, $v): void {
                            $out = [$v];
                        }
                    }

                    C::s($static, "x");
                    (new C())->m($instance, "x");',
                'assertions' => [
                    '$static===' => "list<'x'>",
                    '$instance===' => "list<'x'>",
                ],
            ],
            'paramOutOfAByRefParamAfterTheArgumentThatBindsItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template TFlags as int
                     * @param TFlags $flags
                     * @param-out (TFlags is 256 ? "M256" : "M0") $matches
                     */
                    function after(int $flags, mixed &$matches = []): void {}

                    after(0, $m);',
                'assertions' => [
                    '$m===' => "'M0'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefParamBeforeAnArgumentGivenByName' => [
                'code' => '<?php
                    /**
                     * @template TFlags as int
                     * @param TFlags $flags
                     * @param-out (TFlags is 256 ? "M256" : "M0") $matches
                     */
                    function before(mixed &$matches = [], int $flags = 0): void {}

                    before(matches: $m, flags: 256);',
                'assertions' => [
                    '$m===' => "'M256'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefParamBeforeAnUnpackedArgument' => [
                'code' => '<?php
                    /**
                     * @template TFlags as int
                     * @param TFlags $flags
                     * @param-out (TFlags is 256 ? "M256" : "M0") $matches
                     */
                    function before(mixed &$matches = [], int $flags = 0): void {}

                    before($m, ...[256]);',
                'assertions' => [
                    '$m===' => "'M256'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefParamBeforeANestedMaskArgument' => [
                'code' => '<?php
                    /**
                     * @template TFlags as int-mask<256, 512>
                     * @param TFlags $flags
                     * @param-out (TFlags is 256 ? "M256" : (TFlags is 768 ? "M768" : "M0")) $matches
                     */
                    function pmatch(mixed &$matches = [], int $flags = 0): void {}

                    pmatch($m, 256);
                    pmatch($n, 768);',
                'assertions' => [
                    '$m===' => "'M256'",
                    '$n===' => "'M768'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfTwoByRefParamsBeforeTheArgumentsThatBindThem' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param T $a
                     * @param U $b
                     * @param-out T $x
                     * @param-out U $y
                     */
                    function two(mixed &$x, mixed &$y, mixed $a, mixed $b): void {}

                    two($x, $y, 1, "s");',
                'assertions' => [
                    '$x===' => '1',
                    '$y===' => "'s'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefParamBetweenTheArgumentsThatBindItsTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param T $a
                     * @param U $b
                     * @param-out T|U $r
                     */
                    function mid(mixed $a, mixed &$r, mixed $b): void {}

                    mid(1, $r, "s");',
                'assertions' => [
                    '$r===' => "'s'|1",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefParamWithTheTemplateOfALaterArgumentInATypeArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     * @param-out list<T> $r
                     */
                    function wrap(mixed &$r, mixed $a): void {}

                    wrap($r, 5);',
                'assertions' => [
                    '$r===' => 'list<5>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefParamWithAValueOfTheTemplateOfALaterArgument' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @param-out value-of<T> $r
                     */
                    function vo(mixed &$r, array $a): void {}

                    vo($r, ["x" => 1, "y" => 2]);',
                'assertions' => [
                    '$r===' => '1|2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefParamBeforeAClosureThatBindsItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(): T $f
                     * @param-out T $r
                     */
                    function viaClosure(mixed &$r, callable $f): void {}

                    viaClosure($r, fn() => 42);',
                'assertions' => [
                    '$r===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfANullableByRefParamWhoseTemplateAnotherArgumentBinds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $slot
                     * @param T $value
                     * @param-out T $slot
                     */
                    function before(mixed &$slot, mixed $value): void {
                        $slot = $value;
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @param T|null $slot
                     * @param-out T $slot
                     */
                    function after(mixed $value, mixed &$slot): void {
                        $slot = $value;
                    }

                    $null = null;
                    before($null, 1);
                    before($undefined, 1);
                    $null2 = null;
                    after(1, $null2);
                    after(1, $undefined2);',
                'assertions' => [
                    '$null===' => '1',
                    '$undefined===' => '1',
                    '$null2===' => '1',
                    '$undefined2===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefPropertyBeforeTheArgumentThatBindsItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template TFlags as int
                     * @param TFlags $flags
                     * @param-out (TFlags is 256 ? "M256" : "M0") $matches
                     */
                    function before(mixed &$matches = [], int $flags = 0): void {}

                    final class Holder {
                        public mixed $p = null;

                        public function go(): void {
                            before($this->p, 256);
                            /** @psalm-check-type-exact $this->p = \'M256\' */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAByRefArrayElementBeforeTheArgumentThatBindsItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template TFlags as int
                     * @param TFlags $flags
                     * @param-out (TFlags is 256 ? "M256" : "M0") $matches
                     */
                    function before(mixed &$matches = [], int $flags = 0): void {}

                    $arr = [];
                    before($arr["k"], 256);',
                'assertions' => [
                    '$arr===' => "array{k: 'M256'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAClassTemplateReplacesAMixedVariable' => [
                'code' => '<?php
                    /** @template T of int */
                    class FooBar {
                        /** @param-out T $s */
                        public function fill(mixed &$s): void {}
                    }

                    /** @param mixed $value */
                    function foo($value): int {
                        $fooBar = new FooBar();
                        $fooBar->fill($value);

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfAFunctionTemplateIsWhatTheArgumentsBoundIt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $in
                     * @param-out T $out
                     */
                    function same(mixed $in, mixed &$out): void {
                        $out = $in;
                    }

                    $a = 5;
                    same("x", $a);',
                'assertions' => [
                    '$a===' => "'x'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOnInterfaceMethodWithoutBody' => [
                'code' => '<?php
                    interface I {
                        /** @param-out int $a */
                        public function a(?int &$a = null): void;

                        /** @param-out array{foo: string, ...} $a */
                        public function addFoo(array &$a): void;
                    }',
            ],
            'paramOutOnAbstractMethodWithoutBody' => [
                'code' => '<?php
                    abstract class A {
                        /** @param-out int $a */
                        abstract public function a(?int &$a = null): void;
                    }',
            ],
            'functionParameterNoViolation' => [
                'code' => '<?php
                    /** @return void */
                    function changeInt(int &$a) {
                      $a = 5;
                    }',
            ],
            'variablePassedByReferenceIsReassignedAfterTheCall' => [
                'code' => '<?php
                    function setBool(?bool &$result): void {
                        $result = false;
                    }

                    function setString(?string &$result): void {
                        $result = "";
                    }

                    setBool($hello);
                    $hello = "";
                    setString($hello);',
            ],
            'variablePassedByReferenceToAMethodIsReassignedAfterTheCall' => [
                'code' => '<?php
                    abstract class A {
                        public function __construct(int &$i) {
                            $i++;
                        }

                        abstract public function setInt(int &$i): void;

                        public static function setStaticInt(int &$i): void {
                            $i = 1;
                        }
                    }

                    function f(A $a): void {
                        $x = 0;
                        $a->setInt($x);
                        $x = "a";
                        echo $x;

                        $y = 0;
                        A::setStaticInt($y);
                        $y = "a";
                        echo $y;

                        $z = 0;
                        new class($z) extends A {
                            public function setInt(int &$i): void {}
                        };
                        $z = "a";
                        echo $z;
                    }',
            ],
            'variablePassedByReferenceInABranchIsReassignedAfterIt' => [
                'code' => '<?php
                    function setInt(int &$i): void {
                        $i = 1;
                    }

                    function inIf(bool $b): void {
                        $x = 0;
                        if ($b) {
                            setInt($x);
                            echo $x;
                            return;
                        }
                        $x = "a";
                        echo $x;
                    }

                    function inElseIf(bool $b, bool $c): void {
                        $x = 0;
                        if ($b) {
                            echo 1;
                        } elseif ($c) {
                            setInt($x);
                        } else {
                            setInt($x);
                        }
                        $x = "a";
                        echo $x;
                    }

                    function inLoop(): void {
                        $x = "a";
                        while (rand(0, 1)) {
                            echo $x;
                            $x = 0;
                            setInt($x);
                            $x = "b";
                        }
                    }',
            ],
            'variableReferencingAPropertyPassedToANarrowerParameterIsReassigned' => [
                'code' => '<?php
                    function setInt(int &$i): void {
                        $i = 1;
                    }

                    final class A {
                        /** @var int|string */
                        public $value = 1;

                        public function f(): void {
                            $x = &$this->value;
                            $x = 0;
                            setInt($x);
                            $x = "a";
                        }
                    }',
            ],
            'variablePassedByReferenceToAFunctionUsingAReferenceLocallyIsReassigned' => [
                'code' => '<?php
                    function alias(int &$i): void {
                        $alias = &$i;
                        $alias = 1;
                    }

                    function localArray(int &$i): void {
                        $items = [&$i];
                        $items[0] = 2;
                        $more = ["a" => 1];
                        $more["b"] = &$i;
                        $more["b"] = 3;
                    }

                    function localClosure(int &$i): void {
                        $set = function () use (&$i): void {
                            $i = 3;
                        };
                        $set();
                    }

                    function localClosuresReturningIt(int &$i): void {
                        $get = function () use (&$i): array {
                            return [&$i];
                        };
                        $get();
                        $generate = function () use (&$i): Generator {
                            $i = 4;
                            yield 1;
                        };
                        foreach ($generate() as $_) {
                        }
                    }

                    function boundGlobalAndStatic(int &$i): void {
                        /** @var int $bound_global */
                        global $bound_global;
                        $bound_global = &$i;
                        /** @var int */
                        static $bound_static = 0;
                        $bound_static = &$i;
                    }

                    /** @return list<int> */
                    function otherScopes(int &$i): array {
                        $i = 1;
                        $get = function (int $i): array {
                            $items = [&$i];
                            return $items;
                        };
                        $object = new class {
                            public int $i = 0;
                            public function keep(int &$i): void {
                                $this->i = &$i;
                            }
                        };
                        $object->keep($i);
                        $get(1);
                        return [$i];
                    }

                    function reassign(): void {
                        $a = 0;
                        alias($a);
                        $a = "a";
                        $b = 0;
                        localArray($b);
                        $b = "a";
                        $c = 0;
                        localClosure($c);
                        $c = "a";
                        $d = 0;
                        boundGlobalAndStatic($d);
                        $d = "a";
                        $e = 0;
                        otherScopes($e);
                        $e = "a";
                        $f = 0;
                        localClosuresReturningIt($f);
                        $f = "a";
                        echo $a . $b . $c . $d . $e . $f;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'dontAllowByRefVarToBeAltered' => [
                'code' => '<?php
                    /**
                     * @param ?string $str
                     * @psalm-suppress PossiblyNullArgument
                     */
                    function nullable_ref_modifier(&$str): void {
                        if (strlen($str) > 5) {
                            $str = null;
                        }
                    }',
            ],
            'trackFunctionReturnRefs' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo = "bar";

                        public function &getString() : string {
                            return $this->foo;
                        }
                    }

                    function useString(string &$s) : void {}
                    $a = new A();

                    useString($a->getString());',
            ],
            'assignByRefToMixed' => [
                'code' => '<?php
                    function testRef() : array {
                        $result = [];
                        foreach ([1, 2, 1] as $v) {
                            $x = &$result;
                            if (!isset($x[$v])) {
                                $x[$v] = 0;
                            }
                            $x[$v] ++;
                        }
                        return $result;
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment',
                    'MixedArrayAccess',
                    'MixedReturnStatement',
                    'MixedOperand',
                ],
            ],
            'paramOutOnVariadicParam' => [
                'code' => '<?php
                    /**
                     * @param-out int ...$refs
                     */
                    function setAll(string &...$refs): void {
                        foreach ($refs as &$ref) {
                            $ref = 1;
                        }
                    }

                    $a = "x";
                    setAll($a);',
                'assertions' => ['$a' => 'int'],
            ],
            'paramOutOnVariadicParamTakingNamedArguments' => [
                'code' => '<?php
                    /**
                     * @param-out int ...$refs
                     */
                    function setAll(string &...$refs): void {
                        foreach ($refs as &$ref) {
                            $ref = 1;
                        }
                    }

                    $a = "x";
                    $b = "x";
                    setAll($a, b: $b);',
                'assertions' => ['$a' => 'int', '$b' => 'int'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutRefineType' => [
                'code' => '<?php
                    /**
                     * @param-out string $s
                     */
                    function addFoo(?string &$s) : void {
                        if ($s === null) {
                            $s = "hello";
                        }
                        $s .= "foo";
                    }

                    addFoo($a);

                    echo strlen($a);',
            ],
            'paramOutChangeType' => [
                'code' => '<?php
                    /**
                     * @param-out int $s
                     */
                    function addFoo(?string &$s) : void {
                        if ($s === null) {
                            $s = 5;
                            return;
                        }
                        $s = 4;
                    }

                    addFoo($a);',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'paramOutWithPurity' => [
                'code' => '<?php
                    /**
                     * @param-out Closure[pure](): int $f
                     */
                    function makeClosure(?Closure &$f) : void {
                        $f = fn(): int => 1;
                    }

                    makeClosure($a);',
                'assertions' => [
                    '$a' => 'Closure[pure]():int',
                ],
            ],
            'paramOutReturn' => [
                'code' => '<?php
                    /**
                     * @param-out bool $s
                     */
                    function foo(?bool &$s) : void {
                        $s = true;
                    }

                    $b = false;
                    foo($b);',
                'assertions' => [
                    '$b' => 'bool',
                ],
            ],
            'dontChangeThis' => [
                'code' => '<?php
                    interface I {}
                    class C implements I {
                        public function foo() : self {
                            bar($this);
                            return $this;
                        }
                    }

                    function bar(I &$i) : void {}',
            ],
            'notEmptyArrayAccess' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @param-out int $value
                     */
                    function addValue(&$value) : void {
                        $value = 5;
                    }

                    $foo = [];

                    addValue($foo["a"]);',
            ],
            'paramOutArrayDefaultNullWithThrow' => [
                'code' => '<?php
                    /**
                     * @param-out array{errors: int}|null $info
                     */
                    function idnToAsci(?array &$info = null): void {
                        if (rand(0, 1)) {
                            $info = null;
                        }

                        throw new \UnexpectedValueException();
                    }',
            ],
            'specificArrayWalkBehavior' => [
                'code' => '<?php
                    function withArrayWalk(array &$val): void {
                        array_walk($val, /** @param mixed $arg */ function (&$arg): void {});
                    }
                    function withArrayWalkRecursive(array &$val): void {
                        array_walk_recursive($val, /** @param mixed $arg */ function (&$arg): void {});
                    }',
            ],
            'investigateByrefArg' => [
                'code' => '<?php
                    class A {}
                    function takesNullableObj(?A &$a): bool { return true; }

                    $a = null;

                    if (takesNullableObj($a) === false) {
                        return;
                    } else {}

                    if ($a) {}',
            ],
            'PHP80-paramOutChangeTypeWithNamedArgument' => [
                'code' => '<?php
                    /**
                     * @param-out int $s
                     */
                    function addFoo(bool $five = true, ?string &$s = null) : void {
                        if ($five) {
                            $s = 5;
                            return;
                        }
                        $s = 4;
                    }

                    addFoo(s: $a);',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'paramOutSelfResolvesToDeclaringClass' => [
                'code' => '<?php
                    namespace App;

                    class A {
                        public function name(): string {
                            return "a";
                        }
                    }

                    class B extends A {
                        /** @param-out self $out */
                        public function setSelf(?self &$out): void {
                            $out = $this;
                        }

                        /** @param-out self $out */
                        public static function setSelfStatic(?self &$out): void {
                            $out = new self();
                        }
                    }

                    $b = new B();

                    $direct = null;
                    $b->setSelf($direct);

                    $setSelf = $b->setSelf(...);
                    $viaClosure = null;
                    $setSelf($viaClosure);
                    $name = $viaClosure->name();

                    $setSelfStatic = B::setSelfStatic(...);
                    $viaStaticClosure = null;
                    $setSelfStatic($viaStaticClosure);

                    $fromCallable = \Closure::fromCallable([$b, "setSelf"]);
                    $viaFromCallable = null;
                    $fromCallable($viaFromCallable);',
                'assertions' => [
                    '$direct' => 'App\\B',
                    '$viaClosure' => 'App\\B',
                    '$name' => 'string',
                    '$viaStaticClosure' => 'App\\B',
                    '$viaFromCallable' => 'App\\B',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramOutSelfInTraitResolvesToUsingClass' => [
                'code' => '<?php
                    namespace App;

                    trait Factory {
                        /**
                         * @param mixed $out
                         * @param-out self $out
                         */
                        public function make(&$out): void {
                            $out = new self();
                        }

                        /**
                         * @param mixed $out
                         * @param-out self $out
                         */
                        public static function makeStatic(&$out): void {
                            $out = new self();
                        }
                    }

                    class Widget {
                        use Factory;
                    }

                    final class Gadget extends Widget {}

                    $widget = null;
                    (new Widget())->make($widget);
                    $gadget = null;
                    (new Gadget())->make($gadget);
                    $staticWidget = null;
                    Widget::makeStatic($staticWidget);
                    $staticGadget = null;
                    Gadget::makeStatic($staticGadget);',
                'assertions' => [
                    '$widget' => 'App\\Widget',
                    '$gadget' => 'App\\Widget',
                    '$staticWidget' => 'App\\Widget',
                    '$staticGadget' => 'App\\Widget',
                ],
            ],
            'paramOutSelfInTraitResolvesToUsingClassThroughMixin' => [
                'code' => '<?php
                    namespace App;

                    trait Factory {
                        /**
                         * @param mixed $out
                         * @param-out self $out
                         */
                        public function make(&$out): void {
                            $out = new self();
                        }
                    }

                    class Widget {
                        use Factory;
                    }

                    /** @mixin Widget */
                    class Holder {
                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    $widget = null;
                    (new Holder())->make($widget);',
                'assertions' => [
                    '$widget' => 'App\\Widget',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byRefParamSelfInTraitResolvesToUsingClass' => [
                'code' => '<?php
                    namespace App;

                    trait Factory {
                        public const KIND_A = "a";
                        public const KIND_B = "b";

                        /**
                         * @param self|null $out
                         */
                        public function fill(&$out): void {
                            $out = new self();
                        }

                        /**
                         * @param mixed $out
                         * @param-out self::KIND_* $out
                         */
                        public function kind(&$out): void {
                            $out = self::KIND_A;
                        }
                    }

                    class Widget {
                        use Factory;
                    }

                    $widget = null;
                    (new Widget())->fill($widget);

                    $kind = null;
                    (new Widget())->kind($kind);',
                'assertions' => [
                    '$widget===' => 'App\\Widget|null',
                    '$kind===' => "'a'|'b'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'paramOutStaticInTraitResolvesToCalledClass' => [
                'code' => '<?php
                    namespace App;

                    trait Factory {
                        /**
                         * @param mixed $out
                         * @param-out static $out
                         */
                        public function make(&$out): void {
                            $out = $this;
                        }
                    }

                    class Widget {
                        use Factory;
                    }

                    final class Gadget extends Widget {}

                    $widget = null;
                    (new Widget())->make($widget);
                    $gadget = null;
                    (new Gadget())->make($gadget);',
                'assertions' => [
                    '$widget' => 'App\\Widget',
                    '$gadget' => 'App\\Gadget',
                ],
            ],
            'paramOutParentResolvesToParentClass' => [
                'code' => '<?php
                    namespace App;

                    class A {}

                    class B extends A {
                        /** @param-out parent $out */
                        public function setParent(?A &$out): void {
                            $out = new A();
                        }
                    }

                    $parent = null;
                    (new B())->setParent($parent);',
                'assertions' => [
                    '$parent' => 'App\\A',
                ],
            ],
            'referenceToPropertyAcceptsItsDeclaredType' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                        public ?int $n = 0;
                        /** @var array{a: int} */
                        public array $shape = ["a" => 1];
                        /** @var array<string, int|null> */
                        public array $map = [];
                        public $untyped;
                        public static int $s = 0;
                    }

                    $a = new A();
                    $i = &$a->i;
                    $i = 5;
                    $n = &$a->n;
                    $n = null;
                    $shape_item = &$a->shape["a"];
                    $shape_item = 2;
                    $map_item = &$a->map["x"];
                    $map_item = 3;
                    $untyped = &$a->untyped;
                    $untyped = "anything";
                    $s = &A::$s;
                    $s = 6;',
                'assertions' => [
                    '$i===' => '5',
                    '$shape_item===' => '2',
                ],
                'ignored_issues' => ['MissingPropertyType'],
            ],
            'referenceToPropertyReboundInALoopIsNoLongerConstrainedAfterIt' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, mixed> */
                        public array $data = [];

                        /** @param non-empty-list<string> $path */
                        public function set(array $path, string $value): void {
                            $ref = &$this->data;
                            foreach ($path as $key) {
                                if (!is_array($ref)) {
                                    $ref = [];
                                }
                                $ref = &$ref[$key];
                            }
                            $ref = $value;
                        }
                    }',
            ],
            'referenceToPropertyReboundInEveryBranchIsNoLongerConstrainedAfterThem' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, mixed> */
                        public array $data = [];

                        public function set(bool $b, string $value): void {
                            $ref = &$this->data;
                            if ($b) {
                                $ref = &$ref["a"];
                            } elseif (rand(0, 1)) {
                                $ref = &$ref["b"];
                            } else {
                                $ref = &$ref["c"];
                            }
                            $ref = $value;
                        }
                    }',
            ],
            'referenceToPropertyReboundInEverySwitchCaseIsNoLongerConstrainedAfterIt' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, mixed> */
                        public array $data = [];

                        public function set(int $k, string $value): void {
                            $ref = &$this->data;
                            switch ($k) {
                                case 1:
                                    $ref = &$ref["a"];
                                    break;
                                default:
                                    $ref = &$ref["b"];
                            }
                            $ref = $value;
                        }
                    }',
            ],
            'referenceToPropertyReboundInATernaryIsNoLongerConstrainedAfterIt' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, mixed> */
                        public array $data = [];

                        public function set(bool $b, string $value): void {
                            $ref = &$this->data;
                            $b ? ($ref = &$ref["a"]) : ($ref = &$ref["b"]);
                            $ref = $value;
                        }
                    }',
            ],
            'referenceToPropertyReboundToAnotherPropertyInABranch' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                        public string $s = "";
                    }

                    function f(A $a, bool $b): void {
                        $x = &$a->i;
                        if ($b) {
                            $x = &$a->s;
                            $x = "s";
                        }
                        $x = 1;
                    }',
            ],
            'referenceToTemplatedPropertyOfObjectWithoutTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    function f(Box $box): void {
                        $x = &$box->value;
                        $x = 2;
                    }',
            ],
            'referenceToItemOfTypedArrayPropertyHasTheItemTypeOrNull' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, list<int>> */
                        public array $map = [];
                    }

                    $a = new A();
                    $key = str_repeat("a", rand(1, 2));
                    $x = &$a->map[$key];',
                'assertions' => [
                    '$x===' => 'list<int>|null',
                ],
                'ignored_issues' => ['PossiblyInvalidPropertyAssignmentValue'],
            ],
            'referenceToItemOfMixedArrayPropertyCheckedAgainstNull' => [
                'code' => '<?php
                    final class Cache {
                        private static array $cache = [];

                        public static function get(string $key): mixed {
                            if (null !== $value = &self::$cache[$key]) {
                                return $value[0];
                            }
                            $value = [1];
                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'referenceToPropertyReboundIsNoLongerConstrained' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                    }

                    function rebind(A $a): void {
                        $x = &$a->i;
                        $x = 1;
                        $local = "";
                        $x = &$local;
                        $x = "a";
                    }

                    function unsetReference(A $a): void {
                        $x = &$a->i;
                        $x = 1;
                        unset($x);
                        $x = "a";
                        echo $x;
                    }',
            ],
            'variablePassedByReferenceReboundIsNoLongerConstrained' => [
                'code' => '<?php
                    function setInt(int &$i): void {
                        $i = 1;
                    }

                    function rebind(): void {
                        $x = 0;
                        setInt($x);
                        $local = "";
                        $x = &$local;
                        $x = "a";
                        echo $x;
                    }',
            ],
            'byRefConstraintOfABranchThatReturnsIsDropped' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillString(string &$i): void { $i = "a"; $GLOBALS["string"] = &$i; }

                    function f(int $c): void {
                        if ($c === 1) {
                            $v = 5;
                            fillInt($v);
                            return;
                        } elseif ($c === 2) {
                            $v = 5;
                            fillInt($v);
                            throw new Exception();
                        } else {
                            $v = "b";
                            fillString($v);
                        }
                        $v = "c";
                        echo $v;
                    }',
            ],
            'byRefConstraintOfAnElseThatReturnsDoesNotConflict' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillString(string &$i): void { $i = "a"; $GLOBALS["string"] = &$i; }

                    function f(bool $c): void {
                        if ($c) {
                            $v = 5;
                            fillInt($v);
                        } else {
                            $v = "b";
                            fillString($v);
                            return;
                        }
                        $v = 6;
                        echo $v;
                    }',
            ],
            'byRefConstraintOfAnIfContainsTheOuterOne' => [
                'code' => '<?php
                    function fillObject(object &$data): void { $data = new ArrayObject([1]); }
                    function fill(array|object &$data): void { $data = [1, 2]; }

                    function submit(mixed &$data, bool $write): void {
                        if (!is_array($data) && !is_object($data)) {
                            return;
                        }

                        if (is_object($data)) {
                            fillObject($data);
                        }

                        if ($write) {
                            fill($data);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintOfAnElseIfContainsTheOuterOne' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    $v = 5;
                    if (rand(0, 1)) {
                        fillInt($v);
                    } elseif (rand(0, 1)) {
                        fillIntOrString($v);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintOfAnElseContainsTheOuterOne' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    $v = 5;
                    if (rand(0, 1)) {
                        fillInt($v);
                    } else {
                        fillIntOrString($v);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWithinTheReferencedPropertyAfterANarrowerOne' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int|string $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            if (is_int($r)) {
                                fillInt($r);
                            }
                            if (rand(0, 1)) {
                                fillIntOrString($r);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWiderThanAPropertyNoLongerReferenced' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            $local = 1;
                            $r = &$local;
                            fillInt($r);
                            if (rand(0, 1)) {
                                fillIntOrString($r);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticVariableThatIsNeverWrittenHasTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function make(): stdClass {
                        return new stdClass;
                    }

                    function memoized(): stdClass {
                        static $value = make();
                        /** @psalm-check-type-exact $value = stdClass */

                        return $value;
                    }

                    function readInAnArrowFunction(): int {
                        static $base = 5;
                        $add = fn(int $i): int => $i + $base;

                        return $add(1);
                    }

                    final class Lazy {
                        /** @param Closure(): string $callable */
                        public function __construct(private Closure $callable) {}

                        public function get(): string {
                            static $value = ($this->callable)();
                            /** @psalm-check-type-exact $value = string */

                            return $value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticVariableWhoseNameIsWrittenInANestedScopeHasTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function memoized(): int {
                        static $value = 1;

                        $f = function (): void { $value = "a"; echo $value; };
                        $g = function () use ($value): void { $value = "a"; echo $value; };
                        $h = fn(): string => $value = "a";
                        $f(); $g(); echo $h();
                        echo array_sum(array_map(fn(int $i): int => $i + $value, [1, 2]));

                        function inner(): void { $value = "a"; echo $value; }

                        $o = new class { public function m(): void { $value = "a"; echo $value; } };
                        $o->m();

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticVariableNextToACallOfAFunctionNamedParseStrHasTheTypeOfItsInitializer' => [
                'code' => '<?php
                    namespace App;

                    function parse_str(string $s): void {
                        echo $s;
                    }

                    function f(): int {
                        static $value = 1;
                        \App\parse_str("x");

                        return $value;
                    }',
            ],
            'staticVariableThatIsOnlyReadInWhatIsWrittenHasTheTypeOfItsInitializer' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function f(string $s): array {
                        static $prefix = "x";
                        static $suffix = "y";

                        $keys = [$prefix . $s => 1];
                        $keys[$prefix] = 2;
                        [$suffix => $value] = ["y" => 3];
                        $keys[strtoupper($suffix . $s)] = $value;
                        /** @psalm-check-type-exact $prefix = "x" */
                        /** @psalm-check-type-exact $suffix = "y" */

                        return $keys;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticVariableNextToANestedScopeThatExtractsHasTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = 1;

                        $g = function (array $vars): void { extract($vars); };
                        $g(["value" => "a"]);

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticVariableHoldingAClosureThatReturnsAnObjectShapeHasTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function returned(): int {
                        static $make = /** @return object{a: int} */ fn(): object => (object) ["a" => 1];

                        return $make()->a;
                    }

                    function taken(): int {
                        static $read = /** @param object{a: int} $o */ fn(object $o): int => $o->a;

                        return $read((object) ["a" => 1]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticVariableKeepsItsConstraint' => [
                'code' => '<?php
                    function counter(): int {
                        /** @var int */
                        static $count = 0;
                        $count++;
                        return $count;
                    }',
            ],
            'referenceToTemplatedPropertyAcceptsTheTypeOfTheObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<int> $box */
                    function f(Box $box): void {
                        $x = &$box->value;
                        $x = 2;
                    }',
            ],
            'referenceToStaticPropertyHoldsItsDeclaredTypeAfterEachCallWritingIt' => [
                'code' => '<?php
                    final class A {
                        public static ?int $n = null;

                        public static function reset(): void {
                            self::$n = null;
                        }
                    }

                    A::$n = 5;
                    $n = &A::$n;
                    A::reset();
                    $n = 1;
                    A::reset();',
                'assertions' => [
                    '$n' => 'int|null',
                ],
            ],
            'referenceToPropertyHoldsItsDeclaredTypeAfterACallWritesIt' => [
                'code' => '<?php
                    final class A {
                        public ?int $n = null;
                        public static ?int $s = null;

                        public function resetN(): void {
                            $this->n = null;
                        }

                        public static function resetS(): void {
                            self::$s = null;
                        }
                    }

                    $a = new A();
                    $a->n = 5;
                    $n = &$a->n;
                    $a->resetN();

                    A::$s = 5;
                    $s = &A::$s;
                    A::resetS();',
                'assertions' => [
                    '$n' => 'int|null',
                    '$s' => 'int|null',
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
            'inheritedParamOutIsCheckedInTheOverride' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     */
                    abstract class X {
                        /**
                         * @param-out T $s
                         */
                        abstract public function addFoo(string &$s): void;
                    }

                    /**
                     * @extends X<int>
                     */
                    final class Y extends X {
                        public function addFoo(string &$s): void {
                            $s = 1.5;
                        }
                    }',
                'error_message' => 'Variable $s is limited to values of type int because it is passed by reference',
            ],
            'inheritedParamOutIsCheckedOnceTheNarrowedParamIsWritten' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_int($value)) {
                                $value++;
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenTheParamIsWrittenByACall' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_array($value)) {
                                sort($value);
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, list<mixed> type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenTheParamIsWrittenByAClosure' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            $write = function () use (&$value): void {
                                $value = 1;
                            };
                            $write();
                            if (is_int($value)) {
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenTheParamIsWrittenThroughAnArrayItem' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            $items = [&$value];
                            $items[0] = 1;
                            if (is_int($value)) {
                                return count($items);
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenAPreviousIterationWritesTheParam' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            while (rand(0, 1)) {
                                if (is_int($value)) {
                                    return 1;
                                }
                                $value = 5;
                            }
                            $value = "a";
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedAfterABranchThatMayWriteTheParam' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (rand(0, 1)) {
                                $value = 5;
                            }
                            if (is_int($value)) {
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedAfterACaughtExceptionThatFollowsAWrite' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            try {
                                if (rand(0, 1)) {
                                    $value = 5;
                                    throw new Exception();
                                }
                            } catch (Exception) {
                            }
                            if (is_int($value)) {
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenAPreviousIterationTakesTheBranchThatWrites' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            while (rand(0, 1))
                                if (rand(0, 1)) {
                                    $value = 5;
                                } elseif (is_int($value)) {
                                    return 1;
                                }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenTheParamIsWrittenByACatch' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out int $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            try {
                                echo random_int(0, 1);
                            } catch (RuntimeException $value) {
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type int because it is passed by reference, RuntimeException type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenTheParamIsWrittenThroughADestructuredItem' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_array($value)) {
                                [&$first] = $value;
                                $first = 1;
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, ',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenTheParamIsWrittenThroughAReference' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            $reference = &$value;
                            $reference = 1;
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, 1 type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenTheParamIsWrittenByAForeach' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            foreach ([1, 2] as $value) {
                                echo $value;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, 1|2 type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenAForeachWritesTheItemsOfTheParam' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_array($value)) {
                                foreach ($value as &$item) {
                                    $item = 1;
                                }
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, array',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedWhenAnItemOfTheParamIsUnset' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(mixed &$value): int {
                            if (is_array($value)) {
                                unset($value["a"]);
                                return 1;
                            }
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, array',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ownParamOutIsCheckedAgainstANarrowedParam' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param int $count
                         * @param-out string $value
                         */
                        abstract protected function getType(mixed &$value, $count): int;
                    }

                    abstract class C extends P {
                        /**
                         * @param-out string $value
                         */
                        protected function getType(mixed &$value, $count): int {
                            if (is_int($value)) {
                                return 1;
                            }
                            return $count;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int type found',
                'error_levels' => ['MissingParamType'],
                'php_version' => '8.0',
            ],
            'inheritedParamOutIsCheckedAgainstATypedParamThatIsNotWritten' => [
                'code' => '<?php
                    abstract class P {
                        /**
                         * @param-out string $value
                         */
                        abstract protected function getType(int|string &$value): int;
                    }

                    abstract class C extends P {
                        protected function getType(int|string &$value): int {
                            return 3;
                        }
                    }',
                'error_message' => 'Variable $value is limited to values of type string because it is passed by reference, int|string type found',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unrelatedInterfacesWithDifferentParamOutGiveNone' => [
                'code' => '<?php
                    interface A {
                        /**
                         * @param-out int $s
                         */
                        public function fill(string &$s): void;
                    }

                    interface B {
                        /**
                         * @param-out float $s
                         */
                        public function fill(string &$s): void;
                    }

                    final class Y implements A, B {
                        public function fill(string &$s): void {
                            $s = 42;
                        }
                    }',
                'error_message' => 'Variable $s is limited to values of type string because it is passed by reference',
            ],
            'staticVariableThatIsAssignedIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = 1;

                        if (rand(0, 1)) {
                            return $value;
                        }

                        $value = "a";

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableThatIsIncrementedIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = 1;

                        if (rand(0, 1)) {
                            return $value;
                        }

                        $value++;

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableThatIsGivenToACallIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = 1;

                        if (rand(0, 1)) {
                            return $value;
                        }

                        settype($value, "string");

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableThatIsCapturedByReferenceIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = 1;

                        if (rand(0, 1)) {
                            return $value;
                        }

                        $f = function () use (&$value): void { $value = "a"; }; $f();

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableThatParseStrMayWriteIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(string $query): int {
                        static $value = 1;

                        if (rand(0, 1)) {
                            return $value;
                        }

                        parse_str($query);

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'staticVariableThatIsBoundToAReferenceIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = 1;

                        if (rand(0, 1)) {
                            return $value;
                        }

                        $other = &$value; $other = "a";

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableWhoseItemIsDestructuredByReferenceIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = [1];

                        if (rand(0, 1)) {
                            return $value[0];
                        }

                        [&$item] = $value; $item = "a";

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedPropertyFetch'],
                'php_version' => '8.3',
            ],
            'staticVariableWhoseItemsAreIteratedByReferenceInAListIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = [[1]];

                        if (rand(0, 1)) {
                            return $value[0][0];
                        }

                        foreach ($value as [&$item]) { $item = "a"; }

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedPropertyFetch'],
                'php_version' => '8.3',
            ],
            'staticVariableWhoseItemIsAssignedIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = [1];

                        if (rand(0, 1)) {
                            return $value[0];
                        }

                        $value[0] = "a";

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedPropertyFetch'],
                'php_version' => '8.3',
            ],
            'staticVariableWhosePropertyIsAssignedIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = (object) ["a" => 1];

                        if (rand(0, 1)) {
                            return $value->a;
                        }

                        $value->a = "a";

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedPropertyFetch'],
                'php_version' => '8.3',
            ],
            'staticVariableWhoseObjectIsWrittenThroughACopyIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = (object) ["a" => 1];

                        if (rand(0, 1)) {
                            return $value->a;
                        }

                        $copy = $value; $copy->a = "a";

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedPropertyFetch', 'MixedAssignment', 'MixedPropertyAssignment'],
                'php_version' => '8.3',
            ],
            'staticVariableWhoseObjectIsWrittenInAClosureIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = (object) ["a" => 1];

                        if (rand(0, 1)) {
                            return $value->a;
                        }

                        (function () use ($value): void { $value->a = "a"; })();

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedPropertyFetch', 'MixedAssignment', 'MixedPropertyAssignment'],
                'php_version' => '8.3',
            ],
            'staticVariableWhoseObjectIsPassedInAnArrayIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = (object) ["a" => 1];

                        if (rand(0, 1)) {
                            return $value->a;
                        }

                        array_map(function (object $o): void { $o->a = "a"; }, [$value]);

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedPropertyFetch', 'MixedAssignment', 'MixedPropertyAssignment'],
                'php_version' => '8.3',
            ],
            'staticVariableWhoseItemIsAnObjectWrittenThroughACopyIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = [(object) ["a" => 1]];

                        if (rand(0, 1)) {
                            return $value[0]->a;
                        }

                        $copy = $value[0]; $copy->a = "a";

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['MixedArrayAccess', 'MixedPropertyFetch', 'MixedAssignment', 'MixedPropertyAssignment'],
                'php_version' => '8.3',
            ],
            'staticVariableThatIsExtractedIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = 1;

                        if (rand(0, 1)) {
                            return $value;
                        }

                        extract(["value" => "a"]);

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableOfAFunctionReturningByReferenceIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function &batch_get(): int {
                        static $batch = 1;

                        return $batch;
                    }

                    function batch_set(): void {
                        $b = &batch_get();
                        $b = 2;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableInitializedWithATemplateOfTheClassIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    /** @template T */
                    final class LazyValue {
                        /** @param Closure(): T $callable */
                        public function __construct(private Closure $callable) {}

                        /** @return T */
                        public function getValue(): mixed {
                            static $value = ($this->callable)();

                            return $value;
                        }
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableInitializedWithATemplateOfTheFunctionIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function first(mixed $x): mixed {
                        static $value = $x;

                        return $value;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableInitializedWithANestedTemplateIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return list<T>
                     */
                    function first(mixed $x): array {
                        static $value = [$x];

                        return $value;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableInitializedWithStaticIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Base {
                        public static function instance(): static {
                            static $instance = new static();

                            return $instance;
                        }
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticVariableThatIsWrittenByEvalIsNotOfTheTypeOfItsInitializer' => [
                'code' => '<?php
                    function f(): int {
                        static $value = 1;

                        if (rand(0, 1)) {
                            return $value;
                        }

                        eval(\'$value = "a";\');

                        return 0;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'foreachByReferenceOverAPropertyChecksItsItemType' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public array $ints = [];

                        public function f(): void {
                            foreach ($this->ints as &$v) {
                                $v = "s";
                            }
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'foreachByReferenceOverAnItemOfAStaticPropertyChecksItsItemType' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, list<int>> */
                        public static array $nested = ["k" => []];

                        public static function f(): void {
                            foreach (self::$nested["k"] as &$v) {
                                $v = "s";
                            }
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'byRefParamBoundToItselfKeepsItsConstraint' => [
                'code' => '<?php
                    function f(int &$x): void {
                        $x = &$x;
                        $x = "s";
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'nullAssignedToAByRefParamWithAConditionalParamOutThatDoesNotAllowNull' => [
                'code' => '<?php
                    /**
                     * @template T of int|null
                     * @param T $t
                     * @param-out (T is null ? int : string) $foo
                     */
                    function f($t, ?string &$foo): void {
                        $foo = null;
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'paramOutOfAByRefPropertyBeforeTheArgumentThatBindsItsTemplateIsCheckedAgainstItsDeclaredType' => [
                'code' => '<?php
                    /**
                     * @template TFlags as int
                     * @param TFlags $flags
                     * @param-out (TFlags is 256 ? "M256" : "M0") $matches
                     */
                    function before2(mixed &$matches = [], int $flags = 0): void {}

                    final class D {
                        public int $i = 0;

                        public function go(): void {
                            before2($this->i, 256);
                        }
                    }',
                'error_message' => "cannot be assigned type ''M256",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'paramOutOnMethodWithBodyThatDoesNotMatchIt' => [
                'code' => '<?php
                    class B {
                        /** @param-out int $a */
                        public function a(?int &$a = null): void {}
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'functionParameterViolation' => [
                'code' => '<?php
                    /** @return void */
                    function changeInt(int &$a) {
                      $a = "hello";
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'classMethodParameterViolation' => [
                'code' => '<?php
                    class A {
                      /** @var int */
                      private $foo;

                        public function __construct(int &$foo) {
                            $this->foo = &$foo;
                            $foo = "hello";
                        }
                    }

                    $bar = 5;
                    $a = new A($bar); // $bar is constrained to an int
                    $bar = null; // ReferenceConstraintViolation issue emitted',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'classMethodParameterViolationInPostAssignment' => [
                'code' => '<?php
                    class A {
                      /** @var int */
                      private $foo;

                        public function __construct(int &$foo) {
                            $this->foo = &$foo;
                        }
                    }

                    $bar = 5;
                    $a = new A($bar);
                    $bar = null;',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'referenceKeptInAStaticPropertyLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public static int $i = 0;

                        public static function keep(int &$i): void {
                            self::$i = &$i;
                        }
                    }

                    $x = 5;
                    A::keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21',
            ],
            'referenceKeptInAnArrayLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, array{int}> */
                        public array $items = [];

                        public function keep(int &$i): void {
                            $this->items["a"] = [&$i];
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
            ],
            'referenceKeptThroughAnAliasLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $alias = &$i;
                            $this->value = &$alias;
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughALocalArrayLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $items = [&$i];
                            $this->value = $items;
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAnItemOfALocalArrayLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $items = [];
                            $items["a"]["b"] = &$i;
                            $this->value = $items;
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughALocalClosureLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $get = function () use (&$i): int {
                                return $i;
                            };
                            $this->value = $get;
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughANestedClosureLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $keep = function () use (&$i): void {
                                $this->value = &$i;
                            };
                            $keep();
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughATernaryLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $this->value = rand(0, 1) ? [&$i] : [];
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughACoalesceLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;
                        public mixed $other = null;

                        public function keep(int &$i): void {
                            $this->value ??= $this->other ?? [&$i];
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAnObjectLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $this->value = new ArrayObject([&$i]);
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAStaticVariableLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            static $items = [];
                            $items[] = &$i;
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAGlobalVariableLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            global $items;
                            $items = [&$i];
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughALoopLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            foreach ([1, 2] as $_) {
                                if (isset($alias)) {
                                    $this->value = &$alias;
                                }
                                $alias = &$i;
                            }
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAReferenceToAPropertyLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $items = &$this->value;
                            $items["a"] = &$i;
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAReferenceToAStaticPropertyLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public static array $items = [];

                        public function keep(int &$i): void {
                            $items = &self::$items;
                            $items["a"] = &$i;
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAForeachOverAPropertyLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        /** @var list<array> */
                        public array $rows = [];

                        public function keep(int &$i): void {
                            foreach ($this->rows as &$row) {
                                $row["a"] = &$i;
                            }
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughACastLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $this->value = (object) ["a" => &$i];
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAChainedAssignmentLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public mixed $value = null;

                        public function keep(int &$i): void {
                            $this->value = $items = [&$i];
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptThroughAMatchLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public function match(int &$i, int $b): array {
                            return match ($b) {
                                1 => [&$i],
                                default => [],
                            };
                        }
                    }

                    $x = 5;
                    $items = (new A())->match($x, 1);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptInAGeneratorLimitsTheVariable' => [
                'code' => '<?php
                    /** @return Generator<int, int> */
                    function generate(int &$i): Generator {
                        yield $i;
                        yield $i;
                    }

                    $x = 5;
                    $generator = generate($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptInAnotherByRefParameterLimitsTheVariable' => [
                'code' => '<?php
                    function keep(int &$i, array &$items): void {
                        $items = [&$i];
                    }

                    $x = 5;
                    $items = [];
                    keep($x, $items);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptInAReturnedClosureLimitsTheVariable' => [
                'code' => '<?php
                    /** @return Closure(): int */
                    function keep(int &$i): Closure {
                        return function () use (&$i): int {
                            return $i;
                        };
                    }

                    $x = 5;
                    $get = keep($x);
                    $x = "a";
                    echo $get();',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:21',
            ],
            'referenceKeptFromAVariadicParameterLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        /** @var array<int> */
                        public array $items = [];

                        public function keep(int &...$i): void {
                            $this->items = $i;
                        }
                    }

                    $x = 5;
                    $y = 5;
                    (new A())->keep($x, $y);
                    $y = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:21',
            ],
            'referenceKeptInAPromotedPropertyLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public int &$i) {}
                    }

                    $x = 5;
                    $a = new A(i: $x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'referenceKeptByAnOverloadedMethodLimitsTheVariable' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;

                        /**
                         * @psalm-overload (int $i): void
                         * @psalm-overload (int $i, int $n): void
                         */
                        public function keep(int &$i, int $n = 0): void {
                            $this->i = &$i;
                        }
                    }

                    $x = 5;
                    (new A())->keep($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:21',
            ],
            'referenceKeptStillLimitsTheVariableAfterAnotherCall' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;

                        public function keep(int &$i): void {
                            $this->i = &$i;
                        }
                    }

                    /** @param int|string $i */
                    function read(&$i): void {
                        echo $i;
                    }

                    $x = 5;
                    (new A())->keep($x);
                    read($x);
                    $x = "a";',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:21',
            ],
            'byRefConstraintIsKeptAfterABranchThatReturnsBindsTheVariableElsewhere' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }

                    function f(bool $c, string $o): void {
                        $v = 5;
                        if ($c) {
                            fillInt($v);
                        } else {
                            $v = &$o;
                            return;
                        }
                        $v = "c";
                        echo $v;
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'byRefConstraintOfABranchThatThrowsIsKeptInACatch' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillString(string &$i): void { $i = "a"; $GLOBALS["string"] = &$i; }

                    function f(bool $c): void {
                        try {
                            if ($c) {
                                $v = 5;
                                fillInt($v);
                                throw new Exception();
                            }
                        } catch (Exception $e) {
                        }
                        $v = "c";
                        echo $v;
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'byRefConstraintOfABranchThatContinuesIsKept' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillString(string &$i): void { $i = "a"; $GLOBALS["string"] = &$i; }

                    function f(bool $c): void {
                        foreach ([1, 2] as $_) {
                            if ($c) {
                                $v = 5;
                                fillInt($v);
                                continue;
                            }
                            $v = "c";
                            echo $v;
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'byRefConstraintOfTheConditionOfAnIfThatReturnsIsKept' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillString(string &$i): void { $i = "a"; $GLOBALS["string"] = &$i; }

                    function test(int &$i): bool { $i = 1; $GLOBALS["int"] = &$i; return (bool) rand(0, 1); }

                    function f(): void {
                        $v = 5;
                        if (test($v)) {
                            return;
                        }
                        $v = "c";
                        echo $v;
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'byRefConstraintOfABranchThatReturnsWiderThanTheReferencedProperty' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillString(string &$i): void { $i = "a"; $GLOBALS["string"] = &$i; }

                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            if (rand(0, 1)) {
                                fillIntOrString($r);
                                return;
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'contradictoryReferenceConstraints' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        private $foo;

                        public function __construct(int &$foo) {
                            $this->foo = &$foo;
                        }
                    }

                    class B {
                        /** @var string */
                        private $bar;

                        public function __construct(string &$bar) {
                            $this->bar = &$bar;
                        }
                    }

                    if (rand(0, 1)) {
                        $v = 5;
                        $c = (new A($v)); // $v is constrained to an int
                    } else {
                        $v = "hello";
                        $c =  (new B($v)); // $v is constrained to a string
                    }

                    $v = 8;',
                'error_message' => 'ConflictingReferenceConstraint',
            ],
            'narrowestOfTwoByRefConstraintsIsKeptAfterAnIf' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; $GLOBALS["scalar"] = &$i; }

                    $v = 5;
                    fillInt($v);
                    if (rand(0, 1)) {
                        fillIntOrString($v);
                    }
                    $v = "b";',
                'error_message' => 'ReferenceConstraintViolation',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'narrowestOfTwoByRefConstraintsIsKeptAfterAnElseIf' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; $GLOBALS["scalar"] = &$i; }

                    $v = 5;
                    if (rand(0, 1)) {
                        fillInt($v);
                    } elseif (rand(0, 1)) {
                        fillIntOrString($v);
                    }
                    $v = "b";',
                'error_message' => 'ReferenceConstraintViolation',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'narrowestOfTwoByRefConstraintsIsKeptAfterAnElse' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; $GLOBALS["scalar"] = &$i; }

                    $v = 5;
                    if (rand(0, 1)) {
                        fillInt($v);
                    } else {
                        fillIntOrString($v);
                    }
                    $v = "b";',
                'error_message' => 'ReferenceConstraintViolation',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overlappingReferenceConstraintsConflict' => [
                'code' => '<?php
                    function fillIntOrString(int|string &$i): void { $i = "a"; $GLOBALS["scalar"] = &$i; }
                    function fillIntOrArray(int|array &$i): void { $i = []; $GLOBALS["array"] = &$i; }

                    $v = 5;
                    fillIntOrString($v);
                    if (rand(0, 1)) {
                        $v = 5;
                        fillIntOrArray($v);
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintOfAnIfWiderThanTheReferencedProperty' => [
                'code' => '<?php
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            if (rand(0, 1)) {
                                fillIntOrString($r);
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintOfAnElseIfWiderThanTheReferencedProperty' => [
                'code' => '<?php
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            if (rand(0, 1)) {
                                echo 1;
                            } elseif (rand(0, 1)) {
                                fillIntOrString($r);
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintOfAnElseWiderThanTheReferencedProperty' => [
                'code' => '<?php
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            if (rand(0, 1)) {
                                echo 1;
                            } else {
                                fillIntOrString($r);
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWiderThanTheReferencedPropertyAfterACallOfItsType' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            fillInt($r);
                            if (rand(0, 1)) {
                                fillIntOrString($r);
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWiderThanTheReferencedPropertyAfterAnIfOfItsType' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            if (rand(0, 1)) {
                                fillInt($r);
                            }
                            if (rand(0, 1)) {
                                fillIntOrString($r);
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintOfAnElseWiderThanTheReferencedPropertyAfterAnIfOfItsType' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; }
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            if (rand(0, 1)) {
                                fillInt($r);
                            } else {
                                fillIntOrString($r);
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWiderThanTheReferencedPropertyAfterANarrowerOne' => [
                'code' => '<?php
                    function fillInt(int &$i): void { $i = 1; }
                    function fillScalar(int|string|bool &$i): void { $i = true; }

                    class A {
                        public int|string $foo = 1;

                        public function f(): void {
                            $r = &$this->foo;
                            if (is_int($r)) {
                                fillInt($r);
                            }
                            if (rand(0, 1)) {
                                fillScalar($r);
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWiderThanTheItemsOfTheIteratedProperty' => [
                'code' => '<?php
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        /** @var list<int> */
                        public array $items = [1];

                        public function f(): void {
                            foreach ($this->items as &$item) {
                                if (rand(0, 1)) {
                                    fillIntOrString($item);
                                }
                            }
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWiderThanTheDeclaredTypeOfAStaticVariable' => [
                'code' => '<?php
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    function f(): void {
                        /** @var int */
                        static $s = 1;
                        if (rand(0, 1)) {
                            fillIntOrString($s);
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWiderThanTheDeclaredTypeOfAGlobal' => [
                'code' => '<?php
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    function f(): void {
                        /** @var int $g */
                        global $g;
                        if (rand(0, 1)) {
                            fillIntOrString($g);
                        }
                    }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefConstraintWiderThanThePropertyReferencedOnOnePath' => [
                'code' => '<?php
                    function fillIntOrString(int|string &$i): void { $i = "a"; }

                    class A {
                        public int $foo = 1;

                        public function f(): void {
                            $s = 1;
                            $r = &$s;
                            fillInt($r);
                            if (rand(0, 1)) {
                                $r = &$this->foo;
                            }
                            if (rand(0, 1)) {
                                fillIntOrString($r);
                            }
                        }
                    }
                    function fillInt(int &$i): void { $i = 1; $GLOBALS["int"] = &$i; }',
                'error_message' => 'ConflictingReferenceConstraint',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'invalidDocblockForBadAnnotation' => [
                'code' => '<?php
                    /**
                     * @param-out array<a(),bool> $ar
                     */
                    function foo(array &$ar) : void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'preventTernaryPassedByReference' => [
                'code' => '<?php
                    /**
                     * @param string $p
                     */
                    function b(&$p): string {
                        return $p;
                    }

                    function main(bool $a, string $b, string $c): void {
                        b($a ? $b : $c);
                    }',
                'error_message' => 'InvalidPassByReference',
            ],
            'referenceToTypedArrayConstrainsAssignment' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var list<int> */
                        public array $arr = [];

                        public function __construct()
                        {
                            assert(isset($this->arr[0]));
                            $int = &$this->arr[0];
                            $int = (string) $int;
                        }
                    }
                ',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'referenceToTypedArrayConstrainsAssignmentWithNullReferenceInitialization' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var list<int> */
                        public array $arr = [];

                        public function __construct()
                        {
                            $int = &$this->arr[0]; // If $this->arr[0] isn\'t set, this will set it to null.
                        }
                    }
                ',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
            ],
            'referenceToPropertyConstrainsAssignment' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                    }

                    function f(A $a): void {
                        $x = &$a->i;
                        $x = "";
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'referenceToStaticPropertyConstrainsAssignment' => [
                'code' => '<?php
                    final class A {
                        public static int $i = 0;

                        public static function f(): void {
                            $x = &static::$i;
                            $x = "";
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'referenceBoundToAReferenceToPropertyConstrainsAssignment' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                    }

                    function f(A $a): void {
                        $x = &$a->i;
                        $y = &$x;
                        $y = "";
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'referenceToPropertyKeepsLiteralsOfItsDeclaredType' => [
                'code' => '<?php
                    final class A {
                        /** @var 1|2 */
                        public int $i = 1;
                    }

                    function f(A $a): void {
                        $x = &$a->i;
                        $x = 3;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - Variable $x is limited to values of type 1|2',
            ],
            'referenceToTemplatedPropertyConstrainsAssignment' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box<int> $box */
                    function f(Box $box): void {
                        $x = &$box->value;
                        $x = "";
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'referenceToPrivateSetPropertyNeedsWriteAccess' => [
                'code' => '<?php
                    final class A {
                        public private(set) int $i = 0;
                    }

                    function f(A $a): void {
                        $x = &$a->i;
                        echo $x;
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'referenceToPropertyPossiblyReboundToAnotherPropertyIsLimitedToBoth' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                        public string $s = "";
                    }

                    function f(A $a, bool $b): void {
                        $x = &$a->i;
                        if ($b) {
                            $x = &$a->s;
                        }
                        $x = 1.5;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - Variable $x is limited to values of type int|string because it is a reference to $a->i or $a->s',
            ],
            'constraintFromALaterBranchAfterAReferenceWasRebound' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                    }

                    function takesInt(int &$i): void { $GLOBALS["kept"] = &$i; }

                    function f(A $a, bool $b, bool $c): void {
                        $x = &$a->i;
                        $s = 0;
                        if ($b) {
                            $x = &$s;
                        }
                        if ($c) {
                            takesInt($x);
                        }
                        $x = [];
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'constraintFromAnIfInAnElseifAfterAnEarlierBranchBoundTheVariable' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                    }

                    function takesInt(int &$i): void { $GLOBALS["kept"] = &$i; }

                    function f(A $a, bool $b, bool $c): void {
                        $x = 0;
                        if ($b) {
                            $x = &$a->i;
                        } elseif (rand(0, 1)) {
                            if ($c) {
                                takesInt($x);
                            }
                            $x = [];
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29',
            ],
            'constraintFromAnIfInALoopInAnElseAfterAnEarlierBranchBoundTheVariable' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                    }

                    function takesInt(int &$i): void { $GLOBALS["kept"] = &$i; }

                    /** @param list<int> $list */
                    function f(A $a, bool $b, array $list): void {
                        $x = 0;
                        if ($b) {
                            $x = &$a->i;
                        } else {
                            foreach ($list as $item) {
                                $x = 0;
                                if ($item > 0) {
                                    takesInt($x);
                                }
                                $x = [];
                            }
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:33',
            ],
            'constraintFromAnIfInAClosureInAnElseAfterAnEarlierBranchBoundTheVariable' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                    }

                    function takesInt(int &$i): void { $GLOBALS["kept"] = &$i; }

                    function f(A $a, bool $b): void {
                        $x = 0;
                        if ($b) {
                            $x = &$a->i;
                        } else {
                            $fn = function (bool $c): void {
                                $x = 0;
                                if ($c) {
                                    takesInt($x);
                                }
                                $x = [];
                            };
                            $fn(true);
                        }
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:33',
            ],
            'referenceToPropertyReboundToTheSamePropertyInNestedBranchesNamesItOnce' => [
                'code' => '<?php
                    final class A {
                        public int $i = 0;
                        public string $s = "";
                    }

                    function f(A $a, bool $b, bool $c): void {
                        $x = &$a->i;
                        if ($b) {
                            if ($c) {
                                $x = &$a->i;
                            } else {
                                $x = &$a->s;
                            }
                        }
                        $x = 1.5;
                    }',
                'error_message' => 'because it is a reference to $a->i or $a->s, float',
            ],
            'arrayItemBoundToPropertyStaysUnsupported' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public array $ints = [];
                    }

                    /** @param array<array-key, mixed> $arr */
                    function f(array $arr, A $a): void {
                        $arr["k"] = &$a->ints;
                        $arr["k"] = "s";
                    }',
                'error_message' => 'UnsupportedPropertyReferenceUsage',
            ],
            'referenceToShapeItemConstrainsAssignment' => [
                'code' => '<?php
                    final class A {
                        /** @var array{a: int, b: string} */
                        public array $shape = ["a" => 1, "b" => ""];
                    }

                    function f(A $a): void {
                        $x = &$a->shape["a"];
                        $x = "";
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
        ];
    }

    public function testAByRefParamWhoseOutTypeReadsALaterParamIsCheckedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @template TFlags as int
                 * @param TFlags $flags
                 * @param-out (TFlags is 256 ? "M256" : "M0") $matches
                 */
                function before2(mixed &$matches = [], int $flags = 0): void {}

                final class D {
                    public int $i = 0;

                    public function go(): void {
                        before2($this->i, 256);
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $types[] = $issue->type;
        }

        $this->assertSame(['InvalidPropertyAssignmentValue'], $types);
    }
}
