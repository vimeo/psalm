<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class CallableTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testRequiredClosureParamIsAcceptedForAnOptionalCallableParamByDefault(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(string=):string $callable */
                function map(callable $callable): void {
                    echo $callable();
                }

                map(fn(string $a): string => $a);',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testFalseOfAnInternalFunctionGivenAsACallableIsReportedWhenItIsNotIgnored(): void
    {
        $this->testConfig->ignore_internal_falsable_issues = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(string): string $callback */
                function apply(callable $callback): void {
                    echo $callback("a");
                }

                apply("file_get_contents");',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidArgument');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStrictOptionalCallableParamsRejectsARequiredClosureParam(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidArgument');

        Config::getInstance()->strict_optional_callable_params = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(string=):string $callable */
                function map(callable $callable): void {
                    echo $callable();
                }

                map(fn(string $a): string => $a);',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStrictOptionalCallableParamsRejectsARequiredClosureParamForAVariadicOne(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidArgument');

        Config::getInstance()->strict_optional_callable_params = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(int...):void $callable */
                function run(callable $callable): void {
                    $callable();
                }

                run(function (int $a): void {});',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStrictOptionalCallableParamsAcceptsClosuresCallableWithoutTheVariadicParam(): void
    {
        Config::getInstance()->strict_optional_callable_params = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(int...):void $callable */
                function run(callable $callable): void {
                    $callable();
                }

                run(function (int ...$a): void {});
                run(function (int $a = 1): void {});
                run(function (): void {});',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStrictOptionalCallableParamsRejectsARequiredSecondClosureParam(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidScalarArgument');

        Config::getInstance()->strict_optional_callable_params = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(string, int=):string $callable */
                function map(callable $callable): void {
                    echo $callable("a");
                }

                map(fn(string $a, int $b): string => $a . $b);',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStrictOptionalCallableParamsAcceptsAnOptionalClosureParam(): void
    {
        Config::getInstance()->strict_optional_callable_params = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(string=):string $callable */
                function map(callable $callable): void {
                    echo $callable();
                }

                map(fn(string $a = "d"): string => $a);',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStrictOptionalCallableParamsAcceptsAVariadicClosureParam(): void
    {
        Config::getInstance()->strict_optional_callable_params = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(string=):string $callable */
                function map(callable $callable): void {
                    echo $callable();
                }

                map(fn(string ...$a): string => "x");',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStrictOptionalCallableParamsAcceptsAClosureWithoutParams(): void
    {
        Config::getInstance()->strict_optional_callable_params = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(string=):string $callable */
                function map(callable $callable): void {
                    echo $callable();
                }

                map(fn(): string => "x");',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWrongArgumentCountIsReportedOnceOnACallableObject(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param callable-object(int, int): void $two
                 * @param callable-object(int, int=): void $optional
                 */
                function f($two, $optional): void {
                    $two(1);
                    $two->__invoke(1);
                    $two(1, 2, 3);
                    $two->__invoke(1, 2, 3);
                    $optional(1, 2, 3);
                }',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '7: TooFewArguments - Too few arguments for object::__invoke - expecting parameter #2 to be passed',
                '8: TooFewArguments - Too few arguments for object::__invoke - expecting parameter #2 to be passed',
                '9: TooManyArguments - Too many arguments for object::__invoke - expecting 2 but saw 3',
                '10: TooManyArguments - Too many arguments for object::__invoke - expecting 2 but saw 3',
                '11: TooManyArguments - Too many arguments for object::__invoke - expecting 2 but saw 3',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->type . ' - ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testDocblockCallableParamWithADefaultThatIsNotCallableIsReportedOnce(): void
    {
        Config::getInstance()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param callable(string): string $format */
                function title(string $text, $format = ""): string {
                    return $format($text);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                "2: InvalidParamDefault - Default value type '' for argument 2 of method title "
                    . 'does not match the given type callable[impure](string):string',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->type . ' - ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testStrictOptionalCallableParamsKeepsARequiredContainerParamStrict(): void
    {
        Config::getInstance()->strict_optional_callable_params = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param callable(string):string $callable */
                function map(callable $callable): void {
                    echo $callable("a");
                }

                map(fn(string $a): string => $a);',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNonPublicCallbackGivenToAStubbedLibraryClassIsReported(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->addStubFile(
            'collection.phpstub',
            '<?php
                namespace Lib;

                final class Collection {
                    /**
                     * @param callable(int): int $callback
                     * @return list<int>
                     */
                    public function map(callable $callback): array {}
                }',
        );
        $this->addFile(
            'somefile.php',
            '<?php
                namespace App;

                final class Job {
                    /** @return list<int> */
                    public function run(\Lib\Collection $c): array {
                        return $c->map([$this, "double"]);
                    }

                    private function double(int $i): int {
                        return $i * 2;
                    }
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidArgument');
        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'privateMethodCallableOfAParentConstructorAnalysedForAChild' => [
                'code' => '<?php
                    abstract class Display
                    {
                        /** @var array<string> */
                        protected array $fields;

                        /** @param array<string> $fields */
                        public function __construct(array $fields)
                        {
                            $this->fields = array_filter($fields, [$this, "isShown"]);
                            usort($this->fields, [$this, "compare"]);
                        }

                        private function isShown(string $field): bool
                        {
                            return $field !== "";
                        }

                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display
                    {
                        private int $size;

                        /** @param array<string> $fields */
                        public function __construct(array $fields)
                        {
                            parent::__construct($fields);

                            $this->size = count($this->fields);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pairOfASubclassObjectAndAPrivateMethodKeepsItsTypeOutsideOfACallableParam' => [
                'code' => '<?php
                    abstract class Display
                    {
                        public function log(FormDisplay $other): void
                        {
                            $pair = [$other, "compare"];
                            logArray($pair);
                            $pair[0]->onlyInForm();
                        }

                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display
                    {
                        public function onlyInForm(): void {}
                    }

                    function logArray(array $a): void {
                        echo count($a);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pairOfASubclassObjectAndAPrivateMethodGivenToAShapeParam' => [
                'code' => '<?php
                    abstract class Display
                    {
                        public function pair(FormDisplay $other): void
                        {
                            takesPair([$other, "compare"]);
                        }

                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display {}

                    /** @param array{FormDisplay, string} $p */
                    function takesPair(array $p): void {
                        echo count($p);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pairOfASubclassObjectAndAPrivateMethodGivenToAParamThatIsAClosureOrAShape' => [
                'code' => '<?php
                    abstract class Display
                    {
                        public function pair(FormDisplay $other): void
                        {
                            takesClosureOrPair([$other, "compare"]);
                        }

                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display {}

                    /** @param Closure|array{FormDisplay, string} $p */
                    function takesClosureOrPair($p): void {}',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'privateMethodCallableOfASubclassObjectInTheClassThatDeclaresIt' => [
                'code' => '<?php
                    abstract class Display
                    {
                        /** @var array<string> */
                        protected array $fields = [];

                        public function sort(FormDisplay $other): void
                        {
                            usort($this->fields, [$other, "compare"]);
                        }

                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display
                    {
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pairWhoseFirstItemMayBeAnObjectOrAClassNameMayBeCallable' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     * @param class-string|object $class_or_object
                     * @param array-key $key
                     * @param scalar $scalar
                     */
                    function f(object $object, $class_or_object, $key, $scalar, string $string): void {
                        takesCallable([$object, "foo"]);
                        takesCallable([$class_or_object, "foo"]);
                        takesCallable([$key, "foo"]);
                        takesCallable([$scalar, "foo"]);
                        takesCallable([$string, "foo"]);
                    }',
            ],
            'pairOfTheClassOfAnObjectAndAStaticMethodIsCallable' => [
                'code' => '<?php
                    final class Sorter {
                        /** @var list<int> */
                        public array $items = [];

                        public static function sortItems(int $a, int $b): int {
                            return $a <=> $b;
                        }

                        public function run(object $object, mixed $mixed): void {
                            usort($this->items, [get_class($this), "sortItems"]);
                            usort($this->items, [get_class($object), "sortItems"]);
                            usort($this->items, [get_debug_type($mixed), "sortItems"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nonStaticMethodNamedByItsClassIsCallableFromAnInstanceMethodOfTheClass' => [
                'code' => '<?php
                    abstract class Base {
                        /** @var callable(): void */
                        public $handler = [Base::class, "run"];

                        public function run(): void {}

                        public static function make(): void {}

                        public function own(): callable {
                            return [Base::class, "run"];
                        }

                        public function ownString(): callable {
                            return "Base::run";
                        }

                        public function inClosure(): callable {
                            return (fn(): callable => [Base::class, "run"])();
                        }

                        public static function staticMethod(): callable {
                            return [Base::class, "make"];
                        }

                        public function setHandler(): void {
                            $this->handler = [Base::class, "run"];
                        }

                        /** @return array{class-string, string}|callable */
                        public static function notOnlyACallable(): array|callable {
                            return [Base::class, "run"];
                        }
                    }

                    trait Runs {
                        public function go(): void {}

                        public function viaTrait(): callable {
                            return [self::class, "go"];
                        }
                    }

                    final class Child extends Base {
                        use Runs;

                        public function ofParent(): callable {
                            return [Base::class, "run"];
                        }

                        public function ofItself(): callable {
                            return [Child::class, "run"];
                        }

                        public function ofStatic(): callable {
                            return [static::class, "run"];
                        }
                    }

                    class MaybeExtended {
                        public function run(): void {}

                        public function ofStatic(): callable {
                            return [static::class, "run"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableObjectOrAClosureKeepsTheClosure' => [
                'code' => '<?php
                    final class Foo {}

                    function handler(): object {
                        return new Foo();
                    }

                    $handler = handler();
                    $c = is_callable($handler) ? $handler : fn(Foo $foo): int => 1;',
                'assertions' => [
                    '$c===' => 'Closure[pure](Foo):1|callable-object',
                ],
            ],
            'callableArrayPassedToStrictCallMapKeepsItsArrayType' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class Display
                    {
                        /** @param list<string> $fields @return list<string> */
                        public function filterWith(array $fields): array
                        {
                            $pair = [$this, \'isShown\'];
                            $fields = array_values(array_filter($fields, $pair));
                            $pair[0]->other();
                            return $fields;
                        }

                        public function other(): void {}

                        private function isShown(string $field): bool {
                            return $field !== \'\';
                        }
                    }',
                'assertions' => [],
            ],
            'callableArrayPassedToUserCallableParamKeepsItsArrayType' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class Display
                    {
                        public function run(): void
                        {
                            $pair = [$this, \'isShown\'];
                            takesCallable($pair);
                            $pair[0]->other();
                        }

                        public function other(): void {}

                        public function isShown(string $field): bool {
                            return $field !== \'\';
                        }
                    }

                    /** @param callable(string):bool $c */
                    function takesCallable(callable $c): void {}',
                'assertions' => [],
            ],
            'callableArrayCallInfersTheTemplatesOfTheMethod' => [
                'code' => '<?php
                    final class C {
                        /**
                         * @template T
                         * @param T $value
                         * @param callable(T): int $map
                         */
                        public function map($value, callable $map): int { return $map($value); }
                    }

                    function f(C $c): int {
                        return [$c, "map"]("a", fn($s) => strlen($s));
                    }',
            ],
            'callableArrayCallGivesAByReferenceArgumentItsType' => [
                'code' => '<?php
                    final class C {
                        /** @param-out int $out */
                        public function write(?int &$out): void { $out = 1; }
                    }

                    [new C(), "write"]($written);',
                'assertions' => [
                    '$written===' => 'int',
                ],
            ],
            'callableArrayCallOfAnOverloadedNativeMethod' => [
                'code' => '<?php
                    /** @param mysqli_result<array<string, string>> $result */
                    function f(mysqli_result $result): void {
                        [$result, "fetch_all"](MYSQLI_ASSOC);
                    }',
            ],
            'callableArrayCallOfAMethodReadingItsArgumentsWithFuncGetArgs' => [
                'code' => '<?php
                    final class V {
                        public function countArgs(): int { return func_num_args(); }
                    }

                    echo [new V(), "countArgs"](1);',
            ],
            'callableArrayCallOfAnInaccessibleMethodRunsMagicCall' => [
                'code' => '<?php
                    final class Hidden {
                        private function m(int $i): int { return $i; }
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): int { return $this->m(count($args)); }
                    }

                    echo [new Hidden(), "m"]("x");',
            ],
            'methodStringCallOfAnInaccessibleMethodRunsMagicCallStatic' => [
                'code' => '<?php
                    final class Hidden {
                        private static function st(int $i): int { return $i; }
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int { return self::st(count($args)); }
                    }

                    $f = "Hidden::st";
                    echo $f("x");',
            ],
            'callableOfAStaticPseudoMethodIsAccepted' => [
                'code' => '<?php
                    /** @method static int make(int $i) */
                    class BaseModel {
                        /** @param array<mixed> $a */
                        public static function __callStatic(string $n, array $a): int { return count($a); }
                    }

                    final class Model extends BaseModel {}

                    $f = "BaseModel::make";
                    echo $f(1);
                    echo call_user_func([Model::class, "make"], 1);',
            ],
            'callableArrayCallOfThisInATraitKeepsTheTypeArgumentsOfTheClassUsingIt' => [
                'code' => '<?php
                    /** @template TKey of array-key */
                    trait Conditionable {
                        /** @param callable($this): void $callback */
                        public function when(callable $callback): void {
                            $callback($this);
                        }

                        /** @param callable($this): void $callback */
                        public function whenEmpty(callable $callback): void {
                            [$this, "when"]($callback);
                        }
                    }

                    /** @template TKey of array-key */
                    final class Collection {
                        /** @use Conditionable<TKey> */
                        use Conditionable;
                    }',
            ],
            'callableArrayCallOfAStaticMethodTakesStaticWithoutTheTypeArgumentsOfTheReceiver' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function set($value): void {}

                        /** @param static $other */
                        public static function compare($other): void {}
                    }

                    /**
                     * @param Box<int> $ints
                     * @param Box<string> $strings
                     */
                    function f(Box $ints, Box $strings): void {
                        [$ints, "compare"]($strings);
                    }',
            ],
            'callableArrayCallOnAnIntersectionTakesTheArgumentsOfEachDeclaration' => [
                'code' => '<?php
                    interface I { public function m(int $x): void; }
                    interface J { public function m(string $x): void; }

                    /** @param I&J $o */
                    function f($o): void {
                        [$o, "m"]("x");
                        [$o, "m"](1);
                    }',
            ],
            'callableArrayCallOnAnIntersectionTakesAsManyArgumentsAsOneOfTheDeclarations' => [
                'code' => '<?php
                    interface I { public function m(int $x): void; }
                    interface J { public function m(int $x, int $y): void; }

                    /** @param I&J $o */
                    function f($o): void {
                        [$o, "m"](1, 2);
                    }',
            ],
            'closureGivenToACallableArrayOfSeveralMethodNamesIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class S {
                        /** @param callable(string):void $c */
                        public function cb(callable $c): void { $c("a"); }
                        /** @param callable(int):void $c */
                        public function cbi(callable $c): void { $c(1); }
                    }

                    function f(S $s, bool $b): void {
                        $f = $b ? [$s, "cb"] : [$s, "cbi"];
                        $f(function ($x): void { echo is_string($x) ? strlen($x) : $x; });
                    }',
            ],
            'callableArrayPassedToNonStrictCallMapKeepsItsArrayType' => [
                'code' => '<?php
                    final class Display
                    {
                        /** @param list<string> $fields @return list<string> */
                        public function filterWith(array $fields): array
                        {
                            $pair = [$this, \'isShown\'];
                            $fields = array_values(array_filter($fields, $pair));
                            $pair[0]->other();
                            return $fields;
                        }

                        public function other(): void {}

                        private function isShown(string $field): bool {
                            return $field !== \'\';
                        }
                    }',
                'assertions' => [],
            ],
            'callableInvokableObjectPassedToCallableParamKeepsItsClass' => [
                'code' => '<?php
                    final class Invokable {
                        public function __invoke(int $i): int { return $i; }
                        public function other(): void {}
                    }
                    function takesCallable(callable $c): void {}
                    function f(Invokable $o): void {
                        takesCallable($o);
                        $o->other();
                    }',
                'assertions' => [],
            ],
            'callableLiteralStringPassedToCallableParamKeepsItsLiteral' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}
                    /** @var \'strlen\' $f */
                    $f = \'strlen\';
                    takesCallable($f);',
                'assertions' => [
                    '$f===' => "'strlen'",
                ],
            ],
            'isCallableKeepsALiteralNamingAUserFunction' => [
                'code' => '<?php
                    function handle(int $x): int { return $x; }

                    $cb = "handle";
                    $result = is_callable($cb) ? $cb(1) : null;

                    /**
                     * @param "handle"|"strlen"|"nope" $name
                     * @return "handle"|"strlen"
                     */
                    function callableNames(string $name): string {
                        if (is_callable($name)) {
                            return $name;
                        }

                        return "strlen";
                    }

                    /**
                     * @param "handle"|"strlen"|"nope" $name
                     * @return "nope"
                     */
                    function otherNames(string $name): string {
                        if (!is_callable($name)) {
                            return $name;
                        }

                        return "nope";
                    }

                    /**
                     * @param "handle"|"strlen"|"nope" $name
                     * @return "handle"|"strlen"
                     */
                    function callableNamesInElse(string $name): string {
                        if (!is_callable($name)) {
                            return "strlen";
                        } else {
                            return $name;
                        }
                    }

                    /**
                     * @template T of "handle"|"nope"
                     * @param T $name
                     * @return "handle"
                     */
                    function callableNameOfATemplate(string $name): string {
                        if (is_callable($name)) {
                            return $name;
                        }

                        return "handle";
                    }',
                'assertions' => [
                    '$result===' => 'int|null',
                ],
            ],
            'isCallableKeepsALiteralNamingAFunctionFromTheRoot' => [
                'code' => '<?php
                    namespace Lib {
                        function handle(int $x): int { return $x; }
                    }

                    namespace {
                        /**
                         * @param "\\\\ctype_alnum"|"\\\\Lib\\\\handle"|"\\\\nope" $name
                         * @return "\\\\ctype_alnum"|"\\\\Lib\\\\handle"
                         */
                        function callableNames(string $name): string {
                            if (is_callable($name)) {
                                return $name;
                            }

                            return "\\\\ctype_alnum";
                        }
                    }',
            ],
            'callableArrayOfAMethodTag' => [
                'code' => '<?php
                    /**
                     * @method int magic()
                     */
                    interface Foo {}

                    function call(callable $_c): void {}

                    function f(Foo $f): void {
                        call([$f, "magic"]);
                    }

                    function g(Foo $f): array {
                        return array_map([$f, "magic"], [1]);
                    }',
            ],
            'arrayMapWithACallableArrayNamingAnEmptyMethod' => [
                'code' => '<?php
                    final class Foo {
                        public function __call(string $name, array $args): int { return 0; }
                    }

                    $mapped = array_map([new Foo(), ""], [1]);',
                'assertions' => [],
                'ignored_issues' => ['InvalidArgument'],
            ],
            'arrayMapWithACallableArrayNamingAnEmptyMethodOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param class-string<T> $class
                     */
                    function map(object $object, string $class): void {
                        $of_object = array_map([$object, ""], [1]);
                        $of_class = array_map([$class, ""], [1]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidArgument', 'MixedArgumentTypeCoercion', 'ArgumentTypeCoercion'],
            ],
            'arrayMapWithACallableArrayNamingAMethodWithASeparator' => [
                'code' => '<?php
                    final class Foo {
                        public function __call(string $name, array $args): int { return 0; }
                    }

                    $ampersand = array_map([new Foo(), "&x"], [1]);
                    $colons = array_map([new Foo(), "::x"], [1]);
                    $colons_of_class = array_map(["Foo", "x::"], [1]);',
                'assertions' => [],
                'ignored_issues' => ['InvalidArgument', 'UndefinedMethod'],
            ],
            'callableArrayOfAMethodAssertedByMethodExists' => [
                'code' => '<?php
                    interface Foo {}

                    function call(callable $_c): void {}

                    function f(Foo $f): void {
                        if (method_exists($f, "magic")) {
                            call([$f, "magic"]);
                        }
                    }',
            ],
            'arrayCallableOnAnUnknownClassString' => [
                'code' => '<?php
                    /**
                     * @param class-string $class
                     * @param list<string> $items
                     */
                    function f(string $class, array $items, object $o): void {
                        usort($items, [$class, "compare"]);
                        usort($items, [get_class($o), "compare"]);
                    }',
            ],
            'arrayCallableOnATemplateOfAnUnknownClassString' => [
                'code' => '<?php
                    /**
                     * @template T of class-string
                     * @param T $class
                     */
                    function f(string $class): callable {
                        return [$class, "compare"];
                    }',
            ],
            'invokableObjectGivenForAnIntersectionWithACallableSignature' => [
                'code' => '<?php
                    final class CountedInt implements Countable {
                        public function count(): int { return 0; }
                        public function __invoke(): int { return 1; }
                    }

                    /** @param Countable&callable(): int $c */
                    function callCountable(Countable $c): int {
                        return $c();
                    }

                    /**
                     * @template T
                     * @param Countable&callable(): T $c
                     * @return T
                     */
                    function callCountableT(Countable $c): mixed {
                        return $c();
                    }

                    callCountable(new CountedInt());
                    $d = callCountableT(new CountedInt());',
                'assertions' => [
                    '$d===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableNarrowedByInstanceofOfANonFinalClassIsAnObjectOfIt' => [
                'code' => '<?php
                    class Open {}
                    abstract class Abs {}

                    function a(callable $c, Open $o): array {
                        $viaOpen = $c instanceof Open ? $c : null;
                        $viaAbs = $c instanceof Abs ? $c : null;
                        $viaIdentity = $c === $o ? $c : null;

                        return [$viaOpen, $viaAbs, $viaIdentity];
                    }

                    /** @var callable $c */
                    $c = null;
                    $narrowed = $c instanceof Open ? $c : null;

                    /** @var int|callable $i */
                    $i = null;
                    $narrowedIntOr = $i instanceof Open ? $i : null;

                    /** @var Open|callable $o */
                    $o = null;
                    $narrowedOpenOr = $o instanceof Open ? $o : null;',
                'assertions' => [
                    '$narrowed===' => 'Open&callable-object|null',
                    '$narrowedIntOr===' => 'Open&callable-object|null',
                    '$narrowedOpenOr===' => 'Open|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'callableInAShapeNarrowedByIdentityWithAUnionOfANonFinalClassAndAnother' => [
                'code' => '<?php
                    class Open {}

                    /** @var array{a: int|callable} $a */
                    $a = null;
                    /** @var array{a: Open|callable} $b */
                    $b = null;
                    /** @var array{a: Open|int} $c */
                    $c = null;
                    $narrowedIntOr = $a === $c ? $a : null;
                    $narrowedOpenOr = $b === $c ? $b : null;',
                'assertions' => [
                    '$narrowedIntOr===' => 'array{a: Open&callable-object|int}|null',
                    '$narrowedOpenOr===' => 'array{a: Open}|null',
                ],
            ],
            'isCallableOfAnArrayOfTemplatesIsACallableArray' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     * @param array<TKey, TValue> $a
                     */
                    function ofMixed(array $a): void {
                        if (is_callable($a)) {
                            /** @psalm-check-type-exact $a = callable-array{0: class-string|object, 1: non-empty-string} */;
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue of string
                     * @param array<TKey, TValue> $a
                     */
                    function ofBounded(array $a): void {
                        if (is_callable($a)) {
                            /** @psalm-check-type-exact $a = callable-array{0: class-string, 1: non-empty-string} */;
                        }
                    }

                    /**
                     * @template TKey
                     * @template TValue
                     * @param iterable<TKey, TValue> $i
                     */
                    function ofIterable(iterable $i): void {
                        if (is_callable($i)) {
                            echo "callable";
                        }
                    }',
            ],
            'isCallableOfAnArrayOfAnObjectTemplateOrAStringKeepsTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param array<int, T|string> $a
                     */
                    function f(array $a): void {
                        if (is_callable($a)) {
                            /** @psalm-check-type-exact $a = callable-array{0: T|class-string, 1: non-empty-string} */;
                        }
                    }',
            ],
            'callOfACallableArrayOrMethodStringReturnsWhatTheMethodReturns' => [
                'code' => '<?php
                    final class A {
                        public function pub(int $i): int {
                            return $i * 2;
                        }
                        public static function st(int $i): int {
                            return $i * 2;
                        }
                    }
                    $a = new A();
                    $userFuncArray = call_user_func([$a, "pub"], 1);
                    $userFuncString = call_user_func("A::st", 1);
                    $userFuncArrayArgs = call_user_func_array([$a, "pub"], [1]);
                    $arrayCall = [$a, "pub"](1);
                    $classStringArrayCall = [A::class, "st"](1);
                    $f = "A::st";
                    $stringCall = $f(1);',
                'assertions' => [
                    '$userFuncArray===' => 'int',
                    '$userFuncString===' => 'int',
                    '$userFuncArrayArgs===' => 'int',
                    '$arrayCall===' => 'int',
                    '$classStringArrayCall===' => 'int',
                    '$stringCall===' => 'int',
                ],
            ],
            'callOfACallableArrayOfSeveralKnownMethodNamesIsTheUnionOfTheirReturnTypes' => [
                'code' => '<?php
                    final class A {
                        public function a(): int {
                            return 1;
                        }
                        public function b(): string {
                            return "";
                        }
                        public static function s(): float {
                            return 1.0;
                        }
                        public static function t(): bool {
                            return true;
                        }
                    }

                    /** @param "a"|"b" $name */
                    function instanceCall(A $a, string $name): int|string {
                        return [$a, $name]();
                    }

                    $a = new A();
                    $name = random_int(0, 1) ? "a" : "b";
                    $instance = [$a, $name]();
                    $static = random_int(0, 1) ? "s" : "t";
                    $classString = [A::class, $static]();
                    $single = "a";
                    $singleCall = [$a, $single]();',
                'assertions' => [
                    '$instance===' => 'int|string',
                    '$classString===' => 'bool|float',
                    '$singleCall===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOfACallableArrayResolvesTheTemplatesAndStaticOfItsMethod' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(private mixed $v) {}
                        /** @return T */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }
                    class Maker {
                        final public function __construct() {}
                        public static function create(): static {
                            return new static();
                        }
                    }
                    final class Sub extends Maker {}
                    $box = new Box(5);
                    $value = [$box, "get"]();
                    $made = call_user_func([Sub::class, "create"]);',
                'assertions' => [
                    '$value===' => '5',
                    '$made===' => 'Sub',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOfAUnionWithACallablePartOfUnknownReturnTypeIsMixed' => [
                'code' => '<?php
                    interface Engine {
                        public function render(string $f): string|Stringable;
                    }
                    function e(): Engine {
                        throw new RuntimeException();
                    }
                    function c(): Closure {
                        return fn(string $s): int => 1;
                    }
                    /** @return array{Engine, string} */
                    function dyn(): array {
                        return [e(), "render"];
                    }
                    $e = e();
                    $c = c();
                    $dyn = dyn();
                    $b = rand(0, 1) === 1;
                    $withClosureObject = ($b ? [$e, "render"] : $c)("x");
                    $withDynamicMethod = ($b ? [$e, "render"] : $dyn)("x");',
                'assertions' => [
                    '$withClosureObject===' => 'mixed',
                    '$withDynamicMethod===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'callOfAUnionWithACallableStringIsMixedUnlessAPartHasASignature' => [
                'code' => '<?php
                    interface Engine {
                        public function render(string $f): string|Stringable;
                    }
                    function e(): Engine {
                        throw new RuntimeException();
                    }
                    /** @return callable-string */
                    function cs(): string {
                        return "strlen";
                    }
                    $e = e();
                    $cs = cs();
                    $b = rand(0, 1) === 1;
                    /** @var callable(string):int $typed */
                    $typed = "strlen";
                    $withString = ($b ? [$e, "render"] : $cs)("x");
                    $withStringFirst = ($b ? $cs : [$e, "render"])("x");
                    $withSignature = ($b ? $typed : $cs)("x");
                    $withSignatureFirst = ($b ? $cs : $typed)("x");',
                'assertions' => [
                    '$withString===' => 'mixed',
                    '$withStringFirst===' => 'mixed',
                    '$withSignature===' => 'int',
                    '$withSignatureFirst===' => 'int',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'callOfAUnionOfAnUnknownCallableAndAFunctionNameIsMixed' => [
                'code' => '<?php
                    /** @return callable-string */
                    function cs(): string {
                        return "strlen";
                    }
                    function c(): callable {
                        return "strlen";
                    }
                    $b = rand(0, 1) === 1;
                    $stringFirst = $b ? cs() : "strtoupper";
                    $stringLast = $b ? "strtoupper" : cs();
                    $callableFirst = $b ? c() : "strtoupper";
                    $callableLast = $b ? "strtoupper" : c();
                    $unknownFirst = $b ? "no_such_function" : "strtoupper";
                    $unknownLast = $b ? "strtoupper" : "no_such_function";
                    $r1 = $stringFirst("x");
                    $r2 = $stringLast("x");
                    $r3 = $callableFirst("x");
                    $r4 = $callableLast("x");
                    $r5 = $unknownFirst("x");
                    $r6 = $unknownLast("x");
                    $r7 = call_user_func($callableFirst, "x");
                    $r8 = call_user_func_array($stringFirst, ["x"]);',
                'assertions' => [
                    '$r1' => 'mixed|string',
                    '$r2' => 'mixed|string',
                    '$r3' => 'mixed|string',
                    '$r4' => 'mixed|string',
                    '$r5' => 'mixed|string',
                    '$r6' => 'mixed',
                    '$r7' => 'mixed|string',
                    '$r8' => 'mixed|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'callOfAUnionWithAFunctionNameIsTheUnionOfTheReturnTypes' => [
                'code' => '<?php
                    final class Foo {
                        public static function bar(string $_s): int {
                            return 1;
                        }
                        public function __invoke(string $_s): int {
                            return 1;
                        }
                    }
                    /**
                     * @template T of float|bool
                     * @param T|string $_value
                     * @return T
                     */
                    function bounded(mixed $_value): mixed {
                        throw new RuntimeException();
                    }
                    $b = rand(0, 1) === 1;
                    $r1 = ($b ? "strlen" : "strtoupper")("x");
                    $r2 = ($b ? "strtoupper" : "strlen")("x");
                    $r3 = ($b ? "strtoupper" : fn(string $_s): int => 1)("x");
                    $r4 = ($b ? "strtoupper" : "Foo::bar")("x");
                    $r5 = ($b ? [Foo::class, "bar"] : "strtoupper")("x");
                    $r6 = ($b ? "strtoupper" : new Foo())("x");
                    $r7 = ($b ? "bounded" : "strtoupper")("x");
                    $r8 = ($b ? "strtoupper" : (rand(0, 1) ? "strlen" : "is_numeric"))("x");
                    $r9 = ($b ? "get_class" : fn(object $_o): int => 1)(new Foo());',
                'assertions' => [
                    '$r1' => 'int|string',
                    '$r2' => 'int|string',
                    '$r3' => 'int|string',
                    '$r4' => 'int|string',
                    '$r5' => 'int|string',
                    '$r6' => 'int|string',
                    '$r7' => 'bool|float|string',
                    '$r8' => 'bool|int|string',
                    '$r9' => 'class-string<Foo>|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOfAUnionOfFunctionNamesInfersEachReturnTypeFromTheArguments' => [
                'code' => '<?php
                    /** @return list<int> */
                    function ints(): array {
                        return [1];
                    }
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function identity(mixed $value): mixed {
                        return $value;
                    }
                    $b = rand(0, 1) === 1;
                    $i = rand(0, 5);
                    $s = (string) $i;
                    $minMax = ($b ? "min" : "max")($i, rand(6, 9));
                    $replace = ($b ? "str_replace" : "str_ireplace")("a", "b", $s);
                    $list = ($b ? "array_values" : "array_reverse")(ints());
                    $export = ($b ? "var_export" : "print_r")($i, true);
                    $templated = ($b ? "identity" : "strtoupper")($s);
                    $called = call_user_func($b ? "str_replace" : "str_ireplace", "a", "b", $s);',
                'assertions' => [
                    '$minMax' => 'int<0, 9>',
                    '$replace' => 'string',
                    '$list' => 'list<int>',
                    '$export' => 'string',
                    '$templated' => 'string',
                    '$called' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOfAFunctionNameInAConditionAnalysedTwiceKeepsItsAssertions' => [
                'code' => '<?php
                    /** @psalm-assert int $x */
                    function assertsInt(mixed $x): bool {
                        return is_int($x) ? $x > 0 : throw new RuntimeException();
                    }
                    /** @return int|string */
                    function value(): mixed {
                        return 1;
                    }
                    function inDoWhile(): int {
                        $f = "assertsInt";
                        do {
                            $v = value();
                        } while (!$f($v));
                        return $v;
                    }
                    function inMatch(): int {
                        $f = "assertsInt";
                        $v = value();
                        return match (true) {
                            $f($v) => $v,
                            default => $v,
                        };
                    }
                    function takes(int $i): bool {
                        return $i > 2;
                    }
                    function inMatchCondition(): int {
                        $f = "assertsInt";
                        $v = value();
                        return match (true) {
                            rand(0, 1) === 1, $f($v) && takes($v) => 3,
                            default => 4,
                        };
                    }
                    function ofAUnion(bool $b): string {
                        $f = $b ? fn(string $_s): int => rand(0, 1) : "strtoupper";
                        do {
                            $r = "";
                        } while (($r = $f(uniqid())) === "A");
                        return is_int($r) ? "int" : $r;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOfANullableFunctionNameKeepsItsReturnType' => [
                'code' => '<?php
                    $f = rand(0, 1) ? "strtoupper" : null;
                    $r = $f("x");',
                'assertions' => [
                    '$r' => 'string',
                ],
                'ignored_issues' => ['PossiblyNullFunctionCall'],
            ],
            'callOfAUnionWithAFunctionThatNeverReturnsMayReturn' => [
                'code' => '<?php
                    function stop(string $s): never {
                        throw new RuntimeException($s);
                    }
                    function run(callable $c, bool $b): int {
                        $f = $b ? $c : "stop";
                        $f("x");
                        return 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callOfAUnionWithAnAssertingFunctionAssertsNothing' => [
                'code' => '<?php
                    /** @psalm-assert int $x */
                    function assertsInt(mixed $x): void {
                        if (!is_int($x)) {
                            throw new RuntimeException();
                        }
                    }
                    /** @psalm-assert-if-true int $x */
                    function isInt(mixed $x): bool {
                        return is_int($x);
                    }
                    function c(): callable {
                        return "strlen";
                    }
                    /** @return int|string */
                    function value(): mixed {
                        return 1;
                    }
                    $b = rand(0, 1) === 1;
                    $v = value();
                    ($b ? c() : "assertsInt")($v);
                    $w = value();
                    if (!($b ? c() : "isInt")($w)) {
                        throw new RuntimeException();
                    }
                    $x = value();
                    ($b ? c() : "assert")(is_int($x));',
                'assertions' => [
                    '$x' => 'int|string',
                    '$v' => 'int|string',
                    '$w' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOfACallableArrayGivesTheMethodTemplatesTheirBounds' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        public function id(mixed $x): mixed {
                            return $x;
                        }
                        /**
                         * @template T of int|string
                         * @param T $x
                         * @return list<T>
                         */
                        public function wrap(int|string $x): array {
                            return [$x];
                        }
                    }
                    $a = new A();
                    $unbounded = [$a, "id"]("x");
                    $bounded = [$a, "wrap"]("x");',
                'assertions' => [
                    '$unbounded===' => 'mixed',
                    '$bounded===' => 'list<int|string>',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'callableObjectSignatureConstantIsResolved' => [
                'code' => '<?php
                    final class A {
                        const FOO = 1;

                        /** @return object&callable(): self::FOO */
                        public function f(): object {
                            return function (): int { return 1; };
                        }
                    }

                    $y = (new A)->f()();
                ',
                'assertions' => [
                    '$y===' => '1',
                ],
            ],
            'callableObjectSignatureWithStaticConstant' => [
                'code' => '<?php
                    class A {
                        const FOO = 1;

                        /** @param object&callable(): static::FOO $o */
                        public function f(object $o): void {}

                        /** @param class-string<object&callable(): static::FOO> $c */
                        public function g(string $c): void {}
                    }
                ',
            ],
            'templatesAreInferredFromTheSignatureOfACallableObject' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $f
                     * @param list<T> $l
                     * @return list<U>
                     */
                    function mapList(callable $f, array $l): array { return []; }

                    /**
                     * @template T
                     * @param callable(): T $f
                     * @return T
                     */
                    function call0(callable $f) { return $f(); }

                    /** @return object&callable(int): string */
                    function toString(): object { return fn (int $i): string => (string) $i; }

                    /** @return object&callable(): int */
                    function makeInt(): object { return fn (): int => 1; }

                    /** @return list<int> */
                    function ints(): array { return [1, 2]; }

                    $r = mapList(toString(), ints());
                    $m = array_map(toString(), ints());
                    $i = call0(makeInt());
                ',
                'assertions' => [
                    '$r===' => 'list<string>',
                    '$m===' => 'list<string>',
                    '$i===' => 'int',
                ],
            ],
            'isCallableOnAShapeWhoseOtherElementsAreOptionalKeepsTheCallableArray' => [
                'code' => '<?php
                    /**
                     * @param list{0: string, 1: string, 2?: string} $sealed
                     * @param array{a?: string, ...<int, string>} $unsealed
                     */
                    function f(array $sealed, array $unsealed): void {
                        if (is_callable($sealed)) {
                            /** @psalm-check-type-exact $sealed = callable-list{class-string, non-empty-string} */
                        }

                        if (is_callable($unsealed)) {
                            /** @psalm-check-type-exact $unsealed = callable-array{0: class-string, 1: non-empty-string} */
                        }
                    }',
            ],
            'isCallableOnAListOfStringsKeepsTheCallableArray' => [
                'code' => '<?php
                    /**
                     * @param list<string> $list
                     * @param non-empty-list<scalar> $nonEmptyList
                     * @param list<object|string> $objectOrStringList
                     */
                    function f(array $list, array $nonEmptyList, array $objectOrStringList): void {
                        if (is_callable($list)) {
                            /** @psalm-check-type-exact $list = callable-list{class-string, non-empty-string} */
                        }

                        if (is_callable($nonEmptyList)) {
                            /** @psalm-check-type-exact $nonEmptyList = callable-list{class-string, non-empty-string} */
                        }

                        if (is_callable($objectOrStringList)) {
                            /** @psalm-check-type-exact $objectOrStringList = callable-list{class-string|object, non-empty-string} */
                        }
                    }',
            ],
            'isCallableOnAListOfTwoItemsKeepsTheList' => [
                'code' => '<?php
                    /** @param list<mixed> $list */
                    function takesList(array $list): void {
                        echo count($list);
                    }

                    /**
                     * @param list{object, string} $list
                     * @param array{0: object, 1?: string} $optional
                     */
                    function f(array $list, array $optional): void {
                        if (is_callable($list)) {
                            /** @psalm-check-type-exact $list = callable-list{object, string} */;
                            takesList($list);
                        }

                        if (is_callable($optional)) {
                            /** @psalm-check-type-exact $optional = callable-array{0: object, 1: string} */;
                        }
                    }',
            ],
            'arrayWithOtherItemsThanACallableArrayIsNotCallable' => [
                'code' => '<?php
                    /** @return callable-list{object, string} */
                    function c(): array {
                        return [new ArrayObject(), "count"];
                    }

                    $item = c();
                    $item[1] = 5;
                    $character = c();
                    $character[1][0] = "x";
                    $otherKey = c();
                    $otherKey["x"] = 1;
                    $popped = c();
                    array_pop($popped);
                    $reversed = array_reverse(c());',
                'assertions' => [
                    '$item===' => 'list{object, 5}',
                    '$character===' => 'list{object, non-empty-string}',
                    '$otherKey===' => 'array{0: object, 1: string, x: 1}',
                    '$popped===' => 'list{object}',
                    '$reversed===' => 'list{string, object}',
                ],
            ],
            'arrayWithItemsOfACallableArrayWrittenInALoopIsNotCallable' => [
                'code' => '<?php
                    /** @return callable-list{object, string} */
                    function c(): array {
                        return [new ArrayObject(), "count"];
                    }

                    $byKey = c();
                    foreach ($byKey as $key => $_) {
                        $byKey[$key] = 5;
                    }
                    $byReference = c();
                    foreach ($byReference as &$item) {
                        $item = 5;
                    }
                    unset($item);',
                'assertions' => [
                    '$byKey===' => 'list{5|object, 5|string}',
                    '$byReference===' => 'list{5, 5}',
                ],
            ],
            'writeToAnOffsetOfTheObjectOfACallableArrayKeepsItCallable' => [
                'code' => '<?php
                    /** @param callable-list{ArrayAccess<string, int>, "run"} $c */
                    function f(array $c): callable {
                        $c[0]["x"] = 5;
                        return $c;
                    }',
            ],
            'intKeyedGenericArrayOfStringsCanBeIdenticalToACallable' => [
                'code' => '<?php
                    /** @param array<int, string> $names */
                    function f(array $names, callable $c): bool {
                        return $names === $c;
                    }',
            ],
            'literalArraysOfAnExistingMethodAreCallableArrays' => [
                'code' => '<?php
                    final class Foo {
                        public static function bar(): void {}
                        public function inst(): void {}
                    }

                    final class Magic {
                        public function __call(string $name, array $args): void {}
                        public static function __callStatic(string $name, array $args): void {}
                    }

                    /** @return callable-array{string, string} */
                    function existingStatic(): array {
                        return ["Foo", "bar"];
                    }

                    /** @return callable-array{Foo, string} */
                    function existingInstance(): array {
                        return [new Foo(), "inst"];
                    }

                    /** @return callable-array{string, string} */
                    function magic(): array {
                        return ["Magic", "anything"];
                    }

                    /** @return callable-array{object, string} */
                    function magicObject(): array {
                        return [new Magic(), "anything"];
                    }

                    class Base {
                        public function __call(string $name, array $args): void {}
                    }

                    final class Kid extends Base {}

                    /** @return callable-array{object, string} */
                    function inheritedMagicObject(): array {
                        return [new Kid(), "anything"];
                    }

                    /** @param callable-array{object, string} $c */
                    function takesPair(array $c): void {}

                    takesPair([new Magic(), "anything"]);

                    class Open {}

                    // a subclass of a class that is not final can declare the method
                    /** @return callable-array{object, string} */
                    function subclassMayDeclareIt(Open $o): array {
                        return [$o, "notOnOpen"];
                    }

                    // a pair that is not a literal is not proven wrong, so it is accepted
                    /**
                     * @param array{string, string} $pair
                     * @return callable-array{string, string}
                     */
                    function dynamic(array $pair): array {
                        return $pair;
                    }

                    /**
                     * @method static void pseudoStatic()
                     * @method void pseudoInst()
                     */
                    final class WithMethodTag {}

                    /** @return callable-array{string, string} */
                    function pseudoStaticMethod(): array {
                        return ["WithMethodTag", "pseudoStatic"];
                    }

                    /** @return callable-array{object, string} */
                    function pseudoInstanceMethod(): array {
                        return [new WithMethodTag(), "pseudoInst"];
                    }

                    final class Target {
                        public function fromMixin(): void {}
                    }

                    /** @mixin Target */
                    final class HasMixin {}

                    /** @return callable-array{object, string} */
                    function mixinMethod(): array {
                        return [new HasMixin(), "fromMixin"];
                    }

                    /** @mixin Target */
                    class ParentWithMixin {}

                    final class KidOfMixin extends ParentWithMixin {}

                    /** @return callable-array{object, string} */
                    function inheritedMixinMethod(): array {
                        return [new KidOfMixin(), "fromMixin"];
                    }

                    /** @mixin Target */
                    trait TraitWithMixin {}

                    final class UsesTraitWithMixin {
                        use TraitWithMixin;
                    }

                    /** @return callable-array{object, string} */
                    function mixinMethodOfATrait(): array {
                        return [new UsesTraitWithMixin(), "fromMixin"];
                    }

                    enum MagicEnum {
                        case A;
                        public static function __callStatic(string $n, array $a): mixed { return 1; }
                    }

                    /** @return callable-array{string, string} */
                    function magicOfAnEnum(): array {
                        return ["MagicEnum", "anything"];
                    }

                    interface MagicInterface {
                        public static function __callStatic(string $n, array $a): mixed;
                    }

                    /** @return callable-array{string, string} */
                    function magicOfAnInterface(): array {
                        return ["MagicInterface", "anything"];
                    }

                    /** @return callable-array{string, string} */
                    function magicOfALeadingBackslash(): array {
                        return ["\Magic", "anything"];
                    }

                    class ParentOfPm {
                        public function pm(): void {}
                    }

                    final class KidOfPm extends ParentOfPm {}

                    /** @return callable-array{string, string} */
                    function methodNameWithAScope(): array {
                        return ["KidOfPm", "parent::pm"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableOfATemplatedReturnMayBeAClosure' => [
                'code' => '<?php
                    /**
                     * @template TReturn
                     * @param (callable(mixed...): TReturn) $callable
                     */
                    function parallel(callable $callable): bool
                    {
                        if ($callable instanceof \\Closure) {
                            return true;
                        }

                        return false;
                    }',
            ],
            'callableOfThisInATraitIsTheObjectTheMethodIsCalledOn' => [
                'code' => '<?php
                    final class Str {
                        /** @param callable(static): void $callback */
                        public function __construct(?callable $callback = null) {}

                        /**
                         * @template TReturn
                         * @param callable($this): TReturn $callback
                         * @return TReturn
                         */
                        public function when(callable $callback) {
                            return $callback($this);
                        }

                        /** @param callable(static): void $callback */
                        public static function make(callable $callback): void {
                            $callback(new Str());
                        }

                        public function beforeLast(string $s): self {
                            return $this;
                        }
                    }

                    trait CompilesEchos {
                        public function compile(): void {
                            (new Str())->when(function ($str) {
                                return $str->beforeLast(";");
                            });

                            Str::make(function ($str): void {
                                $str->beforeLast(";");
                            });

                            new Str(function ($str): void {
                                $str->beforeLast(";");
                            });
                        }
                    }

                    final class Compiler {
                        use CompilesEchos;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'callableArrayOnAnIntersectionWithATemplate' => [
                'code' => '<?php
                    interface Foo {
                        public function bar(int $i): int;
                    }

                    /**
                     * @template T of object
                     * @param Foo&T $x
                     * @return list<int>
                     */
                    function f($x): array {
                        return array_map([$x, "bar"], [1]);
                    }

                    interface Baz {}
                    interface Qux {}

                    /**
                     * @template T of Baz&Qux
                     * @param Foo&T $x
                     * @return list<int>
                     */
                    function g($x): array {
                        return array_map([$x, "bar"], [1]);
                    }

                    /**
                     * @param Foo&Baz $x
                     * @return list<int>
                     */
                    function h($x): array {
                        return array_map([$x, "bar"], [1]);
                    }',
            ],
            'callableArrayOnAnIntersectionWithATemplateBoundToAnIntersection' => [
                'code' => '<?php
                    interface Foo {}
                    interface Baz {}
                    interface Bar {
                        public function bar(int $i): int;
                    }

                    /**
                     * @template T of Baz&Bar
                     * @param Foo&T $x
                     * @return list<int>
                     */
                    function f($x): array {
                        return array_map([$x, "bar"], [1]);
                    }',
            ],
            'callableArrayOnAnIntersectionWithATemplateBoundToATemplate' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {
                        public function bar(int $i): int;
                    }

                    /**
                     * @template U of Bar
                     * @template T of U
                     * @param Foo&T $x
                     * @return list<int>
                     */
                    function f($x): array {
                        return array_map([$x, "bar"], [1]);
                    }',
            ],
            'callableArrayOnATemplateIntersectedWithTheClassOfTheMethod' => [
                'code' => '<?php
                    interface Foo {}
                    interface Bar {
                        public function bar(int $i): int;
                    }

                    /**
                     * @template T of Foo
                     * @param T&Bar $x
                     * @return list<int>
                     */
                    function f($x): array {
                        return array_map([$x, "bar"], [1]);
                    }',
            ],
            'sessionGcCallbackTakesAnInt' => [
                'code' => '<?php
                    declare(strict_types=1);

                    session_set_save_handler(
                        static fn(string $path, string $name): bool => $path !== $name,
                        static fn(): bool => true,
                        static fn(string $id): string => $id,
                        static fn(string $id, string $data): bool => $id !== $data,
                        static fn(string $id): bool => $id !== "",
                        static fn(int $max_lifetime): int => $max_lifetime,
                    );',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'sessionReadAndUpdateTimestampCallbacksHaveTheSignatureOfTheInterface' => [
                'code' => '<?php
                    declare(strict_types=1);

                    session_set_save_handler(
                        static fn(string $path, string $name): bool => $path !== $name,
                        static fn(): bool => true,
                        static fn(string $id): string|false => $id === "" ? false : $id,
                        static fn(string $id, string $data): bool => $id !== $data,
                        static fn(string $id): bool => $id !== "",
                        static fn(): bool => true,
                        static fn(): string => "id",
                        static fn(string $id): bool => $id !== "",
                        static fn(string $id, string $data): bool => $id !== $data,
                    );',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
                'php_version' => '8.0',
            ],
            'nonPublicCallbackOfANativeFunctionWrittenInAnotherCase' => [
                'code' => '<?php
                    final class A {
                        private function twice(int $i): int {
                            return $i * 2;
                        }
                        /** @return list<int> */
                        public function upper(): array {
                            return ARRAY_MAP([$this, "twice"], [1, 2]);
                        }
                        /** @return list<int> */
                        public function mixed(): array {
                            return \\Array_Map([$this, "twice"], [1, 2]);
                        }
                    }',
            ],
            'closureWithATypedParamIsACallableOfNever' => [
                'code' => '<?php
                    /** @param callable(never): string $callback */
                    function takesCallable(callable $callback): void {}

                    takesCallable(function (string $value): string {
                        return strtoupper($value);
                    });',
            ],
            'typedClosureParamsOfAMatchOfAResultUnion' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TError
                     */
                    interface Result {
                        /**
                         * @template TReturn
                         * @param callable(TValue): TReturn $ok_fn
                         * @param callable(TError): TReturn $err_fn
                         * @return TReturn
                         */
                        public function match(callable $ok_fn, callable $err_fn): mixed;
                    }

                    /**
                     * @template TValue
                     * @implements Result<TValue, never>
                     */
                    final class Ok implements Result {
                        /** @param TValue $value */
                        public function __construct(private mixed $value) {}

                        public function match(callable $ok_fn, callable $err_fn): mixed {
                            return $ok_fn($this->value);
                        }
                    }

                    /**
                     * @template TError
                     * @implements Result<never, TError>
                     */
                    final class Err implements Result {
                        /** @param TError $error */
                        public function __construct(private mixed $error) {}

                        public function match(callable $ok_fn, callable $err_fn): mixed {
                            return $err_fn($this->error);
                        }
                    }

                    /** @return Ok<int>|Err<string> */
                    function compute(bool $success): Ok|Err {
                        return $success ? new Ok(1) : new Err("failure");
                    }

                    function withTypedParameters(bool $success): string {
                        return compute($success)->match(
                            fn (int $value): string => (string) $value,
                            fn (string $error): string => $error,
                        );
                    }

                    function withAnUntypedOkParameter(bool $success): string {
                        return compute($success)->match(
                            fn ($value): string => (string) $value,
                            fn (string $error): string => $error,
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableOfThisTakesTheTemplatesOfTheObject' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    interface Items extends Countable {
                        /** @param callable($this): void $callback */
                        public function each(callable $callback): void;

                        /** @param callable(static): void $callback */
                        public function eachStatic(callable $callback): void;
                    }

                    /** @template T */
                    final class Box {
                        /** @param callable($this): void $callback */
                        public function each(callable $callback): void { $callback($this); }

                        /** @param callable(static): void $callback */
                        public function eachStatic(callable $callback): void { $callback($this); }
                    }

                    /** @param Items<int, string> $items */
                    function useItems(Items $items): void {
                        $items->each(function ($i): void { echo count($i); });
                        $items->eachStatic(
                            /** @param Items<int, string> $i */
                            function (Items $i): void { echo count($i); }
                        );
                    }

                    /** @param Box<int> $box */
                    function useBox(Box $box): void {
                        $box->eachStatic(function ($_b): void {});
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableOfThisForwardedInATraitWithABoundedTemplate' => [
                'code' => '<?php
                    /** @template TKey of array-key */
                    trait Conditionable {
                        /**
                         * @template R
                         * @param callable($this): R $callback
                         */
                        public function when(callable $callback): void {
                            $callback($this);
                        }

                        /** @param callable(static, TKey): void $callback */
                        public function each(callable $callback): void {}

                        /**
                         * @template R
                         * @param callable($this): R $callback
                         * @param callable(static, TKey): void $each
                         */
                        public function whenEmpty(callable $callback, callable $each): void {
                            $this->when($callback);
                            $this->each($each);

                            (function () use ($callback): void {
                                $this->when($callback);
                            })();
                        }
                    }

                    /** @template TKey of array-key */
                    class Collection {
                        /** @use Conditionable<TKey> */
                        use Conditionable;
                    }

                    /** @template TKey of array-key */
                    final class FinalCollection {
                        /** @use Conditionable<TKey> */
                        use Conditionable;
                    }

                    final class Strings {
                        /** @use Conditionable<string> */
                        use Conditionable;
                    }',
            ],
            'callableOfStaticOfAnotherObjectOfTheClassUsingATrait' => [
                'code' => '<?php
                    /** @template TModel of object */
                    trait Queries {
                        /** @param Closure(static): void $callback */
                        public function where(Closure $callback): void {}

                        /**
                         * @template TRelated of object
                         * @param Builder<TRelated> $query
                         * @param Closure(Builder<TRelated>): void $callback
                         */
                        public function whereRelated(Builder $query, Closure $callback): void {
                            $query->where($callback);
                        }
                    }

                    /** @template TModel of object */
                    final class Builder {
                        /** @use Queries<TModel> */
                        use Queries;
                    }',
            ],
            'callableOfThisForwardedInATraitWithoutTemplatesUsedByAGenericClass' => [
                'code' => '<?php
                    trait Tappable {
                        /** @param callable($this): void $callback */
                        public function tap(callable $callback): void {
                            $callback($this);
                        }

                        /** @param callable($this): void $callback */
                        public function tapTwice(callable $callback): void {
                            $this->tap($callback);
                            $this->tap($callback);
                        }
                    }

                    /** @template T of object */
                    class Box {
                        use Tappable;
                    }

                    /** @template T of object */
                    final class FinalBox {
                        use Tappable;
                    }',
            ],
            'callableOfThisOfAParentWithoutTemplatesTakesTheTemplatesOfTheObject' => [
                'code' => '<?php
                    class Tappable {
                        /** @param callable($this): void $callback */
                        public function tap(callable $callback): void {
                            $callback($this);
                        }
                    }

                    /** @template T of object */
                    class Box extends Tappable {
                        /** @param T $value */
                        public function __construct(public object $value) {}

                        /** @param callable($this): void $callback */
                        public function tapTwice(callable $callback): void {
                            $this->tap($callback);
                            $this->tap(function ($box): void {
                                echo $box->value::class;
                            });
                        }
                    }

                    /** @param Box<ArrayObject<int, int>> $box */
                    function useBox(Box $box): void {
                        $box->tap(function ($b): void {
                            echo count($b->value);
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'truthyCheckOfANullableCallableIsNotRisky' => [
                'code' => '<?php
                    function f(?callable $c): void {
                        if ($c) {
                            $c();
                        }
                    }',
            ],
            'closureReturningAValueWhoseNullOrFalseIsIgnoredFitsACallableReturningAString' => [
                'code' => '<?php
                    /**
                     * @return string|null
                     * @psalm-ignore-nullable-return
                     */
                    function clean(string $s) {
                        return $s === "" ? null : $s;
                    }

                    /**
                     * @return string|false
                     * @psalm-ignore-falsable-return
                     */
                    function cleanOrFalse(string $s) {
                        return $s === "" ? false : $s;
                    }

                    /** @param callable(string): string $callback */
                    function apply(callable $callback): void {
                        echo $callback("a");
                    }

                    apply(fn(string $s) => clean($s));
                    apply(fn(string $s) => cleanOrFalse($s));
                    apply(function (string $s) {
                        return clean($s);
                    });
                    apply("clean");',
            ],
            'internalFunctionWhoseFalseIsIgnoredFitsACallableReturningAString' => [
                'code' => '<?php
                    /** @param callable(string): string $callback */
                    function apply(callable $callback): void {
                        echo $callback("a");
                    }

                    apply("file_get_contents");
                    apply(file_get_contents(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'internalFunctionWithSeveralSignaturesWhoseFalseIsIgnored' => [
                'code' => '<?php
                    /** @param callable(int, string): string $callback */
                    function apply(callable $callback): void {
                        echo $callback(LC_ALL, "a");
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    apply("setlocale");
                    apply(setlocale(...));

                    $closure = setlocale(...);
                    takesString($closure(LC_ALL, "a", "b"));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'iterableFoundCallableIsACallable' => [
                'code' => '<?php
                    function setCallback(callable $c): void {}

                    /** @param callable|iterable<string>|null $c */
                    function f(callable|iterable|null $c): void {
                        if (is_callable($c)) {
                            setCallback($c);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'narrowingThisInAConstructorKeepsWhatItsPropertiesAreInitialisedWith' => [
                'code' => '<?php
                    interface Marker {}

                    final class Definition {
                        public function add(): void {}
                    }

                    class Command {
                        private Definition $definition;
                        private ?int $code = null;

                        public function __construct() {
                            $this->definition = new Definition();

                            if (is_callable($this) && rand(0, 1)) {
                                $this->code = 1;
                            }

                            if ($this instanceof Marker && rand(0, 1)) {
                                $this->code = 2;
                            }

                            $this->definition->add();
                        }
                    }',
            ],
            'narrowingAVariableToAnInterfaceKeepsWhatItsPropertiesAreAssigned' => [
                'code' => '<?php
                    interface Marker {}

                    class Open {
                        public ?string $p = null;
                    }

                    $x = new Open();
                    $x->p = "set";

                    if ($x instanceof Marker && rand(0, 1)) {
                        echo "marked";
                    }

                    if (is_callable($x) && rand(0, 1)) {
                        echo "callable";
                    }

                    $p = $x->p;',
                'assertions' => [
                    '$p===' => '\'set\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableReassignedInABranchOfANarrowingForgetsWhatItsPropertiesAreAssigned' => [
                'code' => '<?php
                    interface Marker {}

                    class Open {
                        public ?string $p = null;
                    }

                    function other(): Open {
                        return new Open();
                    }

                    $x = new Open();
                    $x->p = "set";

                    if ($x instanceof Marker && rand(0, 1)) {
                        $x = other();
                    }

                    $p = $x->p;',
                'assertions' => [
                    '$p===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofAnInterfaceOfACallableInAUnionKeepsTheTypeArguments' => [
                'code' => '<?php
                    /**
                     * @param IteratorAggregate<int, string>|(callable(): Generator<int, string>) $source
                     * @return Traversable<int, string>
                     */
                    function makeIterator($source): Traversable {
                        if ($source instanceof IteratorAggregate) {
                            return $source->getIterator();
                        }

                        return $source();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofAnInterfaceOnACallableIsPossible' => [
                'code' => '<?php
                    interface ShutdownInterface {
                        public function reset(bool $s): void;
                    }

                    function f(callable $fn): void {
                        if ($fn instanceof ShutdownInterface) {
                            $fn->reset(true);
                        }
                    }

                    /** @param callable(string):(?string) $resolver */
                    function g($resolver): void {
                        if ($resolver instanceof ShutdownInterface) {
                            $resolver->reset(false);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableCheckOfThisInAConstructorKeepsThePropertiesForAChild' => [
                'code' => '<?php
                    class Definition {
                        public function add(array $items): void {}
                    }

                    class Command {
                        private Definition $definition;
                        private ?Closure $code = null;

                        public function __construct(?callable $code = null) {
                            $this->definition = new Definition();

                            if (is_callable($this) && $code === null) {
                                $this->code = Closure::fromCallable($this);
                            }

                            $this->configure();
                        }

                        protected function configure(): void {}

                        public function setDefinition(array|Definition $definition): void {
                            if ($definition instanceof Definition) {
                                $this->definition = $definition;
                            } else {
                                $this->definition->add($definition);
                            }
                        }
                    }

                    class DebugCommand extends Command {
                        protected string $name;

                        protected function configure(): void {
                            $this->name = "debug";
                            $this->setDefinition([]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableCheckOfThisInAParentConstructorOfAFinalClass' => [
                'code' => '<?php
                    class Command {
                        public string $result = "none";

                        public function __construct() {
                            if (is_callable($this)) {
                                $this->result = get_debug_type($this());
                            }
                        }
                    }

                    final class Plain extends Command {
                        private int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }

                        public function size(): int {
                            return $this->size;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableCheckOfThisInAParentConstructorOfAFinalClassThatReturnsEarly' => [
                'code' => '<?php
                    class Command {
                        public string $result = "none";

                        public function __construct() {
                            if (!is_callable($this)) {
                                return;
                            }

                            $this->result = get_debug_type($this()) . $this->result;
                        }
                    }

                    final class Plain extends Command {
                        private int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }

                        public function size(): int {
                            return $this->size;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableCheckOfThisRepeatedInAParentConstructorOfAFinalClass' => [
                'code' => '<?php
                    class Command {
                        public int $result = 0;

                        public function __construct() {
                            if (is_callable($this)) {
                                $this->result = 1;
                            }

                            echo "between";

                            if (is_callable($this)) {
                                $this->result++;
                            }

                            $this->result += match (true) {
                                is_callable($this) => 1,
                                default => 2,
                            };
                        }
                    }

                    final class Plain extends Command {
                        public int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchOnACallableCheckOfThisInAParentConstructorOfAFinalClass' => [
                'code' => '<?php
                    class Command {
                        public int $result = 0;

                        public function __construct() {
                            switch (true) {
                                case is_callable($this):
                                    $result = 1;
                                    break;
                                default:
                                    $result = 3;
                            }

                            $this->result = $result;
                        }
                    }

                    final class Plain extends Command {
                        public int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }
                    }',
            ],
            'valueOfTheBranchAFinalClassNeverReachesInAParentConstructor' => [
                'code' => '<?php
                    class Command {
                        public int $result = 0;

                        public function __construct() {
                            $count = is_callable($this) ? 1 : null;

                            if ($count !== null) {
                                echo $count;
                            }

                            if (is_callable($this)) {
                                $size = 1;
                            } else {
                                $size = "2";
                            }

                            $this->result = strlen((string) $size);
                        }
                    }

                    final class Plain extends Command {
                        public int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }
                    }',
            ],
            'callableCheckOfThisInAMethodCalledByAParentConstructorOfAFinalClass' => [
                'code' => '<?php
                    class Command {
                        public string $result = "none";

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $this->result = is_callable($this) ? get_debug_type($this()) : $this->result;
                        }
                    }

                    final class Plain extends Command {
                        private int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }

                        public function size(): int {
                            return $this->size;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableCheckOfThisInATraitUsedByAFinalClass' => [
                'code' => '<?php
                    trait Runs {
                        public string $result = "none";

                        public function run(): void {
                            if (is_callable($this)) {
                                $this->result = get_debug_type($this());
                            }
                        }
                    }

                    final class Plain {
                        use Runs;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableThenInstanceofCheckOfThisInATraitUsedByAFinalClass' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    trait Runs {
                        public string $result = "none";

                        public function run(): void {
                            if (is_callable($this) && $this instanceof HasName) {
                                $this->result = $this->name() . get_debug_type($this()) . $this->result;
                            }
                        }
                    }

                    final class Plain {
                        use Runs;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedCallableCheckOfThisInATraitUsedByAnInvokableClass' => [
                'code' => '<?php
                    trait Runs {
                        public string $result = "none";

                        public function run(): void {
                            if (!is_callable($this)) {
                                $this->result = "not callable" . $this->result;
                            }
                        }
                    }

                    final class Plain {
                        use Runs;

                        public function __invoke(): void {}
                    }',
            ],
            'negatedCallableCheckOfThisInAParentConstructorOfAnInvokableClass' => [
                'code' => '<?php
                    class Command {
                        public string $result = "none";

                        public function __construct() {
                            if (!is_callable($this)) {
                                $this->result = "not callable" . $this->result;
                            }
                        }
                    }

                    final class Invokable extends Command {
                        private int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }

                        public function __invoke(): int {
                            return $this->size;
                        }
                    }',
            ],
            'callableCanBeIdenticalToAnInterfaceOrANonFinalClass' => [
                'code' => '<?php
                    interface Handler {}

                    class Command {}

                    function handler(): Handler {
                        return new class implements Handler {};
                    }

                    function command(): Command {
                        return new Command();
                    }

                    function callback(): callable {
                        return "strlen";
                    }

                    $handler = handler();
                    $command = command();
                    $callback = callback();
                    $sameHandler = null;
                    $sameCommand = null;

                    if ($handler === $callback) {
                        $sameHandler = $handler;
                    }

                    if ($callback === $command) {
                        $sameCommand = $callback;
                    }',
                'assertions' => [
                    '$sameHandler===' => 'Handler&callable-object|null',
                    '$sameCommand===' => 'Command&callable-object|null',
                ],
            ],
            'isCallableOfAnInterfaceAndOfANonFinalClassKeepsThemCallable' => [
                'code' => '<?php
                    interface Handler {}

                    class Command {}

                    function handler(): Handler {
                        return new class implements Handler {};
                    }

                    function command(): Command {
                        return new Command();
                    }

                    $handler = handler();
                    $command = command();
                    $narrowedHandler = null;
                    $narrowedCommand = null;

                    if (is_callable($handler)) {
                        $handler();
                        $narrowedHandler = $handler;
                    }

                    if (is_callable($command)) {
                        $command();
                        $narrowedCommand = $command;
                    }',
                'assertions' => [
                    '$narrowedHandler===' => 'Handler&callable-object|null',
                    '$narrowedCommand===' => 'Command&callable-object|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'isCallableOfAnObjectShapeKeepsItsProperties' => [
                'code' => '<?php
                    /** @param callable-object $c */
                    function takesCallableObject(object $c): void {}

                    /** @param object{a: int} $o */
                    function f(object $o): int {
                        if (!is_callable($o)) {
                            return $o->a;
                        }

                        $o();
                        takesCallableObject($o);
                        /** @psalm-check-type-exact $o = object{a: int}&callable-object */;

                        return $o->a;
                    }

                    /**
                     * @template T of object{a: int}
                     * @param T $o
                     */
                    function g(object $o): int {
                        if (is_callable($o)) {
                            $o();

                            return $o->a;
                        }

                        return 0;
                    }',
            ],
            'callableObjectFoundTraversableOrCountableStaysCallable' => [
                'code' => '<?php
                    /** @param callable-object $o */
                    function f(object $o): void {
                        if ($o instanceof Traversable) {
                            $o();
                        }

                        if (is_iterable($o)) {
                            $o();
                        }

                        if (is_countable($o)) {
                            $o();
                            echo count($o);
                        }
                    }

                    /** @param callable-object(int): string $o */
                    function g(object $o): string {
                        return $o instanceof Countable ? $o(count($o)) : "";
                    }',
            ],
            'callableObjectCanBeIdenticalToAnObjectShape' => [
                'code' => '<?php
                    /**
                     * @param callable-object $c
                     * @param object{a: int} $o
                     */
                    function f(object $c, object $o): int {
                        if ($c === $o) {
                            $c();

                            return $c->a;
                        }

                        if ($o === $c) {
                            $o();

                            return $o->a;
                        }

                        return 0;
                    }',
            ],
            'callableObjectFoundOfAnObjectShapeKeepsItsSignature' => [
                'code' => '<?php
                    /** @psalm-assert object{a: int} $value */
                    function assertShape(mixed $value): void {}

                    /** @param callable-object(int): string $o */
                    function f(object $o): void {
                        assertShape($o);
                        $mapped = array_map($o, [1]);
                        $invoked = $o->__invoke(1);
                        $closure = $o(...);
                        /** @psalm-check-type-exact $mapped = list{string} */;
                        /** @psalm-check-type-exact $invoked = string */;
                        /** @psalm-check-type-exact $closure = Closure(int): string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableObjectShapeIsCalledWithTheKnownSignature' => [
                'code' => '<?php
                    class Open {
                        public function __invoke(string $s): int {
                            return strlen($s);
                        }
                    }

                    /**
                     * @param object{a: int} $s
                     * @param callable-object(int): string $c
                     */
                    function f(object $s, object $c): void {
                        if (is_callable($s) && $c === $s) {
                            $called = $c(1);
                            /** @psalm-check-type-exact $called = string */;
                        }
                    }

                    /**
                     * @param object{a: int}&Open&callable-object $o
                     * @param object{a: int}&Open $p
                     */
                    function g(object $o, object $p): void {
                        $invoked = $o->__invoke("x");
                        $called = $o("x");
                        $other = $p("x");
                        /** @psalm-check-type-exact $invoked = int */;
                        /** @psalm-check-type-exact $called = int */;
                        /** @psalm-check-type-exact $other = int */;
                    }',
            ],
            'callableObjectShapeOfAnInterfaceHasTheDeclaredSignature' => [
                'code' => '<?php
                    interface I {
                        public function __invoke(int $i): int|string;
                    }

                    /**
                     * @param object{a: int}&I&callable-object(int): int $o
                     * @return callable(int): int
                     */
                    function f(object $o): callable {
                        $called = $o(1);
                        $invoked = $o->__invoke(1);
                        /** @psalm-check-type-exact $called = int */;
                        /** @psalm-check-type-exact $invoked = int */;

                        return $o;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableCanBeIdenticalToAnObjectShape' => [
                'code' => '<?php
                    /** @param object{a: int} $o */
                    function f(callable $c, object $o): int {
                        return $c === $o ? $c->a : 0;
                    }',
            ],
            'genericCallableObjectShapeInfersItsTemplates' => [
                'code' => '<?php
                    /**
                     * @param object{a: int}&callable-object<T>(T): T $c
                     * @param object{a: int}&Closure<T>(T): T $d
                     */
                    function f(object $c, object $d): void {
                        $called = $c(1);
                        $closed = $d(1);
                        /** @psalm-check-type-exact $called = 1 */;
                        /** @psalm-check-type-exact $closed = 1 */;
                    }',
            ],
            'callableObjectShapeIsCalledAndAcceptedForACallable' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}

                    /** @param callable-object $c */
                    function takesCallableObject(object $c): void {}

                    /** @param object{a: int}&callable-object $o */
                    function f(object $o): int {
                        $o();
                        takesCallable($o);
                        takesCallableObject($o);

                        return $o->a;
                    }

                    /** @param object{a: int}&Countable&callable-object(int): string $o */
                    function g(object $o): string {
                        return $o(1);
                    }

                    /** @param object{a: int}&Closure(int): string $o */
                    function h(object $o): string {
                        return $o(1);
                    }

                    /** @param iterable<int, int>&callable-object $o */
                    function i(iterable $o): void {
                        $o();
                    }',
            ],
            'callableArrayNamingAMagicMethodMatchesATypedCallable' => [
                'code' => '<?php
                    /**
                     * @method int magic(string $s)
                     */
                    class Foo {
                        public function __call(string $name, array $arguments): mixed {
                            return 1;
                        }
                    }

                    /** @param callable(string): int $c */
                    function take(callable $c): void {
                        $c("x");
                    }

                    take([new Foo(), "magic"]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableArrayOfAMagicMethodHasTheTemplatesOfItsObject' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     * @method void set(T $value)
                     */
                    interface Box {}

                    /** @param callable(): int $c */
                    function takeGetter(callable $c): void {}

                    /** @param callable(int): void $c */
                    function takeSetter(callable $c): void {}

                    /**
                     * @template R
                     * @param callable(): R $c
                     * @return R
                     */
                    function apply(callable $c): mixed {
                        return $c();
                    }

                    /**
                     * @param Box<int> $box
                     * @return array{int}
                     */
                    function test(Box $box): array {
                        takeGetter([$box, "get"]);
                        takeSetter([$box, "set"]);

                        return [apply([$box, "get"])];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callablesOfAClassExtendingAGenericClassHaveTheTypesItBinds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method static T make()
                     */
                    abstract class Box {
                        /** @return T */
                        abstract public static function real(): mixed;

                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }

                        public static function __callStatic(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    /** @extends Box<int> */
                    abstract class IntBox extends Box {}

                    /** @param callable(): int $c */
                    function take(callable $c): void {}

                    function test(IntBox $box): void {
                        take([$box, "make"]);
                        take([$box, "real"]);
                        take([IntBox::class, "real"]);
                        take("IntBox::make");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callablesOfAnEnumUsingAGenericTraitHaveTheTypesItBinds' => [
                'code' => '<?php
                    /** @template T */
                    trait Gets {
                        /** @return T|null */
                        public function get(): mixed {
                            return null;
                        }
                    }

                    enum Suit {
                        /** @use Gets<string> */
                        use Gets;

                        case Hearts;
                    }

                    $closure = Closure::fromCallable([Suit::Hearts, "get"]);',
                'assertions' => [
                    '$closure===' => 'Closure[impure]():(null|string)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callablesOfATraitMethodInheritingTheTemplatesOfTheInterface' => [
                'code' => '<?php
                    interface Handler {
                        /**
                         * @template U of int
                         * @param U $x
                         * @param list<U> $list
                         */
                        public function __invoke(int $x, array $list): void;
                    }

                    trait Handles {
                        public function __invoke(int $x, array $list): void {}
                    }

                    final class C implements Handler {
                        use Handles;
                    }

                    /** @param Closure(int, list<int>): void $c */
                    function takeClosure(Closure $c): void {}

                    /** @param callable(int, list<int>): void $c */
                    function takeCallable(callable $c): void {}

                    function test(C $c): void {
                        takeCallable($c);
                        takeCallable([$c, "__invoke"]);

                        $of_object = Closure::fromCallable($c);
                        $of_object(1, [1]);
                        takeClosure($of_object);

                        $of_method = Closure::fromCallable([$c, "__invoke"]);
                        $of_method(1, [1]);
                        takeClosure($of_method);

                        $first_class = $c(...);
                        $first_class(1, [1]);
                        takeClosure($first_class);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableArrayOfAMagicMethodReturningStatic' => [
                'code' => '<?php
                    /** @method static with(int $x) */
                    interface Fluent {}

                    /** @param callable(int): Fluent $c */
                    function take(callable $c): void {}

                    function test(Fluent $fluent): void {
                        take([$fluent, "with"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'invokeOfATraitReturningSelfReturnsTheClassUsingIt' => [
                'code' => '<?php
                    trait ReturnsSelf {
                        /** @return self */
                        public function __invoke() {
                            return $this;
                        }
                    }

                    class A {
                        use ReturnsSelf;
                    }

                    class B extends A {}

                    /** @param callable(): A $c */
                    function take(callable $c): void {}

                    function test(A $a, B $b): void {
                        take($a);
                        take($b);
                    }',
            ],
            'invokeOfAnObjectBoundToTheTemplateOfItsOwnClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __invoke(mixed $value): void {}

                        /** @param callable(list<T>): void $c */
                        private function take(callable $c): void {}

                        /** @param Box<list<T>> $box */
                        public function test(Box $box): void {
                            $this->take($box);
                            $this->take([$box, "__invoke"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableArrayOfAMagicMethodGuardedByMethodExists' => [
                'code' => '<?php
                    /**
                     * @method void magic()
                     */
                    class Foo {
                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    function call(callable $_callable): void {}

                    function test(Foo $foo): void {
                        if (method_exists($foo, "magic")) {
                            call([$foo, "magic"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableArrayOfAMagicMethodDeclaredByAnAnnotation' => [
                'code' => '<?php
                    /**
                     * @method void magic()
                     * @method static void staticMagic()
                     */
                    class Foo {
                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }

                        public static function __callStatic(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    function call(callable $_callable): void {}

                    function test(Foo $foo): void {
                        call([$foo, "magic"]);
                        call([Foo::class, "staticMagic"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableArrayOfATraitInstanceMethodAnnotationBindsSelfAndParent' => [
                'code' => '<?php
                    /** @method self me(parent $base) */
                    trait Tags {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Base {}

                    class Item extends Base {
                        use Tags;
                    }

                    final class Child extends Item {}

                    /** @param callable(Base): Item $c */
                    function take(callable $c): void {}

                    function test(Child $item): void {
                        take([$item, "me"]);
                        $return = Closure::fromCallable([$item, "me"])(new Base());
                        /** @psalm-check-type-exact $return = Item */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableArrayOfATraitInstanceMethodAnnotationExpandsParentConstantInIntMask' => [
                'code' => '<?php
                    class Base {
                        public const FLAG = 1;
                    }

                    /** @method int-mask<parent::FLAG> flags() */
                    trait Tags {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return 1;
                        }
                    }

                    class Item extends Base {
                        use Tags;
                    }

                    final class Child extends Item {}

                    $child = new Child();
                    $direct = $child->flags();
                    $viaArray = Closure::fromCallable([$child, "flags"])();',
                'assertions' => ['$direct===' => '0|1', '$viaArray===' => '0|1'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableArrayOfATraitStaticMethodAnnotationBindsSelfAndParent' => [
                'code' => '<?php
                    /** @method static parent up(self $item) */
                    trait Tags {
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Base {}

                    class Item extends Base {
                        use Tags;
                    }

                    final class Child extends Item {}

                    /** @param callable(Item): Base $c */
                    function take(callable $c): void {}

                    take([Child::class, "up"]);
                    $return = Closure::fromCallable([Child::class, "up"])(new Item());',
                'assertions' => ['$return===' => 'Base'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callCallableArrayOfAStaticMethodTagUsingATemplateOfItsClassOnAChildClass' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method static void put(T $v)
                     */
                    abstract class Model {
                        /** @param array<mixed> $a */
                        public static function __callStatic(string $n, array $a): void {}
                    }

                    /** @extends Model<int> */
                    final class User extends Model {}

                    User::put(1);
                    call_user_func([User::class, "put"], 1);
                    call_user_func("User::put", 1);
                    $f = [User::class, "put"];
                    $f(1);',
            ],
            'callCallableArrayOfAStaticMethodTagDeclaredSeveralTimes' => [
                'code' => '<?php
                    /**
                     * @method static int make(int $i)
                     * @method static int make(string $s, int $n)
                     */
                    final class Model {
                        /** @param array<mixed> $a */
                        public static function __callStatic(string $n, array $a): int { return count($a); }
                    }

                    echo Model::make(1);
                    echo Model::make("a", 1);
                    echo call_user_func("Model::make", 1);
                    echo call_user_func([Model::class, "make"], "a", 1);',
            ],
            'callCallableArrayOfAMethodTagDeclaredSeveralTimes' => [
                'code' => '<?php
                    /**
                     * @method int make(int $i)
                     * @method int make(string $s, int $n)
                     */
                    final class Model {
                        /** @param array<mixed> $a */
                        public function __call(string $n, array $a): int { return count($a); }
                    }

                    function f(Model $m): void {
                        echo $m->make(1);
                        echo $m->make("a", 1);
                        echo call_user_func([$m, "make"], 1);
                        echo call_user_func([$m, "make"], "a", 1);
                    }',
            ],
            'callCallableArrayOfAStaticMethodTagRedeclaringTheMethodTagOfAnInterface' => [
                'code' => '<?php
                    /** @method int make(int $i) */
                    interface Maker {}

                    /** @method static int make(string $s) */
                    final class Model implements Maker {
                        /** @param array<mixed> $a */
                        public function __call(string $n, array $a): int { return count($a); }

                        /** @param array<mixed> $a */
                        public static function __callStatic(string $n, array $a): int { return count($a); }
                    }

                    echo Model::make("a");
                    echo call_user_func([Model::class, "make"], "a");
                    echo call_user_func("Model::make", "a");

                    function f(Model $m): void {
                        echo $m->make(1);
                        echo call_user_func([$m, "make"], 1);
                    }',
            ],
            'callCallableArrayOfAStaticMethodTagRedeclaringAnInheritedMethod' => [
                'code' => '<?php
                    class Model {
                        public static function make(int $i): int { return $i; }
                    }

                    /** @method static int make(int|string $i) */
                    final class User extends Model {}

                    /** @param class-string<User> $class */
                    function f(string $class): void {
                        echo $class::make("a");
                        echo call_user_func([$class, "make"], "a");
                    }

                    echo User::make("a");
                    echo call_user_func([User::class, "make"], "a");
                    echo call_user_func("User::make", "a");',
            ],
            'callableOfAMagicStaticMethodOfAClassWithoutMagicCall' => [
                'code' => '<?php
                    /** @method static int make(string $x) */
                    class Foo {
                        public static function __callStatic(string $name, array $arguments): mixed {
                            return 1;
                        }

                        public static function inside(): void {
                            call([self::class, "make"]);
                            call([static::class, "make"]);
                        }
                    }

                    final class Bar extends Foo {
                        public static function fromChild(): void {
                            call([parent::class, "make"]);
                        }
                    }

                    /**
                     * @template T
                     * @param callable(string): T $callable
                     * @return T
                     */
                    function call(callable $callable) {
                        return $callable("a");
                    }

                    $array = call([Foo::class, "make"]);
                    $string = call("Foo::make");
                    $concat = call(Foo::class . "::make");
                    $otherCase = call([Foo::class, "MAKE"]);
                    $child = call([Bar::class, "make"]);
                    $mapped = array_map([Foo::class, "make"], ["a"]);',
                'assertions' => [
                    '$array===' => 'int',
                    '$string===' => 'int',
                    '$concat===' => 'int',
                    '$otherCase===' => 'int',
                    '$child===' => 'int',
                    '$mapped===' => 'list{int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableStringOfAMagicStaticMethodOfTheCallingClass' => [
                'code' => '<?php
                    /** @method static int make(string $x) */
                    class Foo {
                        public static function __callStatic(string $name, array $arguments): mixed {
                            return 1;
                        }

                        public static function take(callable $c): void {}

                        public static function inside(): void {
                            self::take(self::class . "::make");
                            self::take("self::make");
                            self::take(static::class . "::make");
                            $mapped = array_map(self::class . "::make", ["a"]);
                            /** @psalm-check-type-exact $mapped = list{int} */;
                        }
                    }

                    final class Bar extends Foo {
                        public static function fromChild(): void {
                            self::take(parent::class . "::make");
                            self::take(self::class . "::make");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion', 'DeprecatedSyntax'],
                'php_version' => '8.0',
            ],
            'invokeInheritedGenericFirstClassCallable' => [
                'code' => '<?php
                    class Helpers {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public static function identity($value) { return $value; }
                    }
                    final class Child extends Helpers {}
                    $method = "identity";
                    $instance = (new Child())->{$method}(...);
                    $static = Child::{$method}(...);
                    $text = $instance("hello");
                    $number = $static(42);',
                'assertions' => [
                    '$text===' => "'hello'",
                    '$number===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeGenericFirstClassFunctionCallable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function identity($value) { return $value; }
                    $identity = identity(...);
                    $text = $identity("hello");
                    $number = $identity(42);',
                'assertions' => [
                    '$text===' => "'hello'",
                    '$number===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeGenericFirstClassStaticCallable' => [
                'code' => '<?php
                    final class Helpers {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public static function identity($value) { return $value; }
                    }
                    $identity = Helpers::identity(...);
                    $copy = $identity(...);
                    $text = $copy("hello");
                    $number = $identity(42);',
                'assertions' => [
                    '$text===' => "'hello'",
                    '$number===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableWithCapturedTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return Closure(): T
                     */
                    function capture($value): Closure {
                        $closure = /** @return T */ static fn () => $value;
                        return $closure(...);
                    }
                    $closure = capture("hello");
                    $copy = $closure(...);
                    $text = $copy();',
                'assertions' => ['$text===' => "'hello'"],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeGenericFirstClassMethodCallable' => [
                'code' => '<?php
                    final class Helpers {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public function identity($value) { return $value; }
                    }
                    $identity = (new Helpers())->identity(...);
                    $text = $identity("hello");
                    $number = $identity(42);',
                'assertions' => [
                    '$text===' => "'hello'",
                    '$number===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfHigherOrderGenericFunction' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param callable(A): B $f
                     * @param list<A> $list
                     * @return list<B>
                     */
                    function mapList(callable $f, array $list): array { return array_map($f, $list); }
                    /**
                     * @template T
                     * @param T ...$values
                     * @return list<T>
                     */
                    function listOf(mixed ...$values): array { return array_values($values); }
                    $map = mapList(...);
                    $strings = $map(fn(int $i): string => (string) $i, [1, 2]);
                    $list_of = listOf(...);
                    $ints = $list_of(1, 2);',
                'assertions' => [
                    '$strings' => 'list<string>',
                    '$ints' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableOfAMethodWithATemplateNamedAsTheOneOfAParentClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /**
                         * @param mixed $value
                         * @return Closure
                         */
                        abstract public function wrap($value = null);
                    }

                    /** @extends Base<string> */
                    class Wrapper extends Base {
                        /**
                         * @template T
                         * @param mixed $value
                         * @return Closure(T): list<T>
                         */
                        public function wrap($value = null) {
                            return static fn($item) => [$item];
                        }
                    }

                    /**
                     * @template A
                     * @template B
                     * @param list<A> $items
                     * @param callable(A): B $callback
                     * @return list<B>
                     */
                    function map(array $items, callable $callback): array {
                        return array_map($callback, $items);
                    }

                    /** @param list<int> $items */
                    function test(array $items, Wrapper $wrapper): void {
                        $wrapped = map($items, $wrapper->wrap());
                        /** @psalm-check-type-exact $wrapped = list<list<int>> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableOfAStaticMethodWithATemplateNamedAsTheOneOfAParentClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /**
                         * @param mixed $value
                         * @return Closure
                         */
                        abstract public static function wrap($value = null);
                    }

                    /** @extends Base<string> */
                    class Wrapper extends Base {
                        /**
                         * @template T
                         * @param mixed $value
                         * @return Closure(T): list<T>
                         */
                        public static function wrap($value = null) {
                            return static fn($item) => [$item];
                        }
                    }

                    /**
                     * @template A
                     * @template B
                     * @param list<A> $items
                     * @param callable(A): B $callback
                     * @return list<B>
                     */
                    function map(array $items, callable $callback): array {
                        return array_map($callback, $items);
                    }

                    /** @param list<int> $items */
                    function test(array $items): void {
                        $wrapped = map($items, Wrapper::wrap());
                        /** @psalm-check-type-exact $wrapped = list<list<int>> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAParentMethodWithATemplateNamedAsTheOneOfItsParentClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /**
                         * @param mixed $value
                         * @return array
                         */
                        abstract public static function wrap($value = null);
                    }

                    /** @extends Base<string> */
                    class Wrapper extends Base {
                        /**
                         * @template T
                         * @param T $value
                         * @return list<T>
                         */
                        public static function wrap($value = null) {
                            return [$value];
                        }
                    }

                    /**
                     * @template A
                     * @template B
                     * @param list<A> $items
                     * @param callable(A): B $callback
                     * @return list<B>
                     */
                    function map(array $items, callable $callback): array {
                        return array_map($callback, $items);
                    }

                    class Child extends Wrapper {
                        /** @param list<int> $items */
                        public function test(array $items): void {
                            $wrapped = map($items, parent::wrap(...));
                            /** @psalm-check-type-exact $wrapped = list<list<int>> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfParamConditionalReturn' => [
                'code' => '<?php
                    /** @return ($x is string ? int : bool) */
                    function pick(string|int $x): int|bool { return is_string($x) ? 1 : true; }
                    final class Picker {
                        /** @return ($x is string ? int : bool) */
                        public function pick(string|int $x): int|bool { return is_string($x) ? 1 : true; }
                    }
                    $pick = pick(...);
                    $int = $pick("a");
                    $bool = $pick(1);
                    $method = (new Picker())->pick(...);
                    $from_method = $method("a");',
                'assertions' => [
                    '$pick===' => 'Closure[impure](int|string):(bool|int)',
                    '$int===' => 'int',
                    '$bool===' => 'bool',
                    '$method===' => 'Closure[impure](int|string):(bool|int)',
                    '$from_method===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfArgCountConditionalReturn' => [
                'code' => '<?php
                    final class Holder {
                        /**
                         * @template T
                         * @param T $value
                         * @return (func_num_args() is 1 ? list<T> : array<string, T>)
                         */
                        public function hold(mixed $value, string $key = ""): array {
                            return func_num_args() === 1 ? [$value] : [$key => $value];
                        }
                    }
                    /** @var array<string, int> $array */;
                    /** @var non-empty-array<string, int> $non_empty */;
                    /** @var list{0: non-empty-array<string, int>, 1?: int} $args */;
                    $keys = array_keys(...);
                    $all = $keys($array);
                    $all_non_empty = $keys($non_empty);
                    $named = $keys(array: $non_empty);
                    $filtered = $keys($non_empty, 1, false);
                    $unpacked = $keys(...$args);
                    $env = getenv(...);
                    $vars = $env();
                    $var = $env("PATH");
                    /** @return (func_num_args() is 1 ? int : string) */
                    function count_args(int $a = 0, int $b = 0, int ...$rest): int|string {
                        return func_num_args() === 1 ? $a : "";
                    }
                    $count_args = count_args(...);
                    $first = $count_args(a: 1);
                    $skipped = $count_args(b: 1);
                    $collected = $count_args(1, c: 1);
                    $hold = (new Holder())->hold(...);
                    $list = $hold(5);
                    $map = $hold(5, "a");',
                'assertions' => [
                    '$all===' => 'list<string>',
                    '$all_non_empty===' => 'non-empty-list<string>',
                    '$named===' => 'non-empty-list<string>',
                    '$filtered===' => 'list<string>',
                    '$unpacked===' => 'list<string>',
                    '$vars===' => 'array<string, string>',
                    '$var===' => 'false|string',
                    '$first===' => 'int',
                    '$skipped===' => 'string',
                    '$collected===' => 'int',
                    '$list===' => 'list<5>',
                    '$map===' => 'array<string, 5>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'funcNumArgsConditionalReturnCountsNamedArgumentsAsPhpDoes' => [
                'code' => '<?php
                    /** @return (func_num_args() is 1 ? int : string) */
                    function count_args(int $a = 0, int $b = 0, int ...$rest): int|string {
                        return func_num_args() === 1 ? $a : "";
                    }

                    class Base {
                        /** @return (func_num_args() is 1 ? int : string) */
                        public function count(int $a = 0, int $b = 0, int ...$rest): int|string {
                            return func_num_args() === 1 ? $a : "";
                        }

                        /** @return (func_num_args() is 1 ? int : string) */
                        public static function countStatic(int $a = 0, int $b = 0, int ...$rest): int|string {
                            return func_num_args() === 1 ? $a : "";
                        }
                    }

                    final class Child extends Base {}

                    $positional = count_args(1);
                    $positional_two = count_args(1, 2);
                    $skipped = count_args(b: 1);
                    $collected = count_args(1, c: 1);
                    $method_skipped = (new Base)->count(b: 1);
                    $method_collected = (new Base)->count(1, c: 1);
                    $static_skipped = Base::countStatic(b: 1);
                    $static_collected = Base::countStatic(1, c: 1);
                    $inherited_skipped = Child::countStatic(b: 1);
                    $inherited_collected = (new Child)->count(1, c: 1);',
                'assertions' => [
                    '$positional===' => 'int',
                    '$positional_two===' => 'string',
                    '$skipped===' => 'string',
                    '$collected===' => 'int',
                    '$method_skipped===' => 'string',
                    '$method_collected===' => 'int',
                    '$static_skipped===' => 'string',
                    '$static_collected===' => 'int',
                    '$inherited_skipped===' => 'string',
                    '$inherited_collected===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfPhpVersionConditionalReturn' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (PHP_VERSION_ID is int<80000, max> ? list<T> : null)
                     */
                    function wrap(mixed $value): ?array { return PHP_VERSION_ID >= 80000 ? [$value] : null; }
                    /** @var non-empty-string $text */;
                    $cut = substr(...);
                    $start = $cut($text, 0);
                    $end = $cut($text, 2);
                    $combine = array_combine(...);
                    $combined = $combine(["a"], [1]);
                    $wrap = wrap(...);
                    $wrapped = $wrap(5);',
                'assertions' => [
                    '$start===' => 'non-empty-string',
                    '$end===' => 'string',
                    '$combined===' => "non-empty-array<'a', 1>",
                    '$wrapped===' => 'list<5>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeClosureFromCallableOfPhpVersionConditionalReturnBeforePhp8' => [
                'code' => '<?php
                    $combine = Closure::fromCallable("array_combine");
                    $combined = $combine(["a"], [1]);',
                'assertions' => [
                    '$combined===' => "false|non-empty-array<'a', 1>",
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'invokeFirstClassCallableOfGenericFunctionWithPurityTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-purity-template P
                     * @param Closure[P](): T $f
                     * @return T
                     * @psalm-purity-from-template P
                     */
                    function run(Closure $f): mixed { return $f(); }
                    $run = run(...);
                    $int = $run(fn(): int => 1);',
                'assertions' => [
                    '$run===' => 'Closure[impure](Closure[impure]():mixed):mixed',
                    '$int' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeUnionOfFirstClassCallablesKeepsTheirBounds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function identity(mixed $value): mixed { return $value; }
                    function anything(mixed $value): mixed { return null; }
                    $first = rand(0, 1) ? identity(...) : anything(...);
                    $second = rand(0, 1) ? anything(...) : identity(...);
                    if (rand(0, 1)) {
                        $third = identity(...);
                    } else {
                        $third = anything(...);
                    }
                    $a = $first(1);
                    $b = $second(1);
                    $c = $third(1);',
                'assertions' => [
                    '$a===' => 'mixed',
                    '$b===' => 'mixed',
                    '$c===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableReassignedInALoopKeepsItsBounds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function identity(mixed $value): mixed { return $value; }
                    function anything(mixed $value): mixed { return null; }
                    $xs = array_fill(0, rand(0, 3), 1);
                    $f = identity(...);
                    foreach ($xs as $_) {
                        $f = anything(...);
                    }
                    $a = $f(1);
                    $g = identity(...);
                    while (rand(0, 1)) {
                        $g = anything(...);
                    }
                    $b = $g(1);',
                'assertions' => [
                    '$a===' => 'mixed',
                    '$b===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableKeepsTheTemplatesInScope' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /**
                         * @template U
                         * @param U $u
                         * @return array{T, U}
                         */
                        public function pair(mixed $u): array { return [$this->v, $u]; }

                        /**
                         * @template U
                         * @param U $u
                         * @return array{T, U}
                         */
                        public static function pairOf(mixed $t, mixed $u): array { return [$t, $u]; }

                        /** @return T */
                        public function first(): mixed {
                            $p = $this->pair(...);
                            $pair = $p("x");
                            /** @psalm-check-type-exact $pair = list{T, \'x\'} */
                            return $pair[0];
                        }

                        /** @return list{T, \'x\'} */
                        public function viaStatic(): array {
                            $p = self::pairOf(...);
                            $pair = $p($this->v, "x");
                            /** @psalm-check-type-exact $pair = list{T, \'x\'} */
                            return $pair;
                        }
                    }

                    /**
                     * @template V
                     * @param V $value
                     * @return V
                     */
                    function identity(mixed $value): mixed { return $value; }

                    /**
                     * @template T
                     * @param T $t
                     * @return T
                     */
                    function viaIdentity(mixed $t): mixed {
                        $id = identity(...);
                        $result = $id($t);
                        /** @psalm-check-type-exact $result = T */
                        return $result;
                    }

                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @return list{A, B}
                     */
                    function withUnbound(mixed $a): array { throw new LogicException(); }
                    $with_unbound = withUnbound(...);
                    $unbound = $with_unbound(1);',
                'assertions' => [
                    '$unbound===' => 'list{1, mixed}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableInItsOwnFunctionKeepsTheTemplatesInScope' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (func_num_args() is 1 ? list<T> : array<string, T>)
                     */
                    function wrap(mixed $value, string $key = ""): array {
                        $wrap = wrap(...);
                        $wrapped = $wrap([$value]);
                        /** @psalm-check-type-exact $wrapped = list<list{T}> */
                        $keyed = $wrap([$value], "a");
                        /** @psalm-check-type-exact $keyed = array<string, list{T}> */
                        return func_num_args() === 1 ? [$value] : [$key => $value];
                    }

                    final class Wrapper {
                        /**
                         * @template T
                         * @param T $value
                         * @return list<T>
                         */
                        public function wrap(mixed $value): array {
                            $wrap = $this->wrap(...);
                            $wrapped = $wrap([$value]);
                            /** @psalm-check-type-exact $wrapped = list<list{T}> */
                            return [$value];
                        }
                    }

                    /**
                     * @template A
                     * @template B of A
                     * @template C of B
                     * @param A $value
                     * @return array{A, B, C}
                     */
                    function chained(mixed $value): array { throw new LogicException(); }
                    $chained = chained(...);
                    $chain = $chained(1);',
                'assertions' => [
                    '$chain===' => 'list{1, 1, 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfMethodOfGenericObjectKeepsItsBounds' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U of T
                         * @param U $u
                         * @return list<U>
                         */
                        public function wrap(mixed $u): array { return [$u]; }
                    }
                    /** @var Box<int> $box */;
                    $wrap = $box->wrap(...);
                    $wrapped = $wrap(5);
                    $direct = $box->wrap(5);',
                'assertions' => [
                    '$wrap===' => 'Closure[impure](int):list<int>',
                    '$wrapped===' => 'list<5>',
                    '$direct===' => 'list<5>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodOfInferredObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /**
                         * @template U
                         * @param U $u
                         * @return array{T, U}
                         */
                        public function pair(mixed $u): array { return [$this->v, $u]; }
                    }
                    $b = new Box(1);
                    $p = $b->pair(...);
                    $pair = $p("x");
                    $direct = $b->pair("x");',
                'assertions' => [
                    '$pair===' => "list{`_0:1, 'x'}",
                    '$direct===' => "list{`_0:1, 'x'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodOfObjectWidenedLater' => [
                'code' => '<?php
                    /** @template T of int|string */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public int|string $v) {}

                        /** @param T $v */
                        public function set(int|string $v): void { $this->v = $v; }

                        /**
                         * @template U
                         * @param U $u
                         * @return array{T, U}
                         */
                        public function pair(mixed $u): array { return [$this->v, $u]; }
                    }
                    $b = new Box(1);
                    $p = $b->pair(...);
                    $b->set("two");
                    $pair = $p("x");
                    $direct = $b->pair("x");',
                'assertions' => [
                    '$pair===' => "list{`_0:'two'|1, 'x'}",
                    '$direct===' => "list{`_0:'two'|1, 'x'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodWithClassTemplateParam' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U
                         * @param T $t
                         * @param U $u
                         * @return array{T, U}
                         */
                        public function pair(mixed $t, mixed $u): array { return [$t, $u]; }
                    }
                    /** @var Box<int|string> $box */;
                    $p = $box->pair(...);
                    $pair = $p(1, "x");',
                'assertions' => [
                    '$p===' => 'Closure[impure](int|string, mixed):list{int|string, mixed}',
                    '$pair===' => "list{int|string, 'x'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodWithOverlappingBounds' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U of int
                         * @param U $u
                         * @return T|U
                         */
                        public function either(int $u): mixed { return $u; }
                    }
                    /** @var Box<int|string> $box */;
                    $either = $box->either(...);
                    $result = $either(5);
                    $direct = $box->either(5);',
                'assertions' => [
                    '$result===' => 'int|string',
                    '$direct===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodWithNullableClassTemplateParam' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U
                         * @param ?T $t
                         * @param U $u
                         * @return array{T, U}
                         */
                        public function pair(mixed $t, mixed $u): array { throw new Exception(); }
                    }
                    /** @var Box<int|string> $box */;
                    $p = $box->pair(...);
                    $pair = $p(1, "x");
                    $direct = $box->pair(1, "x");',
                'assertions' => [
                    '$pair===' => "list{int|string, 'x'}",
                    '$direct===' => "list{int|string, 'x'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodWithClassTemplateOnlyInParams' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U
                         * @param T $t
                         * @param U $u
                         * @return U
                         */
                        public function second(mixed $t, mixed $u): mixed { return $u; }
                    }
                    /** @var Box<int> $box */;
                    $second = $box->second(...);
                    $result = $second(1, "x");
                    $direct = $box->second(1, "x");',
                'assertions' => [
                    '$second===' => 'Closure[impure](int, mixed):mixed',
                    '$result===' => "'x'",
                    '$direct===' => "'x'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodWithNullableClassTemplateOnly' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U
                         * @param U $u
                         * @return array{T|null, U}
                         */
                        public function pair(mixed $u): array { throw new Exception(); }
                    }
                    /** @var Box<int|string> $box */;
                    $p = $box->pair(...);
                    $pair = $p("x");
                    $direct = $box->pair("x");',
                'assertions' => [
                    // whether null is part of T can't be read back from the closure: its own types stay
                    '$pair===' => 'list{int|null|string, mixed}',
                    '$direct===' => "list{int|null|string, 'x'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodWithClassTemplateAbsorbedInMixed' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U
                         * @param U $u
                         * @return list<T>|list<int>|U
                         */
                        public function listUnion(mixed $u): mixed { throw new Exception(); }
                    }
                    /** @var Box<int|string> $box */;
                    $p = $box->listUnion(...);
                    $result = $p("x");
                    $direct = $box->listUnion("x");',
                'assertions' => [
                    '$p===' => 'Closure[impure](mixed):mixed',
                    '$result===' => 'mixed',
                    '$direct===' => "'x'|list<int|string>",
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodReturningStaticOfAFinalClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /**
                         * @template U
                         * @param U $u
                         * @return array{static, U}
                         */
                        public function withValue(mixed $u): array { return [$this, $u]; }
                    }

                    /** @param Box<int> $box */
                    function f(Box $box): void {
                        $p = $box->withValue(...);
                        $a = $p("x");
                        /** @psalm-check-type-exact $a = list{Box<int>, \'x\'} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodReturningStaticOfAClass' => [
                'code' => '<?php
                    /** @template T */
                    class OpenBox {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /**
                         * @template U
                         * @param U $u
                         * @return array{static, U, T}
                         */
                        public function withValue(mixed $u): array { return [$this, $u, $this->v]; }
                    }

                    /** @param OpenBox<int> $open_box */
                    function f(OpenBox $open_box): void {
                        $p = $open_box->withValue(...);
                        $b = $p("x");
                        /** @psalm-check-type-exact $b = list{OpenBox<int>, \'x\', int} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodReturningStaticOfAClassWithoutTemplates' => [
                'code' => '<?php
                    class Plain {
                        /**
                         * @template U
                         * @param U $u
                         * @return array{static, U}
                         */
                        public function withValue(mixed $u): array { return [$this, $u]; }
                    }

                    function f(Plain $plain): void {
                        $p = $plain->withValue(...);
                        $c = $p("x");
                        /** @psalm-check-type-exact $c = list{Plain, \'x\'} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodReturningStaticOnThisInAFinalClass' => [
                'code' => '<?php
                    /** @template T */
                    final class FinalBox {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /**
                         * @template U
                         * @param U $u
                         * @return array{static, U}
                         */
                        public function withValue(mixed $u): array { return [$this, $u]; }

                        /** @return T */
                        public function get(): mixed { return $this->v; }

                        /** @return T */
                        public function inside(): mixed {
                            $p = $this->withValue(...);
                            $r = $p("x");
                            $g = $r[0]->get();
                            /** @psalm-check-type-exact $g = T */;
                            $u = $r[1];
                            /** @psalm-check-type-exact $u = \'x\' */;

                            return $g;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodReturningStaticOnThisInAClass' => [
                'code' => '<?php
                    /** @template T */
                    class OpenBox {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /**
                         * @template U
                         * @param U $u
                         * @return array{static, U}
                         */
                        public function withValue(mixed $u): array { return [$this, $u]; }

                        /** @return T */
                        public function get(): mixed { return $this->v; }

                        /** @return T */
                        public function inside(): mixed {
                            $p = $this->withValue(...);
                            $r = $p("x");
                            $g = $r[0]->get();
                            /** @psalm-check-type-exact $g = T */;
                            $u = $r[1];
                            /** @psalm-check-type-exact $u = \'x\' */;

                            return $g;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodOfExtendedClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box {
                        /**
                         * @template U
                         * @param U $u
                         * @return array{T, U}
                         */
                        public function pair(mixed $u): array { throw new Exception(); }
                    }
                    /** @extends Box<int> */
                    final class IntBox extends Box {}
                    $p = (new IntBox())->pair(...);
                    $pair = $p("x");
                    $direct = (new IntBox())->pair("x");',
                'assertions' => [
                    '$pair===' => "list{int, 'x'}",
                    '$direct===' => "list{int, 'x'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfMethodReturningStaticOnASubclass' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @template T
                         * @param T $value
                         * @return list{T, static}
                         */
                        public function pair(mixed $value): array { return [$value, $this]; }
                    }
                    final class Child extends Base {}
                    $pair = (new Child())->pair(...);
                    $child = $pair(1)[1];',
                'assertions' => [
                    '$child===' => 'Child',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'byReferenceCallbackOfArrayWalkIsAccepted' => [
                'code' => '<?php
                    /** @param list<int> $numbers */
                    function bump(array $numbers): void {
                        array_walk($numbers, function (int &$number): void {
                            $number++;
                        });
                        array_walk_recursive($numbers, function (int &$number): void {
                            $number++;
                        });
                    }',
            ],
            'byReferenceCalleeGivenToAByValueCallableCanBeSuppressed' => [
                'code' => '<?php
                    /** @param callable(int): void $closure */
                    function takesClosure(callable $closure): void {}

                    /** @psalm-suppress CallableByReferenceMismatch */
                    takesClosure(function (int &$i): void {});',
            ],
            'byReferenceVariadicCalleeGivenToAByReferenceVariadicCallableIsAccepted' => [
                'code' => '<?php
                    function bump(int &...$numbers): void {}

                    /** @param callable(int &...$numbers): void $closure */
                    function takesRefCallable(callable $closure): void {}

                    takesRefCallable("bump");',
            ],
            'byReferenceCalleeIsAcceptedByTheByReferenceAlternativeOfAUnion' => [
                'code' => '<?php
                    /** @param callable(int): void|callable(int &$i): void $byValueFirst */
                    function byValueFirst(callable $byValueFirst): void {}

                    /** @param callable(int &$i): void|callable(int): void $byReferenceFirst */
                    function byReferenceFirst(callable $byReferenceFirst): void {}

                    function bump(int &$i): void {}

                    byValueFirst("bump");
                    byReferenceFirst("bump");
                    byValueFirst(function (int &$i): void {});
                    byReferenceFirst(function (int &$i): void {});',
            ],
            'firstClassCallableOfAMethodKeepsTheInheritedReturnType' => [
                'code' => <<<'PHP'
                    <?php
                    abstract class MyClassBase
                    {
                        /**
                         * @return list<int>
                         * @psalm-impure
                         */
                        abstract public function returnsIntArray(): array;
                    }

                    final class MyClass extends MyClassBase
                    {
                        #[\Override]
                        public function returnsIntArray(): array
                        {
                            return [1, 2, 3];
                        }
                    }

                    $callable = (new MyClass())->returnsIntArray(...);
                    $array = $callable();
                    PHP,
                'assertions' => [
                    '$array' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'firstClassCallableOfAnOverrideKeepsItsNarrowerNativeReturnType' => [
                'code' => <<<'PHP'
                    <?php
                    class ParentWithADocblockType
                    {
                        /**
                         * @return int|string
                         * @psalm-impure
                         */
                        public function value()
                        {
                            return 1;
                        }
                    }

                    final class ChildWithANativeType extends ParentWithADocblockType
                    {
                        #[\Override]
                        public function value(): int
                        {
                            return 1;
                        }
                    }

                    $callable = (new ChildWithANativeType())->value(...);
                    $instance = $callable();
                    PHP,
                'assertions' => [
                    '$instance' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'byReferenceCallableParamAcceptsByReferenceCallee' => [
                'code' => '<?php
                    /** @param callable(int &$i): void $closure */
                    function takesRefCallable(callable $closure): void {
                        $v = 1;
                        $closure($v);
                    }
                    function incr(int &$i): void {
                        ++$i;
                    }
                    takesRefCallable("incr");
                    takesRefCallable(function (int &$i): void {
                        ++$i;
                    });',
                'assertions' => [],
            ],
            'byReferenceCallableParamAcceptsByValueCallee' => [
                'code' => '<?php
                    /** @param callable(int &$i): void $closure */
                    function takesRefCallable(callable $closure): void {
                        $v = 1;
                        $closure($v);
                    }
                    function show(int $i): void {
                        echo $i;
                    }
                    takesRefCallable("show");
                    takesRefCallable(function (int $i): void {
                        echo $i;
                    });',
                'assertions' => [],
            ],
            'namedOptionalCallableParam' => [
                'code' => '<?php
                    /** @param callable(int $i=): void $closure */
                    function takesOptional(callable $closure): void {
                        $closure();
                    }
                    takesOptional(function (int $i = 0): void {});',
                'assertions' => [],
            ],
            'stringNamingAFunctionForClosureOrStringParam' => [
                'code' => <<<'PHP'
                    <?php
                    function my_url(?string $path = null): string {
                        return (string) $path;
                    }

                    /** @param (Closure(int): mixed)|string $column */
                    function where($column): string {
                        return is_string($column) ? $column : '';
                    }

                    echo where('my_url');
                    echo where('unknown_name');
                    PHP,
            ],
            'stringNamingAFunctionForClosureOrArrayKeyOrScalarParam' => [
                'code' => <<<'PHP'
                    <?php
                    function my_url(?string $path = null): string {
                        return (string) $path;
                    }

                    /** @param (Closure(int): mixed)|array-key $key */
                    function byKey($key): void {}

                    /** @param (Closure(int): mixed)|scalar $value */
                    function byValue($value): void {}

                    byKey('my_url');
                    byValue('my_url');
                    PHP,
            ],
            'stringNamingAGenericFunctionKeepsTheTemplatesOfACallableOrStringParam' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template A
                     * @param A $a
                     * @return A
                     */
                    function identity($a) {
                        return $a;
                    }

                    /**
                     * @template U
                     * @param (callable(int): U)|string $f
                     * @return list<U>
                     */
                    function apply($f): array {
                        return [];
                    }

                    $byName = apply('identity');
                    $byFirstClassCallable = apply(identity(...));
                    PHP,
                'assertions' => [
                    '$byName===' => 'list<int>',
                    '$byFirstClassCallable===' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayCallableOfAnIntersectionWithTheMethodInTheFirstPart' => [
                'code' => '<?php
                    interface A
                    {
                        public function doSomething(mixed $value): void;
                    }

                    interface B {}

                    final class MyClass
                    {
                        public function __construct(private readonly A&B $ab)
                        {
                        }

                        public function run(array $values): void
                        {
                            array_walk($values, [$this->ab, "doSomething"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayCallableOfAnIntersectionWithTheMethodInAnyPart' => [
                'code' => '<?php
                    interface A {}

                    interface B
                    {
                        public function doSomething(mixed $value): void;
                    }

                    final class MyClass
                    {
                        public function __construct(private readonly A&B $ab)
                        {
                        }

                        public function run(array $values): void
                        {
                            array_walk($values, [$this->ab, "doSomething"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableArrayToTraitMethodResolvesReturnType' => [
                'code' => '<?php
                    /**
                     * @template TOut
                     * @param callable(int): TOut $c
                     * @return TOut
                     */
                    function apply(callable $c) {
                        return $c(1);
                    }
                    trait T {
                        public function viaTrait(int $x): int {
                            return $x;
                        }
                    }
                    class E {
                        use T;
                    }
                    $e = new E();
                    $a = apply([$e, "viaTrait"]);
                    $b = apply([E::class, "viaTrait"]);',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
            ],
            'callableArrayToInheritedMethodResolvesReturnType' => [
                'code' => '<?php
                    /**
                     * @template TOut
                     * @param callable(int): TOut $c
                     * @return TOut
                     */
                    function apply(callable $c) {
                        return $c(1);
                    }
                    class P {
                        public function m(int $x): string {
                            return (string) $x;
                        }
                    }
                    class C extends P {}
                    $a = apply([new C(), "m"]);',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'callableArrayToTraitMethodExpandsSelfToUsingClass' => [
                'code' => '<?php
                    /**
                     * @template TOut
                     * @param callable(int): TOut $c
                     * @return TOut
                     */
                    function apply(callable $c) {
                        return $c(1);
                    }
                    trait T {
                        public static function make(int $x): self {
                            return new self();
                        }
                    }
                    class E {
                        use T;
                    }
                    $a = apply([E::class, "make"]);',
                'assertions' => [
                    '$a===' => 'E',
                ],
            ],
            'callableArrayToInheritedTraitMethodExpandsSelfToTheUsingClass' => [
                'code' => '<?php
                    /**
                     * @template TOut
                     * @param callable(): TOut $c
                     * @return TOut
                     */
                    function apply(callable $c) {
                        return $c();
                    }
                    trait T {
                        public function make(): self {
                            return new self();
                        }
                    }
                    class ParentClass {
                        use T;
                    }
                    class Child extends ParentClass {}
                    $a = apply([new Child(), "make"]);',
                'assertions' => [
                    '$a===' => 'ParentClass',
                ],
            ],
            'callableArrayToInheritedTraitMethodKeepsStaticOfTheCalledClass' => [
                'code' => '<?php
                    /**
                     * @template TOut
                     * @param callable(): TOut $c
                     * @return TOut
                     */
                    function apply(callable $c) {
                        return $c();
                    }
                    trait T {
                        public function make(): static {
                            return $this;
                        }
                    }
                    class ParentClass {
                        use T;
                    }
                    class Child extends ParentClass {}
                    $a = apply([new Child(), "make"]);',
                'assertions' => [
                    '$a===' => 'Child&static',
                ],
            ],
            'callableArrayToInheritedStaticMethodOfFinalClassResolvesStaticToIt' => [
                'code' => '<?php
                    abstract class Foo {
                        final private function __construct() {}

                        public static function create(): static {
                            return new static();
                        }
                    }

                    final class Bar extends Foo {}

                    /**
                     * @template T
                     * @param callable(): T $fn
                     * @return T
                     */
                    function apply(callable $fn) {
                        return $fn();
                    }

                    $a = apply([Bar::class, "create"]);',
                'assertions' => [
                    '$a===' => 'Bar',
                ],
            ],
            'callableArrayToInheritedMethodExpandsSelfToDeclaringClass' => [
                'code' => '<?php
                    /**
                     * @template TOut
                     * @param callable(int): TOut $c
                     * @return TOut
                     */
                    function apply(callable $c) {
                        return $c(1);
                    }
                    class P {
                        public function m(int $x): self {
                            return $this;
                        }
                    }
                    class C extends P {}
                    $a = apply([new C(), "m"]);',
                'assertions' => [
                    '$a===' => 'P',
                ],
            ],
            'callableKeyedArrayKeepsTheCallableFlagWhenItsValuesAreNarrowed' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert array<int, non-empty-string> $value
                     */
                    function assertNonEmptyStrings($value): void {}

                    /** @var callable-array{0: string, 1: string} $a */
                    $a = [];
                    assertNonEmptyStrings($a);',
                'assertions' => [
                    '$a===' => 'callable-array{0: non-empty-string, 1: non-empty-string}',
                ],
            ],
            'callableKeyedArrayShapesKeepTheCallableFlag' => [
                'code' => '<?php
                    /** @var callable-array{0: string, 1: non-empty-string} $a */
                    $a = [];
                    /** @var callable-list{string, non-empty-string} $l */
                    $l = [];',
                'assertions' => [
                    '$a===' => 'callable-array{0: string, 1: non-empty-string}',
                    '$l===' => 'callable-list{string, non-empty-string}',
                ],
            ],
            'byRefUseVar' => [
                'code' => '<?php
                    /** @return void */
                    function run_function(\Closure $fnc) {
                        $fnc();
                    }

                    /**
                     * @return void
                     */
                    function f() {
                        $data = 0;
                        run_function(
                            /**
                             * @return void
                             */
                            function() use(&$data) {
                                $data = 1;
                            }
                        );
                        echo $data;
                    }

                    f();',
            ],
            'inferredArg' => [
                'code' => '<?php
                    $bar = ["foo", "bar"];

                    $bam = array_map(
                        function(string $a) {
                            return $a . "blah";
                        },
                        $bar
                    );',
            ],
            'inferredArgArrowFunction' => [
                'code' => '<?php
                    $bar = ["foo", "bar"];

                    $bam = array_map(
                        fn(string $a) => $a . "blah",
                        $bar
                    );',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'inferArgFromClassContext' => [
                'code' => '<?php
                    final class Calc
                    {
                        /**
                         * @param Closure(int, int): int $_fn
                         */
                        public function __invoke(Closure $_fn): int
                        {
                            return $_fn(42, 42);
                        }
                    }

                    $calc = new Calc();

                    $a = $calc(fn($a, $b) => $a + $b);',
                'assertions' => [
                    '$a' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'inferArgOfAClosureInAShape' => [
                'code' => '<?php
                    /** @param array{onSave: callable(int): void, label?: string, onLoad?: callable(string): void} $options */
                    function configure(array $options): void
                    {
                        $options["onSave"](1);
                    }

                    configure([
                        "label" => "a",
                        "onLoad" => function ($name): void {
                            /** @psalm-check-type-exact $name = string */;
                            echo $name;
                        },
                        "onSave" => function ($id): void {
                            /** @psalm-check-type-exact $id = int */;
                            echo $id + 1;
                        },
                    ]);',
            ],
            'inferArgOfAClosureInAList' => [
                'code' => '<?php
                    /** @param list<callable(string): bool> $filters */
                    function applyFilters(array $filters, string $value): bool
                    {
                        foreach ($filters as $filter) {
                            if (!$filter($value)) {
                                return false;
                            }
                        }

                        return true;
                    }

                    applyFilters([fn($text) => $text !== "", fn($text) => strlen($text) < 10], "abc");',
            ],
            'inferArgOfAClosureInAnArrayGivenToAMethodOrAConstructor' => [
                'code' => '<?php
                    /** @template T */
                    final class Events
                    {
                        /**
                         * @param T $value
                         * @param iterable<string, Closure(int): void> $listeners
                         */
                        public function __construct(public mixed $value, iterable $listeners)
                        {
                            foreach ($listeners as $listener) {
                                $listener(1);
                            }
                        }

                        /** @param array<string, Closure(T): void> $listeners */
                        public function add(array $listeners): void
                        {
                            foreach ($listeners as $listener) {
                                $listener($this->value);
                            }
                        }
                    }

                    $events = new Events("a", ["b" => function ($value): void {
                        echo $value + 1;
                    }]);
                    $events->add(["c" => function ($value): void {
                        echo strlen($value);
                    }]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferArgOfAClosureInANestedArray' => [
                'code' => '<?php
                    /** @param array{events: array<string, list<callable(int): void>>} $options */
                    function configure(array $options): void {}

                    configure(["events" => ["save" => [function ($id): void {
                        /** @psalm-check-type-exact $id = int */;
                    }]]]);',
            ],
            'inferArgOfAClosureInAShapeByItsKey' => [
                'code' => '<?php
                    final class Options
                    {
                        public const ON_SAVE = "onSave";
                    }

                    /** @param array{onSave: callable(int): void, 5: callable(string): void, 6: callable(float): void} $options */
                    function configure(array $options): void {}

                    configure([
                        Options::ON_SAVE => function ($id): void {
                            /** @psalm-check-type-exact $id = int */;
                        },
                        "5" => function ($name): void {
                            /** @psalm-check-type-exact $name = string */;
                        },
                        function ($price): void {
                            /** @psalm-check-type-exact $price = float */;
                        },
                    ]);',
            ],
            'inferArgOfAClosureInAShapeByAConstantOrAVariable' => [
                'code' => '<?php
                    const ON_LOAD = "onLoad";

                    /** @param array{onSave?: callable(int): void, onLoad?: callable(string): void, n?: callable(float): void} $options */
                    function configure(array $options): void {}

                    configure([ON_LOAD => function ($name): void {
                        /** @psalm-check-type-exact $name = string */;
                    }]);

                    $key = "onSave";
                    configure([$key => function ($id): void {
                        /** @psalm-check-type-exact $id = int */;
                    }]);

                    /** @param "onSave"|"onLoad" $any */
                    function any(string $any): void {
                        configure([$any => function ($value): void {
                            /** @psalm-check-type-exact $value = int|string */;
                        }]);
                    }',
            ],
            'closureInAnArrayAtAnUnknownKeyOfAnOpenShapeTakesAnyParam' => [
                'code' => '<?php
                    /** @param array{onSave: callable(int): void, ...} $options */
                    function configure(array $options): void {}

                    function any(string $key): void {
                        configure(["onSave" => "dechex", $key => function (int|string $value): void {
                            if (is_string($value)) {
                                echo strlen($value);
                            }
                        }]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureInAnArrayKeepsTheTemplatesOfTheDocblockOfItsItem' => [
                'code' => '<?php
                    /** @param array{cb: callable(int): int} $options */
                    function configure(array $options): void {}

                    configure([
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        "cb" => function ($value) {
                            return $value;
                        },
                    ]);',
            ],
            'inferArgOfAClosureInAnArrayWithADocblockThatDoesNotTypeIt' => [
                'code' => '<?php
                    /** @param array{cb: callable(int): void} $options */
                    function configure(array $options): void {}

                    configure(["cb" => /** @return void */ function ($value) {
                        /** @psalm-check-type-exact $value = int */;
                    }]);',
            ],
            'inferArgOfAClosureInAShapeWithATypedRest' => [
                'code' => '<?php
                    /** @param array{a?: callable(float): void, ...<int, callable(int): void>} $options */
                    function openShape(array $options): void {}

                    openShape(["a" => function ($value): void {
                        /** @psalm-check-type-exact $value = float */;
                    }]);
                    openShape([5 => function ($value): void {
                        /** @psalm-check-type-exact $value = int */;
                    }]);',
            ],
            'inferArgOfAClosureInAShapeByItsLiteralProperty' => [
                'code' => '<?php
                    /** @param array{type: "a", cb: callable(int): void}|array{type: "b", cb: callable(string): void} $options */
                    function configure(array $options): void {}

                    configure(["type" => "b", "cb" => function ($value): void {
                        /** @psalm-check-type-exact $value = string */;
                    }]);
                    configure(["cb" => function ($value): void {
                        /** @psalm-check-type-exact $value = int */;
                    }, "type" => "a"]);',
            ],
            'inferArgOfAClosureInAShapeByItsBoolNullOrEnumProperty' => [
                'code' => '<?php
                    enum Mode
                    {
                        case Read;
                        case Write;
                    }

                    /** @param array{m: true, cb: callable(int): void}|array{m: false, cb: callable(string): void} $options */
                    function byBool(array $options): void {}

                    byBool(["m" => false, "cb" => function ($value): void {
                        /** @psalm-check-type-exact $value = string */;
                    }]);

                    /** @param array{m: null, cb: callable(int): void}|array{m: string, cb: callable(string): void} $options */
                    function byNull(array $options): void {}

                    byNull(["m" => null, "cb" => function ($value): void {
                        /** @psalm-check-type-exact $value = int */;
                    }]);

                    /** @param array{m: Mode::Read, cb: callable(int): void}|array{m: Mode::Write, cb: callable(string): void} $options */
                    function byEnum(array $options): void {}

                    byEnum(["m" => Mode::Write, "cb" => function ($value): void {
                        /** @psalm-check-type-exact $value = string */;
                    }]);

                    /** @param array{m: float, cb: callable(int): void}|array{m: string, cb: callable(string): void} $options */
                    function byFloat(array $options): void {}

                    byFloat(["m" => 1, "cb" => function ($value): void {
                        /** @psalm-check-type-exact $value = int */;
                    }]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferArgOfAClosureInAnArrayOfAUnion' => [
                'code' => '<?php
                    /** @param null|callable(int): void|array{cb: callable(int): void}|list<callable(string): void> $options */
                    function configure($options): void {}

                    configure(["cb" => function ($value): void {
                        /** @psalm-check-type-exact $value = int */;
                    }]);
                    configure([function ($value): void {
                        /** @psalm-check-type-exact $value = string */;
                    }]);',
            ],
            'inferArgOfAClosureInAnArrayByAnotherArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @param list<callable(T): bool> $filters
                     */
                    function checkAfter($value, array $filters): void {}

                    /**
                     * @template T
                     * @param list<callable(T): bool> $filters
                     * @param T $value
                     */
                    function checkBefore(array $filters, $value): void {}

                    /** @param array{a: string} $row */
                    function check(array $row): void
                    {
                        checkAfter($row, [fn($value) => strlen($value["a"]) > 1]);
                        checkBefore([fn($value) => strlen($value["a"]) > 1], $row);
                    }',
            ],
            'closureInAnArrayCapturingByReferenceKeepsItsPlace' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<callable(T): void> $callbacks
                     * @param T $value
                     */
                    function run(array $callbacks, $value): void {}

                    run([function (int $_) use (&$count): void { $count = 1; }], isset($count) ? 1 : 2);',
            ],
            'closureInAnArrayAssigningAVariableKeepsItsPlace' => [
                'code' => '<?php
                    final class Source
                    {
                        public const NAME = "a";
                    }

                    /**
                     * @template T
                     * @param array{cb: callable(T): void, name: string} $options
                     * @param T $value
                     */
                    function run(array $options, $value): void {}

                    run(["cb" => function (string $_): void {}, "name" => ($class = Source::class)::NAME], $class);

                    /**
                     * @template T
                     * @param array{cb: callable(T): void, found: int|false} $options
                     * @param T $value
                     */
                    function find(array $options, $value): void {}

                    find(["cb" => function (array $_): void {}, "found" => preg_match("/a/", "a", $matches)], $matches);',
            ],
            'closureInAnArrayWhoseShapeDependsOnALaterItemTakesTheParamsOfEachShape' => [
                'code' => '<?php
                    /** @param array{type: "a", cb: callable(int): void}|array{type: "b", cb: callable(string): void} $options */
                    function configure(array $options): void {}

                    /** @param array{type: "b"} $overrides */
                    function override(array $overrides): void {
                        configure(["type" => "a", ...$overrides, "cb" => function (int|string $value): void {
                            if (is_string($value)) {
                                echo strlen($value);
                            }
                        }]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureInAnArrayOfAShapeWithAValueOfProperty' => [
                'code' => '<?php
                    enum Mode: string
                    {
                        case Read = "r";
                        case Write = "w";
                    }

                    /** @param array{mode: value-of<Mode>, cb: callable(int): void}|array{mode: string, n: int, cb: callable(string): void} $options */
                    function configure(array $options): void {}

                    configure(["mode" => "r", "cb" => function (int|string $value): void {
                        if (is_int($value)) {
                            echo $value + 1;
                        }
                    }]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureInAnArrayOfAShapeWithAConstantOfStatic' => [
                'code' => '<?php
                    abstract class Base
                    {
                        /** @var string */
                        public const TYPE = "a";

                        /** @param array{type: static::TYPE, cb: callable(int): void}|array{type: string, n: int, cb: callable(string): void} $options */
                        public function configure(array $options): void {}

                        /** @param array{type: static::TYPE, cb: callable(int): void}|array{type: string, n: int, cb: callable(string): void} $options */
                        public static function build(array $options): void {}
                    }

                    final class Child extends Base
                    {
                        /** @var string */
                        public const TYPE = "z";

                        public static function forward(): void
                        {
                            self::build(["type" => "z", "cb" => function (int|string $value): void {
                                if (is_int($value)) {
                                    echo $value + 1;
                                }
                            }]);
                        }
                    }

                    (new Child())->configure(["type" => "z", "cb" => function (int|string $value): void {
                        if (is_int($value)) {
                            echo $value + 1;
                        }
                    }]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureInAnArrayWhoseLaterUnknownKeyMayReplaceAValueTakesTheParamsOfEachShape' => [
                'code' => '<?php
                    /** @param array{type: "a", cb: callable(int): void}|array{type: "b", cb: callable(string): void} $options */
                    function configure(array $options): void {}

                    /** @param "type" $key */
                    function override(string $key): void {
                        /** @var string $other */
                        $other = $key;
                        /** @psalm-suppress ArgumentTypeCoercion, InvalidArgument */
                        configure(["type" => "a", $other => "b", "cb" => function (int|string $value): void {
                            if (is_string($value)) {
                                echo strlen($value);
                            }
                        }]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedPsalmSuppress'],
                'php_version' => '8.0',
            ],
            'closureInAnArrayBesideAValueALaterArgumentChangesKeepsItsPlace' => [
                'code' => '<?php
                    final class Holder
                    {
                        public ?string $name = null;

                        public function reset(): int
                        {
                            $this->name = null;
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     * @param array{name: string, cb: callable(T): void} $options
                     * @param T $value
                     */
                    function run(array $options, $value): void {}

                    function find(string $matches): void {
                        run(["name" => $matches, "cb" => function (int $_): void {}], (int) preg_match("/a/", "b", $matches));
                    }

                    function reset_holder(Holder $holder): void {
                        if ($holder->name !== null) {
                            run(["name" => $holder->name, "cb" => function (int $_): void {}], $holder->reset());
                        }
                    }',
            ],
            'closureInAnArrayKeepsItsDeclaredTypes' => [
                'code' => '<?php
                    /** @param list<callable(int): void> $callbacks */
                    function run(array $callbacks): void {}

                    run([
                        function (int|string $value): void {
                            /** @psalm-check-type-exact $value = int */;
                        },
                        /** @param int|string $value */
                        function ($value): void {
                            /** @psalm-check-type-exact $value = int|string */;
                        },
                        "a" => /** @param int|string $value */ function ($value): void {
                            /** @psalm-check-type-exact $value = int|string */;
                        },
                    ]);',
                'assertions' => [],
                'ignored_issues' => ['InvalidArgument'],
                'php_version' => '8.0',
            ],
            'inferArgFromClassContextWithNamedArguments' => [
                'code' => '<?php
                    final class Calc
                    {
                        /**
                         * @param Closure(int, int): int ...$_fn
                         */
                        public function __invoke(Closure ...$_fn): int
                        {
                            throw new RuntimeException("???");
                        }
                    }

                    $calc = new Calc();

                    $a = $calc(
                        foo: fn($_a, $_b) => $_a + $_b,
                        bar: fn($_a, $_b) => $_a + $_b,
                        baz: fn($_a, $_b) => $_a + $_b,
                    );',
                'assertions' => [
                    '$a' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'inferArgFromClassContextInGenericContext' => [
                'code' => '<?php
                    /**
                     * @template A
                     */
                    final class ArrayList
                    {
                        /**
                         * @template B
                         * @param Closure(A): B $ab
                         * @return ArrayList<B>
                         */
                        public function map(Closure $ab): ArrayList
                        {
                            throw new RuntimeException("???");
                        }
                    }

                    /**
                     * @template T
                     * @param ArrayList<T> $list
                     * @return ArrayList<array{T}>
                     */
                    function asTupled(ArrayList $list): ArrayList
                    {
                        return $list->map(function ($_a) {
                            return [$_a];
                        });
                    }
                    /** @var ArrayList<int> $a */
                    $a = new ArrayList();
                    $b = asTupled($a);',
                'assertions' => [
                    '$b' => 'ArrayList<list{int}>',
                ],
            ],
            'untypedClosureParamTakesTheTemplateOfTheCaller' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param array<TKey, TValue> $array
                     * @param callable(TValue, TKey): bool $callback
                     * @return array<TKey, TValue>
                     */
                    function where(array $array, callable $callback): array {
                        return array_filter($array, $callback, ARRAY_FILTER_USE_BOTH);
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param array<TKey, TValue> $array
                     * @param callable(TValue, TKey): bool $callback
                     * @return array<TKey, TValue>
                     */
                    function reject(array $array, callable $callback): array {
                        return where($array, fn ($value, $key) => !$callback($value, $key));
                    }

                    /**
                     * @template TKey of array-key
                     * @param array<TKey, mixed> $array
                     * @param callable(TKey): bool $callback
                     * @return array<TKey, mixed>
                     */
                    function rejectKeys(array $array, callable $callback): array {
                        return array_filter($array, fn ($key) => !$callback($key), ARRAY_FILTER_USE_KEY);
                    }',
            ],
            'untypedClosureParamTakesTheClassTemplateOfTheCaller' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /**
                         * @param callable(TValue, TKey): bool $callback
                         * @return self<TKey, TValue>
                         */
                        public function filter(callable $callback): self {
                            return $this;
                        }

                        /**
                         * @param callable(TValue, TKey): bool $callback
                         * @return self<TKey, TValue>
                         */
                        public function reject(callable $callback): self {
                            return $this->filter(function ($value, $key) use ($callback) {
                                return !$callback($value, $key);
                            });
                        }
                    }',
            ],
            'closureReturningTheClassTemplateOfTheCallerToAnotherInstance' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class Opt {
                        /** @param T $v */
                        public function __construct(private mixed $v) {}

                        /**
                         * @template Tu
                         * @param Closure(T): Tu $c
                         * @return Opt<Tu>
                         */
                        public function map(Closure $c): Opt {
                            return new Opt($c($this->v));
                        }

                        /**
                         * @template Tr
                         * @param Closure(T): Opt<Tr> $c
                         * @return Opt<Tr>
                         */
                        public function andThen(Closure $c): Opt {
                            return $c($this->v);
                        }

                        /**
                         * @template Tu
                         * @param Opt<Tu> $other
                         * @return Opt<array{T, Tu}>
                         */
                        public function zip(Opt $other): Opt {
                            return $this->andThen(
                                static fn(mixed $a): Opt => $other->map(static fn(mixed $b): array => [$a, $b]),
                            );
                        }

                        /**
                         * @template Tu
                         * @param Opt<Tu> $other
                         * @return Opt<array{T, Tu}>
                         */
                        public function zipInNestedStaticClosures(Opt $other): Opt {
                            return $this->andThen(
                                static fn(mixed $a): Opt => (
                                    static fn(): Opt => $other->map(static fn(mixed $b): array => [$a, $b])
                                )(),
                            );
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'untypedClosureParamInATraitTakesTheClassTemplateOfTheUsingClass' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    trait Enumerates {
                        /**
                         * @param callable(TValue, TKey): bool $callback
                         * @return static
                         */
                        public function reject(callable $callback) {
                            return $this->filter(function ($value, $key) use ($callback) {
                                return !$callback($value, $key);
                            });
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @use Enumerates<TKey, TValue> */
                        use Enumerates;

                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items) {}

                        /**
                         * @param callable(TValue, TKey): bool $callback
                         * @return static
                         */
                        public function filter(callable $callback) {
                            return new static(array_filter($this->items, $callback, ARRAY_FILTER_USE_BOTH));
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'untypedClosureParamOfAStaticCallTakesTheTemplateOfTheCaller' => [
                'code' => '<?php
                    final class Arr {
                        /**
                         * @template TKey of array-key
                         * @template TValue
                         * @param array<TKey, TValue> $array
                         * @param callable(TValue, TKey): bool $callback
                         * @return array<TKey, TValue>
                         */
                        public static function where(array $array, callable $callback): array {
                            return array_filter($array, $callback, ARRAY_FILTER_USE_BOTH);
                        }

                        /**
                         * @template TKey of array-key
                         * @template TValue
                         * @param array<TKey, TValue> $array
                         * @param callable(TValue, TKey): bool $callback
                         * @return array<TKey, TValue>
                         */
                        public static function reject(array $array, callable $callback): array {
                            return static::where($array, fn ($value, $key) => !$callback($value, $key));
                        }
                    }',
            ],
            'inferArgByPreviousMethodArg' => [
                'code' => '<?php
                    final class ArrayList
                    {
                        /**
                         * @template A
                         * @template B
                         * @template C
                         * @param list<A> $list
                         * @param callable(A): B $first
                         * @param callable(B): C $second
                         * @return list<C>
                         */
                        public function map(array $list, callable $first, callable $second): array
                        {
                            throw new RuntimeException("never");
                        }
                    }
                    $result = (new ArrayList())->map([1, 2, 3], fn($i) => ["num" => $i], fn($i) => ["object" => $i]);',
                'assertions' => [
                    '$result' => 'list<array{object: array{num: int}}>',
                ],
            ],
            'inferArgByPreviousFunctionArg' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     *
                     * @param iterable<array-key, A> $_collection
                     * @param callable(A): B $_ab
                     * @return list<B>
                     */
                    function map(iterable $_collection, callable $_ab) { return []; }

                    /** @template T */
                    final class Foo
                    {
                        /** @return Foo<int> */
                        public function toInt() { throw new RuntimeException("???"); }
                    }

                    /** @var list<Foo<string>> */
                    $items = [];

                    $inferred = map($items, function ($i) {
                        return $i->toInt();
                    });',
                'assertions' => [
                    '$inferred' => 'list<Foo<int>>',
                ],
            ],
            'inferTemplateForExplicitlyTypedArgByPreviousFunctionArg' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     *
                     * @param iterable<array-key, A> $_collection
                     * @param callable(A): B $_ab
                     * @return list<B>
                     */
                    function map(iterable $_collection, callable $_ab) { return []; }

                    /** @template T */
                    final class Foo
                    {
                        /** @return Foo<int> */
                        public function toInt() { throw new RuntimeException("???"); }
                    }

                    /** @var list<Foo<string>> */
                    $items = [];

                    $inferred = map($items, function (Foo $i) {
                        return $i->toInt();
                    });',
                'assertions' => [
                    '$inferred' => 'list<Foo<int>>',
                ],
            ],
            'doNotInferTemplateForExplicitlyTypedWithPhpdocArgByPreviousFunctionArg' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     *
                     * @param iterable<array-key, A> $_collection
                     * @param callable(A): B $_ab
                     * @return list<B>
                     */
                    function map(iterable $_collection, callable $_ab) { return []; }

                    /** @template T */
                    final class Foo { }

                    /** @var list<Foo<string>> */
                    $items = [];

                    $inferred = map($items,
                        /** @param Foo $i */
                        function ($i) {
                            return $i;
                        }
                    );',
                'assertions' => [
                    '$inferred' => 'list<Foo>',
                ],
            ],
            'inferTemplateOfHighOrderFunctionArgByPreviousArg' => [
                'code' => '<?php
                    /**
                     * @return list<int>
                     */
                    function getList() { throw new RuntimeException("???"); }

                    /**
                     * @template T
                     * @return Closure(T): T
                     */
                    function id() { throw new RuntimeException("???"); }

                    /**
                     * @template A
                     * @template B
                     *
                     * @param list<A> $_items
                     * @param callable(A): B $_ab
                     * @return list<B>
                     */
                    function map(array $_items, callable $_ab) { throw new RuntimeException("???"); }

                    $result = map(getList(), id());
                ',
                'assertions' => [
                    '$result' => 'list<int>',
                ],
            ],
            'inferTemplateOfHighOrderFunctionArgByPreviousArgInClassContext' => [
                'code' => '<?php
                    /**
                     * @template A
                     */
                    final class ArrayList
                    {
                        /**
                         * @template B
                         *
                         * @param callable(A): B $ab
                         * @return ArrayList<B>
                         */
                        public function map(callable $ab) { throw new RuntimeException("???"); }
                    }

                    /**
                     * @return ArrayList<int>
                     */
                    function getList() { throw new RuntimeException("???"); }

                    /**
                     * @template T
                     * @return Closure(T): T
                     */
                    function id() { throw new RuntimeException("???"); }

                    $result = getList()->map(id());
                ',
                'assertions' => [
                    '$result' => 'ArrayList<int>',
                ],
            ],
            'inferTemplateOfHighOrderFunctionFromMethodArgByPreviousArg' => [
                'code' => '<?php
                     final class Ops
                     {
                         /**
                          * @template T
                          * @return Closure(list<T>): T
                          */
                         public function flatten() { throw new RuntimeException("???"); }
                     }
                     /**
                      * @return list<list<int>>
                      */
                     function getList() { throw new RuntimeException("???"); }
                     /**
                      * @template T
                      * @return Closure(list<T>): T
                      */
                     function flatten() { throw new RuntimeException("???"); }
                     /**
                      * @template A
                      * @template B
                      *
                      * @param list<A> $_a
                      * @param callable(A): B $_ab
                      * @return list<B>
                      */
                     function map(array $_a, callable $_ab) { throw new RuntimeException("???"); }

                     $ops = new Ops;
                     $result = map(getList(), $ops->flatten());
                 ',
                'assertions' => [
                    '$result' => 'list<int>',
                ],
            ],
            'inferTemplateOfHighOrderFunctionFromStaticMethodArgByPreviousArg' => [
                'code' => '<?php
                     final class StaticOps
                     {
                         /**
                          * @template T
                          * @return Closure(list<T>): T
                          */
                         public static function flatten() { throw new RuntimeException("???"); }
                     }
                     /**
                      * @return list<list<int>>
                      */
                     function getList() { throw new RuntimeException("???"); }
                     /**
                      * @template T
                      * @return Closure(list<T>): T
                      */
                     function flatten() { throw new RuntimeException("???"); }
                     /**
                      * @template A
                      * @template B
                      *
                      * @param list<A> $_a
                      * @param callable(A): B $_ab
                      * @return list<B>
                      */
                     function map(array $_a, callable $_ab) { throw new RuntimeException("???"); }

                     $result = map(getList(), StaticOps::flatten());
                 ',
                'assertions' => [
                    '$result' => 'list<int>',
                ],
            ],
            'inferTemplateOfHighOrderFunctionArgWrittenWithSelfOrStatic' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param list<A> $items
                     * @param callable(A): B $ab
                     * @return list<B>
                     */
                    function map(array $items, callable $ab): array {
                        return array_map($ab, $items);
                    }

                    final class Wrapper {
                        public const FN = "Wrapper::wrap";

                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public static function wrap(mixed $x): array {
                            return [$x];
                        }

                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public function __invoke(mixed $x): array {
                            return [$x];
                        }

                        /** @return array{list<list<int>>, list<list<int>>, list<list<int>>, list<list<int>>, list<list<int>>} */
                        public static function run(): array {
                            return [
                                map([1, 2], self::wrap(...)),
                                map([1, 2], static::wrap(...)),
                                map([1, 2], new self()),
                                map([1, 2], new static()),
                                map([1, 2], self::FN),
                            ];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferTemplateOfHighOrderFunctionArgWrittenWithParent' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param list<A> $items
                     * @param callable(A): B $ab
                     * @return list<B>
                     */
                    function map(array $items, callable $ab): array {
                        return array_map($ab, $items);
                    }

                    abstract class Base {
                        public const FN = "Base::wrap";

                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public static function wrap(mixed $x): array {
                            return [$x];
                        }
                    }

                    final class Child extends Base {
                        /** @return array{list<list<int>>, list<list<int>>} */
                        public static function run(): array {
                            return [map([1, 2], parent::wrap(...)), map([1, 2], parent::FN)];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferTemplateOfAStringCallableNamingAnAliasOfAClassInheritingTheMethod' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param list<A> $items
                     * @param callable(A): B $ab
                     * @return list<B>
                     */
                    function map(array $items, callable $ab): array {
                        return array_map($ab, $items);
                    }

                    class Base {
                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public static function wrap(mixed $x): array {
                            return [$x];
                        }
                    }

                    final class Child extends Base {}

                    class_alias(Child::class, "ChildAlias");

                    $a = map([1, 2], "ChildAlias::wrap");',
                'assertions' => [
                    '$a===' => 'list<list<1|2>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferTemplateOfHighOrderFunctionArgInheritedFromAParent' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param list<A> $items
                     * @param callable(A): B $ab
                     * @return list<B>
                     */
                    function map(array $items, callable $ab): array {
                        return array_map($ab, $items);
                    }

                    class Base {
                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public static function wrap(mixed $x): array {
                            return [$x];
                        }

                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public function inst(mixed $x): array {
                            return [$x];
                        }

                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public function __invoke(mixed $x): array {
                            return [$x];
                        }
                    }

                    final class Child extends Base {}

                    $o = new Child();
                    $a = map([1, 2], Child::wrap(...));
                    $b = map([1, 2], $o->inst(...));
                    $c = map([1, 2], "Child::wrap");
                    $d = map([1, 2], new Child());',
                'assertions' => [
                    '$a===' => 'list<list<1|2>>',
                    '$b===' => 'list<list<1|2>>',
                    '$c===' => 'list<list<1|2>>',
                    '$d===' => 'list<list<1|2>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderMethodArgBindsTheTemplatesOfTheClassItExtends' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    /** @template T */
                    abstract class Base {
                        /**
                         * @param T $x
                         * @return T
                         */
                        public function __invoke(mixed $x): mixed {
                            return $x;
                        }

                        /**
                         * @param T $x
                         * @return T
                         */
                        public static function id(mixed $x): mixed {
                            return $x;
                        }
                    }

                    /** @extends Base<int> */
                    final class IntBox extends Base {}

                    $object = run(1, new IntBox());
                    $string = run(1, "IntBox::id");
                ',
                'assertions' => [
                    '$object===' => 'int',
                    '$string===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderMethodArgReturnsStaticOfItsOwnClass' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Model {
                        public function __invoke(int $_i): static {
                            return $this;
                        }

                        public static function make(int $_i): static {
                            return new static();
                        }
                    }

                    final class User extends Model {
                        public function test(): void {
                            $parent_object = run(1, new Model());
                            /** @psalm-check-type-exact $parent_object = Model */;
                            $parent_string = run(1, "Model::make");
                            /** @psalm-check-type-exact $parent_string = Model */;
                            $static_object = run(1, new static());
                            /** @psalm-check-type-exact $static_object = User */;
                        }
                    }

                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    $object = run(1, new User());
                    $string = run(1, "User::make");
                ',
                'assertions' => [
                    '$object===' => 'User',
                    '$string===' => 'User',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderMethodArgOfATraitReturnsSelfOfTheClassUsingIt' => [
                'code' => '<?php
                    trait Makes {
                        public function __invoke(int $_i): self {
                            return $this;
                        }

                        public static function make(int $_i): self {
                            return new self();
                        }
                    }

                    final class User {
                        use Makes;
                    }

                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    $object = run(1, new User());
                    $string = run(1, "User::make");
                ',
                'assertions' => [
                    '$object===' => 'User',
                    '$string===' => 'User',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderMethodArgKeepsItsConditionalReturnTypeForTheCall' => [
                'code' => '<?php
                    final class Convert {
                        /**
                         * @template T of int|string
                         * @param T $x
                         * @return (T is int ? string : bool)
                         */
                        public static function convert(int|string $x): string|bool {
                            return is_int($x) ? "" : false;
                        }
                    }

                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    $string = run(1, "Convert::convert");
                ',
                'assertions' => [
                    '$string===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgBindsTheTemplatesOfItsConstructor' => [
                'code' => '<?php
                    /** @template T */
                    final class Pair {
                        /** @param T $first */
                        public function __construct(private mixed $first) {}

                        /**
                         * @template S
                         * @param S $second
                         * @return array{T, S}
                         */
                        public function __invoke(mixed $second): array {
                            return [$this->first, $second];
                        }
                    }

                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    $pair = run(1, new Pair("a"));
                ',
                'assertions' => [
                    '$pair===' => "list{'a', 1}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderMethodArgBindsTheTemplatesOfTheTraitItsClassUses' => [
                'code' => '<?php
                    /** @template T */
                    trait Same {
                        /**
                         * @param T $x
                         * @return T
                         */
                        public function __invoke(mixed $x): mixed {
                            return $x;
                        }

                        /**
                         * @param T $x
                         * @return T
                         */
                        public static function same(mixed $x): mixed {
                            return $x;
                        }
                    }

                    final class SameInt {
                        /** @use Same<int> */
                        use Same;
                    }

                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    $object = run(1, new SameInt());
                    $string = run(1, "SameInt::same");
                ',
                'assertions' => [
                    '$object===' => 'int',
                    '$string===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgHasThePurityTheArgumentsOfNewBind' => [
                'code' => '<?php
                    /** @psalm-purity-template P */
                    final class Task {
                        /** @param Closure[P](int): int $f */
                        public function __construct(private Closure $f) {}

                        /**
                         * @psalm-pure
                         * @psalm-purity-from-template P
                         */
                        public function __invoke(int $i): int {
                            return $i;
                        }
                    }

                    /**
                     * @template R
                     * @param pure-callable(int): R $c
                     * @return R
                     */
                    function runPure(callable $c): mixed {
                        return $c(1);
                    }

                    $int = runPure(new Task(static fn(int $i): int => $i + 1));
                ',
                'assertions' => [
                    '$int===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgBindsTheTemplatesOfAnInheritedConstructor' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Constant {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @return T */
                        public function __invoke(int $_i): mixed {
                            return $this->value;
                        }
                    }

                    /**
                     * @template U
                     * @extends Constant<U>
                     */
                    final class ChildConstant extends Constant {}

                    /**
                     * @template R
                     * @param callable(int): R $c
                     * @return R
                     */
                    function run(callable $c): mixed {
                        return $c(1);
                    }

                    $string = run(new ChildConstant("s"));
                ',
                'assertions' => [
                    '$string===' => "'s'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgBindsThePurityOfAnInheritedConstructor' => [
                'code' => '<?php
                    /** @psalm-purity-template P */
                    abstract class Task {
                        /** @param Closure[P](int): int $f */
                        public function __construct(private Closure $f) {}

                        /**
                         * @psalm-pure
                         * @psalm-purity-from-template P
                         */
                        public function __invoke(int $i): int {
                            return $i;
                        }
                    }

                    /**
                     * @psalm-purity-template Q
                     * @extends Task[Q]
                     */
                    final class ChildTask extends Task {}

                    /** @param pure-callable(int): int $c */
                    function runPure(callable $c): int {
                        return $c(1);
                    }

                    runPure(new ChildTask(static fn(int $i): int => $i + 1));
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgBindsTheTemplatesOfTheConstructorItself' => [
                'code' => '<?php
                    /** @template T */
                    final class Constant {
                        /**
                         * @template K of int
                         * @param K $key
                         * @param T $value
                         */
                        public function __construct(public int $key, private mixed $value) {}

                        /** @return T */
                        public function __invoke(int $_i): mixed {
                            return $this->value;
                        }
                    }

                    /**
                     * @template R
                     * @param callable(int): R $c
                     * @return R
                     */
                    function run(callable $c): mixed {
                        return $c(1);
                    }

                    $string = run(new Constant(1, "s"));
                ',
                'assertions' => [
                    '$string===' => "'s'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgInfersAClosureGivenToAConstructorWithTemplates' => [
                'code' => '<?php
                    /**
                     * @template I
                     * @template O
                     */
                    final class Wildcard {
                        /** @param Closure[_](I): O $f */
                        public function __construct(private Closure $f) {}

                        /**
                         * @param I $x
                         * @return O
                         */
                        public function __invoke(mixed $x): mixed {
                            return ($this->f)($x);
                        }
                    }

                    /**
                     * @template I
                     * @template O
                     */
                    final class WithKey {
                        /**
                         * @template K of int
                         * @param Closure(I): O $f
                         * @param K|null $key
                         */
                        public function __construct(private Closure $f, public ?int $key = null) {}

                        /**
                         * @param I $x
                         * @return O
                         */
                        public function __invoke(mixed $x): mixed {
                            return ($this->f)($x);
                        }
                    }

                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    $wildcard = run(1, new Wildcard(fn($x) => $x + 1));
                    $with_key = run(1, new WithKey(fn($x) => $x + 1));
                ',
                'assertions' => [
                    '$wildcard===' => '2',
                    '$with_key===' => '2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferInvokableClassCallable' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    final class MapOperator
                    {
                        /** @var Closure(A): B */
                        private Closure $ab;

                        /**
                         * @param callable(A): B $ab
                         */
                        public function __construct(callable $ab)
                        {
                            $this->ab = Closure::fromCallable($ab);
                        }

                        /**
                         * @template K
                         * @param array<K, A> $a
                         * @return array<K, B>
                         */
                        public function __invoke(array $a): array
                        {
                            $b = [];

                            foreach ($a as $k => $v) {
                                $b[$k] = ($this->ab)($v);
                            }

                            return $b;
                        }
                    }
                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @param callable(A): B $ab
                     * @return B
                     */
                    function pipe(mixed $a, callable $ab): mixed
                    {
                        return $ab($a);
                    }
                    /**
                     * @return array<string, int>
                     */
                    function getDict(): array
                    {
                        return ["fst" => 1, "snd" => 2, "thr" => 3];
                    }
                    $result = pipe(getDict(), new MapOperator(fn($i) => ["num" => $i]));
                ',
                'assertions' => [
                    '$result' => 'array<string, array{num: int}>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferConstCallableDeclaredInTheSameNamespace' => [
                'code' => '<?php
                    namespace Functions;

                    const id = "Functions\id";

                    /**
                     * @template A
                     * @param A $value
                     * @return A
                     */
                    function id(mixed $value): mixed
                    {
                        return $value;
                    }

                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @param callable(A): B $ab
                     * @return B
                     */
                    function pipe1(mixed $a, callable $ab): mixed
                    {
                        return $ab($a);
                    }

                    $const_id = pipe1([42], id);
                    $fully_qualified_const_id = pipe1([42], \Functions\id);
                ',
                'assertions' => [
                    '$const_id===' => 'list{42}',
                    '$fully_qualified_const_id===' => 'list{42}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferImportedConstCallable' => [
                'code' => '<?php
                    namespace Fns {
                        const ID = "Fns\id";

                        /**
                         * @template A
                         * @param A $value
                         * @return A
                         */
                        function id(mixed $value): mixed
                        {
                            return $value;
                        }

                        /**
                         * @template A
                         * @template B
                         * @param A $a
                         * @param callable(A): B $ab
                         * @return B
                         */
                        function pipe1(mixed $a, callable $ab): mixed
                        {
                            return $ab($a);
                        }
                    }

                    namespace UseIt {
                        use const Fns\ID;
                        use function Fns\pipe1;

                        $x = pipe1([42], ID);
                    }
                ',
                'assertions' => [
                    '$x===' => 'list{42}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferConstCallableLikeFirstClassCallable' => [
                'code' => '<?php
                    namespace Functions {
                        use Closure;

                        final class Module
                        {
                            const id = "Functions\Module::id";
                            /**
                             * @template A
                             * @param A $value
                             * @return A
                             */
                            public static function id(mixed $value): mixed
                            {
                                return $value;
                            }
                        }
                        const classId = Module::id;
                        const id = "Functions\id";
                        /**
                         * @template A
                         * @param A $value
                         * @return A
                         */
                        function id(mixed $value): mixed
                        {
                            return $value;
                        }
                        /**
                         * @template A
                         * @template B
                         * @param callable(A): B $callback
                         * @return Closure(list<A>): list<B>
                         */
                        function map(callable $callback): Closure
                        {
                            return fn(array $list) => array_map($callback, $list);
                        }
                        /**
                         * @template A
                         * @template B
                         * @param A $a
                         * @param callable(A): B $ab
                         * @return B
                         */
                        function pipe1(mixed $a, callable $ab): mixed
                        {
                            return $ab($a);
                        }
                        /**
                         * @template A
                         * @template B
                         * @template C
                         * @param A $a
                         * @param callable(A): B $ab
                         * @param callable(B): C $bc
                         * @return C
                         */
                        function pipe2(mixed $a, callable $ab, callable $bc): mixed
                        {
                            return $bc($ab($a));
                        }
                    }

                    namespace App {
                        use Functions\Module;
                        use function Functions\map;
                        use function Functions\pipe1;
                        use function Functions\pipe2;
                        use const Functions\classId;
                        use const Functions\id;

                        $class_const_id = pipe1([42], Module::id);
                        $class_const_composition = pipe1([42], map(Module::id));
                        $class_const_sequential = pipe2([42], map(fn($i) => ["num" => $i]), Module::id);

                        $class_const_alias_id = pipe1([42], classId);
                        $class_const_alias_composition = pipe1([42], map(classId));
                        $class_const_alias_sequential = pipe2([42], map(fn($i) => ["num" => $i]), classId);

                        $const_id = pipe1([42], id);
                        $const_composition = pipe1([42], map(id));
                        $const_sequential = pipe2([42], map(fn($i) => ["num" => $i]), id);

                        $string_id = pipe1([42], "Functions\id");
                        $string_composition = pipe1([42], map("Functions\id"));
                        $string_sequential = pipe2([42], map(fn($i) => ["num" => $i]), "Functions\id");

                        $class_string_id = pipe1([42], "Functions\Module::id");
                        $class_string_composition = pipe1([42], map("Functions\Module::id"));
                        $class_string_sequential = pipe2([42], map(fn($i) => ["num" => $i]), "Functions\Module::id");
                    }
                ',
                'assertions' => [
                    '$class_const_id===' => 'list{42}',
                    '$class_const_composition===' => 'list<42>',
                    '$class_const_sequential===' => 'list<array{num: 42}>',
                    '$class_const_alias_id===' => 'list{42}',
                    '$class_const_alias_composition===' => 'list<42>',
                    '$class_const_alias_sequential===' => 'list<array{num: 42}>',
                    '$const_id===' => 'list{42}',
                    '$const_composition===' => 'list<42>',
                    '$const_sequential===' => 'list<array{num: 42}>',
                    '$string_id===' => 'list{42}',
                    '$string_composition===' => 'list<42>',
                    '$string_sequential===' => 'list<array{num: 42}>',
                    '$class_string_id===' => 'list{42}',
                    '$class_string_composition===' => 'list<42>',
                    '$class_string_sequential===' => 'list<array{num: 42}>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferPipelineWithPartiallyAppliedFunctions' => [
                'code' => '<?php
                    /**
                     * @template T
                     *
                     * @param callable(T, int): bool $_predicate
                     * @return Closure(list<T>): list<T>
                     */
                    function filter(callable $_predicate): Closure { throw new RuntimeException("???"); }
                    /**
                     * @template A
                     * @template B
                     *
                     * @param callable(A): B $_ab
                     * @return Closure(list<A>): list<B>
                     */
                    function map(callable $_ab): Closure { throw new RuntimeException("???"); }
                    /**
                     * @template T
                     * @return (Closure(list<T>): (non-empty-list<T> | null))
                     */
                    function asNonEmptyList(): Closure { throw new RuntimeException("???"); }
                    /**
                     * @template T
                     * @return Closure(T): T
                     */
                    function id(): Closure { throw new RuntimeException("???"); }

                    /**
                     * @template A
                     * @template B
                     * @template C
                     * @template D
                     * @template E
                     * @template F
                     *
                     * @param A $arg
                     * @param callable(A): B $ab
                     * @param callable(B): C $bc
                     * @param callable(C): D $cd
                     * @param callable(D): E $de
                     * @param callable(E): F $ef
                     * @return F
                     */
                    function pipe4(mixed $arg, callable $ab, callable $bc, callable $cd, callable $de, callable $ef): mixed
                    {
                        return $ef($de($cd($bc($ab($arg)))));
                    }

                    /**
                     * @template TFoo of string
                     * @template TBar of bool
                     */
                    final class Item
                    {
                        /**
                         * @param TFoo $foo
                         * @param TBar $bar
                         */
                        public function __construct(
                           public string $foo,
                           public bool $bar,
                       ) { }
                    }

                    /**
                     * @return list<Item>
                     */
                    function getList(): array { return []; }

                    $result = pipe4(
                        getList(),
                        filter(fn($i) => $i->bar),
                        filter(fn(Item $i) => $i->foo !== "bar"),
                        map(fn($i) => new Item("test: " . $i->foo, $i->bar)),
                        asNonEmptyList(),
                        id(),
                    );',
                'assertions' => [
                    '$result' => 'non-empty-list<Item<string, bool>>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferPipelineWithPartiallyAppliedFunctionsAndFirstClassCallable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function id(mixed $value): mixed
                    {
                        return $value;
                    }

                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @param callable(A): B $ab
                     * @return B
                     */
                    function pipe(mixed $a, callable $ab): mixed
                    {
                        return $ab($a);
                    }

                    /**
                     * @template A
                     * @template B
                     * @param callable(A): B $callback
                     * @return Closure(list<A>): list<B>
                     */
                    function map(callable $callback): Closure
                    {
                        return fn($array) => array_map($callback, $array);
                    }

                    /**
                     * @return list<int>
                     */
                    function getNums(): array
                    {
                        return [];
                    }

                    /**
                     * @template T of float|int
                     */
                    final class ObjectNum
                    {
                        /**
                         * @psalm-param T $value
                         */
                        public function __construct(
                            public readonly float|int $value,
                        ) {}
                    }

                    /**
                     * @return list<ObjectNum<int>>
                     */
                    function getObjectNums(): array
                    {
                        return [];
                    }

                    $id = pipe(getNums(), id(...));
                    $wrapped_id = pipe(getNums(), map(id(...)));
                    $id_nested = pipe(getObjectNums(), map(id(...)));
                    $id_nested_simple = pipe(getObjectNums(), id(...));
                ',
                'assertions' => [
                    '$id' => 'list<int>',
                    '$wrapped_id' => 'list<int>',
                    '$id_nested' => 'list<ObjectNum<int>>',
                    '$id_nested_simple' => 'list<ObjectNum<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferFirstClassCallableWithGenericObject' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @param callable(A): B $ab
                     * @return B
                     */
                    function pipe($a, callable $ab)
                    {
                        return $ab($a);
                    }
                    /**
                     * @template A
                     * @psalm-immutable
                     */
                    final class Container
                    {
                        /** @param A $value */
                        public function __construct(
                            public readonly mixed $value,
                        ) {}
                    }
                    /**
                     * @template A
                     * @param Container<A> $container
                     * @return A
                     */
                    function unwrap(Container $container)
                    {
                        return $container->value;
                    }
                    $result = pipe(
                        new Container(42),
                        unwrap(...),
                    );
                ',
                'assertions' => [
                    '$result===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferFirstClassCallableOnMethodCall' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    final class Processor
                    {
                        /**
                         * @param A $a
                         * @param B $b
                         */
                        public function __construct(
                            public readonly mixed $a,
                            public readonly mixed $b,
                        ) {}

                        /**
                         * @template AProcessed
                         * @template BProcessed
                         * @param callable(A): AProcessed $processA
                         * @param callable(B): BProcessed $processB
                         * @return list{AProcessed, BProcessed}
                         */
                        public function process(callable $processA, callable $processB): array
                        {
                            return [$processA($this->a), $processB($this->b)];
                        }
                    }

                    /**
                     * @template A
                     * @param A $value
                     * @return A
                     */
                    function id(mixed $value): mixed
                    {
                        return $value;
                    }

                    function intToString(int $value): string
                    {
                        return (string) $value;
                    }

                    /**
                     * @template A
                     * @param A $value
                     * @return list{A}
                     */
                    function singleToList(mixed $value): array
                    {
                        return [$value];
                    }

                    $processor = new Processor(a: 1, b: 2);

                    $test_id = $processor->process(id(...), id(...));
                    $test_complex = $processor->process(intToString(...), singleToList(...));
                ',
                'assertions' => [
                    '$test_id' => 'list{int, int}',
                    '$test_complex' => 'list{string, list{int}}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferFirstClassCallableOnMethodCallWithMultipleParams' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @template C
                     */
                    final class Processor
                    {
                        /**
                         * @param A $a
                         * @param B $b
                         * @param C $c
                         */
                        public function __construct(
                            public readonly mixed $a,
                            public readonly mixed $b,
                            public readonly mixed $c,
                        ) {}

                        /**
                         * @template AProcessed
                         * @template BProcessed
                         * @template CProcessed
                         * @param callable(A, B, C): list{AProcessed, BProcessed, CProcessed} $processAB
                         * @return list{AProcessed, BProcessed, CProcessed}
                         */
                        public function process(callable $processAB): array
                        {
                            return $processAB($this->a, $this->b, $this->c);
                        }
                    }

                    /**
                     * @template A
                     * @template B
                     * @template C
                     * @param A $value1
                     * @param B $value2
                     * @param C $value3
                     * @return list{A, B, C}
                     */
                    function tripleId(mixed $value1, mixed $value2, mixed $value3): array
                    {
                        return [$value1, $value2, $value3];
                    }

                    $processor = new Processor(a: 1, b: 2, c: 3);

                    $test = $processor->process(tripleId(...));
                ',
                'assertions' => [
                    '$test' => 'list{int, int, int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferFirstClassCallableOnMethodCallWithTemplatedAndNonTemplatedParams' => [
                'code' => '<?php
                    /**
                     * @template T1
                     * @template T2
                     */
                    final class App
                    {
                        /**
                         * @param T1 $param1
                         * @param T2 $param2
                         */
                        public function __construct(
                            private readonly mixed $param1,
                            private readonly mixed $param2,
                        ) {
                        }

                        /**
                         * @template T3
                         * @param callable(T1, T2): T3 $callback
                         * @return T3
                         */
                        public function run(callable $callback): mixed
                        {
                            return $callback($this->param1, $this->param2);
                        }
                    }

                    /**
                     * @template T of int|float
                     * @param T $param2
                     * @return array{param1: int, param2: T}
                     */
                    function appHandler1(int $param1, int|float $param2): array
                    {
                        return ["param1" => $param1, "param2" => $param2];
                    }

                    /**
                     * @template T of int|float
                     * @param T $param1
                     * @return array{param1: T, param2: int}
                     */
                    function appHandler2(int|float $param1, int $param2): array
                    {
                        return ["param1" => $param1, "param2" => $param2];
                    }

                    /**
                     * @return array{param1: int, param2: int}
                     */
                    function appHandler3(int $param1, int $param2): array
                    {
                        return ["param1" => $param1, "param2" => $param2];
                    }

                    $app = new App(param1: 42, param2: 42);

                    $result1 = $app->run(appHandler1(...));
                    $result2 = $app->run(appHandler2(...));
                    $result3 = $app->run(appHandler3(...));
                ',
                'assertions' => [
                    '$result1===' => 'array{param1: int, param2: 42}',
                    '$result2===' => 'array{param1: 42, param2: int}',
                    '$result3===' => 'array{param1: int, param2: int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableFromObject' => [
                'code' => '<?php

                function onKernelController(callable $controller): void
                {
                    if (\is_array($controller)) {
                        $controller = $controller[0];
                    } else {
                        try {
                            $reflection = new \ReflectionFunction($controller(...));
                            $controller = $reflection->getClosureThis();
                        } catch (\ReflectionException) {
                            return;
                        }
                    }
                }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferTypeWhenClosureParamIsOmitted' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @param callable(A): B $ab
                     * @return B
                     */
                    function pipe(mixed $a, callable $ab): mixed
                    {
                        return $ab($a);
                    }
                    /**
                     * @template A
                     * @param callable(A): void $callback
                     * @return Closure(list<A>): list<A>
                     */
                    function iterate(callable $callback): Closure
                    {
                        return function(array $list) use ($callback) {
                            foreach ($list as $item) {
                                $callback($item);
                            }
                            return $list;
                        };
                    }
                    $result1 = pipe(
                        [1, 2, 3],
                        iterate(fn($i) => print_r($i)),
                    );
                    $result2 = pipe(
                        [1, 2, 3],
                        iterate(fn() => print_r("noop")),
                    );',
                'assertions' => [
                    '$result1===' => 'list<1|2|3>',
                    '$result2===' => 'list<1|2|3>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'argumentsOfAFunctionReturningAClosureJoinWhatTheOuterCallGives' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @param callable(A): B $ab
                     * @return B
                     */
                    function pipe(mixed $a, callable $ab): mixed
                    {
                        return $ab($a);
                    }
                    /**
                     * @template T
                     * @param T $default
                     * @return Closure(T|null): T
                     */
                    function orElse(mixed $default): Closure
                    {
                        return fn(mixed $value) => $value ?? $default;
                    }
                    /**
                     * @template T
                     * @param T $item
                     * @return Closure(list<T>): list<T>
                     */
                    function append(mixed $item = null): Closure
                    {
                        return fn(array $list) => [...$list, $item];
                    }
                    /**
                     * @template T
                     * @param T ...$items
                     * @return Closure(list<T>): list<T>
                     */
                    function appendAll(mixed ...$items): Closure
                    {
                        return fn(array $list) => [...$list, ...array_values($items)];
                    }
                    /**
                     * @template T
                     * @param callable(T): bool $matches
                     * @param T $default
                     * @return Closure(list<T>): T
                     */
                    function findOr(callable $matches, mixed $default = null): Closure
                    {
                        return fn(array $list) => array_values(array_filter($list, $matches))[0] ?? $default;
                    }
                    /** @var int|null $nullable */
                    $nullable = null;
                    /** @var list<int> $ints */
                    $ints = [];
                    /** @var list<string> $strings */
                    $strings = [];
                    $or_else = pipe($nullable, orElse("x"));
                    $given = pipe($ints, append("x"));
                    $omitted = pipe($ints, append());
                    $spread = pipe($ints, appendAll(...$strings));
                    $find_or = pipe($ints, findOr("is_int"));',
                'assertions' => [
                    '$or_else===' => "'x'|int",
                    '$given===' => "list<'x'|int>",
                    '$omitted===' => 'list<int|null>',
                    '$spread===' => 'list<int|string>',
                    '$find_or===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferTypeWhenACallableStringOrATemplateDefaultSaysNothingAboutTheParam' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @param A $a
                     * @param callable(A): B $ab
                     * @return B
                     */
                    function pipe(mixed $a, callable $ab): mixed
                    {
                        return $ab($a);
                    }
                    /**
                     * @template A
                     * @param callable(A): void $callback
                     * @return Closure(list<A>): list<A>
                     */
                    function iterate(callable $callback): Closure
                    {
                        return fn(array $list) => $list;
                    }
                    /**
                     * @template A = string
                     * @param callable(A): void $callback
                     * @return Closure(list<A>): list<A>
                     */
                    function iterateWithDefault(callable $callback): Closure
                    {
                        return fn(array $list) => $list;
                    }
                    $string = pipe([1, 2], iterate("var_dump"));
                    $default = pipe([1, 2], iterateWithDefault("var_dump"));
                    $default_closure = pipe([1, 2], iterateWithDefault(function (): void {}));',
                'assertions' => [
                    '$string===' => 'list<1|2>',
                    '$default===' => 'list<1|2>',
                    '$default_closure===' => 'list<1|2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'varReturnType' => [
                'code' => '<?php
                    $add_one = function(int $a) : int {
                        return $a + 1;
                    };

                    $a = $add_one(1);',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'varReturnTypeArray' => [
                'code' => '<?php
                    $add_one = fn(int $a) : int => $a + 1;

                    $a = $add_one(1);',
                'assertions' => [
                    '$a' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'varCallableParamReturnType' => [
                'code' => '<?php
                    $add_one = function(int $a): int {
                        return $a + 1;
                    };

                    /**
                     * @param  callable(int) : int $c
                     */
                    function bar(callable $c) : int {
                        return $c(1);
                    }

                    bar($add_one);',
            ],
            'callableToClosure' => [
                'code' => '<?php
                    /**
                     * @return callable
                     */
                    function foo() {
                        return function(string $a): string {
                            return $a . "blah";
                        };
                    }',
            ],
            'callableToClosureArrow' => [
                'code' => '<?php
                    /**
                     * @return callable
                     */
                    function foo() {
                        return fn(string $a): string => $a . "blah";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'callable' => [
                'code' => '<?php
                    function foo(callable $c): void {
                        echo (string)$c();
                    }',
            ],
            'callableClass' => [
                'code' => '<?php
                    class C {
                        public function __invoke(): string {
                            return "You ran?";
                        }
                    }

                    function foo(callable $c): void {
                        echo (string)$c();
                    }

                    foo(new C());

                    $c2 = new C();
                    $c2();',
            ],
            'invokeMethodExists' => [
                'code' => '<?php
                    function call(object $obj): void {
                        if (!method_exists($obj, "__invoke")) {
                            return;
                        }
                        $obj();
                    }',
            ],
            'correctParamType' => [
                'code' => '<?php
                    $take_string = function(string $s): string { return $s; };
                    $take_string("string");',
            ],
            'callableMethodStringCallable' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo("A::bar");
                    foo(A::class . "::bar");',
            ],
            'callableMethodArrayCallable' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo(["A", "bar"]);
                    foo([A::class, "bar"]);
                    $a = new A();
                    foo([$a, "bar"]);',
            ],
            'invokableObjectAndArrayCallableTakeTheMethodTemplatesFromTheParams' => [
                'code' => '<?php
                    final class Formatter
                    {
                        /**
                         * @template T of int|string
                         * @param T $value
                         * @return (T is int ? string : int)
                         */
                        public function __invoke(int|string $value): int|string
                        {
                            return is_int($value) ? (string) $value : strlen($value);
                        }

                        /**
                         * @template T of int|string
                         * @param T $value
                         * @return (T is int ? string : int)
                         */
                        public function format(int|string $value): int|string
                        {
                            return is_int($value) ? (string) $value : strlen($value);
                        }

                        /**
                         * @template T of int|string
                         * @param T $value
                         */
                        public function str(int|string $value): string
                        {
                            return (string) $value;
                        }
                    }

                    /** @param callable(int): string $callback */
                    function takesIntToString(callable $callback): void {}

                    /** @param callable(string): int $callback */
                    function takesStringToInt(callable $callback): void {}

                    function f(Formatter $formatter): void {
                        takesIntToString($formatter);
                        takesIntToString([$formatter, "format"]);
                        takesIntToString($formatter->format(...));
                        takesStringToInt($formatter);
                        takesStringToInt([$formatter, "format"]);
                        takesIntToString([$formatter, "str"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'polymorphicStaticMethodArrayCallable' => [
                'code' => '<?php
                    class Id {
                        /**
                         * @template B
                         * @param B $b
                         * @return B
                         */
                        public static function id($b) {
                            return $b;
                        }
                    }

                    /**
                     * @param callable(int): int $f
                     */
                    function bar(callable $f): void {}

                    bar([Id::class, "id"]);',
            ],
            'polymorphicInstanceMethodArrayCallable' => [
                'code' => '<?php
                    class Identity {
                        /**
                         * @template B
                         * @param B $b
                         * @return B
                         */
                        public function id($b) {
                            return $b;
                        }
                    }

                    /**
                     * @param callable(string): string $f
                     */
                    function bar(callable $f): void {}

                    $id = new Identity();
                    bar([$id, "id"]);',
            ],
            'polymorphicMultiTemplateArrayCallable' => [
                'code' => '<?php
                    class Pair {
                        /**
                         * @template A
                         * @template B
                         * @param A $a
                         * @param B $b
                         * @return array{A, B}
                         */
                        public static function make($a, $b) {
                            return [$a, $b];
                        }
                    }

                    /**
                     * @param callable(int, string): array{int, string} $f
                     */
                    function bar(callable $f): void {}

                    bar([Pair::class, "make"]);',
            ],
            'polymorphicArrayCallableWithArrayMap' => [
                'code' => '<?php
                    class Id {
                        /**
                         * @template B
                         * @param B $b
                         * @return B
                         */
                        public static function id($b) {
                            return $b;
                        }
                    }

                    $result = array_map([Id::class, "id"], [1, 2, 3]);',
                'assertions' => [
                    '$result' => 'list{int, int, int}',
                ],
            ],
            'callableMethodArrayCallableMissingTypes' => [
                'code' => '<?php
                    function foo(callable $c): void {}

                    /** @psalm-suppress MissingParamType */
                    function bar($a, $b) : void {
                        foo([$a, $b]);
                    }',
            ],
            'arrayMapCallableMethod' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function baz(string $a): string {
                        return $a . "b";
                    }

                    $a = array_map("A::bar", ["one", "two"]);
                    $b = array_map(["A", "bar"], ["one", "two"]);
                    $c = array_map([A::class, "bar"], ["one", "two"]);
                    $d = array_map([new A(), "bar"], ["one", "two"]);
                    $a_instance = new A();
                    $e = array_map([$a_instance, "bar"], ["one", "two"]);
                    $f = array_map("baz", ["one", "two"]);',
                'assertions' => [
                    '$a' => 'list{string, string}',
                    '$b' => 'list{string, string}',
                    '$c' => 'list{string, string}',
                    '$d' => 'list{string, string}',
                    '$e' => 'list{string, string}',
                    '$f' => 'list{string, string}',
                ],
            ],
            'arrayCallableMethod' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo(["A", "bar"]);',
            ],
            'callableFunction' => [
                'code' => '<?php
                    function foo(callable $c): void {}

                    foo("trim");',
            ],
            'inlineCallableFunction' => [
                'code' => '<?php
                    class A {
                        function bar(): void {
                            function foobar(int $a, int $b): int {
                                return $a > $b ? 1 : 0;
                            }

                            $arr = [5, 4, 3, 1, 2];

                            usort($arr, "fooBar");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'closureSelf' => [
                'code' => '<?php
                    class A
                    {
                        /**
                         * @var self[]
                         */
                        private $subitems;

                        /**
                         * @param self[] $in
                         */
                        public function __construct(array $in = [])
                        {
                            array_map(function(self $i): self { return $i; }, $in);

                            $this->subitems = array_map(
                              function(self $i): self {
                                return $i;
                              },
                              $in
                            );
                        }
                    }

                    new A([new A, new A]);',
            ],
            'possiblyUndefinedFunction' => [
                'code' => '<?php
                      /**
                       * @param string|callable $middlewareOrPath
                       */
                      function pipe($middlewareOrPath, ?callable $middleware = null): void {  }

                    pipe("zzzz", function() : void {});',
            ],
            'callableWithNonInvokable' => [
                'code' => '<?php
                    function asd(): void {}
                    class B {}

                    /**
                     * @param callable|B $p
                     */
                    function passes($p): void {}

                    passes("asd");',
            ],
            'callableWithInvokable' => [
                'code' => '<?php
                    function asd(): void {}
                    class A { public function __invoke(): void {} }

                    /**
                     * @param callable|A $p
                     */
                    function fails($p): void {}

                    fails("asd");',
            ],
            'isCallableArray' => [
                'code' => '<?php
                    class A
                    {
                        public function callMeMaybe(string $method): void
                        {
                            $handleMethod = [$this, $method];

                            if (is_callable($handleMethod)) {
                                $handleMethod();
                            }
                        }

                        public function foo(): void {}
                    }
                    $a = new A();
                    $a->callMeMaybe("foo");',
            ],
            'isCallableString' => [
                'code' => '<?php
                    function foo(): void {}

                    function callMeMaybe(string $method): void {
                        if (is_callable($method)) {
                            $method();
                        }
                    }

                    callMeMaybe("foo");',
            ],
            'allowVoidCallable' => [
                'code' => '<?php
                    /**
                     * @param callable():void $p
                     */
                    function doSomething($p): void {}
                    doSomething(function(): bool { return false; });',
            ],
            'callableProperties' => [
                'code' => '<?php
                    class C {
                        /** @psalm-var callable():bool */
                        private $callable;

                        /**
                         * @psalm-mutation-free
                         *
                         * @psalm-param callable():bool $callable
                         */
                        public function __construct(callable $callable) {
                            $this->callable = $callable;
                        }

                        public function callTheCallableDirectly(): bool {
                            return ($this->callable)();
                        }

                        public function callTheCallableIndirectly(): bool {
                            $r = $this->callable;
                            return $r();
                        }
                    }',
            ],
            'setErrorHandlerTakesAnInvokableRequiringTheFourArgumentsPhpPasses' => [
                'code' => '<?php
                    final class ErrorHandler {
                        public static function register(): void {
                            set_error_handler(new ErrorHandler());
                        }

                        public function __invoke(int $type, string $message, string $file, int $line): bool {
                            return false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'setErrorHandlerTakesAClosureRequiringFewerArguments' => [
                'code' => '<?php
                    set_error_handler(static fn(int $type, string $message): bool => false);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'setErrorHandlerTakesAHandlerNotReturningABool' => [
                'code' => '<?php
                    set_error_handler(static function (): void {});

                    set_error_handler(static fn() => null);

                    set_error_handler(static function (int $_type, string $message): void {
                        echo $message;
                    });

                    function chain(?callable $previous): void {
                        set_error_handler(
                            static function (int $type, string $message) use ($previous): mixed {
                                return $previous ? $previous($type, $message) : false;
                            },
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassBuiltinWithOptionalCallableParameter' => [
                'code' => '<?php
                    /** @param callable(string, string=):bool $cb */
                    function takes(callable $cb): void {}
                    takes(str_contains(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassMethodOfBuiltinInterface' => [
                'code' => '<?php
                    /** @param callable(int):mixed $cb */
                    function takes(callable $cb): void {}
                    function pass(Countable $c): void {
                        takes($c->count(...));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallablesAcceptingExtraArguments' => [
                'code' => '<?php
                    /** @param callable(int, string, string):mixed $cb */
                    function takes(callable $cb): void {}
                    function positive(int $n): bool { return $n > 0; }
                    takes(positive(...));
                    takes(static fn(int $n): bool => $n > 0);
                    takes(var_dump(...));',
                'assertions' => [],
                'ignored_issues' => ['ForbiddenCode'],
                'php_version' => '8.1',
            ],
            'nativeFunctionWithSeveralSignaturesNamedByAStringFitsEachTime' => [
                'code' => '<?php
                    /** @param callable(string, array<string, string>):string $c */
                    function takesCallable(callable $c): void {}
                    takesCallable("strtr");
                    takesCallable("strtr");
                    takesCallable("\strtr");

                    /** @param callable(string, array<string, string>):string|null $c */
                    function takesNullableCallable(?callable $c): void {}
                    takesNullableCallable("strtr");
                    takesNullableCallable("strtr");
                    takesNullableCallable("\strtr");

                    echo strtr("a", "b", "c");
                    takesCallable("strtr");
                    takesNullableCallable("strtr");',
            ],
            'pureNativeFunctionGivenForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable(string):string|null $c */
                    function takesPureCallable(?callable $c): void {}
                    takesPureCallable("strrev");
                    takesPureCallable("strrev");
                    takesPureCallable(strrev(...));
                    takesPureCallable("trim");
                    takesPureCallable(trim(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableShapeNamingAPureMethodGivenForANullablePureCallable' => [
                'code' => '<?php
                    final class Foo {
                        /** @psalm-pure */
                        public static function bar(): int {
                            return 1;
                        }
                    }

                    /** @param pure-callable|null $c */
                    function takesPureOrNull(?callable $c): void {}

                    /** @param callable-list{class-string<Foo>, \'bar\'} $a */
                    function f(array $a): void {
                        takesPureOrNull($a);
                    }

                    $b = [Foo::class, "bar"];
                    if (is_callable($b)) {
                        takesPureOrNull($b);
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'xmlHandlersNamedAfterMethodsOfTheObjectOfTheParser' => [
                'code' => '<?php
                    final class Reader {
                        public function parse(string $xml): void {
                            $parser = xml_parser_create();
                            xml_set_object($parser, $this);
                            xml_set_element_handler($parser, "onStart", "onEnd");
                            xml_set_character_data_handler($parser, "onData");
                            xml_parse($parser, $xml);
                        }

                        public function onStart(XMLParser $parser, string $name): void {}
                        public function onEnd(XMLParser $parser, string $name): void {}
                        public function onData(XMLParser $parser, string $data): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
                'php_version' => '8.3',
            ],
            'xmlHandlersNamedAfterMethodsOfTheObjectOfTheParserWithPhp84' => [
                'code' => '<?php
                    final class Reader {
                        public function parse(string $xml): void {
                            $parser = xml_parser_create();
                            xml_set_object($parser, $this);
                            xml_set_element_handler($parser, "onStart", "onEnd");
                            xml_set_character_data_handler($parser, "onData");
                            xml_parse($parser, $xml);
                        }

                        public function onStart(XMLParser $parser, string $name): void {}
                        public function onEnd(XMLParser $parser, string $name): void {}
                        public function onData(XMLParser $parser, string $data): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
                'php_version' => '8.4',
            ],
            'nativeFunctionNameGivenForAStringOrACallable' => [
                'code' => '<?php
                    /** @param callable(string, string):bool|string|null $c */
                    function takesCallableOrString($c): void {}
                    takesCallableOrString("is_string");
                    takesCallableOrString("is_string");',
            ],
            'setErrorHandlerTakesAHandlerReturningNothingBeforePhp8' => [
                'code' => '<?php
                    set_error_handler(static function (int $_type, string $message): void {
                        echo $message;
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'setErrorHandlerTakesAHandlerRequiringTheContextArgumentBeforePhp8' => [
                'code' => '<?php
                    set_error_handler(
                        static fn(int $type, string $message, string $file, int $line, array $context): bool => false,
                    );',
            ],
            'invokableProperties' => [
                'code' => '<?php
                    class A {
                        public function __invoke(): bool { return true; }
                    }

                    class C {
                        /** @var A $invokable */
                        private $invokable;

                        public function __construct(A $invokable) {
                            $this->invokable = $invokable;
                        }

                        public function callTheInvokableDirectly(): bool {
                            return ($this->invokable)();
                        }

                        public function callTheInvokableIndirectly(): bool {
                            $r = $this->invokable;
                            return $r();
                        }
                    }',
            ],
            'nullableReturnTypeShorthand' => [
                'code' => '<?php
                    class A {}
                    /** @param callable(mixed):?A $a */
                    function foo(callable $a): void {}',
            ],
            'callablesCanBeObjects' => [
                'code' => '<?php
                    function foo(callable $c) : void {
                        if (is_object($c)) {
                            $c();
                        }
                    }',
            ],
            'callableFitsTheUnionOfItsForms' => [
                'code' => '<?php
                    final class Holder {
                        public string|array|object $value = "";
                    }

                    function describe(string|array|object $c): void {}
                    function describeNullable(string|array|object|null $c): void {}
                    function describeIterable(string|iterable|object $c): void {}
                    /** @param scalar|list{object|string, string}|array{1: string, 0: object|string}|object $c */
                    function describeShape(mixed $c): void {}
                    /** @param list<string|array|object> $c */
                    function describeAll(array $c): void {}
                    /** @param callable(int): string|string|array|object $c */
                    function describeOrCall(mixed $c): void {}

                    function give(callable $c, ?callable $nullable): string|array|object {
                        describe($c);
                        describeNullable($nullable);
                        describeIterable($c);
                        describeShape($c);
                        describeAll([$c]);
                        describeOrCall($c);
                        $holder = new Holder();
                        $holder->value = $c;

                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableKeepsItsSignatureAsTheObjectOfTheUnionOfItsForms' => [
                'code' => '<?php
                    /** @param string|array|callable-object(int): string $c */
                    function take(mixed $c): void {}

                    /** @param callable(int): string $c */
                    function give(callable $c): void {
                        take($c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableForATemplateOfTheUnionOfItsForms' => [
                'code' => '<?php
                    /**
                     * @template T of string|array|object
                     * @param T $c
                     * @return T
                     */
                    function same(mixed $c): mixed {
                        return $c;
                    }

                    function give(callable $c): void {
                        $same = same($c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableArrayBindsTheTemplateOfTheUnionOfItsForms' => [
                'code' => '<?php
                    /** @template T */
                    final class Values {
                        /** @var list<T> */
                        private array $values = [];

                        /** @param string|array<T>|object $c */
                        public function add(mixed $c): void {
                            if (is_array($c)) {
                                $this->values = array_values($c);
                            }
                        }

                        /** @return list<T> */
                        public function all(): array {
                            return $this->values;
                        }
                    }

                    /** @var callable $c */
                    $values = new Values();
                    $values->add($c);
                    $all = $values->all();',
                'assertions' => ['$all===' => 'list<`_0:class-string|non-empty-string|object>'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectsCanBeCallable' => [
                'code' => '<?php
                    function foo(object $c) : void {
                        if (is_callable($c)) {
                            $c();
                        }
                    }',
            ],
            'unionCanBeCallable' => [
                'code' => '<?php
                    class A {}
                    class B {
                        public function __invoke() : string {
                            return "hello";
                        }
                    }
                    /**
                     * @param A|B $c
                     */
                    function foo($c) : void {
                        if (is_callable($c)) {
                            $c();
                        }
                    }',
            ],
            'goodCallableArgs' => [
                'code' => '<?php
                    /**
                     * @param callable(string,string):int $_p
                     */
                    function f(callable $_p): void {}

                    class C {
                        public static function m(string $a, string $b): int { return $a <=> $b; }
                    }

                    f("strcmp");
                    f([new C, "m"]);
                    f([C::class, "m"]);',
            ],
            'callableWithSpaces' => [
                'code' => '<?php
                    /**
                     * @param callable(string, string) : int $p
                     */
                    function f(callable $p): void {}',
            ],
            'fileExistsCallable' => [
                'code' => '<?php
                    /**
                     * @param non-empty-string $prospective_file_path
                     * @return non-empty-string[]
                     */
                    function foo(string $prospective_file_path) : array {
                        return array_filter(
                            glob($prospective_file_path),
                            "file_exists"
                        );
                    }',
            ],
            'callableSelfArg' => [
                'code' => '<?php
                    class C extends B {}

                    $b = new B();
                    $c = new C();

                    $b->func2(function(B $x): void {});
                    $c->func2(function(B $x): void {});

                    class A {}

                    class B extends A {
                        /**
                         * @param callable(self) $f
                         */
                        function func2(callable $f): void {
                            $f($this);
                        }
                    }',
            ],
            'callableParentArg' => [
                'code' => '<?php
                    class C extends B {}

                    $b = new B();
                    $c = new C();

                    $b->func3(function(A $x): void {});
                    $c->func3(function(A $x): void {});

                    class A {}

                    class B extends A {
                        /**
                         * @param callable(parent) $f
                         */
                        function func3(callable $f): void {
                            $f($this);
                        }
                    }',
            ],
            'callableStaticArg' => [
                'code' => '<?php
                    class C extends B {}

                    $b = new B();
                    $c = new C();

                    $b->func1(function(B $x): void {});
                    $c->func1(function(C $x): void {});

                    class A {}

                    class B extends A {
                        /**
                         * @param callable(static) $f
                         */
                        function func1(callable $f): void {
                            $f($this);
                        }
                    }',
            ],
            'finalClassForwardsItsClosureOfStaticParam' => [
                'code' => '<?php
                    trait HasConditions {
                        /** @param Closure(static): mixed $callback */
                        public function when(bool $condition, Closure $callback): static {
                            if ($condition) {
                                $callback($this);
                            }
                            return $this;
                        }

                        /** @param Closure(static): mixed $callback */
                        public function unless(bool $condition, Closure $callback): static {
                            return $this->when(!$condition, $callback);
                        }
                    }

                    final class Query {
                        use HasConditions;
                    }',
            ],
            'closureWrittenInATraitIsAcceptedForAClosureOfStatic' => [
                'code' => '<?php
                    trait Filters {
                        public function run(): void {
                            $this->where(function (self $typed): void {});
                            $this->where(function ($untyped): void {
                                $untyped->run();
                            });
                            $this->where(fn (self $arrow): int => 1);
                        }

                        /** @param Closure(static): mixed $column */
                        public function where(Closure $column): void {
                            $column($this);
                        }
                    }

                    final class One {
                        use Filters;
                    }

                    class Two {
                        use Filters;
                    }

                    final class Three extends Two {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'finalClassForwardsItsCallableOfListOfStaticParamFromATrait' => [
                'code' => '<?php
                    trait Visits {
                        /** @param callable(list<static>): mixed $callback */
                        public function visit(callable $callback): void {}

                        /** @param callable(list<static>): mixed $callback */
                        public function forward(callable $callback): void {
                            $this->visit($callback);
                        }
                    }

                    final class Box {
                        use Visits;
                    }',
            ],
            'closureParamWithSelfOfATraitMethodIsTheClassUsingIt' => [
                'code' => '<?php
                    trait Checks {
                        /** @param callable(self): void $callback */
                        public function each(callable $callback): void {}

                        /** @param list<callable(self): void> $callbacks */
                        public function all(array $callbacks): void {}
                    }

                    final class Item {
                        use Checks;

                        public function use(): void {}
                    }

                    class Box {
                        use Checks;
                    }

                    final class SmallBox extends Box {}

                    final class Controller {
                        public function run(Item $item, SmallBox $box): void {
                            $item->each(function ($checked): void {
                                $checked->use();
                            });
                            $item->all([function ($checked): void {
                                $checked->use();
                            }]);
                            $box->each(function ($checked): void {
                                /** @psalm-check-type-exact $checked = Box */;
                            });
                        }
                    }',
            ],
            'closureParamWithParentOrTemplateOfSelfOfATraitMethod' => [
                'code' => '<?php
                    trait Checks {
                        /** @param callable(parent): void $callback */
                        public function withParent(callable $callback): void {}

                        /**
                         * @template T of self
                         * @param callable(T): void $callback
                         */
                        public function withTemplate(callable $callback): void {}
                    }

                    class Base {
                        public function ofBase(): void {}
                    }

                    final class Item extends Base {
                        use Checks;

                        public function use(): void {}
                    }

                    function run(Item $item): void {
                        $item->withParent(function ($checked): void {
                            $checked->ofBase();
                        });
                        $item->withTemplate(function ($checked): void {
                            $checked->use();
                        });
                    }',
            ],
            'closureParamWithSelfOfATraitMethodOutsideOfAClass' => [
                'code' => '<?php
                    trait Checks {
                        /** @param callable(self): void $callback */
                        public static function each(callable $callback): void {}
                    }

                    final class Item {
                        use Checks;

                        public function use(): void {}
                    }

                    Item::each(function ($checked): void {
                        $checked->use();
                    });',
            ],
            'finalGenericClassForwardsItsClosureOfStaticParamFromATrait' => [
                'code' => '<?php
                    trait HasConditions {
                        /** @param Closure(static): mixed $callback */
                        public function when(Closure $callback): void {}

                        /** @param Closure(static): mixed $callback */
                        public function unless(Closure $callback): void {
                            $this->when($callback);
                        }
                    }

                    /** @template T */
                    final class Collection {
                        use HasConditions;
                    }',
            ],
            'enumForwardsItsClosureOfStaticParamFromATrait' => [
                'code' => '<?php
                    trait HasConditions {
                        /** @param Closure(static): mixed $callback */
                        public function when(Closure $callback): void {}

                        /** @param Closure(static): mixed $callback */
                        public function unless(Closure $callback): void {
                            $this->when($callback);
                        }
                    }

                    enum Suit {
                        use HasConditions;

                        case Hearts;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'finalClassInstancePassedToItsStaticParam' => [
                'code' => '<?php
                    final class Node {
                        /** @param static $other */
                        public function link($other): void {}

                        public function linkTo(Node $other): void {
                            $this->link($other);
                        }
                    }',
            ],
            'docblockFinalClassForwardsItsClosureOfStaticParamFromATrait' => [
                'code' => '<?php
                    trait HasConditions {
                        /** @param Closure(static): mixed $callback */
                        public function when(Closure $callback): void {}

                        /** @param Closure(static): mixed $callback */
                        public function unless(Closure $callback): void {
                            $this->when($callback);
                        }
                    }

                    /** @final */
                    class Query {
                        use HasConditions;
                    }',
            ],
            'callableStaticReturn' => [
                'code' => '<?php
                    class A {}

                    class B extends A {
                        /**
                         * @param callable():static $f
                         */
                        function func1(callable $f): void {}
                    }

                    final class C extends B {}

                    $c = new C();

                    $c->func1(function(): C { return new C(); });',
            ],
            'callableSelfReturn' => [
                'code' => '<?php
                    class A {}

                    class B extends A {
                        /**
                         * @param callable():self $f
                         */
                        function func2(callable $f): void {}
                    }

                    final class C extends B {}

                    $b = new B();
                    $c = new C();

                    $b->func2(function() { return new B(); });
                    $c->func2(function() { return new C(); });',
            ],
            'callableParentReturn' => [
                'code' => '<?php
                    class A {}

                    class B extends A {
                        /**
                         * @param callable():parent $f
                         */
                        function func3(callable $f): void {}
                    }

                    $b = new B();

                    $b->func3(function() { return new A(); });',
            ],
            'selfArrayMapCallableWrongClass' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(int $param) {}

                        public static function foo(int $param): Foo {
                            return new self($param);
                        }
                        public static function baz(int $param): self {
                            return new self($param);
                        }
                    }

                    class Bar {
                        /**
                         * @return array<int, Foo>
                         */
                        public function bar() {
                            return array_map([Foo::class, "foo"], [1,2,3]);
                        }
                        /** @return array<int, Foo> */
                        public function bat() {
                            return array_map([Foo::class, "baz"], [1]);
                        }
                    }',
            ],
            'dynamicCallableArray' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        private $value = "default";

                        private function modify(string $name, string $value): void {
                            call_user_func([$this, "modify" . $name], $value);
                        }

                        public function modifyFoo(string $value): void {
                            $this->value = $value;
                        }
                    }',
            ],
            'callableIsArrayAssertion' => [
                'code' => '<?php
                    function foo(callable $c) : void {
                        if (is_array($c)) {
                            echo $c[1];
                        }
                    }',
            ],
            'callableOrArrayIsArrayAssertion' => [
                'code' => '<?php
                    /**
                     * @param callable|array $c
                     */
                    function foo($c) : void {
                        if (is_array($c) && isset($c[1]) && is_string($c[1])) {
                            echo $c[1];
                        }
                    }',
            ],
            'dontInferMethodIdWhenFormatDoesntFit' => [
                'code' => '<?php
                    /** @param string|callable $p */
                    function f($p): array {
                      return [];
                    }
                    f("#b::a");',
            ],
            'removeCallableAssertionAfterReassignment' => [
                'code' => '<?php
                    function foo(string $key) : void {
                        $setter = "a" . $key;
                        if (is_callable($setter)) {
                            return;
                        }
                        $setter = "b" . $key;
                        if (is_callable($setter)) {}
                    }',
            ],
            'privateStaticCallbackByLiteralStringAndToAMethodOfTheClass' => [
                'code' => '<?php
                    final class Sorter {
                        public function run(): void {
                            $items = [3, 1];
                            usort($items, "Sorter::compare");
                            $this->apply([self::class, "compare"]);
                        }

                        /** @param callable(int, int): int $callback */
                        private function apply(callable $callback): void {
                            $callback(1, 2);
                        }

                        private static function compare(int $a, int $b): int {
                            return $a <=> $b;
                        }
                    }',
            ],
            'privateStaticCallbackOfTheCurrentClassByClassString' => [
                'code' => '<?php
                    final class Sorter {
                        /** @param list<int> $values */
                        public function sort(array $values): array {
                            usort($values, [self::class, "compare"]);
                            usort($values, [static::class, "compare"]);
                            usort($values, [Sorter::class, "compare"]);

                            return array_map([self::class, "double"], $values);
                        }

                        private static function compare(int $a, int $b): int {
                            return $a <=> $b;
                        }

                        protected static function double(int $a): int {
                            return $a * 2;
                        }
                    }',
            ],
            'protectedStaticCallbackOfASubclassByClassStringGivenToAParentMethod' => [
                'code' => '<?php
                    class Command
                    {
                        public function setCode(callable $code): void {}
                    }

                    abstract class EndlessCommand extends Command
                    {
                        public function __construct()
                        {
                            parent::setCode([self::class, "runLoop"]);
                        }

                        protected static function runLoop(): void {}
                    }',
            ],
            'noExceptionOnSelfString' => [
                'code' => '<?php
                    class Fish {
                        public static function example(array $vals): void {
                            usort($vals, ["self", "compare"]);
                        }

                        /**
                         * @param mixed $a
                         * @param mixed $b
                         */
                        public static function compare($a, $b): int {
                            return -1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'callbackStringRelativeToTheCallingClassInAnyCase' => [
                'code' => '<?php
                    class A {
                        public static function inherited(): void {}
                    }

                    class B extends A {
                        public static function own(): void {}

                        public static function f(callable $c): void {
                            self::f("Self::own");
                            self::f("STATIC::own");
                            self::f("Parent::inherited");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'callbackPairRelativeToTheCallingClassInAnyCase' => [
                'code' => '<?php
                    class A {
                        public static function inherited(): void {}
                    }

                    class B extends A {
                        public static function own(): void {}

                        public static function f(callable $c): void {
                            self::f(["Self", "own"]);
                            self::f(["STATIC", "own"]);
                            self::f(["Parent", "inherited"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'callbackRelativeToTheClassUsingTheTrait' => [
                'code' => '<?php
                    class A {
                        public static function inherited(): void {}
                    }

                    trait T {
                        public static function f(callable $c): void {
                            self::f("self::own");
                            self::f("static::own");
                            self::f("parent::inherited");
                            self::f(self::class . "::own");
                            self::f(parent::class . "::inherited");
                        }
                    }

                    class B extends A {
                        use T;

                        public static function own(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'callbackRelativeToTheClassUsingTheTraitInAClosure' => [
                'code' => '<?php
                    class A {
                        public static function inherited(): void {}
                    }

                    trait T {
                        /** @return Closure(callable): void */
                        public static function f(): Closure {
                            return static function (callable $c): void {
                                self::f()("self::own");
                                self::f()("parent::inherited");
                                self::f()(self::class . "::own");
                            };
                        }
                    }

                    class B extends A {
                        use T;

                        public static function own(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'callbackRelativeToTheClassOfTheCodeWhereThisIsOfAnotherClass' => [
                'code' => '<?php
                    class Bound {}

                    class Host {
                        public static function own(): void {}

                        public static function take(callable $c): void {}

                        public function f(): void {
                            /** @var Bound $this */
                            Host::take("self::own");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'noFatalErrorOnClassWithSlash' => [
                'code' => '<?php
                    class Func {
                        public function __construct(string $name, callable $callable) {}
                    }

                    class Foo {
                        public static function bar(): string { return "asd"; }
                    }

                    new Func("f", ["\Foo", "bar"]);',
            ],
            'staticReturningCallable' => [
                'code' => '<?php
                    abstract class Id
                    {
                        /**
                         * @var string
                         */
                        private $id;

                        final protected function __construct(string $id)
                        {
                            $this->id = $id;
                        }

                        /**
                         * @return static
                         */
                        final public static function fromString(string $id): self
                        {
                            return new static($id);
                        }
                    }

                    final class CriterionId extends Id
                    {
                    }

                    final class CriterionIds
                    {
                        /**
                         * @psalm-var non-empty-list<CriterionId>
                         */
                        private $ids;

                        /**
                         * @psalm-param non-empty-list<CriterionId> $ids
                         */
                        private function __construct(array $ids)
                        {
                            $this->ids = $ids;
                        }

                        /**
                         * @psalm-param non-empty-list<string> $ids
                         */
                        public static function fromStrings(array $ids): self
                        {
                            return new self(array_map([CriterionId::class, "fromString"], $ids));
                        }
                    }',
            ],
            'offsetOnCallable' => [
                'code' => '<?php
                    function c(callable $c) : void {
                        if (is_array($c)) {
                            new ReflectionClass($c[0]);
                        }
                    }',
            ],
            'destructureCallableArray' => [
                'code' => '<?php
                    function getCallable(): callable {
                        return [DateTimeImmutable::class, "createFromFormat"];
                    }

                    $callable = getCallable();

                    if (!is_array($callable)) {
                      exit;
                    }

                    [$classOrObject, $method] = $callable;',
                'assertions' => [
                    '$classOrObject' => 'class-string|object',
                    '$method' => 'string',
                ],
            ],
            'callableInterface' => [
                'code' => '<?php
                    interface CallableInterface{
                        public function __invoke(): bool;
                    }

                    function takesInvokableInterface(CallableInterface $c): void{
                        takesCallable($c);
                    }

                    function takesCallable(callable $c): void {
                        $c();
                    }',
            ],
            'notCallableArrayNoUndefinedClass' => [
                'code' => '<?php
                    /**
                     * @psalm-param array|callable $_fields
                     */
                    function f($_fields): void {}

                    f(["instance_date" => "ASC", "start_time" => "ASC"]);',
            ],
            'callOnInvokableOrCallable' => [
                'code' => '<?php
                    interface Callback {
                        public function __invoke(): void;
                    }

                    /** @var Callback|callable */
                    $test = function (): void {};

                    $test();',
            ],
            'resolveTraitClosureReturn' => [
                'code' => '<?php
                    class B {
                        /**
                         * @psalm-param callable(mixed...):static $i
                         */
                        function takesACall(callable $i) : void {}

                        public function call() : void {
                            $this->takesACall(function() {return $this;});
                        }
                    }',
            ],
            'returnClosureReturningStatic' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class C {
                        /**
                         * @return Closure():static
                         */
                        public static function foo() {
                            return function() {
                                return new static();
                            };
                        }
                    }',
            ],
            'returnsVoidAcceptableForNullable' => [
                'code' => '<?php
                    /** @param callable():?bool $c */
                    function takesCallable(callable $c) : void {}

                    takesCallable(function() { return; });',
            ],
            'callableMethodOutOfClassContextStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public static function hello(): void {
                        echo "hello";
                    }
                }

                $foo = new Foo();
                run(array($foo, "hello"));',
            ],
            'callableMethodOutOfClassContextNonStatic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function hello(): void {
                        echo "hello";
                    }
                }

                $foo = new Foo();
                run(array($foo, "hello"));',
            ],
            'callableClassStringArrayMethodOutOfClassContextStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public static function hello(): void {
                        echo "hello";
                    }
                }

                run(array(Foo::class, "hello"));',
            ],
            'callableClassStringMethodOutOfClassContextStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public static function hello(): void {
                        echo "hello";
                    }
                }

                run("Foo::hello");',
            ],
            'callableInClassStringArrayMethodOutOfClassContextStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array(Foo::class, "hello"));
                    }

                    public static function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableInClassLiteralStringArrayMethodOutOfClassContextStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array("Foo", "hello"));
                    }

                    public static function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableInClassConstantArrayMethodOutOfClassContextStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array(__CLASS__, "hello"));
                    }

                    public static function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableInClassStringMethodOutOfClassContextStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run("Foo::hello");
                    }

                    public static function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableInstanceArrayMethodOutOfClassContextNonStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array($this, "hello"));
                    }

                    public function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableInstanceArrayMethodOutOfClassContextStaticPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array($this, "hello"));
                    }

                    public static function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableInstanceArrayMethodOutOfClassContextNonStatic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array($this, "hello"));
                    }

                    public function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableInstanceArrayMethodClassContextPhpNativeNonStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        call_user_func(array($this, "hello"));
                    }

                    private function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableClassStringArrayMethodClassContextPhpNativeNonStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        call_user_func(array(Foo::class, "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableClassLiteralStringMethodClassContextPhpNativeNonStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        call_user_func("Foo::hello");
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableClassConstantArrayMethodClassContextPhpNativeNonStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        call_user_func(array(__CLASS__, "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }',
            ],
            'callableInstanceArrayMethodClassContextNonStaticPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $this->run_in_c(array($this, "hello"));
                    }

                    public function hello(): void {
                        echo "hello";
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }',
            ],
            'callableInstanceArrayMethodClassContextNonStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $this->run_in_c(array($this, "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    private function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }',
            ],
            'nonPublicCallbackOfANativeClassConstructorIsCalledInTheClass' => [
                'code' => '<?php
                    final class Job
                    {
                        public function run(): void
                        {
                            (new Fiber([$this, "work"]))->start();
                            $keep = new CallbackFilterIterator(new ArrayIterator([1]), [$this, "keep"]);
                            echo iterator_count($keep);
                            Closure::fromCallable([$this, "work"]);
                            (new ArrayObject([2, 1]))->uasort([$this, "compare"]);
                        }

                        private function work(): void {}

                        private function keep(mixed $current, mixed $key, Iterator $iterator): bool
                        {
                            return true;
                        }

                        private function compare(mixed $a, mixed $b): int
                        {
                            return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonPublicCallbackOfANativeMethodInheritedByAUserClassIsCalledInTheClass' => [
                'code' => '<?php
                    /**
                     * @extends ArrayObject<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Sorted extends ArrayObject {}

                    final class Job
                    {
                        public function run(Sorted $sorted): void
                        {
                            $sorted->uasort([$this, "compare"]);
                        }

                        private function compare(mixed $a, mixed $b): int
                        {
                            return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonPublicCallbackOfHeaderRegisterCallbackIsCalledInTheClass' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct() {
                            header_register_callback(array($this, "hello"));
                        }

                        private function hello(): void {
                            header("X-Test: hello");
                        }
                    }',
            ],
            'nonPublicCallbackOfANativeFunctionOutsideTheCallbackListIsCalledInTheClass' => [
                'code' => '<?php
                    final class Job
                    {
                        public function run(): int
                        {
                            return iterator_apply(new ArrayIterator([1, 2, 3]), [$this, "tick"])
                                + iterator_apply(new ArrayIterator([1]), [self::class, "staticTick"]);
                        }

                        private function tick(): bool
                        {
                            return true;
                        }

                        private static function staticTick(): bool
                        {
                            return true;
                        }
                    }',
            ],
            'nonStaticCallbackNamedByAParentClassIsCalledOnThis' => [
                'code' => '<?php
                    class Base {
                        public function inst(int $i): int { return $i; }
                        protected function prot(int $i): int { return $i; }
                        protected static function protStatic(int $i): int { return $i; }
                    }

                    final class Child extends Base {
                        /** @return list<int> */
                        public function run(): array {
                            return [
                                ...array_map([Base::class, "inst"], [1]),
                                ...array_map("Base::inst", [1]),
                                ...array_map([Base::class, "prot"], [1]),
                                ...array_map([Base::class, "protStatic"], [1]),
                            ];
                        }
                    }',
            ],
            'nonStaticCallbackNamedByAParentClassInAClosureIsCalledOnThis' => [
                'code' => '<?php
                    class Base {
                        public function inst(int $i): int { return $i; }
                    }

                    final class Child extends Base {
                        /** @return Closure(): list<int> */
                        public function run(): Closure {
                            return fn(): array => array_map([Base::class, "inst"], [1]);
                        }
                    }',
            ],
            'callableClassConstantArrayMethodClassContextStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $this->run_in_c(array(Foo::class, "hello"));
                    }

                    protected static function hello(): void {
                        echo "hello";
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    private function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }',
            ],
            'callableClassConstantArrayMethodClassContextNonStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $this->run_in_c(array(Foo::class, "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    private function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }',
            ],
            'callableClassStringArrayMethodOtherClassContextStaticPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $bar = new Bar();
                        $bar->run_in_c(array(Foo::class, "hello"));
                    }

                    public static function hello(): void {
                        echo "hello";
                    }
                }

                class Bar {
                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }
                ',
            ],
            'callableInstanceArrayMethodOtherClassContextNonStaticPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $bar = new Bar();
                        $bar->run_in_c(array($this, "hello"));
                    }

                    public function hello(): void {
                        echo "hello";
                    }
                }

                class Bar {
                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }
                ',
            ],
            'callableClassLiteralStringMethodOtherClassContextStaticPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $bar = new Bar();
                        $bar->run_in_c("Foo::hello");
                    }

                    public static function hello(): void {
                        echo "hello";
                    }
                }

                class Bar {
                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }
                ',
            ],
            # @todo valid
            'notCallableListNoUndefinedClass' => [
                'code' => '<?php
                    /**
                     * @param array|callable $arg
                     */
                    function foo($arg): void {}

                    foo(["a", "b"]);',
            ],
            'notCallableArray' => [
                'code' => '<?php
                    /**
                     * @param array{class-string, string}|callable $arg
                     */
                    function foo($arg): void {}

                    foo([\DateTime::class, "format"]);',
            ],
            'notCallableString' => [
                'code' => '<?php
                    /**
                     * @param string|callable $arg
                     */
                    function foo($arg): void {}

                    foo("notACallable");',
            ],
            'functionNamesAcceptingExtraArguments' => [
                'code' => '<?php
                    /** @param callable(int, int...):void $cb */
                    function takesVariadic(callable $cb): void { $cb(1, 2); }
                    function printFirst(int $n): void { echo $n; }
                    takesVariadic("printFirst");
                    takesVariadic("var_dump");',
            ],
            'arrayAndStringCallablesWithAVariadicParam' => [
                'code' => '<?php
                    /** @param callable():string $function */
                    function withoutArgs(callable $function): string { return $function(); }

                    /**
                     * @template R
                     * @param callable(...): R $function
                     * @return R
                     */
                    function withAnyArgs(callable $function) { return $function(); }

                    /** @param callable(int, int...):string $function */
                    function withOneOrMoreArgs(callable $function): string { return $function(1); }

                    final class C {
                        public static function variadic(int ...$_rest): string { return "a"; }
                        public static function none(): string { return "a"; }
                        public static function one(int $_a): string { return "a"; }
                        public function instance(): string { return "a"; }
                    }

                    function variadic(int ...$_rest): string { return "a"; }

                    withoutArgs([C::class, "variadic"]);
                    withoutArgs("C::variadic");
                    withoutArgs("variadic");
                    $a = withAnyArgs([C::class, "none"]);
                    $b = withAnyArgs([new C, "instance"]);
                    $c = withAnyArgs("C::none");
                    withOneOrMoreArgs([C::class, "one"]);',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                    '$c===' => 'string',
                ],
            ],
            'arrayAndStringCallablesWithoutTheOptionalParamsBeforeAVariadicOne' => [
                'code' => '<?php
                    /** @param callable(int=, int...):string $function */
                    function withOptionalThenVariadic(callable $function): string { return $function(); }

                    /** @param callable(int, int=, int...):string $function */
                    function withRequiredOptionalThenVariadic(callable $function): string { return $function(1); }

                    final class C {
                        public static function none(): string { return "a"; }
                        public static function one(int $_a): string { return "a"; }
                    }

                    function none(): string { return "a"; }

                    withOptionalThenVariadic([C::class, "none"]);
                    withOptionalThenVariadic("none");
                    withRequiredOptionalThenVariadic([C::class, "one"]);',
            ],
            'callableOptionalOrAdditionalOptional' => [
                'code' => '<?php
                    /**
                     * @param callable(string, string, string, string=):bool $arg
                     * @return void
                     */
                    function foo($arg) {}

                    function bar(string $a, string $b, string $c, string $d = ""): bool {}

                    foo("bar");

                    /**
                     * @param callable(string, string, string):bool $arg
                     * @return void
                     */
                    function foo1($arg) {}

                    function bar1(string $a, string $b, string $c, string $d = ""): bool {}

                    foo1("bar1");',
                'assertions' => [],
                'ignored_issues' => ['InvalidReturnType'],
            ],
            'abstractInvokeInTrait' => [
                'code' => '<?php
                    function testFunc(callable $func) : void {}

                    trait TestTrait {
                        abstract public function __invoke() : void;

                        public function apply() : void {
                            testFunc($this);
                        }
                    }

                    abstract class TestClass {
                        use TestTrait;
                    }',
            ],
            'variadicClosureAssignability' => [
                'code' => '<?php
                    function withVariadic(int $a, int $b, int ...$rest): int
                    {
                        return 0;
                    }

                    /** @param Closure(int, int): int $f */
                    function int_int(Closure $f): void {}

                    /** @param Closure(int, int, int): int $f */
                    function int_int_int(Closure $f): void {}

                    /** @param Closure(int, int, int, int): int $f */
                    function int_int_int_int(Closure $f): void {}

                    int_int(withVariadic(...));
                    int_int_int(withVariadic(...));
                    int_int_int_int(withVariadic(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'onlyVariadicClosureAssignability' => [
                'code' => '<?php
                    function sum(int ...$nums): int
                    {
                        return array_sum($nums);
                    }

                    /** @param Closure(): int $f */
                    function none(Closure $f): void {}

                    /** @param Closure(int, int): int $f */
                    function int_int(Closure $f): void {}

                    /** @param Closure(int...): int $f */
                    function ints(Closure $f): void {}

                    none(sum(...));
                    int_int(sum(...));
                    ints(sum(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableArrayTypes' => [
                'code' => '<?php
                    /** @var callable-list $c */
                    $c;
                    [$a, $b] = $c;
                    ',
                'assertions' => [
                    '$a' => 'class-string|object',
                    '$b' => 'string',
                    '$c' => 'callable-list{class-string|object, string}',
                ],
            ],
            'inferTypeWithNestedTemplatesAndExplicitTypeHint' => [
                'code' => '<?php
                    /**
                     * @template TResult
                     */
                    interface Message {}

                    /**
                     * @implements Message<list<int>>
                     */
                    final class GetListOfNumbers implements Message {}

                    /**
                     * @template TResult
                     * @template TMessage of Message<TResult>
                     */
                    final class Envelope {}

                    /**
                     * @template TResult
                     * @template TMessage of Message<TResult>
                     * @param class-string<TMessage> $_message
                     * @param callable(TMessage, Envelope<TResult, TMessage>): TResult $_handler
                     */
                    function addHandler(string $_message, callable $_handler): void {}

                    addHandler(GetListOfNumbers::class, function (Message $_message, Envelope $_envelope) {
                        /**
                         * @psalm-check-type-exact $_message = GetListOfNumbers
                         * @psalm-check-type-exact $_envelope = Envelope<list<int>, GetListOfNumbers>
                         */
                        return [1, 2, 3];
                    });',
            ],
            'unsealedAllOptionalCbParam' => [
                'code' => '<?php
                    /**
                     * @param callable(array<string, string>) $arg
                     * @return void
                     */
                    function foo($arg) {}

                    /**
                     * @param array{a?: string}&array<string, string> $cb_arg
                     * @return void
                     */
                    function bar($cb_arg) {}

                    foo("bar");',
            ],
            'callableWithNamedArguments' => [
                'code' => <<<'PHP'
                <?php
                /** @param callable(int $i) $c */
                function f(callable $c): void {
                    $c(i: 1);
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableArrayPassedAsCallable' => [
                'code' => <<<'PHP'
                <?php
                function f(callable $c): void {
                    $c();
                }
                /** @var object $o */;

                $ca = [$o::class, 'createFromFormat'];
                if (!is_callable($ca)) {
                    exit;
                }
                f($ca);
                PHP,
            ],
            'callableWithoutArray' => [
                'code' => '<?php
                    /**
                     * @param array|(callable():array) $var
                     */
                    function text($var): array
                    {
                        if (is_array($var)) {
                            return $var;
                        }

                        //callable-string can\'t specify return type but it doesn\'t error
                        return call_user_func($var);
                    }',
            ],
            'negatedIsStringKeepsArrayOfCallableOrArray' => [
                'code' => '<?php
                    /** @var string|callable|array $p */
                    $p = $_GET["p"];
                    $r = is_string($p) ? 0 : $p;
                ',
                'assertions' => [
                    '$r===' => '0|array<array-key, mixed>|callable-object',
                ],
            ],
            'negatedIsObjectKeepsArrayOfCallableOrArray' => [
                'code' => '<?php
                    /** @var object|callable|array $p */
                    $p = $_GET["p"];
                    $r = is_object($p) ? 0 : $p;
                ',
                'assertions' => [
                    '$r===' => '0|array<array-key, mixed>|callable-string',
                ],
            ],
            'callOfAShapeThatMayBeACallableArray' => [
                'code' => '<?php
                    /**
                     * @param list{0: ArrayObject, 1?: string, 2?: int} $list
                     */
                    function f(array $listener, array $list): void {
                        if (isset($listener[0])) {
                            $listener();
                            call_user_func($listener);
                        }

                        $list();
                    }',
            ],
            'callOfAShapeWhoseMethodIsATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param array<array-key, T> $listener
                     */
                    function f(array $listener): void {
                        if (isset($listener[0])) {
                            $listener();
                        }
                    }',
            ],
            'callOfAShapeWhoseMethodIsATemplateOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @template U of T
                     * @param array{0: ArrayObject, 1?: U, 2?: int} $pair
                     */
                    function f(array $pair): void {
                        $pair();
                    }',
            ],
            'callOfAShapeWhoseOtherKeysAreATemplate' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @param array{0: ArrayObject, ...<K, string>} $pair
                     */
                    function f(array $pair): void {
                        $pair();
                    }',
            ],
            'callOfAUnionOfShapesOfWhichOneMayBeACallableArray' => [
                'code' => '<?php
                    /** @param array{0: ArrayObject, 2: int}|array{0: ArrayObject, 1: string} $pair */
                    function f(array $pair): void {
                        $pair();
                    }',
            ],
            'callOfAShapeThatMayHaveAnotherItemThanItsMethod' => [
                'code' => '<?php
                    final class A {
                        public function go(): int {
                            return 1;
                        }
                    }

                    /** @param array{0: A, 1: "go", 2?: int} $pair */
                    function f(array $pair): int {
                        return $pair();
                    }',
            ],
            'pairWhoseMethodIsATemplateIsCallableArgument' => [
                'code' => '<?php
                    function takesCallable(callable $callable): void {}

                    /**
                     * @template T of string
                     * @param array{ArrayObject, T} $pair
                     */
                    function f(array $pair): void {
                        takesCallable($pair);
                    }',
            ],
            'callableCheckAfterIsStringOnCallableOrArray' => [
                'code' => '<?php
                    /** @param string|callable|array $param */
                    function foo($param): void {
                        if (is_string($param)) {
                            return;
                        }

                        if (is_callable($param)) {
                            return;
                        }
                    }',
            ],
            'protectedCallbackOfASubclassGivenToAParentMethod' => [
                'code' => '<?php
                    class Command
                    {
                        public function setCode(callable $code): void {}
                    }

                    abstract class EndlessCommand extends Command
                    {
                        public function __construct()
                        {
                            parent::setCode([$this, "runLoop"]);
                        }

                        protected function runLoop(): void {}
                    }',
            ],
            'invokableClassLaterInIntersectionIsCallable' => [
                'code' => '<?php
                    interface Named {}
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    /** @param callable(string): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Named&StringHandler $h): void {
                        takesCallback($h);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInvokableLaterInIntersection' => [
                'code' => '<?php
                    interface Named {}
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    /** @param callable(string): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Named&StringHandler $h): void {
                        takesCallback($h(...));
                    }

                    /** @var Named&StringHandler $h */
                    $h = null;
                    $closure = $h(...);
                    $result = $h("a");',
                'assertions' => [
                    '$closure===' => 'Closure[impure](string):int',
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureFromCallableOfAnInvokableLaterInIntersection' => [
                'code' => '<?php
                    interface Named {}
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    /** @param callable(string): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Named&StringHandler $h): void {
                        takesCallback(Closure::fromCallable($h));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'abstractClassOfAnInvokableInterfaceIsCallable' => [
                'code' => '<?php
                    interface Handler { public function __invoke(string $value): int; }
                    abstract class Base implements Handler {}

                    /** @param callable(string): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Base $base): void {
                        takesCallback($base);
                        takesCallback($base(...));
                        $base("a");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'isCallableKeepsTheObjectOfAnInvokableLaterInIntersection' => [
                'code' => '<?php
                    interface Named { public function name(): string; }
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    function f(Named&StringHandler $h): string {
                        if (is_callable($h)) {
                            return $h->name();
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.1',
            ],
            'receiverTemplatesOfAnInvokableLaterInIntersectionAreBound' => [
                'code' => '<?php
                    interface Named {}
                    /** @template T */
                    class Box
                    {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function __invoke(string $key): mixed { return $this->value; }
                    }

                    /** @param callable(string): int $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Named&Box<int> $h */
                    function f(Named $h): void {
                        takesCallback($h);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokeOfAnInterfaceFirstInIntersectionIsNotReplacedByALaterClass' => [
                'code' => '<?php
                    interface Wide { public function __invoke(string|int $value): int; }
                    class Narrow { public function __invoke(string $value): int { return 1; } }

                    /** @param callable(int): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Wide&Narrow $h): void {
                        takesCallback($h);
                        $closure = $h(...);
                        $closure(1);
                        array_map($h, [1]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'closureOfAnInvokableObjectIsAClosureParam' => [
                'code' => '<?php
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    /** @param Closure(string): int $closure */
                    function takesClosure(Closure $closure): void {}

                    function f(StringHandler $h): void {
                        takesClosure($h(...));
                        takesClosure(Closure::fromCallable($h));
                        takesClosure(fn(string $value): int => 1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableObjectIsAcceptedForAnObjectAndForTheSameSignature' => [
                'code' => '<?php
                    /** @param object&callable(int): string $o */
                    function takesIntToString(object $o): void {}

                    /** @param callable-object $o */
                    function takesAny(object $o): void {}

                    /** @param object&callable(int): string $c */
                    function f(object $c): void {
                        takesIntToString($c);
                        takesAny($c);
                        echo get_class($c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectWithInvokeIsACallableObject' => [
                'code' => '<?php
                    /** @param object&callable(int): string $handler */
                    function dispatchTyped(object $handler): void {}

                    /** @param callable-object $handler */
                    function dispatch(object $handler): void {}

                    interface I {}

                    abstract class Base {
                        abstract public function __invoke(int $a): string;
                    }

                    final class Child extends Base {
                        public function __invoke(int $a): string {
                            return (string) $a;
                        }
                    }

                    function f(I $i, Base $b, Closure $c): void {
                        if (is_callable($i)) {
                            dispatch($i);
                        }
                        dispatch($c);
                        dispatchTyped($b);
                        dispatchTyped(new Child());
                        dispatchTyped(fn (int $a): string => (string) $a);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableObjectWithASignatureIsWrittenAsPsalmPrintsIt' => [
                'code' => '<?php
                    /** @param callable-object(int): string $o */
                    function takesIntToString(object $o): void {}

                    /** @param callable(int): string|array $c */
                    function f($c): void {
                        if (!is_array($c) && !is_string($c)) {
                            takesIntToString($c);
                        }
                    }

                    /** @return mixed */
                    function get() {
                        return null;
                    }

                    /** @var callable-object(int): string */
                    $a = get();
                    /** @var callable-object<T>(T): T */
                    $b = get();
                    /** @var callable-object&Countable */
                    $c = get();
                    /** @var Countable&(callable-object(int): string) */
                    $d = get();
                    /** @var object&pure-callable(int): string */
                    $e = get();
                    /** @var (Closure(int): string)&Countable */
                    $f = get();
                    /** @var Countable&(Closure(): string) */
                    $g = get();
                    /** @var Closure&Countable */
                    $h = get();',
                'assertions' => [
                    '$a===' => 'callable-object(int):string',
                    '$b===' => 'callable-object<T>(T):T',
                    '$c===' => 'Countable&callable-object',
                    '$d===' => 'Countable&(callable-object(int):string)',
                    '$e===' => 'callable-object[pure](int):string',
                    '$f===' => '(Closure[impure](int):string)&Countable',
                    '$g===' => 'Countable&(Closure[impure]():string)',
                    '$h===' => 'Closure[impure]&Countable',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'interfaceAndPureCallableIsAcceptedForACallable' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}

                    /** @param pure-callable $c */
                    function takesPure(callable $c): void {}

                    /** @param Countable&pure-callable $c */
                    function forward($c): void {
                        takesCallable($c);
                        takesPure($c);
                    }

                    /** @param Countable&callable(int): string $c */
                    function forwardSigned($c): void {
                        takesCallable($c);
                    }',
            ],
            'objectFoundCallableOfUnknownSignatureIsAcceptedForASignedCallable' => [
                'code' => '<?php
                    /** @param callable(string): list<string> $c */
                    function takesAutocompleter(callable $c): void {}

                    /** @param iterable|(callable(string): list<string>) $choices */
                    function ask($choices): void {
                        if (is_callable($choices)) {
                            takesAutocompleter($choices);
                        }
                    }

                    /** @param Countable&callable-object $c */
                    function countableCallable(object $c): void {
                        takesAutocompleter($c);
                    }',
            ],
            'objectFoundCallableWhoseClassDeclaresInvokeIsAccepted' => [
                'code' => '<?php
                    interface Invokable {
                        public function __invoke(int $i): string;
                    }

                    /** @param callable(int): string $c */
                    function takesIntToString(callable $c): void {}

                    function fromInvokable(Invokable $o): void {
                        if (is_callable($o)) {
                            takesIntToString($o);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'interfaceInvokeOfTheSameSignatureGivenForACallable' => [
                'code' => '<?php
                    interface StrInvokable {
                        public function __invoke(string $s): string;
                    }

                    /** @param callable(string): string $c */
                    function takesStringToString(callable $c): void {}

                    function f(StrInvokable $o): void {
                        takesStringToString($o);
                    }',
            ],
            'callableObjectCalledWithTheArgumentsItsSignatureAccepts' => [
                'code' => '<?php
                    /**
                     * @param callable-object(int, int=): void $optional
                     * @param callable-object(int, int...): void $variadic
                     * @param callable-object(int, int): void $two
                     * @param callable-object[pure] $unknown
                     * @param array{int, int} $args
                     */
                    function f($optional, $variadic, $two, $unknown, array $args): void {
                        $optional(1);
                        $optional->__invoke(1);
                        $variadic(1);
                        $variadic->__invoke(1);
                        $variadic(1, 2, 3);
                        $variadic->__invoke(1, 2, 3);
                        $two(...$args);
                        $two->__invoke(...$args);
                        $unknown(1);
                        $unknown->__invoke(1);
                    }',
            ],
            'invokeCallOnCallableReturnsWhatTheCallableReturns' => [
                'code' => '<?php
                    /**
                     * @param callable(int): string $one
                     * @param callable(): int|callable(): string $several
                     * @return array{string, int|string}
                     */
                    function f($one, $several): array {
                        return [$one->__invoke(1), $several->__invoke()];
                    }

                    /** @param callable(): int|callable(): string $several */
                    function g($several): int {
                        /** @psalm-check-type-exact $result = int|string */
                        $result = $several->__invoke();

                        return (int) $result;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidMethodCall'],
            ],
            'callableObjectIsAcceptedForACallableOfTheSameSignature' => [
                'code' => '<?php
                    /** @param callable(int): string $c */
                    function takesIntToString(callable $c): void {}

                    /** @param pure-callable(int): string $c */
                    function takesPureIntToString(callable $c): void {}

                    /** @param callable $c */
                    function takesAny(callable $c): void {}

                    /** @param object&callable(int): string $c */
                    function f(object $c): void {
                        takesIntToString($c);
                        takesAny($c);
                    }

                    /** @param object&pure-callable(int): string $c */
                    function g(object $c): void {
                        takesIntToString($c);
                        takesPureIntToString($c);
                    }

                    /** @param callable-object $c */
                    function h(object $c): void {
                        takesAny($c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableParamInReturnNamedLikeFunctionParam' => [
                'code' => '<?php
                    /**
                     * @return Closure(int ...$values): int
                     */
                    function makeSum(int ...$values): Closure {
                        return fn (int ...$values): int => array_sum($values);
                    }

                    /**
                     * @return Closure(int &$count): void
                     */
                    function makeIncrement(int $count): Closure {
                        return function (int &$count): void {
                            $count++;
                        };
                    }

                    /**
                     * @return Closure(int &...$counts): void
                     */
                    function makeIncrementAll(int $counts): Closure {
                        return function (int &...$counts): void {};
                    }

                    /**
                     * @return callable[pure](int ...$values): int
                     */
                    function makePureSum(int ...$values): callable {
                        return static fn (int ...$values): int => array_sum($values);
                    }

                    $sum = makeSum();
                    $increment = makeIncrement(0);
                    $increment_all = makeIncrementAll(0);
                    $pure_sum = makePureSum();',
                'assertions' => [
                    '$sum===' => 'Closure[impure](int...):int',
                    '$increment===' => 'Closure[impure](int &$_):void',
                    '$increment_all===' => 'Closure[impure](int &...$_):void',
                    '$pure_sum===' => 'callable[pure](int...):int',
                ],
            ],
            'conditionalReturnOnAParamNamedLikeACallableParam' => [
                'code' => '<?php
                    /**
                     * @return ($strict is true ? Closure(int $strict): int : Closure(mixed $strict): int)
                     */
                    function makeParser(bool $strict): Closure {
                        return $strict
                            ? fn (int $strict): int => $strict
                            : fn (mixed $strict): int => (int) $strict;
                    }

                    $strict_parser = makeParser(true);
                    $loose_parser = makeParser(false);',
                'assertions' => [
                    '$strict_parser===' => 'Closure[impure](int):int',
                    '$loose_parser===' => 'Closure[impure](mixed):int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableParamTypedOnlyInTheDocblockAcceptsACallableDefault' => [
                'code' => '<?php
                    final class Text {
                        public static function shout(string $text): string {
                            return strtoupper($text);
                        }
                    }

                    /** @param callable(string): string $format */
                    function title(string $text, $format = "ucfirst"): string {
                        return $format($text);
                    }

                    /** @param callable(string): string $format */
                    function shout(string $text, $format = [Text::class, "shout"]): string {
                        return $format($text);
                    }

                    $closure = /** @param callable(string): string $format */ function ($format = "ucfirst"): string {
                        return $format("x");
                    };',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableParamTypedOnlyInTheDocblockAcceptsAStaticMethodStringDefault' => [
                'code' => '<?php
                    final class Text {
                        public static function shout(string $text): string {
                            return strtoupper($text);
                        }
                    }

                    /** @param callable(string): string $format */
                    function title(string $text, $format = "Text::shout"): string {
                        return $format($text);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableParamNamedLikeFunctionParamWithDefaultNestedOrAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type Handler = callable(int ...$values): void
                     */
                    final class Registry {
                        /**
                         * @return Handler
                         */
                        public static function handler(int ...$values): callable {
                            return static function (int ...$values): void {};
                        }
                    }

                    /**
                     * @return Closure(int $step=): int
                     */
                    function makeCounter(int $step): Closure {
                        return fn (int $step = 1): int => $step;
                    }

                    /**
                     * @return Closure(Closure(int &$item): void $each): void
                     */
                    function makeWalker(int $item, Closure $each): Closure {
                        return function (Closure $each): void {};
                    }

                    $handler = Registry::handler();
                    $counter = makeCounter(2);
                    $walker = makeWalker(1, fn (int &$item): null => null);',
                'assertions' => [
                    '$handler===' => 'callable[impure](int...):void',
                    '$counter===' => 'Closure[impure](int=):int',
                    '$walker===' => 'Closure[impure](Closure[impure](int &$_):void):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'functionParamReferenceInsideCallableParamsAfterAnOperator' => [
                'code' => '<?php
                    /**
                     * @return Closure(int | $name): void
                     */
                    function makeGreeter(string $name): Closure {
                        return function (int|string $value): void {};
                    }

                    /**
                     * @return Closure(Closure(): $name): void
                     */
                    function makeRunner(string $name): Closure {
                        return function (Closure $producer): void {};
                    }

                    $greet = makeGreeter("Ann");
                    $greet("Ann");
                    $run = makeRunner("Ann");',
                'assertions' => [
                    '$greet===' => 'Closure[impure](\'Ann\'|int):void',
                    '$run===' => 'Closure[impure](Closure[impure]():\'Ann\'):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableParamsWithoutATypeNamedLikeFunctionParams' => [
                'code' => '<?php
                    /**
                     * @return Closure($name, &$names, ...$rest): void
                     */
                    function makeGreeter(string $name, array $names, int $rest): Closure {
                        return function (mixed $name, mixed &$names, mixed ...$rest): void {};
                    }

                    $greet = makeGreeter("Ann", [], 1);',
                'assertions' => [
                    '$greet===' => 'Closure[impure](mixed, mixed &$_, mixed...):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionParamReferenceAsTheTypeOfACallableParam' => [
                'code' => '<?php
                    /**
                     * @return Closure($value is null ? int : string): void
                     */
                    function makeConditional(?string $value): Closure {
                        return function (int|string $v): void {};
                    }

                    /**
                     * @return Closure($value $arg): void
                     */
                    function makeNamed(string $value): Closure {
                        return function (string $arg): void {};
                    }

                    $conditional = makeConditional(null);
                    $named = makeNamed("Ann");',
                'assertions' => [
                    '$conditional===' => 'Closure[impure](int):void',
                    '$named===' => 'Closure[impure](\'Ann\'):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableParamWithoutATypeAfterPurityWithBrackets' => [
                'code' => '<?php
                    /**
                     * @param list<int>|int $tag
                     * @return Closure[($tag is list<int[]> ? pure : io)]($value): void
                     */
                    function makeHandler($tag, int $value): Closure {
                        throw new RuntimeException();
                    }

                    $handler = makeHandler(1, 2);',
                'assertions' => [
                    '$handler===' => 'Closure[io](mixed):void',
                ],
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
            'falseOfStrrposIsReportedWhenItIsGivenAsACallable' => [
                'code' => '<?php
                    /** @param callable(string, string): int $callback */
                    function apply(callable $callback): void {
                        echo $callback("a", "b");
                    }

                    apply("strrpos");',
                'error_message' => 'InvalidArgument',
            ],
            'privateMethodCallableOfAParentFromOutsideItsClass' => [
                'code' => '<?php
                    abstract class Display
                    {
                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display
                    {
                    }

                    function sortBy(FormDisplay $display): void
                    {
                        $fields = ["b", "a"];
                        usort($fields, [$display, "compare"]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:40',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'privateMethodCallableOfAParentInAChild' => [
                'code' => '<?php
                    abstract class Display
                    {
                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display
                    {
                        public function sort(): void
                        {
                            $fields = ["b", "a"];
                            usort($fields, [$this, "compare"]);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:44',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'missingMethodCallableOfASubclassObjectInTheClassThatDeclaresPrivateOnes' => [
                'code' => '<?php
                    abstract class Display
                    {
                        public function sort(FormDisplay $other): void
                        {
                            $fields = ["b", "a"];
                            usort($fields, [$other, "nope"]);
                        }

                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display
                    {
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:44',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'privateMethodCallableOfASubclassObjectGivenToAFunctionOfAnotherScope' => [
                'code' => '<?php
                    abstract class Display
                    {
                        public function a(FormDisplay $other): void
                        {
                            takesCallable([$other, "compare"]);
                        }

                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display {}

                    function takesCallable(callable $c): void {
                        $c("a", "b");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:43',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayCallableOnAClassStringWithoutTheMethod' => [
                'code' => '<?php
                    final class Sorter {}

                    /**
                     * @param class-string<Sorter> $class
                     * @param list<string> $items
                     */
                    function f(string $class, array $items): void {
                        usort($items, [$class, "compare"]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayCallableOnATemplateOfAClassStringWithoutTheMethod' => [
                'code' => '<?php
                    final class Sorter {}

                    /**
                     * @template T of class-string<Sorter>
                     * @param T $class
                     */
                    function f(string $class): callable {
                        return [$class, "compare"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'privateMethodCallableOfASubclassObjectGivenToAMethodOfAnotherClass' => [
                'code' => '<?php
                    abstract class Display
                    {
                        public function a(FormDisplay $other): void
                        {
                            (new Sorter())->sort([$other, "compare"]);
                        }

                        private function compare(string $a, string $b): int
                        {
                            return $a <=> $b;
                        }
                    }

                    final class FormDisplay extends Display {}

                    final class Sorter
                    {
                        public function sort(callable $c): void
                        {
                            $c("a", "b");
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:50',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'pairWhoseFirstItemIsAnIntIsNotCallable' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}

                    takesCallable([1, "foo"]);',
                'error_message' => 'InvalidArgument',
            ],
            'pairWhoseFirstItemIsNullIsNotCallable' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}

                    takesCallable([null, "foo"]);',
                'error_message' => 'InvalidArgument',
            ],
            'pairWhoseFirstItemIsAFloatReturnedAsACallable' => [
                'code' => '<?php
                    function handler(): callable {
                        return [1.5, "foo"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodPairReturnedAsCallableFromAFunction' => [
                'code' => '<?php
                    final class Mailer {
                        public function send(string $to): bool {
                            return $to !== "";
                        }
                    }

                    /** @return callable(string): bool */
                    function handler(): callable {
                        return [Mailer::class, "send"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodStringReturnedAsCallable' => [
                'code' => '<?php
                    final class Mailer {
                        public function send(string $to): bool {
                            return $to !== "";
                        }
                    }

                    /** @return callable(string): bool */
                    function handler(): callable {
                        return "Mailer::send";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodPairReturnedAsCallableFromAStaticMethodOfItsClass' => [
                'code' => '<?php
                    final class Mailer {
                        public function send(string $to): bool {
                            return $to !== "";
                        }

                        public static function handler(): callable {
                            return [self::class, "send"];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodPairOfStaticReturnedAsCallableFromAStaticMethod' => [
                'code' => '<?php
                    class Mailer {
                        public function send(): void {}

                        public static function handler(): callable {
                            return [static::class, "send"];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodPairOfStaticReturnedAsCallableFromAnAbstractClass' => [
                'code' => '<?php
                    abstract class Job {
                        public function run(): void {}

                        public function handler(): callable {
                            return [static::class, "run"];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodPairOfAClassStringReturnedAsCallableFromAFunction' => [
                'code' => '<?php
                    final class Mailer {
                        public function send(): void {}
                    }

                    /** @param class-string<Mailer> $class */
                    function handler(string $class): callable {
                        return [$class, "send"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodPairReturnedAsCallableFromAStaticClosure' => [
                'code' => '<?php
                    final class Mailer {
                        public function send(string $to): bool {
                            return $to !== "";
                        }

                        public function handler(): callable {
                            return (static fn(): callable => [Mailer::class, "send"])();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodPairOfAChildReturnedAsCallableFromItsParent' => [
                'code' => '<?php
                    abstract class Base {
                        public function handler(): callable {
                            return [Child::class, "send"];
                        }
                    }

                    final class Child extends Base {
                        public function send(): void {}
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'abstractMethodPairReturnedAsCallable' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public function send(): void;

                        public function handler(): callable {
                            return [Base::class, "send"];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonStaticMethodPairAssignedToACallablePropertyOfAnotherClass' => [
                'code' => '<?php
                    final class Mailer {
                        public function send(string $to): bool {
                            return $to !== "";
                        }
                    }

                    final class Registry {
                        /** @var callable(string): bool */
                        public $handler;

                        public function __construct() {
                            $this->handler = [Mailer::class, "send"];
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'nonStaticMethodPairAssignedToACallableStaticPropertyInAStaticMethod' => [
                'code' => '<?php
                    final class Mailer {
                        /** @var callable(string): bool|null */
                        public static $handler = null;

                        public function send(string $to): bool {
                            return $to !== "";
                        }

                        public static function setUp(): void {
                            self::$handler = [Mailer::class, "send"];
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'nonStaticMethodPairAsTheDefaultOfACallablePropertyOfAnotherClass' => [
                'code' => '<?php
                    final class Mailer {
                        public function send(string $to): bool {
                            return $to !== "";
                        }
                    }

                    final class Registry {
                        /** @var callable(string): bool */
                        public $handler = [Mailer::class, "send"];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'callingACallableObjectOrAClassWithoutInvoke' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param Foo|callable-object $x */
                    function f($x): void {
                        $x();
                    }',
                'error_message' => 'PossiblyInvalidFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - Cannot treat type Foo as callable',
            ],
            'isCallableOnALiteralNamingNoFunctionIsNeverTrue' => [
                'code' => '<?php
                    function handle(): void {}

                    $cb = "handel";
                    if (is_callable($cb)) {
                        $cb();
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'callableArrayOfAMethodNeitherDeclaredNorTagged' => [
                'code' => '<?php
                    /**
                     * @method int magic()
                     */
                    interface Foo {}

                    function call(callable $_c): void {}

                    function f(Foo $f): void {
                        call([$f, "nope"]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'propertyOfACallableIsThatOfItsObject' => [
                'code' => '<?php
                    /** @param callable $h */
                    function f($h): void {
                        echo $h->x;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30 - Cannot fetch property on possible non-object $h of type callable-string',
            ],
            'propertyAssignedToACallableIsThatOfItsObject' => [
                'code' => '<?php
                    /** @param callable $h */
                    function f($h): void {
                        $h->x = 1;
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'cloneOfACallableIsThatOfItsObject' => [
                'code' => '<?php
                    /** @param callable $h */
                    function f($h): object {
                        return clone $h;
                    }',
                'error_message' => 'PossiblyInvalidClone - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'spreadOfACallableIsThatOfItsArray' => [
                'code' => '<?php
                    /** @param callable $h */
                    function f($h): array {
                        return [...$h];
                    }',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36 - Cannot use spread operator on possibly non-iterable type',
            ],
            'stringCastOfACallableIsThatOfItsString' => [
                'code' => '<?php
                    /** @param callable $h */
                    function f($h): string {
                        return (string) $h;
                    }',
                'error_message' => 'PossiblyInvalidCast - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:41',
            ],
            'concatenationOfACallableIsThatOfItsString' => [
                'code' => '<?php
                    /** @param callable $h */
                    function f($h): string {
                        return "a" . $h;
                    }',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:38 - Cannot concatenate with a',
            ],
            'invokableObjectOfAnotherSignatureGivenForAnIntersectionWithACallable' => [
                'code' => '<?php
                    final class CountedString implements Countable {
                        public function count(): int { return 0; }
                        public function __invoke(): string { return ""; }
                    }

                    /** @param Countable&callable(): int $c */
                    function callCountable(Countable $c): int {
                        return $c();
                    }

                    callCountable(new CountedString());',
                'error_message' => 'InvalidArgument',
            ],
            'callableObjectShapeForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable $c */
                    function takesPure(callable $c): void {}

                    /** @param object{a: int}&callable-object $o */
                    function f(object $o): void {
                        takesPure($o);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'callableObjectShapeOfAnotherSignature' => [
                'code' => '<?php
                    /** @param callable(int): string $c */
                    function takesIntToString(callable $c): void {}

                    /** @param object{a: int}&callable-object(string): string $o */
                    function f(object $o): void {
                        takesIntToString($o);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'objectShapeOfAClassReturnedAsAnotherCallable' => [
                'code' => '<?php
                    class Open {
                        public function __invoke(string $s): int {
                            return strlen($s);
                        }
                    }

                    /**
                     * @param object{a: int}&Open&callable-object $o
                     * @return callable(int): string
                     */
                    function f(object $o): callable {
                        return $o;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'invokeOfACallableObjectShapeOfAClass' => [
                'code' => '<?php
                    class Open {
                        public function __invoke(string $s): int {
                            return strlen($s);
                        }
                    }

                    /** @param object{a: int}&Open&callable-object $o */
                    function f(object $o): int {
                        return $o->__invoke();
                    }',
                'error_message' => 'TooFewArguments',
            ],
            'closureShapeOfAnotherSignature' => [
                'code' => '<?php
                    /** @param callable(int): string $c */
                    function takesIntToString(callable $c): void {}

                    /** @param object{a: int}&Closure(string): string $o */
                    function f(object $o): void {
                        takesIntToString($o);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'closureAddingANullToAValueWhoseNullIsIgnoredIsInvalidForACallableReturningAString' => [
                'code' => '<?php
                    /**
                     * @return string|null
                     * @psalm-ignore-nullable-return
                     */
                    function clean(string $s) {
                        return $s === "" ? null : $s;
                    }

                    /** @param callable(string): string $callback */
                    function apply(callable $callback): void {
                        echo $callback("a");
                    }

                    apply(fn(string $s) => $s === "x" ? null : clean($s));',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:27',
            ],
            'isCallableOfAnObjectShapeFoundCallable' => [
                'code' => '<?php
                    /** @param object{a: int} $o */
                    function f(object $o): void {
                        if (is_callable($o) && is_callable($o)) {
                            echo $o->a;
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'impureCallableObjectForAPureOne' => [
                'code' => '<?php
                    /** @param object&pure-callable(int): string $o */
                    function takesPure(object $o): void {}

                    /** @param object&callable(int): string $c */
                    function impure(object $c): void {
                        takesPure($c);
                    }',
                'error_message' => 'expects callable-object[pure](int):string, but parent type'
                    . ' callable-object(int):string provided',
            ],
            'callableStringGivenForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable $c */
                    function takesPure(callable $c): void {}

                    /** @param callable-string $s */
                    function callableString(string $s): void {
                        takesPure($s);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'callableArrayGivenForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable $c */
                    function takesPure(callable $c): void {}

                    /** @param callable-array $a */
                    function callableArray(array $a): void {
                        takesPure($a);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'callableShapeNamingAnImpureMethodGivenForANullablePureCallable' => [
                'code' => '<?php
                    final class Foo {
                        public static function bar(): int {
                            echo "impure";
                            return 1;
                        }
                    }

                    /** @param pure-callable|null $c */
                    function takesPureOrNull(?callable $c): void {}

                    /** @param callable-list{class-string<Foo>, \'bar\'} $a */
                    function f(array $a): void {
                        takesPureOrNull($a);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'interfaceAndImpureCallableForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable $c */
                    function takesPure(callable $c): void {}

                    /** @param Countable&callable $c */
                    function impure($c): void {
                        takesPure($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35 - Argument 1 of'
                    . ' takesPure expects callable[pure], but parent type Countable&callable-object provided',
            ],
            'stringGivenForACallableIsACoercion' => [
                'code' => '<?php
                    function run(callable $callback): void {
                        $callback();
                    }

                    function f(string $name): void {
                        run($name);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Argument 1 of run expects callable',
            ],
            'numericStringGivenForACallableIsInvalid' => [
                'code' => '<?php
                    function run(callable $callback): void {
                        $callback();
                    }

                    /** @param numeric-string $n */
                    function f(string $n): void {
                        run($n);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Argument 1 of run expects callable',
            ],
            'numericStringGivenForACallableStringIsInvalid' => [
                'code' => '<?php
                    /** @param callable-string $callback */
                    function run(string $callback): void {
                        $callback();
                    }

                    /** @param numeric-string $n */
                    function f(string $n): void {
                        run($n);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Argument 1 of run expects callable-string',
            ],
            'decimalIntStringGivenForACallableStringIsInvalid' => [
                'code' => '<?php
                    /** @param callable-string $callback */
                    function run(string $callback): void {
                        $callback();
                    }

                    /** @param decimal-int-string $n */
                    function f(string $n): void {
                        run($n);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Argument 1 of run expects callable-string',
            ],
            'nonFalsyNumericStringGivenForACallableStringIsInvalid' => [
                'code' => '<?php
                    /** @param callable-string $callback */
                    function run(string $callback): void {
                        $callback();
                    }

                    /** @param non-falsy-string&numeric-string $n */
                    function f(string $n): void {
                        run($n);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Argument 1 of run expects callable-string',
            ],
            'intCastToStringGivenForACallableStringIsInvalid' => [
                'code' => '<?php
                    /** @param callable-string $callback */
                    function run(string $callback): void {
                        $callback();
                    }

                    function f(int $i): void {
                        run((string) $i);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Argument 1 of run expects callable-string',
            ],
            'numericGivenForANumericStringIsACoercion' => [
                'code' => '<?php
                    /** @param numeric-string $number */
                    function run(string $number): void {
                        echo $number;
                    }

                    /** @param numeric $numeric */
                    function f($numeric): void {
                        run($numeric);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Argument 1 of run expects numeric-string, but parent type numeric provided',
            ],
            'stringOrIntGivenForACallableIsPossiblyInvalid' => [
                'code' => '<?php
                    function run(callable $callback): void {
                        $callback();
                    }

                    /** @param string|int $value */
                    function f($value): void {
                        run($value);
                    }',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Argument 1 of run expects callable',
            ],
            'stringReturnedForACallableIsLessSpecific' => [
                'code' => '<?php
                    /** @return callable */
                    function ret(string $name) {
                        return $name;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The type \'string\' is more general than the declared return type',
            ],
            'stringGivenForANumericIsACoercion' => [
                'code' => '<?php
                    /** @param numeric $number */
                    function run($number): void {
                        echo $number;
                    }

                    function f(string $version): void {
                        run($version);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Argument 1 of run expects numeric',
            ],
            'objectFoundCallableForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable(int): string $c */
                    function takesPure(callable $c): void {}

                    function f(Countable $o): void {
                        if (is_callable($o)) {
                            takesPure($o);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:39 - Argument 1 of'
                    . ' takesPure expects callable[pure](int):string, but parent type Countable&callable-object provided',
            ],
            'callableObjectOfUnknownSignatureForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable $c */
                    function takesPure(callable $c): void {}

                    /** @param callable-object $c */
                    function f(object $c): void {
                        takesPure($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35 - Argument 1 of'
                    . ' takesPure expects callable[pure], but parent type callable-object provided',
            ],
            'objectWithoutInvokeForACallableObject' => [
                'code' => '<?php
                    /** @param callable-object $handler */
                    function dispatch(object $handler): void {}

                    class NotCallable {}

                    dispatch(new NotCallable());',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30 - Argument 1 of'
                    . ' dispatch expects callable-object, but NotCallable provided',
            ],
            'objectWithoutInvokeReturnedAsACallableObject' => [
                'code' => '<?php
                    final class NotCallable {}

                    /** @return callable-object */
                    function make(): object {
                        return new NotCallable();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'objectWithInvokeOfAnotherSignatureForACallableObject' => [
                'code' => '<?php
                    /** @param object&callable(int): string $handler */
                    function dispatch(object $handler): void {}

                    final class WrongSignature {
                        /** @return list<int> */
                        public function __invoke(string $a, string $b): array {
                            return [strlen($a), strlen($b)];
                        }
                    }

                    dispatch(new WrongSignature());',
                'error_message' => 'Argument 1 of dispatch expects callable-object(int):string, but WrongSignature provided',
            ],
            'interfaceAndCallableOfAnotherSignatureForACallable' => [
                'code' => '<?php
                    /** @param callable(string): string $c */
                    function takesStringToString(callable $c): void {}

                    /** @param Countable&callable(int): string $c */
                    function f($c): void {
                        takesStringToString($c);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'interfaceInvokeOfAnotherSignatureGivenForACallable' => [
                'code' => '<?php
                    interface StrInvokable {
                        public function __invoke(string $s): string;
                    }

                    /** @param callable(int): string $c */
                    function takesIntToString(callable $c): void {}

                    function f(StrInvokable $o): void {
                        takesIntToString($o);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'interfaceInvokeOfAnotherSignatureGivenForACallableAfterIsCallable' => [
                'code' => '<?php
                    interface StrInvokable {
                        public function __invoke(string $s): string;
                    }

                    /** @param callable(int): string $c */
                    function takesIntToString(callable $c): void {}

                    function f(StrInvokable $o): void {
                        /** @psalm-suppress RedundantCondition */
                        if (is_callable($o)) {
                            takesIntToString($o);
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'isCallableOfAnInterfaceDeclaringInvokeIsRedundant' => [
                'code' => '<?php
                    interface StrInvokable {
                        public function __invoke(string $s): string;
                    }

                    function f(StrInvokable $o): void {
                        if (is_callable($o)) {
                            echo $o("a");
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'intersectionWithAnInterfaceInvokeOfAnotherSignatureGivenForACallable' => [
                'code' => '<?php
                    interface StrInvokable {
                        public function __invoke(string $s): string;
                    }

                    /** @param callable(int): string $c */
                    function takesIntToString(callable $c): void {}

                    function f(Countable&StrInvokable $o): void {
                        takesIntToString($o);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableNarrowedByInstanceofOfAFinalClassWithoutInvoke' => [
                'code' => '<?php
                    final class Fin {}

                    function a(callable $c): void {
                        if ($c instanceof Fin) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29 - Cannot resolve types for $c - callable[impure] does not contain Fin',
            ],
            'callableObjectWhoseSignatureDoesNotAcceptTheTemplateArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $f
                     * @param list<T> $l
                     * @return list<U>
                     */
                    function mapList(callable $f, array $l): array { return []; }

                    /**
                     * @param object&callable(string): string $wrong
                     * @param list<int> $ints
                     */
                    function f(object $wrong, array $ints): void {
                        mapList($wrong, $ints);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'isCallableOfAnArrayWhoseKeysAreTemplatesBoundByStringIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template TKey of string
                     * @param array<TKey, int> $a
                     */
                    function f(array $a): void {
                        if (is_callable($a)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'callOfACallableArrayOfSeveralKnownMethodNamesChargesEachOfThem' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-pure */
                        public function a(): int {
                            return 1;
                        }
                        public function b(): void {
                            echo "b";
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param "a"|"b" $name
                     */
                    function f(A $a, string $name): int {
                        [$a, $name]();
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:25 - The context is pure but method A::b requires impure',
            ],
            'untypedFunctionParamNamedLikeACallableParam' => [
                'code' => '<?php
                    /**
                     * @return array<int, callable(int $signal): void>|null
                     */
                    function initializeSignal($signal) {
                        return null;
                    }',
                'error_message' => 'MissingParamType',
            ],
            'untypedFunctionParamNamedLikeAnOptionalCallableParam' => [
                'code' => '<?php
                    /**
                     * @return Closure(int=$count): void
                     */
                    function makeCounter($count): Closure {
                        return function (int $count = 0): void {};
                    }',
                'error_message' => 'MissingParamType',
            ],
            'byReferenceCallableParamWithoutANameTakesAVariable' => [
                'code' => '<?php
                    /** @param callable(int&): void $f */
                    function run(callable $f): void {
                        $f(1);
                    }',
                'error_message' => 'InvalidPassByReference',
            ],
            'byReferenceCallableParamWithoutATypeTakesAVariable' => [
                'code' => '<?php
                    /** @param callable(&$count): void $f */
                    function run(callable $f): void {
                        $f(1);
                    }',
                'error_message' => 'InvalidPassByReference',
            ],
            'callableObjectWithUndefinedParamClass' => [
                'code' => '<?php
                    /** @param object&callable(Missing): void $o */
                    function f(object $o): void {}
                ',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'callableObjectWithUndefinedReturnClass' => [
                'code' => '<?php
                    /** @param object&callable(): Missing $o */
                    function f(object $o): void {}
                ',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'classStringOfCallableObjectWithUndefinedParamClass' => [
                'code' => '<?php
                    /** @param class-string<object&callable(Missing): void> $c */
                    function f(string $c): void {}
                ',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'isCallableOnAListOfIntsIsNeverTrue' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        if (is_callable($list)) {
                            echo "callable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'isCallableOnAListOfThreeElementsIsNeverTrue' => [
                'code' => '<?php
                    /** @param list{string, string, string} $a */
                    function f(array $a): void {
                        if (is_callable($a)) {
                            echo "callable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'isCallableOnAListWhoseFirstElementIsAnIntIsNeverTrue' => [
                'code' => '<?php
                    /** @param list{int, ...<string>} $a */
                    function f(array $a): void {
                        if (is_callable($a)) {
                            echo "callable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'isCallableOnAShapeWithAnotherRequiredKeyIsNeverTrue' => [
                'code' => '<?php
                    /** @param array{0: string, a: string, ...<int, string>} $a */
                    function f(array $a): void {
                        if (is_callable($a)) {
                            echo "callable";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'literalArrayOfAnUnknownClassIsNotACallableArray' => [
                'code' => '<?php
                    /** @return callable-array{string, string} */
                    function ret(): array {
                        return ["a", "hello"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'literalArrayOfAMissingMethodIsNotACallableArray' => [
                'code' => '<?php
                    final class Foo {
                        public static function bar(): void {}
                    }

                    /** @return callable-array{string, string} */
                    function ret(): array {
                        return ["Foo", "nope"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'literalArrayOfAnObjectOfAFinalClassWithoutTheMethodIsNotACallableArray' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): void {}
                    }

                    /** @return callable-array{object, string} */
                    function ret(): array {
                        return [new Foo(), "nope"];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'callableOfStaticOfTheClassUsingATraitIsNotSharedWithOtherUsers' => [
                'code' => '<?php
                    trait Filters {
                        public function run(): void {
                            (new self())->where(function ($query): void {
                                $query->extra();
                            });
                        }
                    }

                    final class EloquentBuilder {
                        use Filters;

                        /**
                         * @param (Closure(static): mixed)|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }

                        public function extra(): void {}
                    }

                    final class QueryBuilder {
                        use Filters;

                        /**
                         * @param Closure|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }
                    }',
                'error_message' => 'MixedMethodCall',
                'error_levels' => ['InvalidArgument', 'MissingClosureParamType'],
            ],
            'callableOfStaticOfTheClassUsingATraitResolvesStaticPerUser' => [
                'code' => '<?php
                    trait Filters {
                        public function run(): void {
                            (new self())->where(function ($query): void {
                                $query->extra();
                            });
                        }
                    }

                    final class EloquentBuilder {
                        use Filters;

                        /**
                         * @param (Closure(static): mixed)|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }

                        public function extra(): void {}
                    }

                    final class QueryBuilder {
                        use Filters;

                        /**
                         * @param (Closure(static): mixed)|string $column
                         * @return $this
                         */
                        public function where($column) {
                            return $this;
                        }
                    }',
                'error_message' => 'Method QueryBuilder::extra does not exist',
                'error_levels' => ['InvalidArgument'],
            ],
            'closureWrittenInATraitWithAnUnrelatedParamIsRejectedForAClosureOfStatic' => [
                'code' => '<?php
                    final class Other {}

                    trait Filters {
                        public function run(): void {
                            $this->where(function (Other $other): void {});
                        }

                        /** @param Closure(static): mixed $column */
                        public function where(Closure $column): void {
                            $column($this);
                        }
                    }

                    final class One {
                        use Filters;
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:42 - Argument 1 of One::where expects Closure[impure](One):mixed, but Closure[pure](Other):void provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nonPublicCallbackOfANativeFunctionWrittenInAnotherCaseFromAnotherClass' => [
                'code' => '<?php
                    final class A {
                        private function twice(int $i): int {
                            return $i * 2;
                        }
                    }
                    final class B {
                        /** @return list<int> */
                        public function other(A $a): array {
                            return ARRAY_MAP([$a, "twice"], [1, 2]);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'callableOfStaticChecksTheTemplatesOfTheObject' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @param callable(static): void $callback */
                        public function each(callable $callback): void { $callback($this); }
                    }

                    /** @param Box<int> $box */
                    function useBox(Box $box): void {
                        $box->each(
                            /** @param Box<string> $_b */
                            function (Box $_b): void {}
                        );
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'callableOfStaticOfAParentWithoutTemplatesChecksTheTemplatesOfTheObject' => [
                'code' => '<?php
                    class Tappable {
                        /** @param callable(static): void $callback */
                        public function tap(callable $callback): void { $callback($this); }
                    }

                    /** @template T */
                    class Box extends Tappable {}

                    /**
                     * @param Box<int> $box
                     * @param callable(Box<string>): void $callback
                     */
                    function useBox(Box $box, callable $callback): void {
                        $box->tap($callback);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'callableOfAnotherClassForwardedInATraitWithABoundedTemplate' => [
                'code' => '<?php
                    /** @template TKey of array-key */
                    trait Conditionable {
                        /** @param callable($this): void $callback */
                        public function when(callable $callback): void {
                            $callback($this);
                        }

                        /** @param callable(stdClass): void $callback */
                        public function whenEmpty(callable $callback): void {
                            $this->when($callback);
                        }
                    }

                    /** @template TKey of array-key */
                    class Collection {
                        /** @use Conditionable<TKey> */
                        use Conditionable;
                    }',
                'error_message' => 'expects callable[impure](Collection<TKey:Collection as array-key>&static):void, '
                    . 'but callable[impure](stdClass):void provided',
            ],
            'truthyCheckOfACallableOrStringIsRisky' => [
                'code' => '<?php
                    function f(callable|string $c): void {
                        if ($c) {
                            echo "truthy";
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'truthyCheckOfACallableIsRedundant' => [
                'code' => '<?php
                    function f(callable $c): void {
                        if ($c) {
                            $c();
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29',
            ],
            'callableCannotBeIdenticalToAFinalClassWithoutInvoke' => [
                'code' => '<?php
                    final class Command {}

                    function run(Command $command, callable $callback): void {
                        if ($command === $callback) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'isCallableOfAFinalClassWithoutInvokeIsNeverTrue' => [
                'code' => '<?php
                    final class Command {}

                    function run(Command $command): void {
                        if (is_callable($command)) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'callableCheckOfThisNarrowedToAFinalClassWithoutInvoke' => [
                'code' => '<?php
                    class Command {
                        public function run(): void {
                            if ($this instanceof Plain && is_callable($this)) {
                                $this();
                            }
                        }
                    }

                    final class Plain extends Command {}',
                'error_message' => 'NoValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'callableCheckOfThisInAFinalClassWithoutInvoke' => [
                'code' => '<?php
                    final class Plain {
                        public function run(): void {
                            if (is_callable($this)) {
                                $this();
                            }
                        }
                    }',
                'error_message' => 'NoValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'staticCallAfterACallableCheckOfThisInAFinalClassWithoutInvoke' => [
                'code' => '<?php
                    final class Plain {
                        public static function create(): void {}

                        public function run(): void {
                            if (is_callable($this)) {
                                static::create();
                            }
                        }
                    }',
                'error_message' => 'NoValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33',
            ],
            'callableArrayNamingAMagicMethodMismatchesATypedCallable' => [
                'code' => '<?php
                    /**
                     * @method int magic(string $s)
                     */
                    class Foo {
                        public function __call(string $name, array $arguments): mixed {
                            return 1;
                        }
                    }

                    /** @param callable(int): void $c */
                    function take(callable $c): void {
                        $c(1);
                    }

                    take([new Foo(), "magic"]);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableArrayOfAMagicMethodHasTheTemplatesOfItsObject' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     */
                    interface Box {}

                    /** @param callable(): int $c */
                    function take(callable $c): void {}

                    /** @param Box<string> $box */
                    function test(Box $box): void {
                        take([$box, "get"]);
                    }',
                'error_message' => 'expects callable[impure]():int, but callable[impure]():string provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'invokeOfATraitReturningSelfDoesNotReturnTheChildClass' => [
                'code' => '<?php
                    trait ReturnsSelf {
                        /** @return self */
                        public function __invoke() {
                            return $this;
                        }
                    }

                    class A {
                        use ReturnsSelf;
                    }

                    class B extends A {}

                    /** @param callable(): B $c */
                    function take(callable $c): void {}

                    function test(B $b): void {
                        take($b);
                    }',
                'error_message' => 'expects callable[impure]():B, but parent type callable[impure]():A provided',
            ],
            'invokeOfATraitTakesTheParamTypesOfTheInterface' => [
                'code' => '<?php
                    interface Handler {
                        /** @param list<int> $x */
                        public function __invoke(array $x): void;
                    }

                    trait Handles {
                        public function __invoke(array $x): void {}
                    }

                    final class C implements Handler {
                        use Handles;
                    }

                    /** @param callable(array<string, int>): void $c */
                    function take(callable $c): void {}

                    function test(C $c): void {
                        take($c);
                    }',
                'error_message' => 'callable[impure](list<int>):void provided',
            ],
            'callableArrayOfAMethodThatIsNotDeclaredByAnAnnotation' => [
                'code' => '<?php
                    /**
                     * @method void magic()
                     * @method static void staticMagic()
                     */
                    class Foo {
                        public function __call(string $name, array $arguments): mixed {
                            return null;
                        }

                        public static function __callStatic(string $name, array $arguments): mixed {
                            return null;
                        }
                    }

                    function call(callable $_callable): void {}

                    function test(Foo $foo): void {
                        call([$foo, "missing"]);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableOfAStaticMethodAnnotationWithoutMagicCallStatic' => [
                'code' => '<?php
                    /** @method static int make(string $x) */
                    class Foo {}

                    function call(callable $_callable): void {}

                    call([Foo::class, "make"]);',
                'error_message' => 'UndefinedMethod',
            ],
            'callableOfAMagicStaticMethodOnAnObjectWithoutMagicCall' => [
                'code' => '<?php
                    /** @method static int make(string $x) */
                    class Foo {
                        public static function __callStatic(string $name, array $arguments): mixed {
                            return 1;
                        }
                    }

                    function call(callable $_callable): void {}

                    call([new Foo(), "make"]);',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableStringOfAStaticMethodNoAnnotationDeclares' => [
                'code' => '<?php
                    /** @method static int make(string $x) */
                    class Foo {
                        public static function __callStatic(string $name, array $arguments): mixed {
                            return 1;
                        }
                    }

                    function call(callable $_callable): void {}

                    call("Foo::missing");',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nonFinalClassInstancePassedToItsStaticParam' => [
                'code' => '<?php
                    class Node {
                        /** @param static $other */
                        public function link($other): void {}

                        public function linkTo(Node $other): void {
                            $this->link($other);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:41'
                    . ' - Argument 1 of Node::link expects Node&static, but parent type Node provided',
            ],
            'arrayCallableNamingNoClass' => [
                'code' => '<?php
                    function call(callable $callback): void {}

                    call(["", "run"]);',
                'error_message' => 'InvalidArgument',
            ],
            'invokeGenericFirstClassCallableWithInvalidBound' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $value
                     * @return T
                     */
                    function identity($value) { return $value; }
                    $identity = identity(...);
                    $identity(42);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invokeFirstClassCallableOfGenericMethodOfGenericObjectWithInvalidBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U of T
                         * @param U $u
                         * @return list<U>
                         */
                        public function wrap(mixed $u): array { return [$u]; }
                    }
                    /** @var Box<int> $box */;
                    $wrap = $box->wrap(...);
                    $wrap("x");',
                'error_message' => "InvalidArgument - src" . DIRECTORY_SEPARATOR . "somefile.php:13:27 - Argument 1 expects int",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'byReferenceFunctionNameIsNotCallableWithValue' => [
                'code' => '<?php
                    /** @param callable(int): int $closure */
                    function takesClosure($closure): int {
                        return $closure(123);
                    }
                    function takesIntByRef(int &$i): int {
                        return $i ** 2;
                    }
                    takesClosure("takesIntByRef");',
                'error_message' => 'CallableByReferenceMismatch',
            ],
            'byReferenceCallableParamRejectsValueCallee' => [
                'code' => '<?php
                    /** @param callable(int &$i): void $closure */
                    function takesRefCallable(callable $closure): void {}
                    /** @param callable(int): void $closure */
                    function takesValueCallable(callable $closure): void {}
                    /** @param callable(int &$i): void $closure */
                    function forward(callable $closure): void {
                        takesValueCallable($closure);
                    }',
                'error_message' => 'CallableByReferenceMismatch',
            ],
            'byReferenceVariadicFunctionNameIsNotCallableWithValue' => [
                'code' => '<?php
                    function bump(int &...$numbers): void {
                        foreach ($numbers as &$number) {
                            $number++;
                        }
                    }

                    /** @param callable(int): void $closure */
                    function takesValueCallable(callable $closure): void {}

                    takesValueCallable("bump");',
                'error_message' => 'CallableByReferenceMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:40',
            ],
            'byReferenceVariadicClosureIsNotCallableWithValue' => [
                'code' => '<?php
                    /** @param callable(int): void $closure */
                    function takesValueCallable(callable $closure): void {}

                    takesValueCallable(function (int &...$numbers): void {});',
                'error_message' => 'CallableByReferenceMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:40',
            ],
            'byReferenceClosureIsNotCallableWithValue' => [
                'code' => '<?php
                    /** @param callable(int): void $closure */
                    function takesClosure(callable $closure): void {}
                    takesClosure(function (int &$i): void {});',
                'error_message' => 'CallableByReferenceMismatch',
            ],
            'byReferenceClosureIsNotCallableWithValueByAnyAlternativeOfAUnion' => [
                'code' => '<?php
                    /** @param callable(int): void|callable(int, int=): void $closure */
                    function takesClosure(callable $closure): void {}
                    takesClosure(function (int &$i): void {});',
                'error_message' => 'CallableByReferenceMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34',
            ],
            'byReferenceClosureGivenToUsortIsNotCallableWithValues' => [
                'code' => '<?php
                    /** @param list<int> $numbers */
                    function sorted(array $numbers): void {
                        usort($numbers, function (int &$a, int &$b): int {
                            return $a <=> $b;
                        });
                    }',
                'error_message' => 'CallableByReferenceMismatch',
            ],
            'byReferenceClosureGivenToArrayMapIsNotCallableWithValues' => [
                'code' => '<?php
                    /** @param list<int> $numbers */
                    function doubled(array $numbers): array {
                        return array_map(function (int &$n): int {
                            return $n * 2;
                        }, $numbers);
                    }',
                'error_message' => 'CallableByReferenceMismatch',
            ],
            'byReferenceVariadicGivenWhereTwoValuesAreExpectedIsNotCallableWithValues' => [
                'code' => '<?php
                    function bump(int &...$numbers): void {}

                    /** @param callable(int, int): void $closure */
                    function takesValueCallable(callable $closure): void {}

                    takesValueCallable("bump");',
                'error_message' => 'CallableByReferenceMismatch',
            ],
            'byReferenceVariadicGivenWhereALaterParamIsAValueIsNotCallableWithValues' => [
                'code' => '<?php
                    /** @param Closure(int &$a, int $b): int $f */
                    function take(Closure $f): int { $a = 1; return $f($a, 2); }

                    function refs(int &...$xs): int { return count($xs); }

                    take(refs(...));',
                'error_message' => 'CallableByReferenceMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:26',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'stringNamingAFunctionForClosureParamOnly' => [
                'code' => <<<'PHP'
                    <?php
                    function my_url(?string $path = null): string {
                        return (string) $path;
                    }

                    /** @param Closure(int): mixed $column */
                    function where($column): void {}

                    where('my_url');
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:7',
            ],
            'invokableObjectIsNotAClosureParam' => [
                'code' => '<?php
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    function takesClosure(Closure $closure): void {}

                    function f(StringHandler $h): void {
                        takesClosure($h);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:38 - Argument 1 of takesClosure expects Closure[impure], but StringHandler provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgOfAnotherTypeThanTheClassItExtendsBinds' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    /** @template T */
                    abstract class Base {
                        /**
                         * @param T $x
                         * @return T
                         */
                        public function __invoke(mixed $x): mixed {
                            return $x;
                        }

                        /**
                         * @param T $x
                         * @return T
                         */
                        public static function id(mixed $x): mixed {
                            return $x;
                        }
                    }

                    /** @extends Base<int> */
                    final class IntBox extends Base {}

                    run("x", new IntBox());
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'highOrderStringArgOfAnotherTypeThanTheClassItExtendsBinds' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    /** @template T */
                    abstract class Base {
                        /**
                         * @param T $x
                         * @return T
                         */
                        public function __invoke(mixed $x): mixed {
                            return $x;
                        }

                        /**
                         * @param T $x
                         * @return T
                         */
                        public static function id(mixed $x): mixed {
                            return $x;
                        }
                    }

                    /** @extends Base<int> */
                    final class IntBox extends Base {}

                    run("x", "IntBox::id");
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgBoundToAnImpureClosureIsNotPure' => [
                'code' => '<?php
                    /** @psalm-purity-template P */
                    final class Task {
                        /** @param Closure[P](int): int $f */
                        public function __construct(private Closure $f) {}

                        /**
                         * @psalm-pure
                         * @psalm-purity-from-template P
                         */
                        public function __invoke(int $i): int {
                            return $i;
                        }
                    }

                    /**
                     * @template R
                     * @param pure-callable(int): R $c
                     * @return R
                     */
                    function runPure(callable $c): mixed {
                        return $c(1);
                    }

                    runPure(new Task(static function (int $i): int { echo $i; return $i; }));
                ',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgReturnsWhatTheArgumentsOfNewBind' => [
                'code' => '<?php
                    /** @template T */
                    final class Pair {
                        /** @param T $first */
                        public function __construct(private mixed $first) {}

                        /**
                         * @template S
                         * @param S $second
                         * @return array{T, S}
                         */
                        public function __invoke(mixed $second): array {
                            return [$this->first, $second];
                        }
                    }

                    /**
                     * @template A
                     * @template R
                     * @param A $a
                     * @param callable(A): R $c
                     * @return R
                     */
                    function run(mixed $a, callable $c): mixed {
                        return $c($a);
                    }

                    /** @param array{string, string} $_pair */
                    function takesStrings(array $_pair): void {}

                    takesStrings(run("q", new Pair(5)));
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgChecksTheConstructorOfAParentClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @return T */
                        public function __invoke(int $_i): mixed {
                            return $this->value;
                        }
                    }

                    /** @extends Base<string> */
                    final class Bound extends Base {}

                    /**
                     * @template R
                     * @param callable(int): R $c
                     * @return R
                     */
                    function run(callable $c): mixed {
                        return $c(1);
                    }

                    run(new Bound(5));
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'highOrderInvokableArgChecksTheConstructorOfATrait' => [
                'code' => '<?php
                    /** @template T */
                    trait Base {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @return T */
                        public function __invoke(int $_i): mixed {
                            return $this->value;
                        }
                    }

                    final class Bound {
                        /** @use Base<string> */
                        use Base;
                    }

                    /**
                     * @template R
                     * @param callable(int): R $c
                     * @return R
                     */
                    function run(callable $c): mixed {
                        return $c(1);
                    }

                    run(new Bound(5));
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'highOrderFunctionStringWithAPurityTemplateIsNotPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @psalm-purity-template Q
                     * @psalm-purity-from-template Q
                     * @param null|callable[Q](): int $c
                     */
                    function maybeCall(int $i, ?callable $c = null): int {
                        return $c ? $c() : $i;
                    }

                    /**
                     * @template R
                     * @param pure-callable(int): R $c
                     * @return R
                     */
                    function runPure(callable $c): mixed {
                        return $c(1);
                    }

                    runPure("maybeCall");
                ',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'highOrderFirstClassFunctionWithAPurityTemplateIsNotPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @psalm-purity-template Q
                     * @psalm-purity-from-template Q
                     * @param null|callable[Q](): int $c
                     */
                    function maybeCall(int $i, ?callable $c = null): int {
                        return $c ? $c() : $i;
                    }

                    /**
                     * @template R
                     * @param pure-callable(int): R $c
                     * @return R
                     */
                    function runPure(callable $c): mixed {
                        return $c(1);
                    }

                    runPure(maybeCall(...));
                ',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayCallableIsNotAClosureParam' => [
                'code' => '<?php
                    final class Handler { public function handle(): void {} }

                    function takesClosure(Closure $closure): void {}

                    takesClosure([new Handler(), "handle"]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
                'error_levels' => [],
            ],
            'callableMayBeAnObjectTheUnionDoesNotTake' => [
                'code' => '<?php
                    /** @param string|array $c */
                    function take(mixed $c): void {}

                    /** @param callable $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableMayBeAnArrayTheUnionDoesNotTake' => [
                'code' => '<?php
                    /** @param string|object $c */
                    function take(mixed $c): void {}

                    /** @param callable $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableMayBeAStringTheUnionDoesNotTake' => [
                'code' => '<?php
                    /** @param array|object $c */
                    function take(mixed $c): void {}

                    /** @param callable $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableMayBeAnotherObjectThanAClosure' => [
                'code' => '<?php
                    /** @param string|array|Closure $c */
                    function take(mixed $c): void {}

                    /** @param callable $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableArrayIsNoStringKeyedArray' => [
                'code' => '<?php
                    /** @param string|array<string, mixed>|object $c */
                    function take(mixed $c): void {}

                    /** @param callable $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableOfAnotherSignatureThanTheObjectOfTheUnion' => [
                'code' => '<?php
                    /** @param string|array|callable-object(string): string $c */
                    function take(mixed $c): void {}

                    /** @param callable(int): string $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableOfAnotherSignatureThanTheCallableBesideObject' => [
                'code' => '<?php
                    /** @param (callable(string): int)|object $c */
                    function take(mixed $c): void {}

                    /** @param callable(int): string $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableOfAnotherSignatureThanTheCallableBesideStringAndObject' => [
                'code' => '<?php
                    /** @param (callable(string): int)|string|object $c */
                    function take(mixed $c): void {}

                    /** @param callable(int): string $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableOfAnotherSignatureThanTheCallableOfAnAliasBesideObject' => [
                'code' => '<?php
                    /** @psalm-type CallableOrObject = (callable(string): int)|object */
                    final class Types {}

                    /** @psalm-import-type CallableOrObject from Types */
                    final class Taker {
                        /** @param CallableOrObject $c */
                        public function take(mixed $c): void {}
                    }

                    /** @param callable(int): string $c */
                    function give(callable $c): void {
                        (new Taker())->take($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableOfUnknownSignatureForTheCallableBesideAClass' => [
                'code' => '<?php
                    /** @param (callable(string): int)|Countable $c */
                    function take(mixed $c): void {}

                    /** @param callable $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureCallableForAPureCallableBesideObject' => [
                'code' => '<?php
                    /** @param pure-callable|object $c */
                    function take(mixed $c): void {}

                    /** @param callable(int): string $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableTakingItsArgumentByReferenceForTheObjectOfTheUnion' => [
                'code' => '<?php
                    /** @param string|array|callable-object(int): void $c */
                    function take(mixed $c): void {}

                    /** @param callable(int&): void $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'CallableByReferenceMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'intBesideACallableThatFitsTheUnionOfItsForms' => [
                'code' => '<?php
                    /** @param string|array|object $c */
                    function take(mixed $c): void {}

                    /** @param callable|int $c */
                    function give(mixed $c): void {
                        take($c);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'stringNamingAFunctionOfTheWrongSignatureForACallableOrLiteralsParam' => [
                'code' => <<<'PHP'
                    <?php
                    function bad(array $a): int {
                        return count($a);
                    }

                    /** @param (callable(int): mixed)|'asc'|'desc' $f */
                    function sortBy($f): void {}

                    sortBy('bad');
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:8',
            ],
            'arrayCallableOfAnIntersectionWithoutTheMethod' => [
                'code' => '<?php
                    interface A {}

                    interface B
                    {
                        public function doSomething(mixed $value): void;
                    }

                    final class MyClass
                    {
                        public function __construct(private readonly A&B $ab)
                        {
                        }

                        public function run(array $values): void
                        {
                            array_walk($values, [$this->ab, "nope"]);
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'undefinedCallableClass' => [
                'code' => '<?php
                    class A {
                        public function getFoo(): Foo
                        {
                            return new Foo([]);
                        }

                        /**
                         * @param  mixed $argOne
                         * @param  mixed $argTwo
                         * @return void
                         */
                        public function bar($argOne, $argTwo)
                        {
                            $this->getFoo()($argOne, $argTwo);
                        }
                    }',
                'error_message' => 'InvalidFunctionCall',
                'error_levels' => ['UndefinedClass'],
            ],
            'undefinedCallableMethodFullString' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo("A::barr");',
                'error_message' => 'UndefinedMethod',
            ],
            'undefinedCallableMethodClassConcat' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo(A::class . "::barr");',
                'error_message' => 'UndefinedMethod',
            ],
            'undefinedCallableMethodSelfClassConcat' => [
                'code' => '<?php
                    class A {
                        public static function f(callable $c): void {
                            self::f(self::class . "::nope");
                        }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'undefinedCallableMethodStaticClassConcat' => [
                'code' => '<?php
                    class A {
                        public static function f(callable $c): void {
                            self::f(static::class . "::nope");
                        }
                    }',
                'error_message' => 'UndefinedMethod',
                'error_levels' => ['ArgumentTypeCoercion'],
            ],
            'undefinedCallableMethodParentClassConcat' => [
                'code' => '<?php
                    class A {}

                    class B extends A {
                        public static function own(): void {}

                        public static function f(callable $c): void {
                            self::f(parent::class . "::own");
                        }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'undefinedCallableMethodOfTheClassUsingTheTrait' => [
                'code' => '<?php
                    trait T {
                        public static function f(callable $c): void {
                            self::f("self::nope");
                        }
                    }

                    class A {
                        use T;
                    }',
                'error_message' => 'UndefinedMethod',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'undefinedCallableMethodWithAnUnderscoreClassConcat' => [
                'code' => '<?php
                    class A {
                        public static function foo_bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo(A::class . "::foo_bar");
                    foo(A::class . "::foo_barr");',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25',
            ],
            'privateStaticCallbackByClassStringToAFunctionOutsideTheClass' => [
                'code' => '<?php
                    /** @param callable(int, int): int $callback */
                    function apply(callable $callback): void {
                        $callback(1, 2);
                    }

                    final class Sorter {
                        public function run(): void {
                            apply([self::class, "compare"]);
                        }

                        private static function compare(int $a, int $b): int {
                            return $a <=> $b;
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'privateStaticCallbackOfAnotherClassByClassString' => [
                'code' => '<?php
                    final class Other {
                        private static function compare(int $a, int $b): int {
                            return $a <=> $b;
                        }
                    }

                    final class Sorter {
                        /** @param list<int> $values */
                        public function sort(array $values): void {
                            usort($values, [Other::class, "compare"]);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'privateStaticCallbackOfASubclassByClassStringGivenToAParentMethod' => [
                'code' => '<?php
                    class Command
                    {
                        public function setCode(callable $code): void {}
                    }

                    abstract class EndlessCommand extends Command
                    {
                        public function __construct()
                        {
                            parent::setCode([self::class, "runLoop"]);
                        }

                        private static function runLoop(): void {}
                    }',
                'error_message' => 'expects a public static callable',
            ],
            'protectedStaticCallbackByClassStringGivenToAnUnrelatedClassMethod' => [
                'code' => '<?php
                    class Other
                    {
                        public function take(callable $code): void {}
                    }

                    class Runner
                    {
                        public function __construct(private Other $other)
                        {
                            $this->other->take([self::class, "runLoop"]);
                        }

                        protected static function runLoop(): void {}
                    }',
                'error_message' => 'expects a public static callable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'undefinedCallableMethodArray' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo([A::class, "::barr"]);',
                'error_message' => 'InvalidArgument',
            ],
            'polymorphicArrayCallableMismatchedReturn' => [
                'code' => '<?php
                    class Id {
                        /**
                         * @template B
                         * @param B $b
                         * @return B
                         */
                        public static function id($b) {
                            return $b;
                        }
                    }

                    /**
                     * @param callable(int): string $f
                     */
                    function bar(callable $f): void {}

                    bar([Id::class, "id"]);',
                'error_message' => 'InvalidArgument',
            ],
            'invokableObjectWithAConditionalReturnOfATemplateMismatchedReturn' => [
                'code' => '<?php
                    final class Formatter
                    {
                        /**
                         * @template T of int|string
                         * @param T $value
                         * @return (T is int ? string : int)
                         */
                        public function __invoke(int|string $value): int|string
                        {
                            return is_int($value) ? (string) $value : strlen($value);
                        }
                    }

                    /** @param callable(int): int $callback */
                    function takesIntToInt(callable $callback): void {}

                    function f(Formatter $formatter): void {
                        takesIntToInt($formatter);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:39 - Argument 1 of takesIntToInt expects callable[impure](int):int, but callable[impure](int):string provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'stringKeyedGenericArrayIsNotCallableArgument' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    /** @param array<string, string> $headers */
                    function test(array $headers): void {
                        run($headers);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'stringKeyedGenericArrayIsNotCallableReturn' => [
                'code' => '<?php
                    /**
                     * @param array<string, string> $headers
                     * @return callable(int): bool
                     */
                    function ret(array $headers): callable {
                        return $headers;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nonEmptyStringKeyedGenericArrayIsNotCallableArgument' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    /** @param non-empty-array<string, string|int> $options */
                    function test(array $options): void {
                        run($options);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'stringKeyedGenericArrayCannotBeIdenticalToACallable' => [
                'code' => '<?php
                    /** @param array<string, string> $headers */
                    function f(array $headers, callable $c): bool {
                        return $headers === $c;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'intKeyedGenericArrayOfStringsIsCoercedToCallableArgument' => [
                'code' => '<?php
                    function run(callable $c): void {
                        $c();
                    }

                    /** @param array<int, string> $names */
                    function test(array $names): void {
                        run($names);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'shapeThatMayHaveTheMethodOfACallableArrayIsCoercedToCallableArgument' => [
                'code' => '<?php
                    function takesCallable(callable $callable): void {}

                    /** @param array{0: ArrayObject, ...<array-key, string>} $pair */
                    function f(array $pair): void {
                        takesCallable($pair);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:39',
            ],
            'arrayWithAKnownFirstItemIsCoercedFromMixedToCallableArgument' => [
                'code' => '<?php
                    function takesCallable(callable $callable): void {}

                    function f(array $listener): void {
                        if (isset($listener[0])) {
                            takesCallable($listener);
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:43',
            ],
            'shapeWhoseMethodDoesNotExistIsNotCallableArgument' => [
                'code' => '<?php
                    function takesCallable(callable $callable): void {}

                    /** @param array{0: ArrayObject, 1: "missing", 2?: int} $pair */
                    function f(array $pair): void {
                        takesCallable($pair);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'shapeWhoseOtherKeysAreAboveOneIsNotCalled' => [
                'code' => '<?php
                    /** @param array{0: ArrayObject, ...<int<2, max>, string>} $pair */
                    function f(array $pair): void {
                        $pair();
                    }',
                'error_message' => 'InvalidFunctionCall',
            ],
            'shapeWhoseOtherKeysAreATemplateOfStringIsNotCalled' => [
                'code' => '<?php
                    /**
                     * @template K of string
                     * @param array{0: ArrayObject, ...<K, string>} $pair
                     */
                    function f(array $pair): void {
                        $pair();
                    }',
                'error_message' => 'InvalidFunctionCall',
            ],
            'unionOfShapesThatAreNoCallableArrayIsNotCalled' => [
                'code' => '<?php
                    /** @param array{0: ArrayObject, 2: int}|array{1: string, 3: int} $pair */
                    function f(array $pair): void {
                        $pair();
                    }',
                'error_message' => 'InvalidFunctionCall',
            ],
            'shapeWhoseMethodIsATemplateOfIntIsNotCalled' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param array{0: ArrayObject, 1?: T, 2?: int} $pair
                     */
                    function f(array $pair): void {
                        $pair();
                    }',
                'error_message' => 'InvalidFunctionCall',
            ],
            'shapeWithAnotherRequiredKeyIsNotCalled' => [
                'code' => '<?php
                    /** @param array{a: int, ...} $pair */
                    function f(array $pair): void {
                        $pair();
                    }',
                'error_message' => 'InvalidFunctionCall',
            ],
            'shapeWhoseFirstItemIsAnIntIsNotCalled' => [
                'code' => '<?php
                    /** @param array{0: int, ...} $pair */
                    function f(array $pair): void {
                        $pair();
                    }',
                'error_message' => 'InvalidFunctionCall',
            ],
            'shapeWhoseOtherKeysAreStringsIsNotCallableArgument' => [
                'code' => '<?php
                    function takesCallable(callable $callable): void {}

                    /** @param array{0: ArrayObject, ...<string, string>} $pair */
                    function f(array $pair): void {
                        takesCallable($pair);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayCallableOfAMethodTemplateCalledOutsideItsBound' => [
                'code' => '<?php
                    final class Formatter
                    {
                        /**
                         * @template T of int|string
                         * @param T $value
                         */
                        public function str(int|string $value): string
                        {
                            return (string) $value;
                        }
                    }

                    /** @param callable(float): string $callback */
                    function takesFloatToString(callable $callback): void {}

                    function f(Formatter $formatter): void {
                        takesFloatToString([$formatter, "str"]);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'undefinedCallableMethodArrayWithoutClass' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo(["A", "::barr"]);',
                'error_message' => 'InvalidArgument',
            ],
            'undefinedCallableMethodClass' => [
                'code' => '<?php
                    class A {
                        public static function bar(string $a): string {
                            return $a . "b";
                        }
                    }

                    function foo(callable $c): void {}

                    foo("B::bar");',
                'error_message' => 'UndefinedClass',
            ],
            'undefinedCallableFunction' => [
                'code' => '<?php
                    function foo(callable $c): void {}

                    foo("trime");',
                'error_message' => 'UndefinedFunction',
            ],
            'undefinedCallableMethodAfterIsCallableOfAnotherValue' => [
                'code' => '<?php
                    final class A {}

                    function foo(callable $c): void {}

                    function run(mixed $value): void {
                        if (is_callable($value)) {
                            foo("A::typo");
                        }
                    }',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'undefinedCallableFunctionHeldByAVariable' => [
                'code' => '<?php
                    function foo(callable $c): void {}

                    $callback = "trime";
                    foo($callback);',
                'error_message' => 'UndefinedFunction',
            ],
            'stringFunctionCall' => [
                'code' => '<?php
                    $bad_one = "hello";
                    $a = $bad_one(1);',
                'error_message' => 'MixedAssignment',
            ],
            'wrongCallableReturnType' => [
                'code' => '<?php
                    $add_one = function(int $a): int {
                        return $a + 1;
                    };

                    /**
                     * @param callable(int) : int $c
                     */
                    function bar(callable $c) : string {
                        return $c(1);
                    }

                    bar($add_one);',
                'error_message' => 'InvalidReturnStatement',
            ],
            'checkCallableTypeString' => [
                'code' => '<?php
                    /**
                     * @param callable(int,int):int $_p
                     */
                    function f(callable $_p): void {}

                    f("strcmp");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'checkCallableTypeArrayInstanceFirstArg' => [
                'code' => '<?php
                    /**
                     * @param callable(int,int):int $_p
                     */
                    function f(callable $_p): void {}

                    class C {
                        public static function m(string $a, string $b): int { return $a <=> $b; }
                    }

                    f([new C, "m"]);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'checkCallableTypeArrayClassStringFirstArg' => [
                'code' => '<?php
                    /**
                     * @param callable(int,int):int $_p
                     */
                    function f(callable $_p): void {}

                    class C {
                        public static function m(string $a, string $b): int { return $a <=> $b; }
                    }

                    f([C::class, "m"]);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'callableWithSpaceAfterColonBadVarArg' => [
                'code' => '<?php
                    class C {
                        /**
                         * @var callable(string, string): bool $p
                         */
                        public $p;

                        public function __construct() {
                            $this->p = function (string $s, string $t): stdClass {
                                return new stdClass;
                            };
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'callableWithSpaceBeforeColonBadVarArg' => [
                'code' => '<?php
                    class C {
                        /**
                         * @var callable(string, string) :bool $p
                         */
                        public $p;

                        public function __construct() {
                            $this->p = function (string $s, string $t): stdClass {
                                return new stdClass;
                            };
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'callableWithSpacesEitherSideOfColonBadVarArg' => [
                'code' => '<?php
                    class C {
                        /**
                         * @var callable(string, string) : bool $p
                         */
                        public $p;

                        public function __construct() {
                            $this->p = function (string $s, string $t): stdClass {
                                return new stdClass;
                            };
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'badArrayMapArrayCallable' => [
                'code' => '<?php
                    class one { public function two(string $_p): void {} }
                    array_map(["two", "three"], ["one", "two"]);',
                'error_message' => 'InvalidArgument',
            ],
            'noFatalErrorOnMissingClassWithSlash' => [
                'code' => '<?php
                    class Func {
                        public function __construct(string $name, callable $callable) {}
                    }

                    new Func("f", ["\Foo", "bar"]);',
                'error_message' => 'InvalidArgument',
            ],
            'noFatalErrorOnMissingClassWithoutSlash' => [
                'code' => '<?php
                    class Func {
                        public function __construct(string $name, callable $callable) {}
                    }

                    new Func("f", ["Foo", "bar"]);',
                'error_message' => 'InvalidArgument',
            ],
            'invalidArrayCallable' => [
                'code' => '<?php
                    function foo(callable $callback) : void {
                        $callback();
                    }

                    final class Bar {
                        public static function baz() : void {}
                    }

                    foo([Bar::class, "baz", 1231233]);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayCallableWithARequiredParamBeforeTheVariadicOne' => [
                'code' => '<?php
                    /** @param callable():string $function */
                    function withoutArgs(callable $function): string { return $function(); }

                    final class C {
                        public static function oneAndVariadic(int $_a, int ...$_rest): string { return "a"; }
                    }

                    withoutArgs([C::class, "oneAndVariadic"]);',
                'error_message' => 'InvalidArgument',
            ],
            'arrayCallableWithoutTheParamBeforeTheVariadicOne' => [
                'code' => '<?php
                    /** @param callable(int, int...):string $function */
                    function withOneOrMoreArgs(callable $function): string { return $function(1); }

                    final class C {
                        public static function none(): string { return "a"; }
                    }

                    withOneOrMoreArgs([C::class, "none"]);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayCallableWithARequiredParamForAVariadicOne' => [
                'code' => '<?php
                    /** @param callable(...):string $function */
                    function withAnyArgs(callable $function): string { return $function(); }

                    final class C {
                        public static function one(int $_a): string { return "a"; }
                    }

                    withAnyArgs([C::class, "one"]);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayCallableWithARequiredParamForAnOptionalOneBeforeAVariadicOne' => [
                'code' => '<?php
                    /** @param callable(int=, int...):string $function */
                    function withOptionalThenVariadic(callable $function): string { return $function(); }

                    final class C {
                        public static function one(int $_a): string { return "a"; }
                    }

                    withOptionalThenVariadic([C::class, "one"]);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'callableMissingOptional' => [
                'code' => '<?php
                    /**
                     * @param callable(string=):bool $arg
                     * @return void
                     */
                    function foo($arg) {}

                    function bar(): bool {
                        return rand(0, 10) > 5 ? true : false;
                    }

                    foo("bar");',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'callableMissingOptionalThisArray' => [
                'code' => '<?php
                    /**
                     * @param callable(string=):bool $arg
                     * @return void
                     */
                    function foo($arg) {}

                    class A {
                        public function __construct() {
                            foo([$this, "bar"]);
                        }

                        public function bar(): bool {
                            return true;
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'callableMissingOptionalVariableInstanceArray' => [
                'code' => '<?php
                    /**
                     * @param callable(string=):bool $arg
                     * @return void
                     */
                    function foo($arg) {}

                    class A {
                        public function bar(): bool {
                            return true;
                        }
                    }

                    $a_instance = new A();
                    $y = [$a_instance, "bar"];
                    foo($y);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'closureInAnArrayAppendedAfterTheLastKey' => [
                'code' => '<?php
                    /** @param array<int, int|callable(int): void> $options */
                    function configure(array $options): void {}

                    configure([9223372036854775807 => 1, function (int $id): void { echo $id; }]);',
                'error_message' => 'InvalidArrayOffset',
            ],
            'closureInAnArrayWhoseKeyTheShapeDoesNotHaveHasNoInferredParam' => [
                'code' => '<?php
                    /** @param array{onSave: callable(int): void, ...} $options */
                    function configure(array $options): void {}

                    configure(["onSave" => "dechex", "other" => function ($id): void {}]);',
                'error_message' => 'MissingClosureParamType',
            ],
            'closureInAnArrayWhoseKeyAListDoesNotHaveHasNoInferredParam' => [
                'code' => '<?php
                    /** @param list<callable(int): void> $listeners */
                    function listen(array $listeners): void {}

                    listen(["a" => function ($id): void {}]);',
                'error_message' => 'MissingClosureParamType',
                'error_levels' => ['InvalidArgument'],
            ],
            'closureInAnArrayUsingItsInferredParamWrongly' => [
                'code' => '<?php
                    /** @param array{onSave: callable(int): void} $options */
                    function configure(array $options): void {}

                    configure(["onSave" => function ($id): void {
                        echo strlen($id);
                    }]);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => ['MissingClosureParamType', 'MixedArgument'],
            ],
            'callableMissingOptionalMultipleParams' => [
                'code' => '<?php
                    /**
                     * @param callable(string, string, string, string=):bool $arg
                     * @return void
                     */
                    function foo($arg) {}

                    function bar(string $a, string $b, string $c): bool {}

                    foo("bar");',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['InvalidReturnType'],
            ],
            'callableMissingRequiredMultipleParams' => [
                'code' => '<?php
                    /**
                     * @param callable(string, string, string, string):bool $arg
                     * @return void
                     */
                    function foo($arg) {}

                    function bar(string $a, string $b, string $c): bool {}

                    foo("bar");',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['InvalidReturnType'],
            ],
            'callableAdditionalRequiredParam' => [
                'code' => '<?php
                    /**
                     * @param callable(string, string, string):bool $arg
                     * @return void
                     */
                    function foo($arg) {}

                    function bar(string $a, string $b, string $c, string $d): bool {}

                    foo("bar");',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['InvalidReturnType'],
            ],
            'setErrorHandlerTakesNoHandlerRequiringTheContextArgumentRemovedInPhp8' => [
                'code' => '<?php
                    set_error_handler(
                        static fn(int $type, string $message, string $file, int $line, array $context): bool => false,
                    );',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'firstClassStaticBuiltinMethodWithTooFewParameters' => [
                'code' => '<?php
                    /** @param callable(int):mixed $cb */
                    function takes(callable $cb): void {}
                    takes(DateTime::getLastErrors(...));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassFinalBuiltinMethodWithTooFewParameters' => [
                'code' => '<?php
                    /** @param callable(int):mixed $cb */
                    function takes(callable $cb): void {}
                    function pass(Exception $c): void {
                        takes($c->getMessage(...));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassMethodOfFinalBuiltinClassWithTooFewParameters' => [
                'code' => '<?php
                    /** @param callable(int):mixed $cb */
                    function takes(callable $cb): void {}
                    function pass(WeakMap $c): void {
                        takes($c->count(...));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassBuiltinWithTooFewParameters' => [
                'code' => '<?php
                    /** @param callable(int, string, string, int):mixed $cb */
                    function takes(callable $cb): void {}
                    takes(is_int(...));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'builtinClosureWithTooFewParameters' => [
                'code' => '<?php
                    /** @param Closure(int, string, string, int):mixed $cb */
                    function takes(Closure $cb): void {}
                    takes(is_int(...));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticBuiltinMethodNameForVariadicCallable' => [
                'code' => '<?php
                    /** @param callable(int...):mixed $cb */
                    function takesVariadic(callable $cb): void { $cb(1); }
                    takesVariadic("DateTime::getLastErrors");',
                'error_message' => 'InvalidArgument',
            ],
            'fixedBuiltinNameForVariadicCallable' => [
                'code' => '<?php
                    /** @param callable(int, int...):bool $cb */
                    function takesVariadic(callable $cb): void { $cb(1, 2); }
                    takesVariadic("is_int");',
                'error_message' => 'InvalidArgument',
            ],
            'fixedBuiltinForVariadicCallable' => [
                'code' => '<?php
                    /** @param callable(int, int...):bool $cb */
                    function takes(callable $cb): void {}
                    takes(is_int(...));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'setErrorHandlerTakesNoNativeFunctionTakingFewerArguments' => [
                'code' => '<?php
                    set_error_handler("is_int");',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nativeFunctionNamedWithALeadingBackslashTakingFewerArgumentsThanANullableCallable' => [
                'code' => '<?php
                    /** @param callable(string, string):bool|null $c */
                    function takesNullableCallable(?callable $c): void {}
                    takesNullableCallable("\is_string");',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'nativeFunctionWithNoSignatureThatFits' => [
                'code' => '<?php
                    /** @param callable(string, list<int>):int|null $c */
                    function takesNullableCallable(?callable $c): void {}
                    takesNullableCallable("strtr");',
                'error_message' => 'InvalidArgument',
            ],
            'impureNativeFunctionNamedByAStringGivenForANullablePureCallable' => [
                'code' => '<?php
                    /** @param pure-callable(string):bool|null $c */
                    function takesPureCallable(?callable $c): void {}
                    takesPureCallable("unlink");',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'impureNativeFunctionUsedBeforeNamedByAStringGivenForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable(string):bool|null $c */
                    function takesPureCallable(?callable $c): void {}
                    unlink("a");
                    takesPureCallable("unlink");',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnImpureNativeFunctionUsedBeforeGivenForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable(string):bool|null $c */
                    function takesPureCallable(?callable $c): void {}
                    unlink("a");
                    takesPureCallable(unlink(...));',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableMultipleParamsWithOptional' => [
                'code' => '<?php
                    /**
                     * @param callable(string, string, string=):bool $arg
                     * @return void
                     */
                    function foo($arg) {}

                    function bar(string $a, string $b, string $c): bool {}

                    foo("bar");',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['InvalidReturnType'],
            ],
            'preventStringDocblockType' => [
                'code' => '<?php
                    /**
                     * @param string $mapper
                     */
                    function map2(callable $mapper): void {}

                    map2("foo");',
                'error_message' => 'MismatchingDocblockParamType',
            ],
            'moreSpecificCallable' => [
                'code' => '<?php
                    /** @param callable(string):void $c */
                    function takesSpecificCallable(callable $c) : void {
                        $c("foo");
                    }

                    function takesCallable(callable $c) : void {
                        takesSpecificCallable($c);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'undefinedVarInBareCallable' => [
                'code' => '<?php
                    $fn = function(int $a): void{};
                    function a(callable $fn): void{
                      $fn(++$a);
                    }
                    a($fn);',
                'error_message' => 'UndefinedVariable',
            ],
            'dontQualifyStringCallables' => [
                'code' => '<?php
                    namespace NS;

                    function ff() : void {}

                    function run(callable $f) : void {
                        $f();
                    }

                    run("ff");',
                'error_message' => 'UndefinedFunction',
            ],
            'badCustomFunction' => [
                'code' => '<?php
                    /**
                     * @param callable(int):bool $func
                     */
                    function takesFunction(callable $func) : void {}

                    function myFunction( string $foo ) : bool {
                        return false;
                    }

                    takesFunction("myFunction");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'emptyCallable' => [
                'code' => '<?php
                    $a = "";
                    $a();',
                'error_message' => 'InvalidFunctionCall',
            ],
            'callableMethodOutOfClassContextNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    private static function hello(): void {
                        echo "hello";
                    }
                }

                $foo = new Foo();
                run(array($foo, "hello"));',
                'error_message' => 'InvalidArgument',
            ],
            'nonPublicMethodOfAFullyQualifiedStringGivenToANullableCallable' => [
                'code' => '<?php
                    class Foo {
                        private static function bar(): void {}
                    }

                    function foo(?callable $c): void {}

                    foo("\Foo::bar");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:8:25 - Argument 1 of foo expects a public static callable, but a non-public',
            ],
            'nonStaticCallbackNamedByAParentClassInAStaticMethod' => [
                'code' => '<?php
                    class Base {
                        public function inst(int $i): int { return $i; }
                    }

                    final class Child extends Base {
                        /** @return list<int> */
                        public static function run(): array {
                            return array_map([Base::class, "inst"], [1]);
                        }
                    }',
                'error_message' => 'expects a public static callable, but a non-static callable provided',
            ],
            'nonStaticCallbackNamedByAParentClassInAStaticClosure' => [
                'code' => '<?php
                    class Base {
                        public function inst(int $i): int { return $i; }
                    }

                    final class Child extends Base {
                        /** @return Closure(): list<int> */
                        public function run(): Closure {
                            return static fn(): array => array_map([Base::class, "inst"], [1]);
                        }
                    }',
                'error_message' => 'expects a public static callable, but a non-static callable provided',
            ],
            'nonStaticCallbackNamedByAParentClassGivenToAMethodCallingItLater' => [
                'code' => '<?php
                    class Base {
                        public function inst(int $i): int { return $i; }

                        /** @param callable(int): int $c */
                        public function take(callable $c): int { return $c(1); }
                    }

                    final class Child extends Base {
                        public function run(): int {
                            return $this->take([Base::class, "inst"]);
                        }
                    }',
                'error_message' => 'expects a public static callable, but a non-static callable provided',
            ],
            'nonStaticErrorHandlerNamedByAParentClass' => [
                'code' => '<?php
                    class Base {
                        public function handle(int $level, string $message): bool { return $level > 0 && $message !== ""; }
                    }

                    final class Child extends Base {
                        public function run(): void {
                            set_error_handler([Base::class, "handle"]);
                        }
                    }',
                'error_message' => 'expects a public static callable, but a non-static callable provided',
            ],
            'xmlHandlerNamingNeitherAFunctionNorAMethodOfTheClass' => [
                'code' => '<?php
                    final class Reader {
                        public function parse(string $xml): void {
                            $parser = xml_parser_create();
                            xml_set_character_data_handler($parser, "onDatta");
                            xml_parse($parser, $xml);
                        }

                        public function onData(XMLParser $parser, string $data): void {}
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:69',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'methodNameGivenToAUserFunctionNamedAsAnXmlOne' => [
                'code' => '<?php
                    function xml_set_mine(callable $handler): void { $handler("a"); }

                    final class Reader {
                        public function parse(): void {
                            xml_set_mine("onData");
                        }

                        public function onData(string $data): void { echo $data; }
                    }',
                'error_message' => 'UndefinedFunction',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'xmlHandlerNamingAMissingFunctionOutsideAClass' => [
                'code' => '<?php
                    $parser = xml_parser_create();
                    xml_set_element_handler($parser, "onStart", null);',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:54',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'xmlHandlerNamingAMissingMethodInAPair' => [
                'code' => '<?php
                    final class Reader {
                        public function parse(string $xml): void {
                            $parser = xml_parser_create();
                            xml_set_character_data_handler($parser, [$this, "onData"]);
                            xml_parse($parser, $xml);
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'nonStaticSessionHandlerNamedByAParentClass' => [
                'code' => '<?php
                    class Base {
                        public function open(string $path, string $name): bool { return $path !== $name; }
                        public static function close(): bool { return true; }
                        public static function read(string $id): string { return $id; }
                        public static function write(string $id, string $data): bool { return $id !== $data; }
                        public static function destroy(string $id): bool { return $id !== ""; }
                        public static function gc(string $lifetime): bool { return $lifetime !== ""; }
                    }

                    final class Child extends Base {
                        public function run(): void {
                            session_set_save_handler(
                                [Base::class, "open"],
                                [Base::class, "close"],
                                [Base::class, "read"],
                                [Base::class, "write"],
                                [Base::class, "destroy"],
                                [Base::class, "gc"],
                            );
                        }
                    }',
                'error_message' => 'expects a public static callable, but a non-static callable provided',
            ],
            'nonStaticCallbackNamedByAParentClassGivenToAFunction' => [
                'code' => '<?php
                    class Base {
                        public function inst(int $i): int { return $i; }
                    }

                    function take(callable $c): void {}

                    final class Child extends Base {
                        public function run(): void {
                            take([Base::class, "inst"]);
                        }
                    }',
                'error_message' => 'expects a public static callable, but a non-static callable provided',
            ],
            'nonStaticCallbackNamedByAnotherClass' => [
                'code' => '<?php
                    class Other {
                        public function inst(int $i): int { return $i; }
                    }

                    final class Child {
                        /** @return list<int> */
                        public function run(): array {
                            return array_map([Other::class, "inst"], [1]);
                        }
                    }',
                'error_message' => 'expects a public static callable, but a non-static callable provided',
            ],
            'abstractCallbackNamedByAParentClass' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public function inst(int $i): int;
                    }

                    final class Child extends Base {
                        public function inst(int $i): int { return $i; }

                        /** @return list<int> */
                        public function run(): array {
                            return array_map([Base::class, "inst"], [1]);
                        }
                    }',
                'error_message' => 'expects a public static callable, but a non-static callable provided',
            ],
            'callableMethodOutOfClassContextNonStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    protected function hello(): void {
                        echo "hello";
                    }
                }

                $foo = new Foo();
                run(array($foo, "hello"));',
                'error_message' => 'InvalidArgument',
            ],
            'callableClassStringArrayMethodOutOfClassContextNonStatic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function hello(): void {
                        echo "hello";
                    }
                }

                run(array(Foo::class, "hello"));',
                'error_message' => 'InvalidArgument',
            ],
            'callableClassStringArrayMethodOutOfClassContextNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    private static function hello(): void {
                        echo "hello";
                    }
                }

                run(array(Foo::class, "hello"));',
                'error_message' => 'InvalidArgument',
            ],
            'callableClassStringArrayMethodOutOfClassContextNonStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    protected function hello(): void {
                        echo "hello";
                    }
                }

                run(array(Foo::class, "hello"));',
                'error_message' => 'InvalidArgument',
            ],
            'callableClassStringMethodOutOfClassContextNonStatic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function hello(): void {
                        echo "hello";
                    }
                }

                run("Foo::hello");',
                'error_message' => 'InvalidArgument',
            ],
            'callableClassStringMethodOutOfClassContextNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    private static function hello(): void {
                        echo "hello";
                    }
                }

                run("Foo::hello");',
                'error_message' => 'InvalidArgument',
            ],
            'callableClassStringMethodOutOfClassContextNonStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    protected function hello(): void {
                        echo "hello";
                    }
                }

                run("Foo::hello");',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassStringArrayMethodOutOfClassContextNonStatic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array(Foo::class, "hello"));
                    }

                    public function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassStringArrayMethodOutOfClassContextNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array(Foo::class, "hello"));
                    }

                    private static function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassStringArrayMethodOutOfClassContextNonStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array(Foo::class, "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassLiteralStringArrayMethodOutOfClassContextNonStatic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array("Foo", "hello"));
                    }

                    public function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassLiteralStringArrayMethodOutOfClassContextNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array("Foo", "hello"));
                    }

                    private static function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassLiteralStringArrayMethodOutOfClassContextNonStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array("Foo", "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassConstantArrayMethodOutOfClassContextNonStatic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array(__CLASS__, "hello"));
                    }

                    public function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassConstantArrayMethodOutOfClassContextNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array(__CLASS__, "hello"));
                    }

                    private static function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassConstantArrayMethodOutOfClassContextNonStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array(__CLASS__, "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassStringMethodOutOfClassContextNonStatic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run("Foo::hello");
                    }

                    public function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassStringMethodOutOfClassContextNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run("Foo::hello");
                    }

                    private static function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInClassStringMethodOutOfClassContextNonStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run("Foo::hello");
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInstanceArrayMethodOutOfClassContextNonStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array($this, "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInstanceArrayMethodOutOfClassContextStaticNonPublic' => [
                'code' => '<?php
                /**
                 * @param callable $callable
                 * @return void
                 */
                function run($callable) {
                    call_user_func($callable);
                }

                class Foo {
                    public function __construct() {
                        run(array($this, "hello"));
                    }

                    protected static function hello(): void {
                        echo "hello";
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableClassStringArrayMethodOtherClassContextNonStaticPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $bar = new Bar();
                        $bar->run_in_c(array(Foo::class, "hello"));
                    }

                    public function hello(): void {
                        echo "hello";
                    }
                }

                class Bar {
                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableInstanceArrayMethodOtherClassContextNonStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $bar = new Bar();
                        $bar->run_in_c(array($this, "hello"));
                    }

                    protected function hello(): void {
                        echo "hello";
                    }
                }

                class Bar {
                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            'callableClassLiteralStringMethodOtherClassContextStaticNonPublic' => [
                'code' => '<?php
                class Foo {
                    public function __construct() {
                        $bar = new Bar();
                        $bar->run_in_c("Foo::hello");
                    }

                    protected static function hello(): void {
                        echo "hello";
                    }
                }

                class Bar {
                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run_in_c($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'InvalidArgument',
            ],
            # @todo invalid
            'ImpureFunctionCall' => [
                'code' => '<?php
                    /**
                     * @psalm-template T
                     *
                     * @psalm-param array<int, T> $values
                     * @psalm-param (callable(T): numeric) $num_func
                     *
                     * @psalm-return null|T
                     *
                     * @psalm-pure
                     */
                    function max_by(array $values, callable $num_func)
                    {
                        $max = null;
                        $max_num = null;
                        foreach ($values as $value) {
                            $value_num = $num_func($value);
                            if (null === $max_num || $value_num >= $max_num) {
                                $max = $value;
                                $max_num = $value_num;
                            }
                        }

                        return $max;
                    }

                    $c = max_by([1, 2, 3], static function(int $a): int {
                        return $a + mt_rand(0, $a);
                    });

                    echo $c;
                ',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
            ],
            'constructCallableFromClassStringArray' => [
                'code' => '<?php
                    interface Foo {
                        public function bar() : int;
                    }

                    /**
                     * @param callable():string $c
                     */
                    function takesCallableReturningString(callable $c) : void {
                        $c();
                    }

                    /**
                     * @param class-string<Foo> $c
                     */
                    function foo(string $c) : void {
                        takesCallableReturningString([$c, "bar"]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'inexistentCallableinCallableString' => [
                'code' => '<?php
                    /**
                     * @param callable-string $c
                     */
                    function c(string $c): void {
                        $c();
                    }

                    c("hii");',
                'error_message' => 'InvalidArgument',
            ],
            'negatedArgumentOfALiteralCallableStringCallIsAnalysed' => [
                'code' => '<?php
                    final class Foo {
                        public static function take(bool $_b): void {}
                    }

                    /** @param mixed $value */
                    function f($value): void {
                        $cb = "Foo::take";
                        $cb(!$value->flag);
                    }',
                'error_message' => 'MixedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:30',
            ],
            'argumentOfACallableStringCallIsAnalysed' => [
                'code' => '<?php
                    /** @param callable-string $cb */
                    function f(string $cb, int $i): void {
                        $cb(-$undefined, $i);
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30',
            ],
            'argumentOfACallableArrayCallIsChecked' => [
                'code' => '<?php
                    final class C {
                        public function m(int $i): int { return $i; }
                    }

                    function f(C $c): void {
                        $f = [$c, "m"];
                        echo $f("a");
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'argumentOfACallUserFuncArrayOfACallableArrayIsChecked' => [
                'code' => '<?php
                    final class C {
                        public function m(int $i): int { return $i; }
                    }

                    function f(C $c): void {
                        $f = [$c, "m"];
                        echo call_user_func_array($f, ["a"]);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'argumentOfAMethodStringCallIsChecked' => [
                'code' => '<?php
                    final class C {
                        public static function st(int $i): int { return $i; }
                    }

                    $f = "C::st";
                    echo $f("a");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'argumentOfAStaticPseudoMethodCallIsChecked' => [
                'code' => '<?php
                    /** @method static int make(int $i) */
                    final class Model {
                        /** @param array<mixed> $a */
                        public static function __callStatic(string $n, array $a): int { return count($a); }
                    }

                    $f = "Model::make";
                    echo $f("a");',
                'error_message' => 'InvalidArgument',
            ],
            'argumentOfACallUserFuncArrayOfAMethodStringIsChecked' => [
                'code' => '<?php
                    final class C {
                        public static function st(int $i): int { return $i; }
                    }

                    $f = "C::st";
                    echo call_user_func_array($f, ["a"]);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'missingArgumentOfACallableArrayCallIsReported' => [
                'code' => '<?php
                    final class C {
                        public function m(int $i): int { return $i; }
                    }

                    function f(C $c): void {
                        echo [$c, "m"]();
                    }',
                'error_message' => 'TooFewArguments',
            ],
            'tooManyArgumentsOfACallableArrayCallAreReported' => [
                'code' => '<?php
                    final class C {
                        public function m(int $i): int { return $i; }
                    }

                    function f(C $c): void {
                        echo [$c, "m"](1, 2);
                    }',
                'error_message' => 'TooManyArguments',
            ],
            'argumentOfACallableArrayCallOfAnOverloadedNativeMethodIsChecked' => [
                'code' => '<?php
                    function f(mysqli_result $result): void {
                        [$result, "fetch_all"]([]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'argumentOfACallableArrayCallOnAnIntersectionIsChecked' => [
                'code' => '<?php
                    interface I { public function m(int $x): void; }
                    interface J { public function m(string $x): void; }

                    /** @param I&J $o */
                    function f($o): void {
                        [$o, "m"]([]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'argumentOfACallableArrayCallOfAnAccessibleMethodOfAClassWithMagicCallIsChecked' => [
                'code' => '<?php
                    final class C {
                        private function m(int $i): int { return $i; }
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): int { return count($args); }
                        public function f(): int { return [$this, "m"]("x"); }
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'argumentOfACallableArrayCallIsCheckedWithTheTemplatesOfItsObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function set($value): void {}
                    }

                    /** @param Box<int> $box */
                    function f(Box $box): void {
                        [$box, "set"]("a");
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'argumentOfACallableArrayCallOnAReceiverOfAnUnknownTypeArgumentIsNever' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function set($value): void {}
                    }

                    /** @param Box<*> $box */
                    function f(Box $box): void {
                        [$box, "set"]("a");
                    }',
                'error_message' => 'Argument 1 of Box::set expects never, but \'a\' provided',
            ],
            'argumentOfACallableArrayCallIsCheckedWithTheBoundOfATemplateOfTheMethod' => [
                'code' => '<?php
                    final class C {
                        /**
                         * @template T of Countable
                         * @param T $value
                         */
                        public function count($value): int { return count($value); }
                    }

                    function f(C $c): void {
                        echo [$c, "count"](1);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'argumentOfACallOfAClosureOrACallableArrayIsCheckedWithTheClosure' => [
                'code' => '<?php
                    final class C {
                        public function m(int $i): int { return $i; }
                    }

                    function f(C $c, bool $b): void {
                        $f = $b ? [$c, "m"] : fn(string $s): int => strlen($s);
                        echo $f(1);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'argumentErrorInAClosureForOneOfTheMethodsOfACallableArray' => [
                'code' => '<?php
                    final class S {
                        /** @param callable(string):void $c */
                        public function cb(callable $c): void { $c("a"); }
                        /** @param callable(int):void $c */
                        public function cbi(callable $c): void { $c(1); }
                    }

                    function f(S $s, bool $b): void {
                        $f = $b ? [$s, "cb"] : [$s, "cbi"];
                        $f(function ($x): void { echo strlen($x); });
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'nonFalsyStringIsNotCallableString' => [
                'code' => '<?php
                    /**
                     * @param callable-string $c
                     */
                    function takesCallableString(string $c): void {}

                    /**
                     * @param non-falsy-string $s
                     */
                    function f(string $s): void {
                        takesCallableString($s);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'getTypeIsNotCallableString' => [
                'code' => '<?php
                    /**
                     * @param callable-string $c
                     */
                    function takesCallableString(string $c): void {}

                    function f(int $x): void {
                        takesCallableString(gettype($x));
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'mismatchParamTypeFromDocblock' => [
                'code' => '<?php
                    /**
                     * @template A
                     */
                    final class ArrayList
                    {
                        /**
                         * @template B
                         * @param Closure(A): B $effect
                         * @return ArrayList<B>
                         */
                        public function map(Closure $effect): ArrayList
                        {
                            throw new RuntimeException("???");
                        }
                    }

                    /**
                     * @template T
                     * @template B
                     *
                     * @param ArrayList<T> $list
                     * @return ArrayList<array{T}>
                     */
                    function genericContext(ArrayList $list): ArrayList
                    {
                        return $list->map(
                            /** @param B $_a */
                            function ($_a) {
                                return [$_a];
                            }
                        );
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'callableArrayParentConstantDeprecated' => [
                'code' => '<?php
                class Z {
                    public static function hello(): void {
                        echo "hello";
                    }
                }

                class A extends Z {
                    public function __construct() {
                        $this->run(["parent", "hello"]);
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'DeprecatedSyntax',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'callableParentConstantDeprecated' => [
                'code' => '<?php
                class Z {
                    public static function hello(): void {
                        echo "hello";
                    }
                }

                class A extends Z {
                    public function __construct() {
                        $this->run("parent::hello");
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'DeprecatedSyntax',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'callableSelfConstantDeprecated' => [
                'code' => '<?php
                class A {
                    public function __construct() {
                        $this->run("self::hello");
                    }

                    public static function hello(): void {
                        echo "hello";
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'DeprecatedSyntax',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'callableStaticConstantDeprecated' => [
                'code' => '<?php
                class A {
                    public function __construct() {
                        $this->run("static::hello");
                    }

                    public static function hello(): void {
                        echo "hello";
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'DeprecatedSyntax',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'callableArrayStaticConstantDeprecated' => [
                'code' => '<?php
                class A {
                    public function __construct() {
                        $this->run(["static", "hello"]);
                    }

                    public static function hello(): void {
                        echo "hello";
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'DeprecatedSyntax',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'invalidFirstClassCallableCannotBeInferred' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    final class App
                    {
                        /**
                         * @param T1 $param1
                         */
                        public function __construct(
                            private readonly mixed $param1,
                        ) {}

                        /**
                         * @template T2
                         * @param callable(T1): T2 $callback
                         * @return T2
                         */
                        public function run(callable $callback): mixed
                        {
                            return $callback($this->param1);
                        }
                    }

                    /**
                     * @template P1 of int|float
                     * @param P1 $param1
                     * @return array{param1: P1}
                     */
                    function appHandler(mixed $param1): array
                    {
                        return ["param1" => $param1];
                    }

                    $result = (new App(param1: [42]))->run(appHandler(...));
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'variadicClosureAssignability' => [
                'code' => '<?php
                    function add(int $a, int $b, int ...$rest): int
                    {
                        return 0;
                    }

                    /** @param Closure(int, int, string, int, int): int $f */
                    function int_int_string_int_int(Closure $f): void {}

                    /** @param Closure(int, int, int, string, int): int $f */
                    function int_int_int_string_int(Closure $f): void {}

                    /** @param Closure(int, int, int, int, string): int $f */
                    function int_int_int_int_string(Closure $f): void {}

                    int_int_string_int_int(add(...));
                    int_int_int_string_int(add(...));
                    int_int_int_int_string(add(...));',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'onlyVariadicFirstClassCallableIsCheckedAgainstEveryParam' => [
                'code' => '<?php
                    function sum(int ...$nums): int
                    {
                        return array_sum($nums);
                    }

                    /** @param callable(int, string): int $f */
                    function int_string(callable $f): void {}

                    int_string(sum(...));',
                'error_message' => 'Argument 1 of int_string expects callable[impure](int, string):int',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'onlyVariadicFunctionNameIsCheckedAgainstEveryParam' => [
                'code' => '<?php
                    function sum(int ...$nums): int
                    {
                        return array_sum($nums);
                    }

                    /** @param callable(int, string): int $f */
                    function int_string(callable $f): void {}

                    int_string("sum");',
                'error_message' => 'Argument 1 of int_string expects callable[impure](int, string):int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'onlyVariadicArrowFunctionIsCheckedAgainstEveryParam' => [
                'code' => '<?php
                    function sum(int ...$nums): int
                    {
                        return array_sum($nums);
                    }

                    /** @param callable(int, string): int $f */
                    function int_string(callable $f): void {}

                    int_string(fn(int ...$nums): int => array_sum($nums));',
                'error_message' => 'Argument 1 of int_string expects callable[impure](int, string):int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableWithInvalidNamedArguments' => [
                'code' => <<<'PHP'
                <?php
                /** @param callable(int $a) $c */
                function f(callable $c): void {
                    $c(b: 1);
                }
                PHP,
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'parentCallableArrayWithoutParent' => [
                'code' => '<?php
                class A {
                    public function __construct() {
                        $this->run(["parent", "hello"]);
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'ParentNotFound',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'parentCallableInAnotherCaseWithoutParent' => [
                'code' => '<?php
                class A {
                    public static function run(callable $callable): void {
                        self::run("Parent::hello");
                    }
                }',
                'error_message' => 'ParentNotFound',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'parentCallableWithoutParent' => [
                'code' => '<?php
                class A {
                    public function __construct() {
                        $this->run("parent::hello");
                    }

                    /**
                     * @param callable $callable
                     * @return void
                     */
                    public function run($callable) {
                        call_user_func($callable);
                    }
                }',
                'error_message' => 'ParentNotFound',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'wrongCallableInUnion' => [
                'code' => '<?php
                    /**
                     * @param int|callable $arg
                     */
                    function foo($arg): void {}

                    foo([\DateTime::class, "wrongMethod"]);',
                'error_message' => 'InvalidArgument',
            ],
            'privateCallbackOfASubclassGivenToAParentMethod' => [
                'code' => '<?php
                    class Command
                    {
                        public function setCode(callable $code): void {}
                    }

                    abstract class EndlessCommand extends Command
                    {
                        public function __construct()
                        {
                            parent::setCode([$this, "runLoop"]);
                        }

                        private function runLoop(): void {}
                    }',
                'error_message' => 'expects a public callable',
            ],
            'nonPublicCallbackGivenToANativeClassFromAnotherClass' => [
                'code' => '<?php
                    final class A {
                        private function work(): void {}
                    }
                    final class B {
                        public function run(A $a): void {
                            (new Fiber([$a, "work"]))->start();
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nonPublicCallbackGivenToANativeFunctionFromAnotherClass' => [
                'code' => '<?php
                    final class A {
                        private function tick(): bool {
                            return true;
                        }
                    }
                    final class B {
                        public function run(A $a): int {
                            return iterator_apply(new ArrayIterator([1]), [$a, "tick"]);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'nonPublicCallbackGivenToAUserFunctionFromTheClass' => [
                'code' => '<?php
                    function runIt(callable $callback): void {
                        $callback();
                    }

                    final class Job {
                        public function run(): void {
                            runIt([$this, "work"]);
                        }

                        private function work(): void {}
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'protectedCallbackGivenToAnUnrelatedClassMethod' => [
                'code' => '<?php
                    class Other
                    {
                        public function take(callable $code): void {}
                    }

                    class Runner
                    {
                        public function __construct(private Other $other)
                        {
                            $this->other->take([$this, "runLoop"]);
                        }

                        protected function runLoop(): void {}
                    }',
                'error_message' => 'expects a public callable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'emptyStringIsNotCallable' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}

                    takesCallable("");',
                'error_message' => 'InvalidArgument',
            ],
            'zeroStringIsNotCallable' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}

                    takesCallable("0");',
                'error_message' => 'InvalidArgument',
            ],
            'numericStringIsNotCallable' => [
                'code' => '<?php
                    function takesCallable(callable $c): void {}

                    takesCallable("1e3");',
                'error_message' => 'InvalidArgument',
            ],
            'numericStringIsNotACallableForABuiltin' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        usort($a, "123");
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'enumWithAnInvokeMethodOfAWrongParamTypeIsNotCallable' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        public function __invoke(string $value): int { return 1; }
                    }

                    /** @param callable(int): int $callback */
                    function takesIntCallback(callable $callback): void {}

                    function f(Suit $suit): void {
                        takesIntCallback($suit);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:42',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invokableLaterInIntersectionWithAWrongParamTypeIsNotCallable' => [
                'code' => '<?php
                    interface Named {}
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    /** @param callable(int): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Named&StringHandler $h): void {
                        takesCallback($h);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInvokableLaterInIntersectionWithAWrongParamTypeIsNotCallable' => [
                'code' => '<?php
                    interface Named {}
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    /** @param callable(int): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Named&StringHandler $h): void {
                        takesCallback($h(...));
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureFromCallableOfAnInvokableLaterInIntersectionWithAWrongParamTypeIsNotCallable' => [
                'code' => '<?php
                    interface Named {}
                    class StringHandler { public function __invoke(string $value): int { return 1; } }

                    /** @param callable(int): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Named&StringHandler $h): void {
                        takesCallback(Closure::fromCallable($h));
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intersectionWithoutInvokeIsNotCallable' => [
                'code' => '<?php
                    interface Named {}
                    interface Other {}

                    /** @param callable(string): int $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Named&Other $h): void {
                        takesCallback($h);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableObjectIsNotAnObjectShape' => [
                'code' => '<?php
                    /** @param object{foo: int} $o */
                    function takesShape(object $o): void {
                        echo $o->foo;
                    }

                    /** @param callable-object $c */
                    function f(object $c): void {
                        takesShape($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'callableObjectWithAnotherSignatureIsNotAccepted' => [
                'code' => '<?php
                    /** @param object&callable(int): string $o */
                    function takesIntToString(object $o): void {}

                    /** @param object&callable(string): int $c */
                    function f(object $c): void {
                        takesIntToString($c);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'callableObjectWithAnotherSignatureIsNotAcceptedForACallable' => [
                'code' => '<?php
                    /** @param callable(string): string $c */
                    function takesStringToString(callable $c): void {}

                    /** @param object&callable(int): string $c */
                    function f(object $c): void {
                        takesStringToString($c);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'impureCallableObjectIsNotAcceptedForAPureCallable' => [
                'code' => '<?php
                    /** @param pure-callable $c */
                    function takesPureCallable(callable $c): void {}

                    /** @param object&callable $c */
                    function f(object $c): void {
                        takesPureCallable($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'callableObjectOfUnknownSignatureIsOnlyCoercedToOneWithASignature' => [
                'code' => '<?php
                    /** @param object&callable(int): string $o */
                    function takesIntToString(object $o): void {}

                    /** @param callable-object $c */
                    function f(object $c): void {
                        takesIntToString($c);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'objectIsCoercedToAClosure' => [
                'code' => '<?php
                    function takesClosure(Closure $closure): void {}

                    function f(object $object): void {
                        takesClosure($object);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'callableObjectIsCoercedToAClosure' => [
                'code' => '<?php
                    /** @param callable-object $object */
                    function f($object): Closure {
                        return $object;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'callableObjectWithTheSignatureOfAClosureIsCoercedToIt' => [
                'code' => '<?php
                    /** @param Closure(string): int $closure */
                    function takesClosure(Closure $closure): void {}

                    /** @param callable-object(string): int $object */
                    function f(object $object): void {
                        takesClosure($object);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'callableObjectWithAnotherSignatureIsNotCoercedToAClosure' => [
                'code' => '<?php
                    /** @param Closure(string): int $closure */
                    function takesClosure(Closure $closure): void {}

                    /** @param callable-object(int, int): string $object */
                    function f(object $object): void {
                        takesClosure($object);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'objectShapeIsNotAClosure' => [
                'code' => '<?php
                    function takesClosure(Closure $closure): void {}

                    /** @param object{a: int} $object */
                    function f(object $object): void {
                        takesClosure($object);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'docblockCallableParamWithADefaultNamingAMissingFunction' => [
                'code' => '<?php
                    /** @param callable(string): string $f */
                    function a($f = \'no_such_function_xyz\'): string {
                        return $f(\'x\');
                    }',
                'error_message' => 'InvalidParamDefault - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:32 - Default value \'no_such_function_xyz\' for argument 1 of method a does not name',
            ],
            'docblockCallableParamWithADefaultNamingAMissingStaticMethod' => [
                'code' => '<?php
                    /** @param callable(string): string $f */
                    function b($f = \'Nope::missing\'): string {
                        return $f(\'x\');
                    }',
                'error_message' => 'InvalidParamDefault - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:32 - Default value \'Nope::missing\' for argument 1 of method b does not name',
            ],
            'docblockCallableParamWithADefaultNamingAMissingMethodOfAnExistingClass' => [
                'code' => '<?php
                    final class Text {
                        public static function shout(string $text): string {
                            return strtoupper($text);
                        }
                    }

                    /** @param callable(string): string $f */
                    function c($f = \'Text::whisper\'): string {
                        return $f(\'x\');
                    }',
                'error_message' => 'InvalidParamDefault - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:8:32 - Default value \'Text::whisper\' for argument 1 of method c does not name',
            ],
            'nativeNullableCallableParamWithADefaultOtherThanNullIsStillReported' => [
                'code' => '<?php
                    function title(string $text, ?callable $format = \'ucfirst\'): string {
                        return $format ? $format($text) : $text;
                    }',
                'error_message' => 'can only be null',
            ],
            'nativeCallableParamWithADefaultOtherThanNullIsStillReported' => [
                'code' => '<?php
                    /** @param callable(string): string $format */
                    function title(string $text, callable $format = "ucfirst"): string {
                        return $format($text);
                    }',
                'error_message' => 'can only be null',
            ],
            'callableParamWithDefaultValueIsInvalidDocblock' => [
                'code' => '<?php
                    /** @param callable(array $a = []): void $cb */
                    function f(callable $cb): void {}',
                'error_message' => 'InvalidDocblock',
            ],
        ];
    }
}
