<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\Test;
use Psalm\Context;
use Psalm\Internal\MethodIdentifier;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class DocblockInheritanceTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    #[Test]
    public function aMethodOfAReflectedNativeClassInCallMapKeepsItsNativeParameterTypes(): void
    {
        $this->addFile('somefile.php', '<?php (new Phar("/tmp/a.phar"))->offsetExists("a");');
        $this->analyzeFile('somefile.php', new Context());

        $storage = $this->project_analyzer->getCodebase()->methods->getStorage(
            new MethodIdentifier('Phar', 'offsetexists'),
        );

        self::assertSame('string', $storage->params[0]->type?->getId());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'anInheritedParameterTypeBringsTheTemplatesOfTheOverriddenMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @return list<mixed>
                         */
                        #[Override]
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    $list = (new Q())->wrap(1, [2]);
                    $closure = (new Q())->wrap(...);
                    $of_closure = $closure("a", []);',
                'assertions' => [
                    '$list' => 'list<mixed>',
                    '$of_closure' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeBringsTheTemplatesOfTheOverriddenStaticMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public static function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @return list<mixed>
                         */
                        #[Override]
                        public static function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    $list = Q::wrap(1, [2]);',
                'assertions' => [
                    '$list' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeBringsTheTemplatesOfTheMethodOverriddenByATrait' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    trait Wraps {
                        /** @return list<mixed> */
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    class Q implements P {
                        use Wraps;
                    }

                    final class R extends Q {}

                    $list = (new R())->wrap(1, [2]);',
                'assertions' => [
                    '$list' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeBringsTheTemplatesBoundedByThoseOfTheClass' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    /** @template C of object */
                    abstract class P {
                        /**
                         * @template T of C
                         * @param C $object
                         * @param T $other
                         * @return C
                         */
                        abstract public function pick(object $object, object $other): object;
                    }

                    /**
                     * @template D of object
                     * @extends P<D>
                     */
                    class Q extends P {
                        /** @return D */
                        #[Override]
                        public function pick(object $object, object $other): object {
                            return $other;
                        }
                    }

                    /** @param Q<A> $q */
                    function pick(Q $q): void {
                        $picked = $q->pick(new A(), new B());
                        /** @psalm-check-type-exact $picked = A */
                        echo $picked::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aByReferenceParameterInheritsItsTypeWithTheTemplatesOfTheOverriddenMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param array<array-key, T> $array
                         * @param-out list<T> $array
                         */
                        public function listOf(array &$array): void;
                    }

                    final class Q implements P {
                        /** @return void */
                        #[Override]
                        public function listOf(array &$array): void {
                            $array = array_values($array);
                        }
                    }

                    $array = ["a" => 1];
                    (new Q())->listOf($array);',
                'assertions' => [
                    '$array===' => 'list<1>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'theParameterOfAnOverrideOfAnOverrideInheritsItsTypeWithTheTemplatesOfTheFirstMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param array<array-key, T> $array
                         * @param-out list<T> $array
                         */
                        public function listOf(array &$array): void;
                    }

                    class Q implements P {
                        /** @return void */
                        #[Override]
                        public function listOf(array &$array): void {
                            $array = array_values($array);
                        }
                    }

                    final class R extends Q {
                        /** @return void */
                        #[Override]
                        public function listOf(array &$array): void {
                            $array = array_values($array);
                        }
                    }

                    trait Lists {
                        /** @return void */
                        public function listOf(array &$array): void {
                            $array = array_values($array);
                        }
                    }

                    final class S implements P {
                        use Lists;
                    }

                    $array = ["a" => 1];
                    (new R())->listOf($array);
                    $ofTrait = ["a" => 2];
                    (new S())->listOf($ofTrait);',
                'assertions' => [
                    '$array===' => 'list<1>',
                    '$ofTrait===' => 'list<2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aMethodWithoutDocblockInheritsTheTypeOfItsByReferenceParameter' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param-out list<T> $value
                         * @return T
                         */
                        public function wrap(&$value);
                    }

                    final class Q implements P {
                        #[Override]
                        public function wrap(&$value) {
                            $result = $value;
                            $value = [$value];
                            return $result;
                        }
                    }

                    $value = 1;
                    $result = (new Q())->wrap($value);',
                'assertions' => [
                    '$value===' => 'list<1>',
                    '$result===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aVariadicParameterDoesNotInheritTheTypeOfTheFirstParameterItReplaces' => [
                'code' => '<?php
                    class Mailer {
                        /**
                         * @param non-empty-string $to
                         * @param list<string> $lines
                         */
                        public function send($to, $lines): void {}

                        /** @param-out string $a */
                        public function read(int &$a, array &$b): void {
                            $a = "a";
                        }
                    }

                    final class LoggingMailer extends Mailer {
                        /** @psalm-suppress MissingParamType */
                        #[Override]
                        public function send(...$args): void {}

                        /** @psalm-suppress MissingParamType */
                        #[Override]
                        public function read(&...$args): void {}
                    }

                    (new LoggingMailer())->send("a", ["b"]);
                    $a = 1;
                    $b = [];
                    (new LoggingMailer())->read($a, $b);',
                'assertions' => [
                    '$b' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.3',
            ],
            'aVariadicParameterDoesNotInheritTheTypeAnAncestorGivesToOneOfTheParametersItReplaces' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param string $a
                         * @param-out string $a
                         */
                        public function f(&$a): void;
                    }

                    class A implements I {
                        /**
                         * @param string $a
                         * @param-out string $a
                         * @param int $b
                         */
                        #[Override]
                        public function f(&$a, &$b = 0): void {}
                    }

                    final class B extends A {
                        /** @psalm-suppress MissingParamType */
                        #[Override]
                        public function f(&...$args): void {}
                    }

                    $a = "a";
                    $b = 1;
                    (new B())->f($a, $b);',
                'assertions' => [
                    '$b' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.3',
            ],
            'aVariadicParameterReplacingParametersOfDifferentTypesBindsTheTemplateOfTheFirstOne' => [
                'code' => '<?php
                    class Foo {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @param int $n
                         * @return T
                         */
                        public function make($class, $n = 0);

                        /**
                         * @template T
                         * @param T $value
                         * @param int $n
                         * @return T
                         */
                        public function id($value, $n = 0);

                        /**
                         * @param ?string $id
                         * @param int $n
                         * @return ($id is null ? list<string> : string)
                         */
                        public function find($id, $n = 0);
                    }

                    abstract class Q implements P {
                        #[Override]
                        abstract public function make(...$args);

                        #[Override]
                        abstract public function id(...$args);

                        #[Override]
                        abstract public function find(...$args);
                    }

                    /** @return array{Foo, string, string} */
                    function f(Q $q): array {
                        $made = $q->make(Foo::class);
                        /** @psalm-check-type-exact $made = Foo */
                        $id = $q->id("x");
                        /** @psalm-check-type-exact $id = "x" */
                        $found = $q->find("x");
                        /** @psalm-check-type-exact $found = string */
                        return [$made, $id, $found];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aVariadicParameterInheritsTheTypeOfAVariadicParameter' => [
                'code' => '<?php
                    class P {
                        /** @param list<int> ...$lists */
                        public function f(array ...$lists): void {}
                    }

                    final class Q extends P {
                        #[Override]
                        public function f(array ...$lists): void {
                            foreach ($lists as $list) {
                                /** @psalm-check-type-exact $list = list<int> */
                                echo count($list);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aVariadicParameterInheritsTheTypeOfTheParametersOfTheSameTypeItReplaces' => [
                'code' => '<?php
                    class P {
                        /** @param list<int> $list */
                        public function last(int $i, array $list): void {}

                        /**
                         * @param non-empty-string $a
                         * @param non-empty-string $b
                         */
                        public function all(string $a, string $b): void {}
                    }

                    final class Q extends P {
                        #[Override]
                        public function last(int $i, array ...$lists): void {
                            foreach ($lists as $list) {
                                /** @psalm-check-type-exact $list = list<int> */
                                echo count($list);
                            }
                        }

                        #[Override]
                        public function all(string ...$strings): void {
                            foreach ($strings as $string) {
                                /** @psalm-check-type-exact $string = non-empty-string */
                                echo $string;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anOverrideKeepsTheNativeTypeItAddsToAConditionalReturnTypeParameter' => [
                'code' => '<?php
                    class D {
                        /** @param positive-int $x */
                        public function f(int $x, string $y): void {}
                    }

                    interface I {
                        /**
                         * @param string $y
                         * @return ($x is int ? void : void)
                         */
                        public function f(int|string $x, string $y);
                    }

                    final class E extends D implements I {
                        #[Override]
                        public function f(int|string $x, string $y): void {
                            /** @psalm-check-type-exact $x = int<1, max>|string */
                            echo $x;
                        }
                    }

                    (new E())->f("a", "b");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeAcceptsTheDefaultValueOfTheOverride' => [
                'code' => '<?php
                    class P {
                        /** @param string $name */
                        public function name($name): void {}

                        /** @param positive-int $limit */
                        public function limit(int $limit): void {}

                        /** @param positive-int $limit */
                        public function constantLimit(int $limit): void {}

                        /** @param array{a: int} $options */
                        public function options(array $options): void {}

                        /** @param float $ratio */
                        public function ratio($ratio): void {}
                    }

                    final class Q extends P {
                        private const NO_LIMIT = -1;

                        #[Override]
                        public function name($name = null): void {
                            /** @psalm-check-type-exact $name = string|null */
                            echo $name === null ? "none" : $name;
                        }

                        #[Override]
                        public function limit(int $limit = 0): void {
                            /** @psalm-check-type-exact $limit = int<0, max> */
                            echo $limit === 0 ? "all" : $limit;
                        }

                        #[Override]
                        public function constantLimit(int $limit = self::NO_LIMIT): void {
                            echo $limit === -1 ? "all" : $limit;
                        }

                        #[Override]
                        public function options(array $options = []): void {
                            echo $options["a"] ?? 0;
                        }

                        #[Override]
                        public function ratio($ratio = 1): void {
                            /** @psalm-check-type-exact $ratio = float */
                            echo $ratio;
                        }
                    }

                    (new Q())->name(null);
                    (new Q())->limit(0);
                    (new Q())->constantLimit(-1);
                    (new Q())->options([]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeNamingATemplateAcceptsTheDefaultValueOfTheOverride' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T of object
                         * @param T $value
                         * @return T
                         */
                        public function bounded($value);

                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public function unbounded($value);
                    }

                    final class Q implements P {
                        #[Override]
                        public function bounded($value = null) {
                            return $value ?? throw new Exception();
                        }

                        #[Override]
                        public function unbounded($value = null) {
                            return $value;
                        }
                    }

                    (new Q())->bounded(null);
                    $bounded = (new Q())->bounded(new ArrayIterator([1]));
                    $unbounded = (new Q())->unbounded(null);',
                'assertions' => [
                    '$bounded' => 'ArrayIterator[pure]<int, int>',
                    '$unbounded' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aDefaultValueTheTemplateAcceptsIsNotAddedToTheInheritedParameterType' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public function unbounded($value);

                        /**
                         * @template T of int|string
                         * @param T $value
                         * @return T
                         */
                        public function bounded($value);

                        /** @return ($many is true ? list<string> : string) */
                        public function find(bool $many = false);
                    }

                    final class Q implements P {
                        #[Override]
                        public function unbounded($value = false) {
                            return $value;
                        }

                        #[Override]
                        public function bounded($value = 0) {
                            return $value;
                        }

                        #[Override]
                        public function find(bool $many = false) {
                            return $many ? ["a"] : "a";
                        }
                    }

                    $unbounded = (new Q())->unbounded("a");
                    $bounded = (new Q())->bounded("a");
                    $found = (new Q())->find();',
                'assertions' => [
                    '$unbounded===' => "'a'",
                    '$bounded===' => "'a'",
                    '$found' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aByReferenceParameterInheritsTheOnlyOutTypeWhateverTheOrderOfTheInterfaces' => [
                'code' => '<?php
                    interface I1 {
                        /** @param list<int> $list */
                        public function f(array &$list): void;
                    }

                    interface I2 {
                        /**
                         * @param list<int> $list
                         * @param-out list<string> $list
                         */
                        public function f(array &$list): void;
                    }

                    final class A implements I1, I2 {
                        #[Override]
                        public function f(array &$list): void {
                            $list = ["x"];
                        }
                    }

                    final class B implements I2, I1 {
                        #[Override]
                        public function f(array &$list): void {
                            $list = ["x"];
                        }
                    }

                    $a = [1];
                    (new A())->f($a);
                    $b = [1];
                    (new B())->f($b);',
                'assertions' => [
                    '$a' => 'list<string>',
                    '$b' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aGenericObjectInTheDefaultValueDoesNotWidenTheInheritedParameterType' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    class P {
                        /** @param Box<int> $box */
                        public function box(Box $box): void {}

                        /** @param list<Box<int>> $boxes */
                        public function boxes(array $boxes): void {}
                    }

                    final class Q extends P {
                        #[Override]
                        public function box(Box $box = new Box(1)): void {
                            /** @psalm-check-type-exact $box = Box<int> */
                            echo $box->value;
                        }

                        #[Override]
                        public function boxes(array $boxes = [new Box(1)]): void {
                            /** @psalm-check-type-exact $boxes = list<Box<int>> */
                            echo count($boxes);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aDefaultValueIsComparedWithTheBoundOfTheRedeclaredTemplate' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T of object
                         * @param T $value
                         * @return T
                         */
                        public function f($value);
                    }

                    final class Q implements P {
                        /**
                         * @template T
                         * @return T
                         */
                        #[Override]
                        public function f($value = null) {
                            return $value;
                        }
                    }

                    function g(?string $s): ?string {
                        $f = (new Q())->f($s);
                        /** @psalm-check-type-exact $f = string|null */
                        return $f;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aVariadicByReferenceParameterInheritsTheTypeAndTheOutTypeSeparately' => [
                'code' => '<?php
                    class P {
                        /**
                         * @param list<int> $a
                         * @param list<int> $b
                         * @param-out string $b
                         */
                        public function sameType(array &$a, array &$b): void {
                            $b = "b";
                        }

                        /**
                         * @param int $a
                         * @param-out string $a
                         * @param list<int> $b
                         * @param-out string $b
                         */
                        public function sameOutType(&$a, &$b): void {
                            $a = "a";
                            $b = "b";
                        }
                    }

                    final class Q extends P {
                        #[Override]
                        public function sameType(array &...$lists): void {
                            foreach ($lists as $list) {
                                /** @psalm-check-type-exact $list = list<int> */
                                echo count($list);
                            }
                        }

                        /** @psalm-suppress MissingParamType */
                        #[Override]
                        public function sameOutType(&...$args): void {}
                    }

                    $a = 1;
                    $b = [1];
                    (new Q())->sameOutType($a, $b);',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aByReferenceParameterInheritsTheOutTypeOfTheNearestMethodDocumentingIt' => [
                'code' => '<?php
                    interface I {
                        /** @param list<int> $list */
                        public function f(array &$list): void;

                        /**
                         * @param list<int> $list
                         * @param-out list<string> $list
                         */
                        public function g(array &$list): void;
                    }

                    class A implements I {
                        /** @param-out list<string> $list */
                        #[Override]
                        public function f(array &$list): void {
                            $list = ["x"];
                        }

                        /** @param list<int> $list */
                        #[Override]
                        public function g(array &$list): void {}
                    }

                    final class B extends A {
                        #[Override]
                        public function f(array &$list): void {
                            $list = ["y"];
                        }

                        #[Override]
                        public function g(array &$list): void {}
                    }

                    $f = [1];
                    (new B())->f($f);
                    $g = [1];
                    (new B())->g($g);',
                'assertions' => [
                    '$f' => 'list<string>',
                    '$g' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'theInheritedReturnTypeHasTheTemplateTheOverrideRedeclares' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $list
                         * @return T
                         */
                        public function first($value, array $list);
                    }

                    final class AllParams implements P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $list
                         */
                        #[Override]
                        public function first($value, array $list) {
                            return $value;
                        }
                    }

                    final class OneParam implements P {
                        /**
                         * @template T
                         * @param T $value
                         */
                        #[Override]
                        public function first($value, array $list) {
                            return $value;
                        }
                    }

                    final class OtherParam implements P {
                        /** @param list<mixed> $list */
                        #[Override]
                        public function first($value, array $list) {
                            return $value;
                        }
                    }

                    $all = (new AllParams())->first("a", [1]);
                    $one = (new OneParam())->first("a", [1]);
                    $other = (new OtherParam())->first("a", [1]);',
                'assertions' => [
                    '$all===' => "'a'|1",
                    '$one===' => "'a'|1",
                    '$other===' => "'a'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aConditionalReturnTypeOnAParameterOfATemplateOfTheMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T as bool
                         * @param T $many
                         * @return (T is true ? string : array)
                         */
                        public function find(bool $many = true);
                    }

                    final class Q implements P {
                        /** @return ($many is true ? string : list<string>) */
                        #[Override]
                        public function find(bool $many = true): string|array {
                            return $many ? "a" : ["a"];
                        }
                    }

                    final class R implements P {
                        /**
                         * @template T as bool
                         * @param T $many
                         * @return ($many is true ? string : list<string>)
                         */
                        #[Override]
                        public function find(bool $many = true): string|array {
                            return $many ? "a" : ["a"];
                        }
                    }

                    $q = (new Q())->find(false);
                    $r = (new R())->find(false);',
                'assertions' => [
                    '$q===' => 'list<string>',
                    '$r===' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateIsTheOneOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return $this->make($class);
                        }
                    }

                    $a = (new Q())->make(A::class);
                    $b = (new Q())->make(B::class);',
                'assertions' => [
                    '$a===' => 'A',
                    '$b===' => 'B',
                ],
                'ignored_issues' => ['InfiniteRecursion'],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateWithAWiderBoundIsTheOneOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return $this->make($class);
                        }
                    }

                    $b = (new Q())->make(B::class);',
                'assertions' => [
                    '$b===' => 'B',
                ],
                'ignored_issues' => ['InfiniteRecursion'],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateIsTheOneOfTheParametersTheOverrideDocumentsToo' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @template T
                         * @param T $value
                         * @return list<T>
                         */
                        #[Override]
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    $list = (new Q())->wrap(1, [2]);',
                'assertions' => [
                    '$list===' => 'list<1|2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'theClosureOfAMethodWithARedeclaredTemplateInfersIt' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @template T
                         * @return list<T>
                         */
                        #[Override]
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    $closure = (new Q())->wrap(...);
                    $list = $closure(1, [2]);',
                'assertions' => [
                    '$list===' => 'list<1|2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateBoundedByAnotherIsTheOneOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    interface P {
                        /**
                         * @template T of object
                         * @template U of T
                         * @param Box<T> $box
                         * @param U $object
                         * @return U
                         */
                        public function put(Box $box, object $object): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @template U of T
                         * @return U
                         */
                        #[Override]
                        public function put(Box $box, object $object): object {
                            return $object;
                        }
                    }

                    $b = (new Q())->put(new Box(new A()), new B());',
                'assertions' => [
                    '$b===' => 'B',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateDocumentedForAnotherParameterIsNotTheOneOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    interface P {
                        /**
                         * @template T of object
                         * @template U of object
                         * @param Box<U> $first
                         * @param Box<T> $second
                         */
                        public function put(Box $first, Box $second): void;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @param Box<T> $first
                         * @return void
                         */
                        #[Override]
                        public function put(Box $first, Box $second): void {}
                    }

                    (new Q())->put(new Box(new A()), new Box(new B()));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritParentReturnDocbblock' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @return int[]
                         */
                        public function doFoo() {
                            return [1, 2, 3];
                        }
                    }

                    class Bar extends Foo {
                        public function doFoo(): array {
                            return [4, 5, 6];
                        }
                    }

                    $b = (new Bar)->doFoo();',
                'assertions' => [
                    '$b' => 'array<array-key, int>',
                ],
            ],
            'inheritedSelfAnnotation' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param self $i
                         * @return self
                         */
                        function foo(self $i) : self;
                    }

                    class C implements I {
                        public function foo(I $i) : I {
                            return $i;
                        }
                    }

                    function takeI(I $i) : I {
                        return (new C)->foo($i);
                    }',
            ],
            'inheritTwice' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @return string[]
                         */
                        public function aa() {
                            return [];
                        }
                    }

                    class Bar extends Foo {
                        public function aa() {
                            return [];
                        }
                    }

                    class Baz extends Bar {
                        public function aa() {
                            return [];
                        }
                    }',
            ],
            'inheritTwiceWithArrayType' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @return string[]
                         */
                        public function aa() : array {
                            return [];
                        }
                    }

                    class Bar extends Foo {
                        public function aa() : array {
                            return [];
                        }
                    }

                    class Baz extends Bar {
                        public function aa() : array {
                            return [];
                        }
                    }',
            ],
            'inheritCorrectReturnTypeOnInterface' => [
                'code' => '<?php
                    interface A {
                        /**
                         * @return A
                         */
                        public function map(): A;
                    }

                    interface B extends A {
                        /**
                         * @return B
                         */
                        public function map(): A;
                    }

                    function takesB(B $f) : B {
                        return $f->map();
                    }',
            ],
            'inheritCorrectReturnTypeOnClass' => [
                'code' => '<?php
                    interface A {
                        /**
                         * @return A
                         */
                        public function map(): A;
                    }

                    interface B extends A {
                        /**
                         * @return B
                         */
                        public function map(): A;
                    }

                    class F implements B {
                        public function map(): A {
                            return new F();
                        }
                    }

                    function takesF(F $f) : B {
                        return $f->map();
                    }',
            ],
            'inheritCorrectParamOnTypeChange' => [
                'code' => '<?php
                    class A
                    {
                        /** @param array<int, int>|int $className */
                        public function a(array|int $className): int
                        {
                            return 0;
                        }
                    }

                    class B extends A
                    {
                        /** @param array<int, int>|int|bool $className */
                        public function a(array|int|bool $className): int
                        {
                            return 0;
                        }
                    }

                    print_r((new A)->a(1));
                    print_r((new B)->a(true));
                    ',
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
            'anOverrideMayNotWriteAnotherClassThanTheTemplateOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    interface P {
                        /**
                         * @template T of object
                         * @param Box<T> $box
                         */
                        public function write(Box $box): void;
                    }

                    final class Q implements P {
                        /**
                         * @return void
                         */
                        #[Override]
                        public function write(Box $box): void {
                            $box->value = new B();
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideMayNotWriteAnotherClassThanTheTemplateItRedeclares' => [
                'code' => '<?php
                    class A {}

                    final class B {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    interface P {
                        /**
                         * @template T of object
                         * @param Box<T> $box
                         */
                        public function write(Box $box): void;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @return void
                         */
                        #[Override]
                        public function write(Box $box): void {
                            $box->value = new B();
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideMayNotCallACallableOfTheTemplateOfTheInheritedParameterTypeWithAnotherType' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param list<T> $list
                         * @param callable(T): bool $callback
                         * @return list<T>
                         */
                        public function filter(array $list, callable $callback): array;
                    }

                    final class Q implements P {
                        /** @return list<mixed> */
                        #[Override]
                        public function filter(array $list, callable $callback): array {
                            return $callback("a") ? $list : [];
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aCallableOfTheTemplateOfAnInheritedParameterTypeIsComparedWithTheOtherArguments' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param list<T> $list
                         * @param callable(T): bool $callback
                         * @return list<T>
                         */
                        public function filter(array $list, callable $callback): array;
                    }

                    final class Q implements P {
                        /** @return list<mixed> */
                        #[Override]
                        public function filter(array $list, callable $callback): array {
                            return array_values(array_filter($list, $callback));
                        }
                    }

                    (new Q())->filter([1, 2], fn(string $x): bool => $x !== "");',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:47 - Argument 2 of Q::filter expects callable',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anArgumentOutsideTheBoundOfTheTemplateOfAnInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B {}

                    interface P {
                        /**
                         * @template T of A
                         * @param T $value
                         * @param list<T> $more
                         */
                        public function wrap($value, array $more): void;
                    }

                    final class Q implements P {
                        /** @return void */
                        #[Override]
                        public function wrap($value, array $more): void {}
                    }

                    (new Q())->wrap(new B(), []);',
                'error_message' => 'expects A, but B provided',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideMayNotWriteAnotherTypeToTheByReferenceParameterOfTheInheritedType' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param array<array-key, T> $array
                         */
                        public function add(array &$array): void;
                    }

                    final class Q implements P {
                        /** @return void */
                        #[Override]
                        public function add(array &$array): void {
                            $array[] = "a";
                        }
                    }

                    $array = [1];
                    (new Q())->add($array);',
                'error_message' => 'ReferenceConstraintViolation',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideMayNotWriteAnotherTypeThanTheOneTheOverriddenMethodLeavesInTheParameter' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param array<array-key, T> $array
                         * @param-out list<T> $array
                         */
                        public function add(array &$array): void;
                    }

                    final class Q implements P {
                        /** @return void */
                        #[Override]
                        public function add(array &$array): void {
                            $array[] = "a";
                        }
                    }

                    $array = [1];
                    (new Q())->add($array);',
                'error_message' => 'ReferenceConstraintViolation',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateWithANarrowerBoundNarrowsTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of A
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return $this->make($class);
                        }
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateDoesNotMakeTheCodeAfterACallUnreachable' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return $this->make($class);
                        }
                    }

                    (new Q())->make(A::class);
                    strlen(1.5);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideReturningAnotherTypeThanTheTemplateItRedeclares' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return new B();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aTemplateTheOverrideDoesNotDeclareIsNotInItsDocblock' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @return list<T>
                         */
                        #[Override]
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => ['ImplementedReturnTypeMismatch'],
                'php_version' => '8.3',
            ],
            'automaticInheritDoc' => [
                'code' => '<?php
                    class Y {
                        /**
                         * @param string[] $arr
                         */
                        public function boo(array $arr) : void {}
                    }

                    class X extends Y {
                        public function boo(array $arr) : void {}
                    }

                    (new X())->boo([1, 2]);',
                'error_message' => 'InvalidArgument',
            ],
            'aParameterInheritsTheTypeOfTheVariadicParameterTakingItsArgument' => [
                'code' => '<?php
                    class P {
                        /** @param list<int> ...$lists */
                        public function f(array ...$lists): void {}
                    }

                    final class Q extends P {
                        #[Override]
                        public function f(array $first = [], array ...$lists): void {}
                    }

                    (new Q())->f([1], ["a"]);',
                'error_message' => 'Argument 2 of Q::f expects list<int>, but list',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeOnlyAcceptsTheDefaultValueOfTheOverrideBesides' => [
                'code' => '<?php
                    class P {
                        /** @param positive-int $limit */
                        public function limit(int $limit): void {}
                    }

                    final class Q extends P {
                        #[Override]
                        public function limit(int $limit = 0): void {}
                    }

                    (new Q())->limit(-1);',
                'error_message' => 'Argument 1 of Q::limit expects int<0, max>, but -1 provided',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aDefaultValueNamingACircularConstantIsNotAddedToTheInheritedParameterType' => [
                'code' => '<?php
                    class P {
                        /** @param positive-int $limit */
                        public function limit(int $limit): void {}
                    }

                    final class Q extends P {
                        private const A = self::B;
                        private const B = self::A;

                        #[Override]
                        public function limit(int $limit = self::A): void {}
                    }

                    (new Q())->limit(0);',
                'error_message' => 'Argument 1 of Q::limit expects int<1, max>, but 0 provided',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aParameterInheritsTheTypeASharedAncestorInheritsWhateverTheOrderOfTheClasses' => [
                'code' => '<?php
                    final class C implements L, R {
                        #[Override]
                        public function m(int $x): void {}
                    }

                    interface L extends B {
                        #[Override]
                        public function m(int $x): void;
                    }

                    interface R extends B {
                        #[Override]
                        public function m(int $x): void;
                    }

                    interface B extends A {
                        /**
                         * @template T of int<1, 5>
                         * @return void
                         */
                        #[Override]
                        public function m(int $x): void;
                    }

                    interface A {
                        /**
                         * @template T of int
                         * @param T $x
                         */
                        public function m(int $x): void;
                    }

                    (new C())->m(0);',
                'error_message' => 'Argument 1 of C::m expects int<1, 5>, but 0 provided',
                'error_levels' => ['MoreSpecificImplementedParamType'],
                'php_version' => '8.3',
            ],
            'aParameterOfAStubbedMethodInCallMapInheritsTheTypeOfTheInterfaceItImplements' => [
                'code' => '<?php
                    function f(DOMDocument $document): void {
                        $document->append(new stdClass());
                    }',
                'error_message' => 'Argument 1 of DOMDocument::append expects DOMNode|string',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aReturnTypeIsInheritedThroughTheTemplateOfAnOverrideWhoseDocblockOnlyDocumentsOtherParameters' => [
                'code' => '<?php
                    class Foo {}

                    interface P {
                        /**
                         * @template T of object
                         * @return T
                         */
                        public function make();
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @param int $n
                         */
                        #[Override]
                        public function make(int $n = 0) {
                            return new Foo();
                        }
                    }',
                'error_message' => "The inferred type 'Foo' does not match the declared return type 'T:fn-q::make as object' for Q::make",
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aParameterInheritsTheTypeItsDocumentingMethodInheritsWhateverTheOrderOfTheClasses' => [
                'code' => '<?php
                    final class C extends B {
                        #[Override]
                        public function m(int $x): void {}
                    }

                    class B extends A {
                        /**
                         * @template T of int<1, 5>
                         * @return void
                         */
                        #[Override]
                        public function m(int $x): void {}
                    }

                    abstract class A {
                        /**
                         * @template T of int
                         * @param T $x
                         */
                        public function m(int $x): void {}
                    }

                    (new C())->m(0);',
                'error_message' => 'Argument 1 of C::m expects int<1, 5>, but 0 provided',
                'error_levels' => ['MoreSpecificImplementedParamType'],
                'php_version' => '8.3',
            ],
        ];
    }
}
