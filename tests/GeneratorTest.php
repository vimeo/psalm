<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class GeneratorTest extends TestCase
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
            'theValueOfAYieldIsWhatIsSentToTheGenerator' => [
                'code' => '<?php
                    $f = fn() => yield 1;

                    function noDeclaredGenerator() {
                        $x = yield 1;
                        /** @psalm-check-type-exact $x = mixed */;
                    }

                    /** @return Generator<int, int, string, void> */
                    function sendsString(): Generator {
                        $x = yield 1;
                        /** @psalm-check-type-exact $x = string */;
                    }

                    /** @return Generator<int, int, void, void> */
                    function sendsNothing(): Generator {
                        $x = yield 1;
                        /** @psalm-check-type-exact $x = null */;
                    }',
                'assertions' => [
                    '$f===' => 'Closure[pure]():Generator[pure]<int, 1, mixed, mixed>',
                ],
                'ignored_issues' => ['MissingReturnType', 'MissingClosureReturnType', 'MixedAssignment'],
            ],
            'varAnnotationOfAYieldSeesTheTemplatesOfTheFunction' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $data
                     * @return Generator<int, mixed, mixed, void>
                     */
                    function gen(array $data): Generator {
                        /** @psalm-suppress MixedAssignment */
                        $x = /** @var T $data */ yield $data;
                        /** @psalm-check-type $data = array<array-key, mixed> */;
                        echo (int) $x;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnnecessaryVarAnnotation'],
            ],
            'varAnnotationOfAYieldSeesTheTypeAliasesOfTheFile' => [
                'code' => '<?php
                    /**
                     * @psalm-type Pair = array{int, int}
                     */
                    final class Holder {
                        /** @return Generator<int, mixed, mixed, void> */
                        public function gen(): Generator {
                            $data = [1, 2];
                            /** @psalm-suppress MixedAssignment */
                            $x = /** @var Pair $data */ yield $data;
                            /** @psalm-check-type-exact $data = list{int, int} */;
                            echo (int) $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnnecessaryVarAnnotation'],
            ],
            'yieldFromOfAnOuterGeneratorWithoutASendTypeToAnInnerOneSentNull' => [
                'code' => '<?php
                    /** @return Generator<int, string, null, void> */
                    function lines(): Generator {
                        yield "a";
                    }

                    /** @return Generator<int, string> */
                    function allLines(): Generator {
                        yield from lines();
                    }

                    /** @return Generator<int, string, mixed, mixed> */
                    function allLinesWithMixedSend(): Generator {
                        yield from lines();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorWithoutASendTypeToAnInnerOneTakingNull' => [
                'code' => '<?php
                    /** @return Generator<int, string, ?int, void> */
                    function inner(): Generator {
                        yield "a";
                    }

                    /** @return Generator<int, string> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorWithANarrowerSendType' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return Generator<int, string, positive-int, void> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'yieldFromInAFunctionWithoutADeclaredReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    function outer() {
                        yield from inner();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'yieldFromForwardsTheSendTypeOfTheInnerGenerator' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x;
                    }

                    /** @return Generator<int, string, int, void> */
                    function outer(): Generator {
                        yield from inner();
                    }

                    /** @return Generator<int, string, int, string> */
                    function innerWithResult(): Generator {
                        $x = yield "a";
                        return (string) $x;
                    }

                    /** @return Generator<int, string, int, void> */
                    function outerWithResult(): Generator {
                        $result = yield from innerWithResult();
                        echo $result;
                    }',
            ],
            'generator' => [
                'code' => '<?php
                    /**
                     * @param  int  $start
                     * @param  int  $limit
                     * @param  int  $step
                     * @return Generator<int>
                     */
                    function xrange($start, $limit, $step = 1) {
                        for ($i = $start; $i <= $limit; $i += $step) {
                            yield $i;
                        }
                    }

                    $a = null;

                    /*
                     * Note that an array is never created or returned,
                     * which saves memory.
                     */
                    foreach (xrange(1, 9, 2) as $number) {
                        $a = $number;
                    }',
                'assertions' => [
                    '$a' => 'int|null',
                ],
            ],
            'generatorReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, stdClass> */
                    function g():Generator { yield new stdClass; }

                    $g = g();',
                'assertions' => [
                    '$g' => 'Generator<int, stdClass, mixed, mixed>',
                ],
            ],
            'generatorSend' => [
                'code' => '<?php
                    /** @return Generator<int, string, DateTimeInterface, void> */
                    function g(): Generator {
                        $date = yield 1 => "string";
                        $date->format("m");
                    }
                    g()->send(new \DateTime("now"));
                ',
            ],
            'generatorSendInvalidArgument' => [
                'code' => '<?php
                    /** @return Generator<int, string, DateTimeInterface, void> */
                    function g(): Generator {
                        yield 1 => "string";
                    }
                    g()->send(1);
                ',
                'assertions' => [],
                'ignored_issues' => ['InvalidArgument'],
            ],
            'generatorDelegation' => [
                'code' => '<?php
                    /**
                     * @return Generator<int, int, mixed, int>
                     */
                    function count_to_ten(): Generator {
                        yield 1;
                        yield 2;
                        yield from [3, 4];
                        yield from new ArrayIterator([5, 6]);
                        yield from seven_eight();
                        return yield from nine_ten();
                    }

                    /**
                     * @return Generator<int, int>
                     */
                    function seven_eight(): Generator {
                        yield 7;
                        yield from eight();
                    }

                    /**
                     * @return Generator<int,int>
                     */
                    function eight(): Generator {
                        yield 8;
                    }

                    /**
                     * @return Generator<int,int, mixed, int>
                     */
                    function nine_ten(): Generator {
                        yield 9;
                        return 10;
                    }

                    $gen = count_to_ten();
                    foreach ($gen as $num) {
                        echo "$num ";
                    }
                    $gen2 = $gen->getReturn();',
                'assertions' => [
                    '$gen' => 'Generator<int, int, mixed, int>',
                    '$gen2' => 'int',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'yieldFromArray' => [
                'code' => '<?php
                    /**
                     * @return Generator<int, int, mixed, void>
                     */
                    function Bar() : Generator {
                        yield from [1];
                    }',
            ],
            'generatorWithNestedYield' => [
                'code' => '<?php
                    function other_generator(): Generator {
                      yield "traffic";
                      return 1;
                    }
                    function foo(): Generator {
                      /** @var int */
                      $value = yield from other_generator();
                      var_export($value);
                    }',
            ],
            'generatorVoidReturn' => [
                'code' => '<?php
                    /**
                     * @return Generator
                     */
                    function generator2() : Generator {
                        if (rand(0,1)) {
                            return;
                        }
                        yield 2;
                    }',
            ],
            'returnType' => [
                'code' => '<?php
                    function takesInt(int $i) : void {
                        echo $i;
                    }

                    function takesString(string $s) : void {
                        echo $s;
                    }

                    /**
                     * @return Generator<int, string, mixed, int>
                     */
                    function other_generator() : Generator {
                        yield "traffic";
                        return 1;
                    }

                    /**
                     * @return Generator<int, string>
                     */
                    function foo() : Generator {
                        $a = yield from other_generator();
                        takesInt($a);
                    }

                    foreach (foo() as $s) {
                        takesString($s);
                    }',
            ],
            'returnTypeArr' => [
                'code' => '<?php
                    function foo() : Generator {
                        $result = yield from [2];
                        /** @psalm-check-type-exact $result = null */;
                    }
                    function foo2() : Generator {
                        $result = yield from [];
                        /** @psalm-check-type-exact $result = null */;
                    }',
            ],
            'expectNonNullableTypeWithYield' => [
                'code' => '<?php
                    function example() : Generator {
                        yield from [2];
                        return null;
                    }',
            ],
            'yieldFromIterable' => [
                'code' => '<?php
                    /**
                     * @param iterable<int, string> $s
                     * @return Generator<int, string>
                     */
                    function foo(iterable $s) : Traversable {
                        yield from $s;
                    }',
            ],
            'yieldWithReturn' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, int> */
                    function gen(): Generator {
                        yield 3 => "abc";

                        $foo = 4;

                        return $foo;
                    }',
            ],
            'echoYield' => [
                'code' => '<?php
                    /** @return Generator<void, void, string, void> */
                    function gen(): Generator {
                        echo yield;
                    }',
            ],
            'SKIPPED-yieldFromTwiceWithVoidSend' => [ // #13927
                'code' => '<?php
                    /**
                     * @return \Generator<int, string, void, string>
                     */
                    function test(): \Generator {
                        return yield "value";
                    }

                    function load(string $rsa_key): \Generator {
                        echo (yield from test()) . (yield from test());
                        return 5;
                    }',
            ],
            'iteratorUnion' => [
                'code' => '<?php
                    /** @return Iterator|IteratorAggregate */
                    function getIteratorOrAggregate() {
                        yield 2;
                    }
                    echo json_encode(iterator_to_array(getIteratorOrAggregate()));',
            ],
            'yieldNonExistentClass' => [
                'code' => '<?php
                    class T {
                        private const FACTORIES = [
                            ClassNotExisting::class,
                        ];

                        function f() : Generator {
                            foreach (self::FACTORIES as $f) {
                                if (class_exists($f)) {
                                    yield new $f();
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
            ],
            'fillTemplatesForIteratorFromGenerator' => [
                'code' => '<?php
                    /**
                     * @return Generator<int, string>
                     */
                    function generator(): Generator
                    {
                        yield "test";
                    }

                    $iterator = new NoRewindIterator(generator());
                    ',
                'assertions' => [
                    '$iterator' => 'NoRewindIterator[impure]<int, string, Generator<int, string, mixed, mixed>>',
                ],
            ],
            'detectYieldInNew' => [
                'code' => '<?php
                    /** @psalm-suppress MissingClosureReturnType */
                    $_a = function() { return new RuntimeException(yield "a"); };
                    ',
                'assertions' => [
                    '$_a' => 'Closure[pure]():Generator[pure]<int, string, mixed, RuntimeException>',
                ],
                // what `yield` gives is what is sent to the generator
                'ignored_issues' => ['MixedArgument'],
            ],
            'detectYieldInArray' => [
                'code' => '<?php
                    /** @psalm-suppress MissingClosureReturnType */
                    $_a = function() { return [yield "a"]; };
                    ',
                'assertions' => [
                    // what `yield` gives is what is sent to the generator
                    '$_a' => 'Closure[pure]():Generator[pure]<int, string, mixed, list{mixed}>',
                ],
            ],
            'generatorReturnNullOrNothingWithIterableReturnType' => [
                'code' => '<?php
                    /** @return iterable<int, string> */
                    function a(): iterable {
                        if (rand(0, 1)) {
                            return;
                        }
                        if (rand(0, 1)) {
                            return null;
                        }
                        yield "a";
                    }',
            ],
            'generatorBareReturnMatchesNullReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, null> */
                    function a(): Generator {
                        yield 1 => "a";
                        return;
                    }',
            ],
            'generatorEndingWithoutReturnMatchesNullReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, null> */
                    function a(): Generator {
                        yield 1 => "a";
                    }',
            ],
            'generatorBareReturnOrValueMatchesNullableReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, int|null> */
                    function a(): Generator {
                        yield 1 => "a";
                        if (rand(0, 1)) {
                            return;
                        }
                        return 1;
                    }',
            ],
            'generatorBareReturnInfersNullReturnType' => [
                'code' => '<?php
                    /** @psalm-suppress MissingClosureReturnType */
                    $_a = function(bool $b) {
                        yield "a";
                        if ($b) {
                            return;
                        }
                        return 1;
                    };
                    /** @psalm-suppress MissingClosureReturnType */
                    $_b = function() { yield "a"; };
                    ',
                'assertions' => [
                    '$_a' => 'Closure[pure](bool):Generator[pure]<int, string, mixed, int|null>',
                    '$_b' => 'Closure[pure]():Generator[pure]<int, string, mixed, null>',
                ],
            ],
            'generatorVoidAndNullReturnTypesAreInterchangeable' => [
                'code' => '<?php
                    /** @param Generator<int, string, mixed, null> $g */
                    function takesNull(Generator $g): void {}
                    /** @param Generator<int, string, mixed, void> $g */
                    function takesVoid(Generator $g): void {}
                    /** @return Generator<int, string, mixed, void> */
                    function returnsVoid(): Generator { yield "a"; }
                    /** @return Generator<int, string, mixed, null> */
                    function returnsNull(): Generator { yield "a"; }

                    takesNull(returnsVoid());
                    takesVoid(returnsNull());',
            ],
            'generatorReturnTemplateBoundedByVoidOrNull' => [
                'code' => '<?php
                    /** @param Generator<int, string, mixed, null> $g */
                    function takesNull(Generator $g): void {}
                    /** @param Generator<int, string, mixed, void> $g */
                    function takesVoid(Generator $g): void {}

                    /**
                     * @template T of void
                     * @param Generator<int, string, mixed, T> $g
                     */
                    function forwardVoid(Generator $g): void {
                        takesVoid($g);
                        takesNull($g);
                    }

                    /**
                     * @template T of null
                     * @param Generator<int, string, mixed, T> $g
                     */
                    function forwardNull(Generator $g): void {
                        takesVoid($g);
                        takesNull($g);
                    }',
            ],
            'generatorReturnNullMatchesVoidReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, void> */
                    function a(): Generator {
                        yield "a";
                        return null;
                    }',
            ],
            'generatorGetReturnAfterEndingWithoutValueIsNull' => [
                'code' => '<?php
                    /** @psalm-suppress MissingClosureReturnType */
                    $f = function() { yield "a"; };
                    $r = $f()->getReturn();',
                'assertions' => [
                    '$r===' => 'null',
                ],
            ],
            'generatorDeclaredVoidReturnTypeReadsAsNull' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, void> */
                    function inner(): Generator { yield "a"; }

                    /** @return Generator<int, string, mixed, null> */
                    function outer(): Generator {
                        $x = yield from inner();
                        /** @psalm-check-type-exact $x = null */;
                        return $x;
                    }

                    $r = inner()->getReturn();',
                'assertions' => [
                    '$r===' => 'null',
                ],
            ],
            'generatorReturnWithIntersectionReturnType' => [
                'code' => '<?php
                    /** @return Traversable&Generator<int, int, mixed, int> */
                    function a(): Traversable {
                        yield 1;
                        return 2;
                    }',
            ],
            'generatorReturnWithUnionOfGeneratorAndIterator' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, int>|Iterator<int, string> */
                    function a(): Iterator {
                        yield "a";
                        return new ArrayIterator([]);
                    }',
            ],
            'generatorReturnWithTemplateBoundedByGenerator' => [
                'code' => '<?php
                    /**
                     * @template T of Generator<int, int, mixed, int>
                     * @return T
                     */
                    function a(): Generator {
                        yield 1;
                        return 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidReturnType'],
            ],
            'generatorReturnMatchingDeclaredReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, string> */
                    function a(): Generator {
                        yield 1;
                        return "a";
                    }',
            ],
            'arrowFunctionGeneratorWithIterableReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int> */
                    function withResult(): Generator {
                        yield 1;
                        return 3;
                    }

                    $a = fn(): iterable => yield 1;
                    $b = fn(): Generator => yield 1;
                    $c = fn(): Generator => yield from [1, 2];
                    $e = fn(): iterable => yield from withResult();
                    $d = function (): iterable {
                        yield 1;
                        return;
                    };',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'yieldFromReturnedByGenerator' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int> */
                    function inner(): Generator {
                        yield 1;
                        return 3;
                    }

                    /** @return Generator<int, int, mixed, int> */
                    function outer(): Generator {
                        return yield from inner();
                    }',
            ],
            'generatorReturnInTraitMethodMatchingDeclaredReturnType' => [
                'code' => '<?php
                    trait T {
                        /** @return Generator<int, int, mixed, int> */
                        public function values(): Generator {
                            yield 1;
                            return 42;
                        }

                        public function nothing(): iterable {
                            yield 1;
                            return;
                        }
                    }

                    final class C {
                        use T;
                    }',
            ],
            'generatorReturnInTraitMethodWithTemplatedReturnTypeSpecializedToGenerator' => [
                'code' => '<?php
                    /** @template T of Traversable */
                    trait GenericGenerator {
                        /** @return T */
                        public function gen(): Traversable {
                            yield 1;
                            return 42;
                        }
                    }

                    final class ConcreteGenerator {
                        /** @use GenericGenerator<Generator<int, int, mixed, int>> */
                        use GenericGenerator;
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
            'yieldFromOfAnOuterGeneratorWithoutASendTypeToAnInnerOneExpectingInt' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return Generator<int, string> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'error_message' => 'InvalidIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - yield from forwards send() values of type null to Generator<int, string, int, void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorSendingNullToAnInnerOneExpectingInt' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return Generator<int, string, null, void> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'error_message' => 'InvalidIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - yield from forwards send() values of type null to Generator<int, string, int, void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorSendingStringToAnInnerOneExpectingInt' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return Generator<int, string, string, void> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'error_message' => 'InvalidIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - yield from forwards send() values of type string to Generator<int, string, int, void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterIterableSendingNullToAnInnerOneExpectingInt' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return iterable<int, string> */
                    function outer(): iterable {
                        yield from inner();
                    }',
                'error_message' => 'InvalidIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - yield from forwards send() values of type null to Generator<int, string, int, void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'shouldWarnAboutNoGeneratorReturn' => [
                'code' => '<?php
                    function generator2() : Generator {
                        if (rand(0,1)) {
                            return;
                        }
                        yield 2;
                    }

                    function notagenerator() : Generator {
                        if (rand(0, 1)) {
                            return;
                        }
                        return generator2();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'expectNonNullableTypeWithNullReturn' => [
                'code' => '<?php
                    function example() : Generator {
                        yield from [2];
                        return null;
                    }

                    function example2() : Generator {
                        if (rand(0, 1)) {
                            return example();
                        }
                        return null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'invalidIterator' => [
                'code' => '<?php
                    function example() : int {
                        return 0;
                    }

                    function example2() : Generator {
                        yield from example();
                    }',
                'error_message' => 'InvalidIterator',
            ],
            'foreachOverAGeneratorWithASendTypeIsInvalid' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x;
                    }

                    foreach (inner() as $value) {
                        echo $value;
                    }',
                'error_message' => 'InvalidIterator',
            ],
            'rawObjectIteration' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;
                    }
                    function example() : Generator {
                        $arr = new A;

                        yield from $arr;
                    }',
                'error_message' => 'RawObjectIteration',
            ],
            'possibleRawObjectIteration' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;
                    }

                    class B extends A {}

                    function bar(A $a): void {}

                    function gen() : Generator {
                        $arr = [];

                        if (rand(0, 10) > 5) {
                            $arr[] = new A;
                        } else {
                            $arr = new B;
                        }

                        yield from $arr;
                    }',
                'error_message' => 'PossibleRawObjectIteration',
            ],
            'possibleRawObjectIterationFromIsset' => [
                'code' => '<?php
                    function foo(array $a) : Generator {
                        if (isset($a["a"]["b"])) {
                            yield from $a["a"];
                        }
                    }',
                'error_message' => 'PossibleRawObjectIteration',
            ],
            'hiddenGeneratorReturnWithIterable' => [
                'code' => '<?php
                    /** @return iterable<int, string> */
                    function a(): iterable {
                        yield "a";
                        return 1;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
            ],
            'hiddenGeneratorReturnWithIterator' => [
                'code' => '<?php
                    function a(): Iterator {
                        yield "a";
                        return 1;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'hiddenGeneratorReturnWithTraversable' => [
                'code' => '<?php
                    function a(): Traversable {
                        yield "a";
                        return 1;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'hiddenGeneratorReturnInClosure' => [
                'code' => '<?php
                    $a = function (): iterable {
                        yield "a";
                        return 1;
                    };',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'hiddenGeneratorReturnWithYieldFrom' => [
                'code' => '<?php
                    function inner(): Generator {
                        yield 1;
                        return 3;
                    }

                    function outer(): iterable {
                        return yield from inner();
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
            ],
            'generatorReturnDoesNotMatchDeclaredReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, string> */
                    function a(): Generator {
                        yield 1;
                        return 1;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
            ],
            'generatorBareReturnDoesNotMatchNonNullableReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int> */
                    function a(): Generator {
                        yield 1;
                        return;
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
            ],
            'generatorReturnValueDoesNotMatchVoidReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, void> */
                    function a(): Generator {
                        yield 1;
                        return 1;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32'
                    . ' - No return values are expected',
            ],
            'generatorReturnDoesNotMatchIntersectionWithGeneratorFirst' => [
                'code' => '<?php
                    /** @return Traversable&Generator<int, int, mixed, int> */
                    function a(): Traversable {
                        yield 1;
                        return "not an int";
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32'
                    . ' - The inferred type \'\'not an int\'\' does not match the declared return type \'int\' for a',
            ],
            'generatorReturnDoesNotMatchIntersectionWithGeneratorLast' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int>&Traversable */
                    function a(): Generator {
                        yield 1;
                        return "not an int";
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32'
                    . ' - The inferred type \'\'not an int\'\' does not match the declared return type \'int\' for a',
            ],
            'hiddenGeneratorReturnOfAnExplicitYield' => [
                'code' => '<?php
                    function a(): iterable {
                        return yield "hello";
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
            ],
            'hiddenGeneratorReturnOfAnExplicitYieldInClosure' => [
                'code' => '<?php
                    $a = function (): iterable {
                        return yield "hello";
                    };',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
            ],
            'hiddenGeneratorReturnInTraitMethod' => [
                'code' => '<?php
                    trait T {
                        public function values(): iterable {
                            yield 1;
                            return 42;
                        }
                    }

                    final class C {
                        use T;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
            ],
            'hiddenGeneratorReturnInTraitMethodWithTemplatedReturnTypeSpecializedToIterator' => [
                'code' => '<?php
                    /** @template T of Traversable */
                    trait GenericGenerator {
                        /** @return T */
                        public function gen(): Traversable {
                            yield 1;
                            return 42;
                        }
                    }

                    final class ConcreteGenerator {
                        /** @use GenericGenerator<Iterator<int, int>> */
                        use GenericGenerator;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36',
            ],
        ];
    }
}
