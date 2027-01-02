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

final class AssertAnnotationTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testAssertionOnPhpDocPropertyWithConfigOption(): void
    {
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @property ?string $maybe */
                class Bag {}

                /** @psalm-assert-if-true !null $a->maybe */
                function hasValue(Bag $a): bool { return $a->maybe !== null; }

                function readValue(Bag $a): string {
                    return hasValue($a) ? $a->maybe : "";
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDontForgetAssertionAfterMutationFreeCall(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo
                {
                    public ?string $bar = null;

                    /** @psalm-mutation-free */
                    public function mutationFree(): void {}
                }

                /**
                 * @psalm-assert-if-true !null $foo->bar
                 * @psalm-mutation-free
                 */
                function assertBarNotNull(Foo $foo): bool
                {
                    return $foo->bar !== null;
                }

                $foo = new Foo();

                if (assertBarNotNull($foo)) {
                    $foo->mutationFree();
                    requiresString($foo->bar);
                }

                function requiresString(string $str): void {}
            ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testArrayKeyExistsAssertionOfAnArgumentOffset(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-assert array-key-exists $c[$key] */
                function check(int $key, array $c): void {
                    if (!array_key_exists($key, $c)) {
                        throw new RuntimeException();
                    }
                }

                function f(array $c, int $key): void {
                    check(0, $c);
                    echo (string) $c[0];
                    check($key, $c);
                    echo (string) $c[$key];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testArrayKeyExistsAssertionDoesNotCoverOtherOffsets(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedIntArrayOffset');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-assert array-key-exists $c[$key] */
                function check(int $key, array $c): void {}

                function f(array $c): void {
                    check(0, $c);
                    echo (string) $c[1];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAssertIfTrueAndIfFalseOnAnOffsetWhoseKeyContainsTheParameterName(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Obj {}

                /** @psalm-assert-if-true Obj $data["data"] */
                function has(array $data): bool {
                    return isset($data["data"]) && $data["data"] instanceof Obj;
                }

                /** @psalm-assert-if-false Obj $context["context"] */
                function lacks(array $context): bool {
                    return !isset($context["context"]) || !$context["context"] instanceof Obj;
                }

                /** @psalm-assert Obj $a["a"] */
                function assertA(array $a): void {
                    if (!isset($a["a"]) || !$a["a"] instanceof Obj) {
                        throw new InvalidArgumentException("a");
                    }
                }

                function f(array $d, array $c, array $e): void {
                    if (has($d)) {
                        echo get_class($d["data"]);
                    }

                    if (!lacks($c)) {
                        echo get_class($c["context"]);
                    }

                    assertA($e);
                    echo get_class($e["a"]);
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testArrayKeyExistsAssertionOfNamedArguments(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-assert array-key-exists $target[$key] */
                function check(string $key, array $target, array $other): void {}

                function f(array $a, array $b, array $c): void {
                    check(key: "k", other: $b, target: $a);
                    echo (string) $a["k"];

                    check("m", other: $c, target: $b);
                    echo (string) $b["m"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testArrayKeyExistsAssertionOfNamedArgumentsDoesNotCoverTheOtherArray(): void
    {
        Config::getInstance()->ensure_array_string_offsets_exist = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyUndefinedStringArrayOffset - somefile.php:8');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-assert array-key-exists $target[$key] */
                function check(string $key, array $target, array $other): void {}

                function f(array $a, array $b): void {
                    check(key: "k", other: $b, target: $a);

                    echo (string) $b["k"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForgetAssertionAfterNonMutationFreeCall(): void
    {
        $this->expectExceptionMessage('PossiblyNullArgument');
        $this->expectException(CodeException::class);
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo
                {
                    public ?string $bar = null;

                    public function nonMutationFree(): void {}
                }

                /**
                 * @psalm-assert-if-true !null $foo->bar
                 */
                function assertBarNotNull(Foo $foo): bool
                {
                    return $foo->bar !== null;
                }

                $foo = new Foo();

                if (assertBarNotNull($foo)) {
                    $foo->nonMutationFree();
                    requiresString($foo->bar);
                }

                function requiresString(string $_str): void {}
            ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAssertsAlongCallStaticMethodWork(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php

            class ImportedAssert
            {
                /** @psalm-assert non-empty-string $b
                 * @psalm-pure */
                public static function notEmptyStrOnly(string $b): void
                {
                    if ("" === $b) throw new \Exception("");
                }

                public function __callStatic() {}
            }

            /** @return non-empty-string */
            function returnNonEmpty(string $b): string
            {
                ImportedAssert::notEmptyStrOnly($b);

                return $b;
            }
            ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAssertInvalidDocblockMessageDoesNotIncludeTrace(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches(
            '!^InvalidDocblock - ' . 'somefile\\.php:10:5 - Invalid @psalm-assert union type: Invalid type \'\\$expected\'$!',
        );

        $this->addFile(
            'somefile.php',
            <<<'PHP'
            <?php
                /**
                 * Asserts that two variables are not the same.
                 *
                 * @template T
                 * @param T      $expected
                 * @param mixed  $actual
                 * @psalm-assert !=$expected $actual
                 */
                function assertNotSame($expected, $actual) : void {}
            PHP,
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testTheBodyIsAnalysedAfterAnAssertionNamingAMissingClass(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-assert Missing $v */
                function f(mixed $v): void {
                    echo $undefinedVar;
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['UndefinedDocblockClass', 'UndefinedVariable', 'MixedArgument'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }


    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'assertionOfOnlySomeTargetsOfACallDoesNotNarrow' => [
                'code' => '<?php
                    final class Plain {
                        public function check(mixed $_x): void {}
                        public static function checkStatic(mixed $_x): void {}
                    }

                    final class AssertsInt {
                        /** @psalm-assert int $x */
                        public function check(mixed $x): void {}
                        /** @psalm-assert int $x */
                        public static function checkStatic(mixed $x): void {}
                    }

                    final class AssertsString {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void {}
                    }

                    final class AlsoAssertsInt {
                        /** @psalm-assert int $x */
                        public function check(mixed $x): void {}
                        public function other(mixed $_x): void {}
                    }

                    function getMixed(): mixed {
                        return 1;
                    }

                    /** @var Plain|AssertsInt $receiver */
                    $receiver = new Plain();
                    $fromMethod = getMixed();
                    $receiver->check($fromMethod);

                    /** @var class-string<Plain>|class-string<AssertsInt> $class */
                    $class = Plain::class;
                    $fromStatic = getMixed();
                    $class::checkStatic($fromStatic);

                    /** @var "check"|"other" $name */
                    $name = "check";
                    $fromName = getMixed();
                    (new AlsoAssertsInt())->$name($fromName);',
                'assertions' => [
                    '$fromMethod===' => 'mixed',
                    '$fromStatic===' => 'mixed',
                    '$fromName===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'assertionsOfEveryTargetOfACallNarrowToWhatAnyOfThemAsserts' => [
                'code' => '<?php
                    final class Plain {
                        public function check(mixed $_x): void {}
                        public static function checkStatic(mixed $_x): void {}
                    }

                    final class AssertsInt {
                        /** @psalm-assert int $x */
                        public function check(mixed $x): void {}
                        /** @psalm-assert int $x */
                        public static function checkStatic(mixed $x): void {}
                    }

                    final class AssertsString {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void {}
                    }

                    final class AlsoAssertsInt {
                        /** @psalm-assert int $x */
                        public function check(mixed $x): void {}
                        public function other(mixed $_x): void {}
                    }

                    function getMixed(): mixed {
                        return 1;
                    }

                    /** @var AssertsInt|AssertsString $either */
                    $either = new AssertsInt();
                    $intOrString = getMixed();
                    $either->check($intOrString);

                    /** @var AssertsInt|AlsoAssertsInt $both */
                    $both = new AssertsInt();
                    $int = getMixed();
                    $both->check($int);

                    /** @var AssertsInt|null $nullable */
                    $nullable = new AssertsInt();
                    $fromNullable = getMixed();
                    $nullable->check($fromNullable);',
                'assertions' => [
                    '$intOrString===' => 'int|string',
                    '$int===' => 'int',
                    '$fromNullable===' => 'int',
                ],
                'ignored_issues' => ['MixedAssignment', 'PossiblyNullReference'],
                'php_version' => '8.0',
            ],
            'negatedArrayAssertionKeepsAWiderArrayOfAUnion' => [
                'code' => '<?php
                    /** @psalm-assert-if-true array<string, string> $value */
                    function isStringMap(mixed $value): bool {
                        return is_array($value) && rand(0, 1) === 1;
                    }

                    /** @psalm-assert-if-true iterable<string, string> $value */
                    function isStringIterable(mixed $value): bool {
                        return is_iterable($value) && rand(0, 1) === 1;
                    }

                    /** @param array<string, mixed>|null $options */
                    function nullable(?array $options): void {
                        if (!isStringMap($options)) {
                            /** @psalm-check-type-exact $options = array<string, mixed>|null */
                            echo 1;
                        }
                    }

                    /** @param array<string, mixed>|string $options */
                    function orString(array|string $options): void {
                        if (!isStringMap($options)) {
                            /** @psalm-check-type-exact $options = array<string, mixed>|string */
                            echo 1;
                        }
                    }

                    /** @param array{0: int, 1: string}|null $pair */
                    function shape(?array $pair): void {
                        if (is_array($pair) && array_is_list($pair)) {
                            echo 1;
                        } else {
                            /** @psalm-check-type-exact $pair = array{0: int, 1: string}|null */
                            echo 2;
                        }
                    }

                    /** @param iterable<int, int>|null $items */
                    function iter(?iterable $items): void {
                        if (!isStringIterable($items)) {
                            /** @psalm-check-type-exact $items = iterable<int, int>|null */
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedArrayAssertionRemovesAnArrayItHoldsWhole' => [
                'code' => '<?php
                    /** @psalm-assert-if-true array<string, string> $value */
                    function isStringMap(mixed $value): bool {
                        return is_array($value) && rand(0, 1) === 1;
                    }

                    /**
                     * @param array<string, string>|null $same
                     * @param array<string, mixed>|null $any
                     * @param iterable<int, int>|null $items
                     */
                    function f(?array $same, ?array $any, ?iterable $items): void {
                        if (!isStringMap($same)) {
                            /** @psalm-check-type-exact $same = null */
                            echo 1;
                        }
                        if (!is_array($any)) {
                            /** @psalm-check-type-exact $any = null */
                            echo 1;
                        }
                        if (!is_iterable($items)) {
                            /** @psalm-check-type-exact $items = null */
                            echo 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedEqualityAssertionOfNullOrABoolNarrowsMixed' => [
                'code' => '<?php
                    /** @psalm-assert-if-true !=null $value */
                    function filled(mixed $value): bool {
                        return $value !== null && $value !== "";
                    }

                    /** @psalm-assert !=false $value */
                    function assertNotFalse(mixed $value): void {}

                    /** @psalm-assert !=true $value */
                    function assertNotTrue(mixed $value): void {}

                    /** @param array<string, mixed> $data */
                    function length(array $data): int {
                        $name = $data["name"] ?? null;

                        return filled($name) ? strlen($name) : 0;
                    }

                    /** @param non-empty-mixed|null $value */
                    function isFilled(mixed $value): bool {
                        if (filled($value)) {
                            return true;
                        }

                        return false;
                    }

                    /** @var array<string, mixed> $data */
                    $data = [];

                    $notNull = $data["a"] ?? null;
                    if (!filled($notNull)) {
                        exit;
                    }

                    $notFalse = $data["b"] ?? false;
                    assertNotFalse($notFalse);

                    $notTrue = $data["c"] ?? true;
                    assertNotTrue($notTrue);',
                'assertions' => [
                    '$notNull===' => 'mixed',
                    '$notFalse===' => 'mixed',
                    '$notTrue===' => 'mixed',
                ],
                'ignored_issues' => ['MixedArgument', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'assertingTheClassWithNarrowerTypeArgumentsNarrowsThemInsteadOfIntersecting' => [
                'code' => '<?php
                    /** @template T of object */
                    interface Foo {
                        /**
                         * @template TCheck
                         * @param TCheck $type
                         * @psalm-assert-if-true Foo<TCheck> $this
                         */
                        public function supports(object $type): bool;
                    }

                    /** @var Foo<object> $f */
                    $f = null;
                    $narrowed = null;

                    if ($f->supports(new stdClass())) {
                        $narrowed = $f;
                    }',
                'assertions' => [
                    '$narrowed===' => 'Foo<stdClass>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertingTheClassWithTypeArgumentsThatDontFitOrAreWiderKeepsTheIntersection' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /** @psalm-assert I<"x"> $i */
                    function isX(I $i): void {}

                    /** @psalm-assert I<int|string> $i */
                    function isIntOrString(I $i): void {}

                    /** @var I<int> $a */
                    $a = null;
                    /** @var I<int> $b */
                    $b = null;
                    isX($a);
                    isIntOrString($b);',
                'assertions' => [
                    '$a===' => 'I<int>&I<\'x\'>',
                    '$b===' => 'I<int>&I<int|string>',
                ],
            ],
            'assertingTheClassWithNarrowerTypeArgumentsNarrowsMixedAndNullable' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /** @psalm-assert I<int> $i */
                    function isInt(?I $i): void {}

                    /** @var I<mixed> $a */
                    $a = null;
                    /** @var I<int|string>|null $b */
                    $b = null;
                    isInt($a);
                    isInt($b);',
                'assertions' => [
                    '$a===' => 'I<int>',
                    '$b===' => 'I<int>',
                ],
            ],
            'assertingIfFalseTheClassWithNarrowerTypeArgumentsNarrowsThemInTheFalseBranch' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /** @psalm-assert-if-false I<int> $i */
                    function isNotInt(I $i): bool { return false; }

                    /** @var I<int|string> $a */
                    $a = null;

                    if (!isNotInt($a)) {
                        $false_branch = $a;
                    } else {
                        $true_branch = $a;
                    }',
                'assertions' => [
                    '$false_branch===' => 'I<int>',
                    '$true_branch===' => 'I<int|string>',
                ],
            ],
            'assertingAParentClassWithNarrowerTypeArgumentsNarrowsThoseOfTheChild' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /**
                     * @template T
                     * @extends I<T>
                     */
                    interface Child extends I {}

                    /** @psalm-assert I<string> $i */
                    function isString(I $i): void {}

                    /** @var Child<int|string> $a */
                    $a = null;
                    /** @var Child<mixed> $b */
                    $b = null;
                    isString($a);
                    isString($b);',
                'assertions' => [
                    '$a===' => 'Child<string>',
                    '$b===' => 'Child<string>',
                ],
            ],
            'assertingAParentClassNarrowsTheTypeArgumentsOfTheChildItIsPassedAs' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    abstract class Base {}

                    /**
                     * @template A
                     * @template B
                     * @extends Base<B, A>
                     */
                    abstract class Pair extends Base {}

                    /** @psalm-assert Base<string, int> $b */
                    function isBaseOfStringAndInt(Base $b): void {}

                    /** @psalm-assert Pair<int|float, string|bool> $b */
                    function isPairOfNumberAndScalar(Base $b): void {}

                    /** @var Pair<int|float, string|bool> $a */
                    $a = null;
                    /** @var Base<string, int> $b */
                    $b = null;
                    isBaseOfStringAndInt($a);
                    isPairOfNumberAndScalar($b);',
                'assertions' => [
                    '$a===' => 'Pair<int, string>',
                    '$b===' => 'Pair<int, string>',
                ],
            ],
            'assertingAChildWrittenWithFewerTypeArgumentsThanItHasTemplatesKeepsTheParent' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    interface Base {}

                    /**
                     * @template A
                     * @template B
                     * @extends Base<A, B>
                     */
                    interface Child extends Base {}

                    /** @psalm-assert Child<int> $b */
                    function isChildOfInt(Base $b): void {}

                    /** @var Base<int, string> $b */
                    isChildOfInt($b);',
                'assertions' => [
                    '$b===' => 'Child<int>&Base<int, string>',
                ],
                'ignored_issues' => ['MissingTemplateParam', 'MissingTypeArguments'],
            ],
            'assertingAParentOfAChildWrittenWithFewerTypeArgumentsThanItHasTemplatesKeepsTheChild' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    interface Base {}

                    /**
                     * @template A
                     * @template B
                     * @extends Base<A, B>
                     */
                    interface Child extends Base {}

                    /** @psalm-assert Base<int, string> $c */
                    function isBase(object $c): void {}

                    /** @var Child<int|float> $c */
                    isBase($c);',
                'assertions' => [
                    '$c===' => 'Child<float|int>&Base<int, string>',
                ],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'assertionOfAUnionWithAReceiverThatNeverReturns' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }

                        /** @psalm-assert string $x */
                        public static function checkStatically(mixed $x): void {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }

                        /** @psalm-assert-if-true string $x */
                        public function isString(mixed $x): bool {
                            return is_string($x);
                        }
                    }

                    final class B {
                        /** @return never */
                        public function check(mixed $x): void {
                            throw new Exception();
                        }

                        /** @return never */
                        public static function checkStatically(mixed $x): void {
                            throw new Exception();
                        }

                        /** @return never */
                        public function isString(mixed $x): bool {
                            throw new Exception();
                        }
                    }

                    function check(A|B $o, mixed $x): string {
                        $o->check($x);
                        return $x;
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function checkStatically(string $class, mixed $x): string {
                        $class::checkStatically($x);
                        return $x;
                    }

                    function isString(A|B $o, mixed $x): string {
                        return $o->isString($x) ? $x : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOfATemplateWithATypeThatNeverReturns' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }
                    }

                    final class B {
                        public function check(mixed $x): never {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of A|B
                     * @template U of B
                     * @param T $t
                     * @param A|U $u
                     */
                    function f($t, $u, mixed $x, mixed $y): void {
                        $t->check($x);
                        /** @psalm-check-type-exact $x = string */;
                        $u->check($y);
                        /** @psalm-check-type-exact $y = string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callOnAUnionWithACallableObject' => [
                'code' => '<?php
                    final class A {
                        public function __invoke(): void {}
                    }

                    final class B {
                        /** @return never */
                        public function __invoke() {
                            throw new Exception();
                        }
                    }

                    /** @param callable-object|A $o */
                    function callAUnion(object $o): void {
                        $o->__invoke();
                    }

                    /** @param callable-object|B $o */
                    function callAReceiverThatNeverReturns(object $o): void {
                        $o->__invoke();
                    }

                    /** @param callable|Closure|null $o */
                    function callAnObject($o): void {
                        if (is_object($o)) {
                            $o->__invoke();
                        }
                    }

                    function callAMethodThatExists(stdClass|A $o): void {
                        if (method_exists($o, "run")) {
                            $o->run();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertIfTrueOfAMethodNotReturningABoolComparedWithFalseKeepsTheMethodNarrowing' => [
                'code' => '<?php
                    final class Box {
                        public ?int $v = null;

                        /**
                         * @psalm-assert-if-true !null $this->v
                         * @psalm-capabilities read-props
                         */
                        public function get(): string|false {
                            return $this->v === null ? false : (string) $this->v;
                        }
                    }

                    /** @psalm-pure */
                    function takesString(string $s): string {
                        return $s;
                    }

                    function f(Box $b): int {
                        if ($b->get() !== false) {
                            echo takesString($b->get());

                            return $b->v + 1;
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertIfFalseOfAMemoizedMethodComparedWithABool' => [
                'code' => '<?php
                    final class Numbers {
                        /** @var list<int> */
                        public array $items = [];

                        /**
                         * @return list<int>
                         * @psalm-capabilities read-props
                         */
                        public function getAll(): array {
                            return $this->items;
                        }

                        /**
                         * @psalm-assert-if-false non-empty-list<int> $this->getAll()
                         * @psalm-capabilities read-props
                         */
                        public function isEmpty(): bool {
                            return !$this->items;
                        }

                        /**
                         * @psalm-assert-if-false non-empty-list<int> $this->items
                         * @psalm-capabilities read-props
                         */
                        public function hasNoItems(): bool {
                            return !$this->items;
                        }
                    }

                    /**
                     * @param non-empty-list<int> $numbers
                     * @psalm-pure
                     */
                    function takesNonEmpty(array $numbers): int {
                        return count($numbers);
                    }

                    function f(Numbers $n): void {
                        if (false === $n->isEmpty()) {
                            echo takesNonEmpty($n->getAll());
                        }

                        if (false === $n->hasNoItems()) {
                            echo takesNonEmpty($n->items);
                        }

                        if ($n->isEmpty() === false) {
                            echo takesNonEmpty($n->getAll());
                        }

                        if ($n->isEmpty() !== true) {
                            echo takesNonEmpty($n->getAll());
                        }

                        if (true !== $n->hasNoItems()) {
                            echo takesNonEmpty($n->items);
                        }
                    }',
            ],
            'assertIterableIntersectionOnAnIterable' => [
                'code' => '<?php
                    /**
                     * @psalm-assert iterable&Countable $x
                     */
                    function assertCountable(mixed $x): void {}

                    function f(iterable $x): int {
                        assertCountable($x);
                        return count($x);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertIterableIntersectionKeepsTheIntersectedTypes' => [
                'code' => '<?php
                    /**
                     * @psalm-assert iterable&Countable $x
                     */
                    function assertCountable(mixed $x): void {}

                    function m(): mixed { return 1; }
                    function t(): Traversable { return new ArrayIterator([]); }
                    function o(): object { return new ArrayObject([]); }

                    $m = m();
                    assertCountable($m);
                    $t = t();
                    assertCountable($t);
                    $o = o();
                    assertCountable($o);',
                'assertions' => [
                    '$m' => 'iterable<mixed, mixed>&Countable',
                    '$t' => 'Traversable[impure]<mixed, mixed>&Countable',
                    '$o' => 'Traversable&Countable',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'negatedIterableIntersectionKeepsWhatMayNotBeCountable' => [
                'code' => '<?php
                    /** @psalm-assert-if-true iterable&Countable $x */
                    function isCountable(mixed $x): bool {
                        return is_iterable($x) && $x instanceof Countable;
                    }

                    function t(): Traversable { return new ArrayIterator([]); }
                    /** @return iterable|int */
                    function i() { return 1; }

                    $t = t();
                    if (isCountable($t)) {
                        throw new Exception();
                    }
                    $i = i();
                    if (isCountable($i)) {
                        throw new Exception();
                    }',
                'assertions' => [
                    '$t' => 'Traversable[impure]<mixed, mixed>',
                    '$i' => 'int|iterable<mixed, mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedIterableIntersectionKeepsAnArray' => [
                'code' => '<?php
                    /** @psalm-assert-if-true iterable&Countable $x */
                    function isCountable(mixed $x): bool {
                        return is_iterable($x) && $x instanceof Countable;
                    }

                    /** @return array<int> */
                    function a(): array { return []; }

                    $a = a();
                    if (isCountable($a)) {
                        throw new Exception();
                    }',
                'assertions' => [
                    '$a' => 'array<array-key, int>',
                ],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'assertIterableIntersectionOnABoundedTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-assert iterable&Countable $x
                     */
                    function assertCountable(mixed $x): void {}

                    /**
                     * @template T of iterable<int, string>
                     * @param T $x
                     */
                    function f($x): int {
                        assertCountable($x);
                        return count($x);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertShapeOnANonEmptyArrayFiltersEachItemByTheValueType' => [
                'code' => '<?php
                    /**
                     * @param mixed $v
                     * @psalm-assert-if-true array{a: int|bool, b: string} $v
                     */
                    function isAB($v): bool {
                        return true;
                    }

                    /** @var non-empty-array<string, int|string|null> */
                    $a = [];

                    if (!isAB($a)) {
                        throw new RuntimeException();
                    }',
                'assertions' => [
                    '$a===' => 'array{a: int, b: string}',
                ],
            ],
            'assertListOnANonEmptyArrayNarrowsItsValues' => [
                'code' => '<?php
                    /**
                     * @param mixed $v
                     * @psalm-assert-if-true list<int> $v
                     */
                    function isIntList($v): bool {
                        return true;
                    }

                    /** @var non-empty-array<int, int|string> */
                    $a = [];

                    if (!isIntList($a)) {
                        throw new RuntimeException();
                    }',
                'assertions' => [
                    '$a===' => 'non-empty-list<int>',
                ],
            ],
            'assertListOnAStringKeyedArrayThatMayBeEmptyIsPossible' => [
                'code' => '<?php
                    /**
                     * @param mixed $v
                     * @psalm-assert-if-true list<int> $v
                     */
                    function isIntList($v): bool {
                        return true;
                    }

                    /** @param array<string, mixed> $a */
                    function f(array $a): void {
                        if (isIntList($a)) {
                            echo count($a);
                        }
                    }',
            ],
            'assertShapeWhoseRestFitsNoValueOfTheArrayDropsTheRest' => [
                'code' => '<?php
                    /**
                     * @param mixed $v
                     * @psalm-assert-if-true array{a: int, ...<string, bool>} $v
                     */
                    function isABoolRest($v): bool {
                        return true;
                    }

                    /** @param non-empty-array<string, int|string> $a */
                    function h(array $a): array {
                        if (isABoolRest($a)) {
                            /** @psalm-check-type-exact $a = array{a: int} */;
                        }

                        return $a;
                    }',
            ],
            'assertListOfANonEmptyArrayKeepsItNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert-if-true list<int> $value
                     */
                    function isIntList($value): bool {
                        return is_array($value) && array_is_list($value);
                    }

                    /** @param mixed[] $ids */
                    function first(array $ids): int {
                        if (count($ids) === 2 && isIntList($ids)) {
                            /** @psalm-check-type-exact $ids = non-empty-list<int> */;
                            return $ids[0];
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionOnAPropertyIsForgottenAfterAMethodWritingIt' => [
                'code' => '<?php
                    /**
                     * @psalm-template ExpectedType
                     * @psalm-param ExpectedType $expected
                     * @psalm-assert =ExpectedType $actual
                     */
                    function assertSame(mixed $expected, mixed $actual): void {
                        if ($expected !== $actual) {
                            throw new \\Exception();
                        }
                    }

                    final class Container {
                        /** @var list<int> */
                        public array $prop = [];

                        public function add(int $number): void {
                            $this->prop[] = $number;
                        }
                    }

                    $container = new Container();
                    $container->add(1);
                    assertSame([1], $container->prop);
                    $container->add(2);
                    assertSame([1, 2], $container->prop);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertIfTrueOnThisOfANullsafeMethodCallLeavesTheNullCheckOfTheReceiverUseful' => [
                'code' => '<?php
                    interface Stamp {}

                    /** @return ReflectionClass<Stamp>|null */
                    function inIf(?ReflectionClass $r): ?ReflectionClass {
                        if ($r?->implementsInterface(Stamp::class)) {
                            return $r;
                        }
                        return null;
                    }

                    function inOr(?ReflectionClass $r): ReflectionClass {
                        if (!$r?->implementsInterface(Stamp::class) || !$r->isInstantiable()) {
                            throw new RuntimeException();
                        }
                        return $r;
                    }

                    $a = inIf(null);
                    $b = inOr(null);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertIfTrueOfANullsafeMethodCallHoldsWhereItIsTruthy' => [
                'code' => '<?php
                    final class M {
                        /** @psalm-assert-if-true non-falsy-string $a */
                        public function isText(string $a): bool {
                            return $a !== "" && $a !== "0";
                        }
                        /** @psalm-assert-if-false non-falsy-string $a */
                        public function isNotText(string $a): bool {
                            return $a === "" || $a === "0";
                        }
                    }

                    /** @param non-falsy-string $s */
                    function useText(string $s): void {}

                    function inTheIf(string $s, ?M $m): void {
                        if ($m?->isText($s)) {
                            useText($s);
                        }
                    }

                    function afterAnEarlyReturn(string $s, ?M $m): void {
                        if (!$m?->isText($s)) {
                            return;
                        }
                        useText($s);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callWithTwoAssertIfTrueTagsKeepsItsOwnAssertionWhenComparedToFalse' => [
                'code' => '<?php
                    final class Box {
                        public ?int $v = null;
                        public ?int $w = null;

                        /**
                         * @psalm-assert-if-true !null $this->v
                         * @psalm-assert-if-true !null $this->w
                         * @psalm-capabilities read-props
                         */
                        public function get(): string|false {
                            return $this->v === null || $this->w === null ? false : (string) $this->v;
                        }
                    }

                    /** @psalm-pure */
                    function takesString(string $s): string {
                        return $s;
                    }

                    function f(Box $b): string {
                        if ($b->get() !== false) {
                            return takesString($b->get());
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parentCallKeepsTemplatedAssertIfTrueOfAnUndocumentedOverride' => [
                'code' => '<?php
                    interface Item { public function name(): string; }

                    /** @template T */
                    abstract class Coll {
                        /** @psalm-assert-if-true T $item */
                        abstract protected function isValid(mixed $item): bool;
                    }

                    /** @extends Coll<Item> */
                    class ItemColl extends Coll {
                        protected function isValid(mixed $item): bool {
                            return $item instanceof Item;
                        }
                    }

                    final class NamedItemColl extends ItemColl {
                        protected function isValid(mixed $item): bool {
                            if (!parent::isValid($item)) {
                                return false;
                            }

                            return $item->name() === "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallKeepsAssertIfTrueOfAnUndocumentedOverride' => [
                'code' => '<?php
                    abstract class Coll {
                        /** @psalm-assert-if-true \DateTime $item */
                        public static function isDate(mixed $item): bool {
                            return $item instanceof \DateTime;
                        }
                    }

                    final class DColl extends Coll {
                        public static function isDate(mixed $item): bool {
                            return $item instanceof \DateTime;
                        }
                    }

                    function year(mixed $x): string {
                        if (DColl::isDate($x)) {
                            return $x->format("Y");
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOfParentIsTheParentClass' => [
                'code' => '<?php
                    class Base {
                        public int $value = 1;
                    }

                    final class Child extends Base {
                        /** @psalm-assert-if-true parent $other */
                        public static function isBase(mixed $other): bool {
                            return $other instanceof Base;
                        }
                    }

                    function getValue(mixed $other): int {
                        return Child::isBase($other) ? $other->value : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parentCallKeepsTemplatedAssertIfFalseOfAnUndocumentedOverride' => [
                'code' => '<?php
                    interface Item { public function name(): string; }

                    /** @template T */
                    abstract class Coll {
                        /** @psalm-assert-if-false T $item */
                        abstract protected function isInvalid(mixed $item): bool;
                    }

                    /** @extends Coll<Item> */
                    class ItemColl extends Coll {
                        protected function isInvalid(mixed $item): bool {
                            return !$item instanceof Item;
                        }
                    }

                    final class NamedItemColl extends ItemColl {
                        protected function isInvalid(mixed $item): bool {
                            if (parent::isInvalid($item)) {
                                return true;
                            }

                            return $item->name() !== "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOnAStringParameterOfABuiltinKeepsAMixedArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function f(mixed $a, mixed $b, mixed $c, mixed $d): void {
                        if (str_contains($a, 'x')) {
                            /** @psalm-check-type-exact $a = mixed */
                        }

                        if (str_starts_with($b, 'x')) {
                            /** @psalm-check-type-exact $b = mixed */
                        }

                        if (str_ends_with($c, 'x')) {
                            /** @psalm-check-type-exact $c = mixed */
                        }

                        if (strpos($d, 'x') !== false) {
                            /** @psalm-check-type-exact $d = mixed */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'assertionOnAStringParameterOfABuiltinStillNarrowsAStringArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string $a, string $b, string $c, string $d): void {
                        if (str_contains($a, 'x')) {
                            /** @psalm-check-type-exact $a = non-falsy-string */
                        }

                        if (str_starts_with($b, 'x')) {
                            /** @psalm-check-type-exact $b = non-falsy-string */
                        }

                        if (str_ends_with($c, 'x')) {
                            /** @psalm-check-type-exact $c = non-falsy-string */
                        }

                        if (strpos($d, 'x') !== false) {
                            /** @psalm-check-type-exact $d = non-falsy-string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionOfABuiltinThatReturnsZeroHoldsWhenItIsComparedToFalse' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string $a, string $b): void {
                        if (stripos($a, 'x') !== false) {
                            /** @psalm-check-type-exact $a = non-falsy-string */
                        }

                        if (false !== strpos($b, 'x')) {
                            /** @psalm-check-type-exact $b = non-falsy-string */
                        }
                    }
                    PHP,
            ],
            'assertionOfABuiltinThatReturnsZeroIsNotNegatedWhenItReturnsFalse' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string $a, string $b): void {
                        if (strpos($a, 'x') === false) {
                            /** @psalm-check-type-exact $a = string */
                        }

                        if (false === stripos($b, 'x')) {
                            /** @psalm-check-type-exact $b = string */
                        }
                    }
                    PHP,
            ],
            'assertionOfABuiltinThatReturnsZeroHoldsAfterLeavingWhereItReturnsFalse' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string $a, string $b): string {
                        if (strpos($a, 'x') === false) {
                            return '';
                        }

                        /** @psalm-check-type-exact $a = non-falsy-string */;

                        if (false === stripos($b, 'x') || rand(0, 1)) {
                            return '';
                        }

                        /** @psalm-check-type-exact $b = non-falsy-string */;

                        return $a . $b;
                    }

                    function g(string $s): string {
                        if (strpos($s, 'x') === false) {
                            return '';
                        }

                        $position = strpos($s, 'x');

                        return substr($s, $position);
                    }
                    PHP,
            ],
            'assertionOfAUserFunctionThatReturnsZeroHoldsWhenItIsComparedToFalse' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-assert-if-true non-empty-string $s
                     */
                    function position(string $s): int|false {
                        return $s === '' ? false : 0;
                    }

                    final class Finder {
                        /**
                         * @psalm-assert-if-true non-empty-string $s
                         */
                        public function position(string $s): int|false {
                            return $s === '' ? false : 0;
                        }

                        /**
                         * @psalm-assert-if-true non-empty-string $s
                         */
                        public static function staticPosition(string $s): int|false {
                            return $s === '' ? false : 0;
                        }
                    }

                    function f(string $a, string $b, string $c, Finder $finder): void {
                        if (position($a) !== false) {
                            /** @psalm-check-type-exact $a = non-empty-string */
                        }

                        if ($finder->position($b) !== false) {
                            /** @psalm-check-type-exact $b = non-empty-string */
                        }

                        if (Finder::staticPosition($c) !== false) {
                            /** @psalm-check-type-exact $c = non-empty-string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOnAStringParameterOfABuiltinKeepsAnObjectArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function f(SplFileInfo $file): void {
                        if (str_contains($file, 'x')) {
                            /** @psalm-check-type-exact $file = SplFileInfo */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.1',
            ],
            'assertionOnAStringParameterOfABuiltinKeepsAnArgumentContainingMixed' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $a, string $s): void {
                        $x = $a['k'];
                        if ($x === null) {
                            $x = $s;
                        }

                        if (str_contains($x, 'x')) {
                            /** @psalm-check-type-exact $x = mixed|string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
                'php_version' => '8.1',
            ],
            'assertionOnAStringParameterOfABuiltinNarrowsAMixedArgumentInStrictMode' => [
                'code' => <<<'PHP'
                    <?php
                    declare(strict_types=1);

                    function f(mixed $a): void {
                        if (str_contains($a, 'x')) {
                            /** @psalm-check-type-exact $a = non-falsy-string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'assertionOnAStringParameterOfAUserFunctionNarrowsAMixedArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-assert-if-true non-empty-string $s */
                    function nn(string $s): bool {
                        return $s !== '';
                    }

                    function f(mixed $a): void {
                        if (nn($a)) {
                            /** @psalm-check-type-exact $a = non-empty-string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'assertOnAMixedParameterStillNarrowsAMixedArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-assert-if-true non-empty-string $s */
                    function nonEmpty(mixed $s): bool {
                        return is_string($s) && $s !== '';
                    }

                    /** @psalm-assert non-empty-array $a */
                    function assertNonEmptyArray(array $a): void {
                        if ($a === []) {
                            throw new InvalidArgumentException();
                        }
                    }

                    function f(mixed $m, mixed $n): void {
                        if (nonEmpty($m)) {
                            /** @psalm-check-type-exact $m = non-empty-string */
                        }

                        assertNonEmptyArray($n);
                        /** @psalm-check-type-exact $n = non-empty-array<array-key, mixed> */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'selfOfATraitAssertionIsTheClassUsingTheTraitEverywhere' => [
                'code' => '<?php
                    trait Comparable {
                        /** @psalm-assert-if-true self $other */
                        public function equals(object $other): bool {
                            return $other instanceof self;
                        }

                        /** @psalm-assert-if-true list<self> $others */
                        public function allEqual(array $others): bool {
                            return true;
                        }

                        /** @psalm-assert-if-true self $other */
                        public static function isOne(object $other): bool {
                            return $other instanceof self;
                        }

                        /** @psalm-assert self $other */
                        public function mustBe(object $other): void {}
                    }

                    class Foo {
                        use Comparable;
                    }

                    class Bar extends Foo {}

                    /** @param list<object> $xs */
                    function check(Bar $bar, object $a, array $xs, object $b, object $c, object $d): void {
                        if ($bar->equals($a)) {
                            /** @psalm-check-type-exact $a = Foo */
                            echo 1;
                        }

                        if ($bar->allEqual($xs)) {
                            /** @psalm-check-type-exact $xs = list<Foo> */
                            echo 2;
                        }

                        if (Bar::isOne($b)) {
                            /** @psalm-check-type-exact $b = Foo */
                            echo 3;
                        }

                        $bar->mustBe($c);
                        /** @psalm-check-type-exact $c = Foo */
                        echo 4;
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal', 'UnusedParam'],
                'php_version' => '8.1',
            ],
            'selfOfAnAssertionOfATraitConstructorIsTheClassUsingTheTrait' => [
                'code' => '<?php
                    trait T {
                        /** @psalm-assert self $other */
                        public function __construct(mixed $other) {}
                    }

                    class A {
                        use T;
                    }

                    function getMixed(): mixed { return 1; }

                    /** @var mixed $other */
                    $other = getMixed();
                    new A($other);',
                'assertions' => [
                    '$other===' => 'A',
                ],
                'ignored_issues' => ['MixedAssignment', 'UnusedConstructor'],
                'php_version' => '8.0',
            ],
            'selfOfATraitAssertionKeepsItsIntersectionTypeArgumentsAndConstants' => [
                'code' => '<?php
                    interface Marked {
                        public function mark(): int;
                    }

                    /** @template T */
                    trait Checks {
                        /** @psalm-assert-if-true self&Marked $other */
                        public static function isMarked(object $other): bool {
                            return $other instanceof self && $other instanceof Marked;
                        }

                        /** @psalm-assert-if-true self<int> $other */
                        public static function isOfInt(object $other): bool {
                            return $other instanceof self;
                        }

                        /** @psalm-assert-if-true self::TYPE_* $type */
                        public static function isType(int $type): bool {
                            return $type === 1 || $type === 2;
                        }

                        /** @psalm-assert-if-true class-string<self> $class */
                        public static function isClass(string $class): bool {
                            return is_a($class, self::class, true);
                        }
                    }

                    /** @template T */
                    class Foo {
                        /** @use Checks<T> */
                        use Checks;

                        const TYPE_A = 1;
                        const TYPE_B = 2;
                    }

                    function check(object $a, object $b, int $type, string $class): void {
                        if (Foo::isMarked($a)) {
                            echo $a->mark();
                        }

                        if (Foo::isOfInt($b)) {
                            /** @psalm-check-type-exact $b = Foo<int> */
                            echo 2;
                        }

                        if (Foo::isType($type)) {
                            /** @psalm-check-type-exact $type = 1|2 */
                            echo 3;
                        }

                        if (Foo::isClass($class)) {
                            /** @psalm-check-type-exact $class = class-string<Foo> */
                            echo 4;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.1',
            ],
            'assertClassStringOfInterfaceNarrowsUnrelatedClass' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }

                    class A {}

                    /** @psalm-assert-if-true class-string<HasName> $c */
                    function hasName(string $c): bool {
                        return is_a($c, HasName::class, true);
                    }

                    /** @param class-string<A> $c */
                    function asserted(string $c): string {
                        if (hasName($c)) {
                            $name = $c::name();
                            /** @psalm-check-type-exact $c = class-string<HasName&A> */
                            return $name;
                        }
                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.1',
            ],
            'assertClassStringOfInterfaceKeepsInterfaceInEveryOrder' => [
                'code' => '<?php
                    interface I {
                        public static function i(): string;
                    }
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {}
                    class Open {}

                    /** @psalm-assert-if-true class-string<A> $c */
                    function isA(string $c): bool {
                        return is_a($c, A::class, true);
                    }

                    /** @psalm-assert-if-true class-string<HasName> $c */
                    function hasName(string $c): bool {
                        return is_a($c, HasName::class, true);
                    }

                    /** @psalm-assert-if-true class-string<I> $c */
                    function isI(string $c): bool {
                        return is_a($c, I::class, true);
                    }

                    /** @param class-string<I> $c */
                    function g(string $c): void {
                        if (isA($c)) {
                            /** @psalm-check-type-exact $c = class-string<A&I> */
                            $x = 1;
                        }
                        if (hasName($c)) {
                            /** @psalm-check-type-exact $c = class-string<HasName&I> */
                            $x = 1;
                        }
                    }

                    /** @param class-string<Open> $c */
                    function h(string $c): void {
                        if (hasName($c) && isI($c)) {
                            /** @psalm-check-type-exact $c = class-string<HasName&Open&I> */
                            $x = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal', 'UnusedVariable'],
                'php_version' => '8.1',
            ],
            'assertClassStringOfTemplateKeepsTheMatchingBound' => [
                'code' => '<?php
                    interface I {
                        public static function name(): string;
                    }
                    final class A {}
                    final class B implements I {
                        public static function name(): string {
                            return "";
                        }
                    }

                    /** @psalm-assert-if-true class-string<I> $c */
                    function isI(string $c): bool {
                        return is_a($c, I::class, true);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @return class-string<B>
                     */
                    function f(string $c): string {
                        if (isI($c)) {
                            return $c;
                        }
                        throw new \Exception();
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.1',
            ],
            'assertObjectShapeOnObject' => [
                'code' => '<?php
                    /** @psalm-assert object{a: int} $obj */
                    function assertShape(mixed $obj): void {}

                    function getObject(): object {
                        return new stdClass;
                    }

                    $b = getObject();
                    assertShape($b);',
                'assertions' => [
                    '$b===' => 'object{a:int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertObjectShapeOnObjectKeepsEarlierShape' => [
                'code' => '<?php
                    /** @psalm-assert object{a: int} $obj */
                    function assertA(mixed $obj): void {}

                    /** @psalm-assert object{b: string} $obj */
                    function assertB(mixed $obj): void {}

                    function getObject(): object {
                        return new stdClass;
                    }

                    $b = getObject();
                    assertA($b);
                    assertB($b);',
                'assertions' => [
                    '$b===' => 'object{a:int, b:string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'falseBranchOfARefinedTypeGuardKeepsTheRestOfTheType' => [
                'code' => '<?php
                    /** @psalm-assert-if-true non-empty-array $value */
                    function isNonEmptyArray(mixed $value): bool {
                        return is_array($value) && $value !== [];
                    }

                    /** @psalm-assert-if-true object{id: int} $value */
                    function hasId(mixed $value): bool {
                        return is_object($value) && isset($value->id) && is_int($value->id);
                    }

                    /** @psalm-assert-if-true callable-object $value */
                    function isInvokable(mixed $value): bool {
                        return is_object($value) && is_callable($value);
                    }

                    /** @psalm-assert-if-true non-empty-scalar $value */
                    function isNonEmptyScalar(mixed $value): bool {
                        return is_scalar($value) && (bool) $value;
                    }

                    /** @psalm-assert-if-true empty-scalar $value */
                    function isEmptyScalar(mixed $value): bool {
                        return is_scalar($value) && !$value;
                    }

                    /** @psalm-assert-if-true array $value */
                    function isArray(mixed $value): bool {
                        return is_array($value);
                    }

                    /** @psalm-assert-if-true 1.5 $value */
                    function isOneAndAHalf(mixed $value): bool {
                        return $value === 1.5;
                    }

                    function g(float|int $n): void {
                        if (!isOneAndAHalf($n)) {
                            /** @psalm-check-type-exact $n = float|int */;
                        }
                    }

                    function f(array|int $a, stdClass|string $o, stdClass|int $c, int|null $s): void {
                        if (!isNonEmptyArray($a)) {
                            /** @psalm-check-type-exact $a = array<array-key, mixed>|int */;
                        }
                        if (!hasId($o)) {
                            /** @psalm-check-type-exact $o = stdClass|string */;
                        }
                        if (!isInvokable($c)) {
                            /** @psalm-check-type-exact $c = stdClass|int */;
                        }
                        if (!isNonEmptyScalar($s)) {
                            /** @psalm-check-type-exact $s = int|null */;
                        }
                        if (!isEmptyScalar($s)) {
                            /** @psalm-check-type-exact $s = int|null */;
                        }
                        if (!isArray($a)) {
                            /** @psalm-check-type-exact $a = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'falseBranchOfARefinedTypeGuardDropsThePartsItHoldsWhole' => [
                'code' => '<?php
                    /** @psalm-assert-if-true callable-object $value */
                    function isInvokable(mixed $value): bool {
                        return is_object($value) && is_callable($value);
                    }

                    /** @psalm-assert-if-true non-empty-scalar $value */
                    function isNonEmptyScalar(mixed $value): bool {
                        return is_scalar($value) && (bool) $value;
                    }

                    /** @psalm-assert-if-true empty-scalar $value */
                    function isEmptyScalar(mixed $value): bool {
                        return is_scalar($value) && !$value;
                    }

                    function closureOrInt(Closure|int $c): void {
                        if (!isInvokable($c)) {
                            /** @psalm-check-type-exact $c = int */;
                        }
                    }

                    /** @param positive-int|null $s */
                    function positiveInt(?int $s): void {
                        if (!isNonEmptyScalar($s)) {
                            /** @psalm-check-type-exact $s = null */;
                        }
                    }

                    /** @param non-falsy-string|true|null $s */
                    function nonFalsyString(string|bool|null $s): void {
                        if (!isNonEmptyScalar($s)) {
                            /** @psalm-check-type-exact $s = null */;
                        }
                    }

                    /** @param 0|\'\'|false|null $s */
                    function emptyOnes(int|string|bool|null $s): void {
                        if (!isEmptyScalar($s)) {
                            /** @psalm-check-type-exact $s = null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'falseBranchOfAnObjectShapeGuardKeepsTheShapesItDoesNotHoldWhole' => [
                'code' => '<?php
                    /** @psalm-assert-if-true object{id: int} $value */
                    function hasId(mixed $value): bool {
                        return is_object($value) && isset($value->id) && is_int($value->id);
                    }

                    /** @param object{id: int|string} $o */
                    function wider(object $o): void {
                        if (!hasId($o)) {
                            /** @psalm-check-type-exact $o = object{id:int|string} */;
                        }
                    }

                    /** @param object{name: string}|stdClass $o */
                    function unrelated(object $o): void {
                        if (!hasId($o)) {
                            /** @psalm-check-type-exact $o = object{name:string}|stdClass */;
                        }
                    }

                    /** @param object{id: int, name: string}|stdClass $o */
                    function narrower(object $o): void {
                        if (!hasId($o)) {
                            /** @psalm-check-type-exact $o = stdClass */;
                        }
                    }

                    /** @param object{id: int} $o */
                    function same(object $o): void {
                        if (!hasId($o)) {
                            /** @psalm-check-type-exact $o = never */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['NoValue', 'RedundantCondition', 'TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'negatedArrayAssertionKeepsTheExistingArrayType' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert-if-true array<string, string> $value
                     */
                    function isStringMap($value): bool {
                        return true;
                    }

                    /**
                     * @param mixed $value
                     * @psalm-assert-if-true array{name: string} $value
                     */
                    function isNamed($value): bool {
                        return true;
                    }

                    /** @param list<int> $numbers */
                    function withMap(array $numbers): void {
                        if (!isStringMap($numbers)) {
                            /** @psalm-check-type-exact $numbers = list<int> */;
                        }
                    }

                    /** @param list<int> $numbers */
                    function withShape(array $numbers): void {
                        if (!isNamed($numbers)) {
                            /** @psalm-check-type-exact $numbers = list<int> */;
                        }
                    }',
            ],
            'callAssignedInAConditionKeepsItsAssertIfFalseAssertionsWhereItIsFalse' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true string $s
                     * @psalm-assert-if-true null $i
                     * @psalm-assert-if-false null $s
                     * @psalm-assert-if-false int $i
                     */
                    function hasString(?string $s, ?int $i): bool {
                        return $s !== null;
                    }

                    function inElse(?string $s, ?int $i): int {
                        if ($r = hasString($s, $i)) {
                            return strlen($s);
                        }

                        /** @psalm-check-type-exact $r = false */;
                        return $i;
                    }

                    function negated(?string $s, ?int $i): int {
                        if (!($r = hasString($s, $i))) {
                            return $i;
                        }

                        /** @psalm-check-type-exact $r = true */;
                        return strlen($s);
                    }

                    function comparedWithFalse(?string $s, ?int $i): int {
                        if (($r = hasString($s, $i)) === false) {
                            return $i;
                        }

                        return strlen($s);
                    }',
            ],
            'callAssignedInAConditionAppliesEveryAssertIfTrueOfDifferentVariables' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true int $a
                     * @psalm-assert-if-true string $b
                     */
                    function areValid(mixed $a, mixed $b): bool {
                        return is_int($a) && is_string($b);
                    }

                    final class Range {
                        /**
                         * @psalm-assert-if-true int $from
                         * @psalm-assert-if-true int $to
                         */
                        public function isComplete(?int $from, ?int $to): bool {
                            return $from !== null && $to !== null;
                        }

                        /**
                         * @psalm-assert-if-true int $from
                         * @psalm-assert-if-true int $to
                         */
                        public static function areComplete(?int $from, ?int $to): bool {
                            return $from !== null && $to !== null;
                        }
                    }

                    function ofFunction(mixed $x, mixed $y): void {
                        if ($ok = areValid($x, $y)) {
                            /** @psalm-check-type-exact $x = int */;
                            /** @psalm-check-type-exact $y = string */;
                        } else {
                            /** @psalm-check-type-exact $x = mixed */;
                            /** @psalm-check-type-exact $y = mixed */;
                        }
                    }

                    function ofMethod(Range $range, ?int $x, ?int $y): void {
                        if ($ok = $range->isComplete($x, $y)) {
                            /** @psalm-check-type-exact $x = int */;
                            /** @psalm-check-type-exact $y = int */;
                        } else {
                            /** @psalm-check-type-exact $x = int|null */;
                            /** @psalm-check-type-exact $y = int|null */;
                        }
                    }

                    function ofStaticMethod(?int $x, ?int $y): void {
                        if (!($ok = Range::areComplete($x, $y))) {
                            /** @psalm-check-type-exact $x = int|null */;
                            /** @psalm-check-type-exact $y = int|null */;
                            return;
                        }

                        /** @psalm-check-type-exact $x = int */;
                        /** @psalm-check-type-exact $y = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callAssignedInAConditionAppliesSeveralAssertIfTrueOfOneVariable' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true int $x
                     * @psalm-assert-if-true positive-int $x
                     */
                    function isPositive(mixed $x): bool {
                        return is_int($x) && $x > 0;
                    }

                    function f(mixed $x): void {
                        if ($ok = isPositive($x)) {
                            /** @psalm-check-type-exact $x = int<1, max> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertIfTrueOfAVariableTheConditionOverwritesSaysNothingOfTheNewValue' => [
                'code' => '<?php
                    final class Node {
                        public ?int $value = null;

                        /**
                         * @psalm-assert-if-true int $value
                         * @psalm-assert-if-true int $other
                         */
                        public function next(?int $value, ?int $other): ?Node {
                            return $value !== null && $other !== null ? $this : null;
                        }
                    }

                    function ofProperty(Node $node, ?int $y): void {
                        if ($node = $node->next($node->value, $y)) {
                            $value = $node->value;
                            /** @psalm-check-type-exact $value = int|null */;
                            /** @psalm-check-type-exact $y = int */;
                        } else {
                            /** @psalm-check-type-exact $y = int|null */;
                        }
                    }

                    function chained(Node $node, ?int $y): void {
                        if ($other = $node = $node->next($node->value, $y)) {
                            $value = $node->value;
                            /** @psalm-check-type-exact $value = int|null */;
                            /** @psalm-check-type-exact $y = int */;
                        } else {
                            /** @psalm-check-type-exact $y = int|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonAssignedInAConditionDoesNotApplyEveryNegatedAssertIfFalse' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function either(?int $a, ?int $b): bool {
                        return $a !== null || $b !== null;
                    }

                    function notIdenticalToFalse(?int $x, ?int $y): void {
                        if ($ok = (either($x, $y) !== false)) {
                            /** @psalm-check-type-exact $x = int|null */;
                            /** @psalm-check-type-exact $y = int|null */;
                        } else {
                            /** @psalm-check-type-exact $x = null */;
                            /** @psalm-check-type-exact $y = null */;
                        }
                    }

                    function identicalToTrue(?int $x, ?int $y): void {
                        if ($ok = (either($x, $y) === true)) {
                            /** @psalm-check-type-exact $x = int|null */;
                            /** @psalm-check-type-exact $y = int|null */;
                        } else {
                            /** @psalm-check-type-exact $x = null */;
                            /** @psalm-check-type-exact $y = null */;
                        }
                    }',
            ],
            'comparisonAssignedInAConditionDoesNotNegateSeveralAssertIfFalseOfOneVariable' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false !null $a
                     * @psalm-assert-if-false !string $a
                     */
                    function notAnInt(int|string|null $a): bool {
                        return !is_int($a);
                    }

                    function f(int|string|null $x): void {
                        if ($ok = (notAnInt($x) !== false)) {
                            /** @psalm-check-type-exact $x = null|string */;
                        } else {
                            /** @psalm-check-type-exact $x = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonAssignedInAConditionNegatesASingleAssertIfFalse' => [
                'code' => '<?php
                    /** @psalm-assert-if-false null $a */
                    function hasValue(?int $a): bool {
                        return $a !== null;
                    }

                    function f(?int $x): void {
                        if ($ok = (hasValue($x) !== false)) {
                            /** @psalm-check-type-exact $x = int */;
                        } else {
                            /** @psalm-check-type-exact $x = null */;
                        }
                    }',
            ],
            'comparisonAssignedInAConditionWithSeveralAssertIfFalseKeepsWhereTheCallReturnedFalse' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true !null $a
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function first(?int $a, ?int $b): bool {
                        if ($a === null && $b !== null) {
                            throw new Exception();
                        }

                        return $a !== null;
                    }

                    function f(?int $x, ?int $y): void {
                        if ($ok = (first($x, $y) !== true)) {
                            /** @psalm-check-type-exact $x = null */;
                            /** @psalm-check-type-exact $y = null */;
                        } else {
                            /** @psalm-check-type-exact $x = int */;
                        }
                    }',
            ],
            'comparisonAssignedInAConditionDoesNotNegateAssertIfFalseOfSomeReceivers' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert-if-false null $a */
                        public function check(?int $a): bool {
                            return $a !== null;
                        }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-false null $a
                         * @psalm-assert-if-false null $b
                         */
                        public function check(?int $a, ?int $b = null): bool {
                            return $a !== null || $b !== null;
                        }
                    }

                    function f(A|B $o, ?int $x): void {
                        if ($ok = ($o->check($x) !== false)) {
                            /** @psalm-check-type-exact $x = int|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonWithFalseOfACallNotReturningOnlyBoolKeepsEveryAssertIfFalse' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function orFalse(?int $a, ?int $b): int|false {
                        return $a === null && $b === null ? false : 0;
                    }

                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function orNull(?int $a, ?int $b): ?bool {
                        if ($a === null && $b === null) {
                            return false;
                        }

                        return $a === null ? null : true;
                    }

                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function objectOrFalse(?int $a, ?int $b): stdClass|false {
                        return $a === null && $b === null ? false : new stdClass();
                    }

                    function identicalOfObject(?int $x, ?int $y): void {
                        if (objectOrFalse($x, $y) === false) {
                            /** @psalm-check-type-exact $x = null */;
                            /** @psalm-check-type-exact $y = null */;
                        }
                    }

                    function identical(?int $x, ?int $y): void {
                        if (orFalse($x, $y) === false) {
                            /** @psalm-check-type-exact $x = null */;
                            /** @psalm-check-type-exact $y = null */;
                        }
                    }

                    function assignedIdentical(?int $x, ?int $y): void {
                        if ($ok = (orNull($x, $y) === false)) {
                            /** @psalm-check-type-exact $x = null */;
                            /** @psalm-check-type-exact $y = null */;
                        }
                    }

                    function notIdentical(?int $x, ?int $y): void {
                        if (orFalse($x, $y) !== false) {
                            /** @psalm-check-type-exact $x = int|null */;
                            /** @psalm-check-type-exact $y = int|null */;
                        } else {
                            /** @psalm-check-type-exact $x = null */;
                            /** @psalm-check-type-exact $y = null */;
                        }
                    }

                    function assignedNotIdentical(?int $x, ?int $y): void {
                        if ($ok = (orNull($x, $y) !== false)) {
                            /** @psalm-check-type-exact $x = int|null */;
                            /** @psalm-check-type-exact $y = int|null */;
                        } else {
                            /** @psalm-check-type-exact $x = null */;
                            /** @psalm-check-type-exact $y = null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalToFalseKeepsEveryAssertIfFalseOfAConditionalArgument' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false !null $a
                     * @psalm-assert-if-false !null $b
                     */
                    function missing(?int $a, ?int $b): int|false {
                        return $a !== null && $b !== null ? false : 1;
                    }

                    function f(?int $b): void {
                        if (missing(rand(0, 1) ? 1 : null, $b) === false) {
                            /** @psalm-check-type-exact $b = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notIdenticalToFalseKeepsTheCommonAssertIfFalseOfSeveralReceivers' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert-if-false null $a */
                        public function check(?int $a): int|false {
                            return $a === null ? false : 1;
                        }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-false null $a
                         * @psalm-assert-if-false null $b
                         */
                        public function check(?int $a, ?int $b = null): int|false {
                            return $a === null && $b === null ? false : 1;
                        }
                    }

                    function f(A|B $o, ?int $x): void {
                        if ($o->check($x) !== false) {
                            /** @psalm-check-type-exact $x = int|null */;
                        } else {
                            /** @psalm-check-type-exact $x = null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'repeatedAssignmentInAConditionKeepsItsAssertions' => [
                'code' => '<?php
                    function f(?string $x): void {
                        if ($ok = $ok = is_string($x)) {
                            /** @psalm-check-type-exact $x = string */;
                        }
                    }',
            ],
            'assertIfFalseOfAVariableTheConditionOverwritesSaysNothingOfTheNewValue' => [
                'code' => '<?php
                    /**
                     * @param mixed $x
                     * @psalm-assert-if-false string $x
                     */
                    function rejects($x): bool {
                        return !is_string($x);
                    }

                    /** @param mixed $x */
                    function overwritten($x): string {
                        if (!($x = rejects($x))) {
                            return (string) $x;
                        }

                        return "";
                    }',
            ],
            'callWithSeveralAssertIfTrueComparedWithFalseAssertsThemWhereItIsNotFalse' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true string $a
                     * @psalm-assert-if-true string $b
                     */
                    function both(?string $a, ?string $b): bool {
                        return $a !== null && $b !== null;
                    }

                    function identicalToFalse(?string $a, ?string $b): string {
                        if (false === both($a, $b)) {
                            throw new Exception();
                        }

                        return $a . $b;
                    }

                    final class Builder {
                        private ?string $id = null;
                        private ?string $handles = null;

                        public function build(): string {
                            if (false === $this->isValid()) {
                                throw new Exception();
                            }

                            return $this->id . $this->handles;
                        }

                        /**
                         * @psalm-assert-if-true string $this->id
                         * @psalm-assert-if-true string $this->handles
                         */
                        private function isValid(): bool {
                            return $this->id !== null && $this->handles !== null;
                        }
                    }',
            ],
            'assertIfTrueAndIfFalseOfAUnionTypeKeepEveryMember' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-assert-if-true int|string $value
                     */
                    function isIntOrString(mixed $value): bool {
                        return is_int($value) || is_string($value);
                    }

                    /**
                     * @psalm-assert-if-false int|string $value
                     */
                    function isNotIntOrString(mixed $value): bool {
                        return !is_int($value) && !is_string($value);
                    }

                    function test(mixed $a, int|string|null $b, mixed $c): void {
                        if (isIntOrString($a)) {
                            /** @psalm-check-type-exact $a = int|string */
                        }

                        if (isIntOrString($b)) {
                            /** @psalm-check-type-exact $b = int|string */
                        } else {
                            /** @psalm-check-type-exact $b = null */
                        }

                        if (isNotIntOrString($c)) {
                            return;
                        }

                        /** @psalm-check-type-exact $c = int|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertIfTrueAndFalseKeepEveryAlternativeOfAUnion' => [
                'code' => '<?php
                    /** @psalm-assert-if-true \'a\'|\'b\' $x */
                    function isAOrB(string $x): bool {
                        return $x === "a" || $x === "b";
                    }

                    /** @psalm-assert-if-false \'a\'|\'b\' $x */
                    function isNotAOrB(string $x): bool {
                        return $x !== "a" && $x !== "b";
                    }

                    /** @var string $s */
                    $s = "";
                    /** @var string $t */
                    $t = "";

                    $ifTrue = isAOrB($s) ? $s : null;
                    $ifFalse = isNotAOrB($t) ? null : $t;',
                'assertions' => [
                    '$ifTrue===' => "'a'|'b'|null",
                    '$ifFalse===' => "'a'|'b'|null",
                ],
            ],
            'assertIfTrueUnionDoesNotIntersectUnrelatedFinalClasses' => [
                'code' => '<?php
                    interface ToOneAssociation {}
                    interface OneToOneAssociation extends ToOneAssociation {}

                    abstract class Association {
                        /**
                         * @psalm-assert-if-true OwningSide $this
                         * @psalm-assert-if-false InverseSide $this
                         */
                        final public function isOwningSide(): bool {
                            return $this instanceof OwningSide;
                        }

                        /** @psalm-assert-if-true ToOneAssociation $this */
                        final public function isToOne(): bool {
                            return $this instanceof ToOneAssociation;
                        }

                        /** @psalm-assert-if-true OneToOneOwningSide|ManyToOneAssociation $this */
                        final public function isToOneOwningSide(): bool {
                            return $this->isToOne() && $this->isOwningSide();
                        }

                        /** @psalm-assert-if-true OneToOneAssociation $this */
                        final public function isOneToOne(): bool {
                            return $this instanceof OneToOneAssociation;
                        }
                    }

                    abstract class OwningSide extends Association {}
                    abstract class InverseSide extends Association {}
                    abstract class ToOneOwningSide extends OwningSide implements ToOneAssociation {}
                    final class ManyToOneAssociation extends ToOneOwningSide {}
                    final class OneToOneOwningSide extends ToOneOwningSide implements OneToOneAssociation {}
                    final class OneToOneInverseSide extends InverseSide implements OneToOneAssociation {}
                    final class ManyToManyOwningSide extends OwningSide {}

                    /** @var ManyToOneAssociation|OneToOneOwningSide|OneToOneInverseSide|ManyToManyOwningSide $assoc */
                    $assoc = null;

                    if ($assoc->isToOne()) {
                        /** @psalm-check-type-exact $assoc = ManyToOneAssociation|OneToOneInverseSide|OneToOneOwningSide */;

                        if ($assoc->isOwningSide()) {
                            assert($assoc->isToOneOwningSide());
                            /** @psalm-check-type-exact $assoc = ManyToOneAssociation|OneToOneOwningSide */;

                            if ($assoc->isOneToOne()) {
                                /** @psalm-check-type-exact $assoc = OneToOneOwningSide */;
                            }
                        }
                    }',
                'assertions' => [],
            ],
            'assertIfTrueAndFalseKeepEveryAlternativeOfAUnionOnAProperty' => [
                'code' => '<?php
                    final class Foo {
                        public string $bar = "";

                        /** @psalm-assert-if-true \'a\'|\'b\' $this->bar */
                        public function hasAOrB(): bool {
                            return $this->bar === "a" || $this->bar === "b";
                        }

                        /** @psalm-assert-if-false \'a\'|\'b\' $this->bar */
                        public function hasNotAOrB(): bool {
                            return $this->bar !== "a" && $this->bar !== "b";
                        }
                    }

                    /** @psalm-assert-if-true \'a\'|\'b\' $foo->bar */
                    function fooHasAOrB(Foo $foo): bool {
                        return $foo->hasAOrB();
                    }

                    /** @psalm-assert-if-false \'a\'|\'b\' $foo->bar */
                    function fooHasNotAOrB(Foo $foo): bool {
                        return $foo->hasNotAOrB();
                    }

                    $one = new Foo();
                    $two = new Foo();
                    $three = new Foo();
                    $four = new Foo();

                    $viaThisTrue = $one->hasAOrB() ? $one->bar : null;
                    $viaThisFalse = $two->hasNotAOrB() ? null : $two->bar;
                    $viaArgumentTrue = fooHasAOrB($three) ? $three->bar : null;
                    $viaArgumentFalse = fooHasNotAOrB($four) ? null : $four->bar;',
                'assertions' => [
                    '$viaThisTrue===' => "'a'|'b'|null",
                    '$viaThisFalse===' => "'a'|'b'|null",
                    '$viaArgumentTrue===' => "'a'|'b'|null",
                    '$viaArgumentFalse===' => "'a'|'b'|null",
                ],
            ],
            'reflectionNamedTypeNameOfANonBuiltinTypeMaybeSelfStaticOrParent' => [
                'code' => '<?php
                    /** @var ReflectionNamedType $type */
                    $type = null;

                    $name = $type->isBuiltin() ? null : $type->getName();',
                'assertions' => [
                    '$name===' => "'parent'|'self'|'static'|class-string|null",
                ],
            ],
            'assertIfTrueSelfInATraitMeansTheClassUsingIt' => [
                'code' => '<?php
                    interface Comparable {
                        public function equals(Comparable $object): bool;
                    }

                    trait ComparableTrait {
                        /** @psalm-assert-if-true self $object */
                        public function equals(Comparable $object): bool {
                            return get_class($this) === get_class($object);
                        }
                    }

                    class Foo implements Comparable {
                        use ComparableTrait;

                        public ?string $baz = null;

                        public function update(Comparable $object): void {
                            if (!$this->equals($object)) {
                                throw new LogicException();
                            }

                            $this->baz = $object->baz;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'assertArrayKeyExistsWithNamedArgumentsNarrowsTheArrayOfItsParameter' => [
                'code' => '<?php
                    /**
                     * @param array{k?: int} $target
                     * @param array{k?: int} $other
                     * @psalm-assert array-key-exists $target[$key]
                     */
                    function check(string $key, array $target, array $other): void {}

                    /**
                     * @param array{k?: int} $target
                     * @param array{k?: int} $other
                     * @psalm-assert-if-true array-key-exists $target[$key]
                     */
                    function has(string $key, array $target, array $other): bool {
                        return array_key_exists($key, $target);
                    }

                    /**
                     * @param array{k?: int} $a
                     * @param array{k?: int} $b
                     */
                    function viaAssert(array $a, array $b): void {
                        check(key: "k", other: $b, target: $a);
                        /** @psalm-check-type-exact $a = array{k: int} */
                        /** @psalm-check-type-exact $b = array{k?: int} */
                    }

                    /**
                     * @param array{k?: int} $a
                     * @param array{k?: int} $b
                     */
                    function viaAssertIfTrue(array $a, array $b): void {
                        if (has(key: "k", other: $b, target: $a)) {
                            /** @psalm-check-type-exact $a = array{k: int} */
                            /** @psalm-check-type-exact $b = array{k?: int} */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionsWithNamedArgumentsAreAboutTheArgumentOfTheirParameter' => [
                'code' => '<?php
                    /** @psalm-assert int $target */
                    function assertInt(mixed $other, mixed $target): void {}

                    /** @psalm-assert-if-true int $target */
                    function isInt(mixed $other, mixed $target): bool {
                        return is_int($target);
                    }

                    /** @psalm-assert-if-false int $target */
                    function isNotInt(mixed $other, mixed $target): bool {
                        return !is_int($target);
                    }

                    final class Asserts {
                        /** @psalm-assert int $target */
                        public function assertInt(mixed $other, mixed $target): void {}

                        /** @psalm-assert int $target */
                        public static function assertIntStatic(mixed $other, mixed $target): void {}
                    }

                    final class AssertingConstructor {
                        /** @psalm-assert int $target */
                        public function __construct(mixed $other, mixed $target) {}
                    }

                    function viaFunction(mixed $a, mixed $b): void {
                        assertInt(target: $a, other: $b);
                        /** @psalm-check-type-exact $a = int */
                        /** @psalm-check-type-exact $b = mixed */
                    }

                    function viaIfTrue(mixed $a, mixed $b): void {
                        if (isInt(target: $a, other: $b)) {
                            /** @psalm-check-type-exact $a = int */
                            /** @psalm-check-type-exact $b = mixed */
                        }
                    }

                    function viaIfFalse(mixed $a, mixed $b): void {
                        if (!isNotInt(target: $a, other: $b)) {
                            /** @psalm-check-type-exact $a = int */
                            /** @psalm-check-type-exact $b = mixed */
                        }
                    }

                    function viaMethod(Asserts $asserts, mixed $a, mixed $b): void {
                        $asserts->assertInt(target: $a, other: $b);
                        /** @psalm-check-type-exact $a = int */
                        /** @psalm-check-type-exact $b = mixed */
                    }

                    function viaStaticMethod(mixed $a, mixed $b): void {
                        Asserts::assertIntStatic(target: $a, other: $b);
                        /** @psalm-check-type-exact $a = int */
                        /** @psalm-check-type-exact $b = mixed */
                    }

                    function viaConstructor(mixed $a, mixed $b): void {
                        new AssertingConstructor(target: $a, other: $b);
                        /** @psalm-check-type-exact $a = int */
                        /** @psalm-check-type-exact $b = mixed */
                    }

                    function positionalAfterNamed(mixed $a, mixed $b): void {
                        assertInt($b, target: $a);
                        /** @psalm-check-type-exact $a = int */
                        /** @psalm-check-type-exact $b = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOnAParameterANamedArgumentSkipsIsNotApplied' => [
                'code' => '<?php
                    /** @psalm-assert int $first */
                    function assertFirst(mixed $first = 0, mixed $second = null): void {}

                    function skipped(mixed $b): void {
                        assertFirst(second: $b);
                        /** @psalm-check-type-exact $b = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAssertionsWithNamedArgumentsAreAboutTheArgumentOfTheirParameter' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;
                    }

                    /** @psalm-assert !null $target->name */
                    function assertNamed(int $min, User $target): void {
                        if ($target->name === null || strlen($target->name) < $min) {
                            throw new InvalidArgumentException();
                        }
                    }

                    /** @psalm-assert-if-true !null $target->name */
                    function isNamed(User $other, User $target): bool {
                        return $target->name !== null && $other->name === null;
                    }

                    /** @psalm-assert-if-false !null $target->name */
                    function isAnonymous(User $other, User $target): bool {
                        return $target->name === null || $other->name !== null;
                    }

                    final class Asserts {
                        /** @psalm-assert-if-true !null $target->name */
                        public function isNamed(User $other, User $target): bool {
                            return $target->name !== null && $other->name === null;
                        }

                        /** @psalm-assert-if-true !null $target->name */
                        public static function isNamedStatic(User $other, User $target): bool {
                            return $target->name !== null && $other->name === null;
                        }
                    }

                    final class AssertingConstructor {
                        /** @psalm-assert !null $target->name */
                        public function __construct(int $min, User $target) {
                            if ($target->name === null || strlen($target->name) < $min) {
                                throw new InvalidArgumentException();
                            }
                        }
                    }

                    function viaFunction(User $a, int $n): void {
                        assertNamed(target: $a, min: $n);
                        /** @psalm-check-type-exact $a->name = string */
                    }

                    function viaIfTrue(User $a, User $b): void {
                        if (isNamed(target: $a, other: $b)) {
                            /** @psalm-check-type-exact $a->name = string */
                        }
                    }

                    function viaIfFalse(User $a, User $b): void {
                        if (!isAnonymous(target: $a, other: $b)) {
                            /** @psalm-check-type-exact $a->name = string */
                        }
                    }

                    function viaMethod(Asserts $asserts, User $a, User $b): void {
                        if ($asserts->isNamed(target: $a, other: $b)) {
                            /** @psalm-check-type-exact $a->name = string */
                        }
                    }

                    function viaStaticMethod(User $a, User $b): void {
                        if (Asserts::isNamedStatic(target: $a, other: $b)) {
                            /** @psalm-check-type-exact $a->name = string */
                        }
                    }

                    function viaConstructor(User $a, int $n): void {
                        new AssertingConstructor(target: $a, min: $n);
                        /** @psalm-check-type-exact $a->name = string */
                    }

                    function positionalAfterNamed(User $a, User $b): void {
                        if (isNamed($b, target: $a)) {
                            /** @psalm-check-type-exact $a->name = string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAssertionOnAParameterANamedArgumentSkipsIsNotApplied' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;
                    }

                    /** @psalm-assert-if-true !null $other->name */
                    function otherNamed(User $user, ?User $other = null): bool {
                        return $other !== null && $other->name !== null && $user->name !== null;
                    }

                    function skipped(User $a): void {
                        if (otherNamed(user: $a)) {
                            echo "named";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodAssertionWithNamedArgumentsIsAboutTheArgumentOfItsParameter' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class B {
                        public function get(): ?string { return null; }
                    }

                    /** @psalm-immutable */
                    class A {
                        public function __construct(public B $b) {}
                    }

                    /** @psalm-assert !null $a->b->get() */
                    function assertGets(A $a, A $other): void {}

                    function f(A $x, A $y): int {
                        assertGets(other: $y, a: $x);

                        return strlen($x->b->get());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOnAParameterOfAnUnpackedArgumentSaysNothingOfTheArray' => [
                'code' => '<?php
                    class A {
                        public ?string $name = null;
                    }

                    /** @psalm-assert int $value */
                    function assertInt(mixed $value): void {}

                    /** @psalm-assert-if-true int $value */
                    function isInt(mixed $value): bool { return is_int($value); }

                    /** @psalm-assert !null $a->name */
                    function assertNamed(int $i, A $a): void {}

                    /** @psalm-assert string $last */
                    function assertLastIsString(int $i, mixed $j, mixed $last): void {}

                    /** @param list<int> $args */
                    function f(array $args): int {
                        assertInt(...$args);

                        return count($args);
                    }

                    /** @param list<int> $args */
                    function g(array $args): int {
                        return isInt(...$args) ? count($args) : 0;
                    }

                    /** @param array{A} $args */
                    function h(array $args): A {
                        assertNamed(1, ...$args);

                        return $args[0];
                    }

                    /** @param array{int, int} $args */
                    function i(array $args, mixed $last): string {
                        assertLastIsString(...$args, last: $last);

                        return $last;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertArrayKeyExistsOfAnArgumentOffsetNarrowsTheArray' => [
                'code' => '<?php
                    /** @psalm-assert array-key-exists $array[$key] */
                    function check(string $key, array $array): void {}

                    /** @psalm-assert-if-true array-key-exists $array[$key] */
                    function has(string $key, array $array): bool {
                        return array_key_exists($key, $array);
                    }

                    /** @psalm-assert-if-false array-key-exists $array[$key] */
                    function missing(string $key, array $array): bool {
                        return !array_key_exists($key, $array);
                    }

                    /** @var array<array-key, mixed> $a */
                    $a = [];
                    /** @var array<array-key, mixed> $b */
                    $b = [];
                    /** @var array<array-key, mixed> $c */
                    $c = [];
                    /** @var array<array-key, mixed> $d */
                    $d = [];

                    check("k", $a);
                    $afterCheck = $a;
                    $ifTrue = has("k", $b) ? $b : null;
                    $ifFalse = missing("k", $c) ? null : $c;
                    check(uniqid(), $d);
                    $unknownKey = $d;',
                'assertions' => [
                    '$afterCheck' => 'array{k: mixed, ...<array-key, mixed>}',
                    '$ifTrue' => 'array{k: mixed, ...<array-key, mixed>}|null',
                    '$ifFalse' => 'array{k: mixed, ...<array-key, mixed>}|null',
                    '$unknownKey' => 'array<array-key, mixed>',
                ],
            ],
            'assertIfFalseOfAUnionOfAnArgumentOffsetNarrowsTheOffsetWhereTheCallIsTrue' => [
                'code' => '<?php
                    /** @psalm-assert-if-false int|string $array[$key] */
                    function other(array $array, string $key): bool {
                        return !is_int($array[$key]) && !is_string($array[$key]);
                    }

                    /** @param array{k: int|string|float} $a */
                    function f(array $a): void {
                        if (other($a, "k")) {
                            /** @psalm-check-type-exact $a = array{k: float} */
                        } else {
                            /** @psalm-check-type-exact $a = array{k: int|string} */
                        }
                        if (other($a, "k") === true) {
                            /** @psalm-check-type-exact $a = array{k: float} */
                        }
                        if (($b = other($a, "k")) === true) {
                            /** @psalm-check-type-exact $a = array{k: float} */
                        }
                    }',
            ],
            'assertArrayKeyExistsOfAMethodArgumentOffset' => [
                'code' => '<?php
                    final class Asserter {
                        /** @psalm-assert array-key-exists $array[$key] */
                        public function check(array $array, string $key): void {}

                        /** @psalm-assert array-key-exists $array[$key] */
                        public static function checkStatic(string $key, array $array): void {}
                    }

                    /** @var array<array-key, mixed> $a */
                    $a = [];
                    /** @var array<array-key, mixed> $b */
                    $b = [];

                    (new Asserter())->check($a, "k");
                    Asserter::checkStatic("j", $b);
                    $first = $a;
                    $second = $b;',
                'assertions' => [
                    '$first' => 'array{k: mixed, ...<array-key, mixed>}',
                    '$second' => 'array{j: mixed, ...<array-key, mixed>}',
                ],
            ],
            'staticInAnAssertionKeepsTheTemplateArgumentsOfTheReceiver' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @psalm-assert-if-true static $other */
                        public function same(object $other): bool {
                            return $other::class === static::class;
                        }
                    }

                    /** @param Box<int> $box */
                    function check(Box $box, object $other): void {
                        if ($box->same($other)) {
                            /** @psalm-check-type-exact $other = Box<int> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticWithTemplateArgumentsInAnAssertion' => [
                'code' => '<?php
                    /** @template T of int */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public int $value) {}

                        /** @psalm-assert-if-true static<T> $other */
                        public function same(object $other): bool {
                            return $other instanceof static && $other->value === $this->value;
                        }
                    }

                    /** @template T of int */
                    trait Sameness {
                        /** @psalm-assert-if-true static<T> $other */
                        public function sameAs(object $other): bool {
                            return $other instanceof static;
                        }
                    }

                    /** @template T of int */
                    final class Counter {
                        /** @use Sameness<T> */
                        use Sameness;
                    }

                    /** @param Box<1> $box */
                    function checkBox(Box $box, object $other): void {
                        if ($box->same($other)) {
                            /** @psalm-check-type-exact $other = Box<1> */;
                        }
                    }

                    /** @param Counter<1> $counter */
                    function checkCounter(Counter $counter, object $other): void {
                        if ($counter->sameAs($other)) {
                            /** @psalm-check-type-exact $other = Counter<1> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticInAnAssertionOfAStaticCallIsTheClassItNames' => [
                'code' => '<?php
                    abstract class Model {
                        /** @psalm-assert-if-true static $x */
                        public static function is(object $x): bool {
                            return $x instanceof static;
                        }

                        /** @psalm-assert-if-false static $x */
                        public static function isNot(object $x): bool {
                            return !$x instanceof static;
                        }

                        /** @psalm-assert static $x */
                        public static function mustBe(object $x): void {
                            if (!$x instanceof static) {
                                throw new Exception();
                            }
                        }
                    }

                    final class User extends Model {
                        public string $name = "";
                    }

                    function ifTrue(object $o): string {
                        if (User::is($o)) {
                            /** @psalm-check-type-exact $o = User */;
                            return $o->name;
                        }

                        return "";
                    }

                    function ifFalse(object $o): string {
                        if (User::isNot($o)) {
                            return "";
                        }

                        /** @psalm-check-type-exact $o = User */;
                        return $o->name;
                    }

                    function always(object $o): string {
                        User::mustBe($o);
                        /** @psalm-check-type-exact $o = User */;
                        return $o->name;
                    }',
            ],
            'staticInAnAssertionOfAForwardingStaticCallIsTheCallersStatic' => [
                'code' => '<?php
                    abstract class Model {
                        /** @psalm-assert-if-true static $x */
                        public static function is(object $x): bool {
                            return $x instanceof static;
                        }

                        /** @psalm-assert static $x */
                        public static function mustBe(object $x): void {
                            if (!$x instanceof static) {
                                throw new Exception();
                            }
                        }

                        /** @return static|null */
                        public static function fromSelf(object $o): ?Model {
                            if (self::is($o)) {
                                return $o;
                            }

                            return null;
                        }

                        /** @return static|null */
                        public static function fromStatic(object $o): ?Model {
                            if (static::is($o)) {
                                return $o;
                            }

                            return null;
                        }

                        /** @return static */
                        public static function always(object $o): Model {
                            static::mustBe($o);
                            return $o;
                        }
                    }

                    class User extends Model {
                        /** @return static|null */
                        public static function fromParent(object $o): ?User {
                            if (parent::is($o)) {
                                return $o;
                            }

                            return null;
                        }
                    }

                    final class Admin extends User {
                        public static function fromParentOfAFinalClass(object $o): ?Admin {
                            if (parent::is($o)) {
                                /** @psalm-check-type-exact $o = Admin */;
                                return $o;
                            }

                            return null;
                        }
                    }',
            ],
            'staticInAnAssertOfAnInstanceCallIsTheTypeOfTheObject' => [
                'code' => '<?php
                    abstract class Model {
                        /** @psalm-assert static $x */
                        public function mustBe(object $x): void {
                            if (!$x instanceof static) {
                                throw new Exception();
                            }
                        }

                        public function onThis(object $o): void {
                            $this->mustBe($o);
                            /** @psalm-check-type-exact $o = Model&static */;
                        }
                    }

                    final class User extends Model {}

                    function onAFinalClass(User $u, object $o): void {
                        $u->mustBe($o);
                        /** @psalm-check-type-exact $o = User */;
                    }

                    function onAnAbstractClass(Model $m, object $o): void {
                        $m->mustBe($o);
                        /** @psalm-check-type-exact $o = Model&static */;
                    }',
            ],
            'staticInAnAssertionOnAnObjectThatMayBeOfASubclassIsNotNegated' => [
                'code' => '<?php
                    class User {
                        /** @psalm-assert-if-true static $x */
                        public static function is(object $x): bool {
                            return $x instanceof static;
                        }

                        /** @psalm-assert-if-true static $x */
                        public function same(object $x): bool {
                            return $x instanceof static;
                        }
                    }

                    final class Admin extends User {}

                    final class Other {}

                    function onTheClassOfAnObject(User $u, User|Other $o): void {
                        if ($u::is($o)) {
                            /** @psalm-check-type-exact $o = User&static */;
                        } else {
                            /** @psalm-check-type-exact $o = Other|User */;
                        }
                    }

                    /** @param class-string<User> $class */
                    function onAClassString(string $class, User|Other $o): void {
                        if ($class::is($o)) {
                            /** @psalm-check-type-exact $o = User&static */;
                        } else {
                            /** @psalm-check-type-exact $o = Other|User */;
                        }
                    }

                    function onAnObject(User $u, User|Other $o): void {
                        if ($u->same($o)) {
                            /** @psalm-check-type-exact $o = User&static */;
                        } else {
                            /** @psalm-check-type-exact $o = Other|User */;
                        }
                    }

                    function onAnObjectOfAFinalClass(Admin $a, Admin|Other $o): void {
                        if ($a->same($o)) {
                            /** @psalm-check-type-exact $o = Admin */;
                        } else {
                            /** @psalm-check-type-exact $o = Other */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticInAnAssertionOfAStaticCallOnAClassStringOfATemplateIsTheTemplate' => [
                'code' => '<?php
                    class Model {
                        /** @psalm-assert-if-true static $x */
                        public static function is(object $x): bool {
                            return $x instanceof static;
                        }

                        /** @psalm-assert static $x */
                        public static function mustBe(object $x): void {
                            if (!$x instanceof static) {
                                throw new Exception();
                            }
                        }
                    }

                    /**
                     * @template T of Model
                     * @param class-string<T> $class
                     * @return T
                     */
                    function ifTrue(string $class, object $o): Model {
                        if ($class::is($o)) {
                            return $o;
                        }

                        throw new Exception();
                    }

                    /**
                     * @template T of Model
                     * @param class-string<T> $class
                     * @return T
                     */
                    function always(string $class, object $o): Model {
                        $class::mustBe($o);
                        return $o;
                    }',
            ],
            'staticInAnAssertOfAConstructorIsTheClassInstantiated' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Box {
                        /** @psalm-assert static $x */
                        public function __construct(object $x) {
                            if (!$x instanceof static) {
                                throw new Exception();
                            }
                        }

                        public static function make(object $o): void {
                            new static($o);
                            /** @psalm-check-type-exact $o = Box&static */;
                        }
                    }

                    final class SubBox extends Box {}

                    function onAFinalClass(object $o): void {
                        new SubBox($o);
                        /** @psalm-check-type-exact $o = SubBox */;
                    }

                    function onAClass(object $o): void {
                        new Box($o);
                        /** @psalm-check-type-exact $o = Box */;
                    }',
            ],
            'negatedAssertIfTrueOfALiteralStringKeepsTheString' => [
                'code' => '<?php
                    /** @psalm-assert-if-true literal-string $s */
                    function isKnown(mixed $s): bool {
                        return in_array($s, ["a", "b"], true);
                    }

                    function check(string $s): void {
                        if (isKnown($s)) {
                            /** @psalm-check-type-exact $s = literal-string */
                            return;
                        }

                        /** @psalm-check-type-exact $s = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticInAnAssertionOfAStaticMethodOfAGenericClassKeepsTheTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @psalm-assert-if-true static $value */
                        public static function is(mixed $value): bool {
                            return $value instanceof static;
                        }
                    }

                    /**
                     * @param Box<int>|string $value
                     * @return Box<int>|null
                     */
                    function boxOrNull($value): ?Box {
                        if (Box::is($value)) {
                            return $value;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticWithTypeArgumentsInAnAssertionTakesThemOnlyOnAClassWithTemplates' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @psalm-assert-if-true static<int> $value */
                        public function isIntBox(mixed $value): bool {
                            return $value instanceof static;
                        }

                        /** @psalm-assert-if-true static<int> $value */
                        public static function isAnIntBox(mixed $value): bool {
                            return $value instanceof static;
                        }
                    }

                    /** @return Box<int>|null */
                    function intBox(mixed $value): ?Box {
                        if (Box::isAnIntBox($value)) {
                            return $value;
                        }

                        return null;
                    }

                    /** @extends Box<int> */
                    class IntBox extends Box {
                        public function same(mixed $value): static {
                            if ($this->isIntBox($value)) {
                                return $value;
                            }

                            throw new Exception();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticATemplateOfAnAssertionIsBoundToIsTheCallers' => [
                'code' => '<?php
                    final class Guard {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $value
                         */
                        public static function isInstanceOf(string $class, mixed $value): bool {
                            return $value instanceof $class;
                        }

                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $value
                         */
                        public function isAnInstanceOf(string $class, mixed $value): bool {
                            return $value instanceof $class;
                        }
                    }

                    class Caller {
                        public function viaStatic(mixed $value): ?static {
                            if (Guard::isInstanceOf(static::class, $value)) {
                                return $value;
                            }

                            return null;
                        }

                        public function viaInstance(Guard $guard, mixed $value): ?static {
                            if ($guard->isAnInstanceOf(static::class, $value)) {
                                return $value;
                            }

                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticInAnAssertionKeepsWhatItIsIntersectedWith' => [
                'code' => '<?php
                    interface Marker {
                        public function mark(): void;
                    }

                    class Shape {
                        /** @psalm-assert-if-true static&Marker $value */
                        public static function isMarked(mixed $value): bool {
                            return $value instanceof static && $value instanceof Marker;
                        }

                        /** @psalm-assert-if-true static&Marker $value */
                        public function isAlsoMarked(mixed $value): bool {
                            return $value instanceof static && $value instanceof Marker;
                        }
                    }

                    function viaStatic(mixed $value): void {
                        if (Shape::isMarked($value)) {
                            $value->mark();
                        }
                    }

                    function viaInstance(Shape $shape, mixed $value): void {
                        if ($shape->isAlsoMarked($value)) {
                            $value->mark();
                        }
                    }

                    /**
                     * @template T of Shape
                     * @param T $shape
                     */
                    function viaTemplate(Shape $shape, mixed $value): void {
                        if ($shape->isAlsoMarked($value)) {
                            $value->mark();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticInAnAssertionOfAnInheritedMethodIsTheCalledClass' => [
                'code' => '<?php
                    interface Comparable {
                        /** @psalm-assert-if-true static $object */
                        public function equals(Comparable $object): bool;

                        /** @psalm-assert-if-false static $object */
                        public function differs(Comparable $object): bool;

                        /** @psalm-assert static $object */
                        public function mustEqual(Comparable $object): void;
                    }

                    final class Money implements Comparable {
                        public int $amount = 0;

                        public function equals(Comparable $object): bool {
                            return $object instanceof self && $object->amount === $this->amount;
                        }

                        public function differs(Comparable $object): bool {
                            return !$this->equals($object);
                        }

                        public function mustEqual(Comparable $object): void {
                        }

                        public function ifTrue(Comparable $object): int {
                            if ($this->equals($object)) {
                                return $object->amount;
                            }

                            return 0;
                        }

                        public function ifFalse(Comparable $object): int {
                            if ($this->differs($object)) {
                                return 0;
                            }

                            return $object->amount;
                        }

                        public function always(Comparable $object): int {
                            $this->mustEqual($object);

                            return $object->amount;
                        }
                    }',
            ],
            'negatedAssertIfTrueOfALowercaseStringKeepsTheString' => [
                'code' => '<?php
                    /** @psalm-assert-if-true lowercase-string $s */
                    function isLower(mixed $s): bool {
                        return is_string($s) && $s === strtolower($s);
                    }

                    function check(string $s): void {
                        if (isLower($s)) {
                            /** @psalm-check-type-exact $s = lowercase-string */
                            return;
                        }

                        /** @psalm-check-type-exact $s = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionAboutAPropertyOfAnObjectShapeArgument' => [
                'code' => '<?php
                    /**
                     * @param object{hasFoo: bool} $obj
                     * @psalm-assert-if-true true $obj->hasFoo
                     */
                    function validate(object $obj): bool {
                        return $obj->hasFoo;
                    }

                    /** @var object{hasFoo: bool} $shape */
                    $shape = (object) ["hasFoo" => true];

                    if (validate($shape)) {
                        echo "valid";
                    }',
            ],
            'assertionAboutAPropertyOfANonVariableArgument' => [
                'code' => '<?php
                    final class HasP {
                        public ?string $p = null;
                    }

                    /**
                     * @psalm-assert-if-true !null $h->p
                     */
                    function hasP(HasP $h): bool { return $h->p !== null; }

                    if (hasP(new HasP())) {}',
            ],
            'assertionAboutAPropertyOfAnArgumentThatIsNotAVariableOrIsNotPassed' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;
                    }

                    /** @psalm-assert-if-true !null $user->name */
                    function hasName(?User $user = null): bool {
                        return $user !== null && $user->name !== null;
                    }

                    /** @psalm-assert-if-false !null $user->name */
                    function hasNoName(?User $user = null): bool {
                        return $user === null || $user->name === null;
                    }

                    /** @psalm-assert !null $user->name */
                    function assertName(?User $user = null): void {
                        if ($user === null || $user->name === null) {
                            throw new RuntimeException("no name");
                        }
                    }

                    function loadUser(): User {
                        return new User();
                    }

                    function f(bool $flag, User $a, User $b, User $c, User $d): void {
                        if (hasName(loadUser()) || hasName($flag ? $a : $b) || hasName(new User()) || hasName()) {
                            echo "named";
                        }

                        if (!hasNoName(loadUser()) || !hasNoName()) {
                            echo "named";
                        }

                        assertName(loadUser());
                        assertName();

                        if (hasName($a)) {
                            echo strlen($a->name);
                        }

                        if (!hasNoName($c)) {
                            echo strlen($c->name);
                        }

                        assertName($d);
                        echo strlen($d->name);
                    }',
            ],
            'assertKeyOfAClassConstantNarrowsToItsKeys' => [
                'code' => '<?php
                    final class OwnerTypes {
                        public const ALLOWED = ["organization" => true, "prof" => true];
                    }

                    /** @psalm-assert key-of<OwnerTypes::ALLOWED> $type */
                    function assertOwnerType(string $type): void {
                        if (!array_key_exists($type, OwnerTypes::ALLOWED)) {
                            throw new InvalidArgumentException("unknown owner type");
                        }
                    }

                    function getOwnerType(): string {
                        return "";
                    }

                    $type = getOwnerType();
                    assertOwnerType($type);',
                'assertions' => [
                    '$type===' => "'organization'|'prof'",
                ],
            ],
            'assertTemplateBoundToAUnionNarrowsToIt' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $expected
                     * @psalm-assert T $actual
                     */
                    function assertSame(string $expected, string $actual): void {}

                    /** @var "a"|"b" $expected */
                    $expected = rand(0, 1) ? "a" : "b";
                    function getActual(): string {
                        return "";
                    }

                    $actual = getActual();
                    assertSame($expected, $actual);',
                'assertions' => [
                    '$actual===' => "'a'|'b'",
                ],
            ],
            'assertedTemplateThatStandsForItsBoundNarrowsToIt' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    /**
                     * @template T of Foo
                     * @param class-string<T> $class
                     * @psalm-assert T $value
                     */
                    function assertIs(mixed $value, string $class): void {}

                    /**
                     * @template T of Foo
                     * @param class-string<T> $class
                     * @psalm-assert T|null $value
                     */
                    function assertIsOrNull(mixed $value, string $class): void {}

                    /**
                     * @template T
                     * @param T $other
                     * @psalm-assert T|null $value
                     */
                    function assertIsLikeOrNull(mixed $value, mixed $other): void {}

                    /**
                     * @template T of Foo
                     * @param T $other
                     * @psalm-assert !T $value
                     */
                    function assertIsNotLike(mixed $value, object $other): void {}

                    function getMixed(): mixed { return 1; }
                    function getFooOrBarOrNull(): Foo|Bar|null { return null; }

                    /** @var mixed $is */
                    $is = getMixed();
                    assertIs($is, Foo::class);

                    /** @var mixed $isOrNull */
                    $isOrNull = getMixed();
                    assertIsOrNull($isOrNull, Foo::class);

                    $isOneOrNull = getFooOrBarOrNull();
                    assertIsOrNull($isOneOrNull, Foo::class);

                    $isLikeOrNull = getFooOrBarOrNull();
                    assertIsLikeOrNull($isLikeOrNull, getMixed());

                    $isNotLike = getFooOrBarOrNull();
                    assertIsNotLike($isNotLike, new Foo());',
                'assertions' => [
                    '$is===' => 'Foo',
                    '$isOrNull===' => 'Foo|null',
                    '$isOneOrNull===' => 'Foo|null',
                    '$isLikeOrNull===' => 'Bar|Foo|null',
                    '$isNotLike===' => 'Bar|Foo|null',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
                'php_version' => '8.0',
            ],
            'assertedTemplateThatStandsForItsBoundIsNotRedundantOnAnUnknownClass' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template T of object
                     * @param class-string<T> $class
                     * @psalm-assert T $value
                     */
                    function assertIs(mixed $value, string $class): void {}

                    /** @param class-string $class */
                    function f(Foo $foo, string $class): Foo {
                        assertIs($foo, $class);

                        return $foo;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertedTemplateThatStandsForItsBoundIsNotRedundantOnAValueOfItsBound' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template T of object
                     * @param class-string<T>|T $class
                     * @psalm-assert T $value
                     */
                    function assertIs(mixed $value, string|object $class): void {}

                    /** @template T of Foo */
                    class Handler {
                        /** @psalm-assert T $foo */
                        public function assertSupports(Foo $foo): void {}
                    }

                    function f(Foo $foo, object $object, Handler $handler): Foo {
                        assertIs($foo, $object);
                        $handler->assertSupports($foo);

                        return $foo;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'everyAssertionOfACallOnTheSameVariableIsKept' => [
                'code' => '<?php
                    /**
                     * @psalm-assert string $a
                     * @psalm-assert true $b
                     */
                    function stringThenTrue(mixed $a, bool $b): void {}

                    /**
                     * @psalm-assert true $a
                     * @psalm-assert true $b
                     */
                    function bothTrue(bool $a, bool $b): void {}

                    /** @return int|string|null */
                    function get() { return rand(0, 1) ? 1 : (rand(0, 1) ? "a" : null); }

                    $string = get();
                    stringThenTrue($string, $string !== "");

                    $first = get();
                    bothTrue($first !== null, is_string($first) || $first === null);

                    $last = get();
                    bothTrue(is_string($last) || $last === null, $last !== null);',
                'assertions' => [
                    '$string===' => 'non-empty-string',
                    '$first===' => 'string',
                    '$last===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionsAreAboutTheStaticPropertyNamedWithSelf' => [
                'code' => '<?php
                    namespace App;

                    class User {
                        public ?string $name = null;
                    }

                    class Loader {
                        public ?string $file = null;

                        /** @psalm-assert !null $this->file */
                        public function load(): void {}
                    }

                    /** @psalm-assert !null $value */
                    function assertNotNull(mixed $value): void {}

                    /** @psalm-assert !null $user->name */
                    function assertNamed(User $user): void {}

                    /** @psalm-assert-if-true !null $user->name */
                    function isNamed(User $user): bool { return $user->name !== null; }

                    /** @psalm-assert string $context["key"] */
                    function assertHasKey(array $context): void {}

                    trait Lengths {
                        public static ?string $text = null;

                        public static function lengthOfText(): int {
                            assertNotNull(self::$text);

                            return strlen(self::$text);
                        }
                    }

                    class A {
                        use Lengths;

                        public static ?string $value = null;
                        public static User $user;
                        public static Loader $loader;
                        public static array $context = [];

                        public static function lengthOfValue(): int {
                            assertNotNull(self::$value);

                            return strlen(self::$value);
                        }

                        public static function lengthOfName(): int {
                            assertNamed(self::$user);

                            return strlen(self::$user->name);
                        }

                        public static function lengthOfNameIfNamed(): int {
                            return isNamed(self::$user) ? strlen(self::$user->name) : 0;
                        }

                        public static function lengthOfKey(): int {
                            assertHasKey(self::$context);

                            return strlen(self::$context["key"]);
                        }

                        public static function lengthOfFile(): int {
                            self::$loader->load();

                            return strlen(self::$loader->file);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '8.0',
            ],
            'assertKeyOfAClassConstantOnAPropertyNotFetchedYetNarrowsToItsKeys' => [
                'code' => '<?php
                    final class OwnerTypes {
                        public const ALLOWED = ["organization" => true, "prof" => true];
                    }

                    final class Owner {
                        public function __construct(public string $type) {}

                        /** @psalm-assert key-of<OwnerTypes::ALLOWED> $this->type */
                        public function assertKnownType(): void {
                            if (!array_key_exists($this->type, OwnerTypes::ALLOWED)) {
                                throw new InvalidArgumentException("unknown owner type");
                            }
                        }
                    }

                    function ownerType(Owner $owner): void {
                        $owner->assertKnownType();
                        /** @psalm-check-type-exact $owner->type = \'organization\'|\'prof\' */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implicitAssertInstanceOfB' => [
                'code' => '<?php
                    namespace Bar;

                    class A {}
                    class B extends A {
                        public function foo(): void {}
                    }

                    function assertInstanceOfB(A $var): void {
                        if (!$var instanceof B) {
                            throw new \Exception();
                        }
                    }

                    function takesA(A $a): void {
                        assertInstanceOfB($a);
                        $a->foo();
                    }',
            ],
            'implicitAssertEqualsNull' => [
                'code' => '<?php
                    function takesInt(int $int): void { echo $int; }

                    function getIntOrNull(): ?int {
                        return rand(0,1) === 0 ? null : 1;
                    }

                    /** @param mixed $value */
                    function assertNotNull($value): void {
                        if (null === $value) {
                            throw new Exception();
                        }
                    }

                    $value = getIntOrNull();
                    assertNotNull($value);
                    takesInt($value);',
            ],
            'dropInReplacementForAssert' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @param mixed $_b
                     * @psalm-assert !falsy $_b
                     */
                    function myAssert($_b) : void {
                        if (!$_b) {
                            throw new \Exception("bad");
                        }
                    }

                    function bar(?string $s) : string {
                        myAssert($s !== null);
                        return $s;
                    }',
            ],
            'dropInReplacementForAntiAssert' => [
                'code' => '<?php
                    /**
                     * @param mixed $foo
                     * @psalm-assert falsy $foo
                     */
                    function abort_if($foo): void
                    {
                        if ($foo) {
                            throw new \RuntimeException();
                        }
                    }

                    /**
                     * @param string|null $foo
                     */
                    function removeNullable($foo): string
                    {
                        abort_if(is_null($foo));
                        return $foo;
                    }',
            ],
            'sortOfReplacementForAssert' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @param mixed $_b
                     * @psalm-assert true $_b
                     */
                    function myAssert($_b) : void {
                        if ($_b !== true) {
                            throw new \Exception("bad");
                        }
                    }

                    function bar(?string $s) : string {
                        myAssert($s !== null);
                        return $s;
                    }',
            ],
            'implicitAssertInstanceOfInterface' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public function bar() : void {}
                    }
                    interface I {
                        public function foo(): void;
                    }
                    class B extends A implements I {
                        public function foo(): void {}
                    }

                    function assertInstanceOfI(A $var): void {
                        if (!$var instanceof I) {
                            throw new \Exception();
                        }
                    }

                    function takesA(A $a): void {
                        assertInstanceOfI($a);
                        $a->bar();
                        $a->foo();
                    }',
            ],
            'implicitAssertInstanceOfMultipleInterfaces' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public function bar() : void {}
                    }
                    interface I1 {
                        public function foo1(): void;
                    }
                    interface I2 {
                        public function foo2(): void;
                    }
                    class B extends A implements I1, I2 {
                        public function foo1(): void {}
                        public function foo2(): void {}
                    }

                    function assertInstanceOfInterfaces(A $var): void {
                        if (!$var instanceof I1 || !$var instanceof I2) {
                            throw new \Exception();
                        }
                    }

                    function takesA(A $a): void {
                        assertInstanceOfInterfaces($a);
                        $a->bar();
                        $a->foo1();
                    }',
            ],
            'implicitAssertInstanceOfBInClassMethod' => [
                'code' => '<?php
                    namespace Bar;

                    class A {}
                    class B extends A {
                        public function foo(): void {}
                    }

                    class C {
                        private function assertInstanceOfB(A $var): void {
                            if (!$var instanceof B) {
                                throw new \Exception();
                            }
                        }

                        private function takesA(A $a): void {
                            $this->assertInstanceOfB($a);
                            $a->foo();
                        }
                    }',
            ],
            'implicitAssertPropertyNotNull' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public function foo(): void {}
                    }

                    class B {
                        /** @var A|null */
                        public $a;

                        private function assertNotNullProperty(): void {
                            if (!$this->a) {
                                throw new \Exception();
                            }
                        }

                        public function takesA(A $a): void {
                            $this->assertNotNullProperty();
                            $a->foo();
                        }
                    }',
            ],
            'implicitAssertWithoutRedundantCondition' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @param mixed $data
                     * @throws \Exception
                     */
                    function assertIsLongString($data): void {
                        if (!\is_string($data)) {
                            throw new \Exception;
                        }
                        if (strlen($data) < 100) {
                            throw new \Exception;
                        }
                    }

                    /**
                     * @throws \Exception
                     */
                    function f(string $s): void {
                        assertIsLongString($s);
                    }',
            ],
            'inferredAssertionsNextToAConditionThatProvesNothing' => [
                'code' => '<?php
                    function assertBefore(?string $a, ?int $b, ?int $c): void {
                        if ($a === null) {
                            throw new Exception();
                        }
                        if ($b === null && $c === null) {
                            throw new Exception();
                        }
                    }

                    function assertAfter(?string $a, ?int $b, ?int $c): void {
                        if ($b === null && $c === null) {
                            throw new Exception();
                        }
                        if ($a === null) {
                            throw new Exception();
                        }
                    }

                    function assertNextToAUnion(?string $a, ?int $b, ?int $c): void {
                        if ($a === null) {
                            throw new Exception();
                        }
                        if ($b !== 1 && $b !== 2) {
                            throw new Exception();
                        }
                        if ($c === null) {
                            throw new Exception();
                        }
                    }

                    function before(?string $a): string {
                        assertBefore($a, 1, 2);
                        return $a;
                    }

                    function after(?string $a): string {
                        assertAfter($a, 1, 2);
                        return $a;
                    }

                    /** @return array{string, int} */
                    function nextToAUnion(?string $a, ?int $b, ?int $c): array {
                        assertNextToAUnion($a, $b, $c);
                        return [$a, $c];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferredAssertionsOfPropertiesAndReferences' => [
                'code' => '<?php
                    final class A {
                        private ?string $b = null;
                        private ?string $c = null;

                        private function assertAll(?int &$d, ?int $e): void {
                            if ($this->b === null) {
                                throw new Exception();
                            } elseif ($d === null) {
                                throw new Exception();
                            }
                            if (($e = $this->c) === null) {
                                throw new Exception();
                            }
                        }

                        /** @return array{string, int} */
                        public function run(?int $d): array {
                            $this->assertAll($d, 1);
                            return [$this->b, $d];
                        }
                    }',
            ],
            'inferredAssertionBeforeAComment' => [
                'code' => '<?php
                    function assertCommented(?int $a): void {
                        if ($a === null) {
                            throw new Exception();
                        }
                        // checked
                    }

                    function commented(?int $a): int {
                        assertCommented($a);
                        return $a;
                    }',
            ],
            'inferredAssertionOfAnIfWithOtherBranches' => [
                'code' => '<?php
                    function assertFirst(?int $a, ?int $b): void {
                        if ($a === null) {
                            throw new Exception();
                        } elseif ($a === 0) {
                            throw new Exception();
                        }
                        if ($b === null) {
                            throw new Exception();
                        } else {
                            echo $b;
                        }
                    }

                    /** @return array{int, int} */
                    function first(?int $a, ?int $b): array {
                        assertFirst($a, $b);
                        return [$a, $b];
                    }',
            ],
            'inferredAssertionsAroundABranchThatGoesOn' => [
                'code' => '<?php
                    function assertBoth(?int $a, ?int $b, ?int $c): void {
                        if ($a === null) {
                            throw new Exception();
                        } else {
                            echo serialize($b);
                        }
                        if ($b === null) {
                            throw new Exception();
                        } elseif ($b === 2) {
                            echo $b;
                        }
                        if ($c === null) {
                            throw new Exception();
                        }
                    }

                    /** @return array{int, int, int} */
                    function both(?int $a, ?int $b, ?int $c): array {
                        assertBoth($a, $b, $c);
                        return [$a, $b, $c];
                    }

                    final class A {
                        private ?string $b = null;

                        private function assertOpen(?int &$c): void {
                            if ($this->b === null || $c === null) {
                                throw new Exception();
                            } elseif ($c === 2) {
                                return;
                            } else {
                                echo "x";
                            }
                        }

                        /** @return array{string, int} */
                        public function run(?int $c): array {
                            $this->assertOpen($c);
                            return [$this->b, $c];
                        }
                    }',
            ],
            'inferredAssertionNextToAClosureWithItsOwnVariableOfThatName' => [
                'code' => '<?php
                    function assertElse(?int $a, ?int $b): void {
                        if ($a === null) {
                            throw new Exception();
                        } else {
                            $show = function (): void {
                                foreach ([1] as $b) {
                                    echo $b;
                                }
                            };
                            $show();
                        }
                        if ($b === null) {
                            throw new Exception();
                        }
                    }

                    function f(?int $b): int {
                        assertElse(1, $b);
                        return $b;
                    }',
            ],
            'assertInstanceOfBAnnotation' => [
                'code' => '<?php
                    namespace Bar;

                    class A {}
                    class B extends A {
                        public function foo(): void {}
                    }

                    /** @psalm-assert B $var */
                    function myAssertInstanceOfB(A $var): void {
                        if (!$var instanceof B) {
                            throw new \Exception();
                        }
                    }

                    function takesA(A $a): void {
                        myAssertInstanceOfB($a);
                        $a->foo();
                    }',
            ],
            'assertIfTrueAnnotation' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-assert-if-true string $myVar */
                    function isValidString(?string $myVar) : bool {
                        return $myVar !== null && $myVar[0] === "a";
                    }

                    $myString = rand(0, 1) ? "abacus" : null;

                    if (isValidString($myString)) {
                        echo "Ma chaine " . $myString;
                    }',
            ],
            'assertIfFalseAnnotation' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-assert-if-false string $myVar */
                    function isInvalidString(?string $myVar) : bool {
                        return $myVar === null || $myVar[0] !== "a";
                    }

                    $myString = rand(0, 1) ? "abacus" : null;

                    if (isInvalidString($myString)) {
                        // do something
                    } else {
                        echo "Ma chaine " . $myString;
                    }',
            ],
            'assertSessionVar' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @psalm-assert-if-true string $a
                     * @param mixed $a
                     */
                    function my_is_string($a) : bool
                    {
                        return is_string($a);
                    }

                    if (my_is_string($_SESSION["abc"])) {
                        $i = substr($_SESSION["abc"], 1, 2);
                    }',
            ],
            'dontBleedBadAssertVarIntoContext' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        public function foo() : bool {
                            return (bool) rand(0, 1);
                        }
                        public function bar() : bool {
                            return (bool) rand(0, 1);
                        }
                    }

                    /**
                     * Asserts that a condition is false.
                     *
                     * @param bool   $condition
                     * @param string $message
                     *
                     * @psalm-assert false $actual
                     */
                    function assertFalse($condition, $message = "") : void {}

                    function takesA(A $a) : void {
                        assertFalse($a->foo());
                        assertFalse($a->bar());
                    }',
            ],
            'assertAllStrings' => [
                'code' => '<?php
                    /**
                     * @psalm-assert iterable<mixed,string> $i
                     *
                     * @param iterable<mixed,mixed> $i
                     */
                    function assertAllStrings(iterable $i): void {
                        /** @psalm-suppress MixedAssignment */
                        foreach ($i as $s) {
                            if (!is_string($s)) {
                                throw new \UnexpectedValueException("");
                            }
                        }
                    }

                    function getArray(): array {
                        return [];
                    }

                    function getIterable(): iterable {
                        return [];
                    }

                    $array = getArray();
                    assertAllStrings($array);

                    $iterable = getIterable();
                    assertAllStrings($iterable);',
                'assertions' => [
                    '$array' => 'array<array-key, string>',
                    '$iterable' => 'iterable<mixed, string>',
                ],
            ],
            'assertStaticMethodIfFalse' => [
                'code' => '<?php
                    class StringUtility {
                        /**
                         * @psalm-assert-if-false !null $yStr
                         */
                        public static function isNull(?string $yStr): bool {
                            if ($yStr === null) {
                                return true;
                            }
                            return false;
                        }
                    }

                    function test(?string $in) : void {
                        $str = "test";
                        if(!StringUtility::isNull($in)) {
                            $str .= $in;
                        }
                    }',
            ],
            'assertStaticMethodIfTrue' => [
                'code' => '<?php
                    class StringUtility {
                        /**
                         * @psalm-assert-if-true !null $yStr
                         */
                        public static function isNotNull(?string $yStr): bool {
                            if ($yStr === null) {
                                return true;
                            }
                            return false;
                        }
                    }

                    function test(?string $in) : void {
                        $str = "test";
                        if(StringUtility::isNotNull($in)) {
                            $str .= $in;
                        }
                    }',
            ],
            'assertUnion' => [
                'code' => '<?php
                    class Foo{
                        public function bar() : void {}
                    }

                    /**
                     * @param mixed $b
                     * @psalm-assert int|Foo $b
                     */
                    function assertIntOrFoo($b) : void {
                        if (!is_int($b) && !(is_object($b) && $b instanceof Foo)) {
                            throw new \Exception("bad");
                        }
                    }

                    /** @psalm-suppress MixedAssignment */
                    $a = $GLOBALS["a"];

                    assertIntOrFoo($a);

                    if (!is_int($a)) $a->bar();',
            ],
            'assertThisType' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert FooType $this
                         */
                        public function isFoo() : bool {
                            if (!$this instanceof FooType) {
                                throw new \Exception();
                            }

                            return true;
                        }
                    }

                    class FooType extends Type {
                        public function bar(): void {}
                    }

                    function takesType(Type $t) : void {
                        $t->isFoo();
                        $t->bar();
                    }',
            ],
            'assertThisTypeIfTrue' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert-if-true FooType $this
                         */
                        public function isFoo() : bool {
                            return $this instanceof FooType;
                        }
                    }

                    class FooType extends Type {
                        public function bar(): void {}
                    }

                    function takesType(Type $t) : void {
                        if ($t->isFoo()) {
                            $t->bar();
                        }
                    }',
            ],
            'assertIfTrueThisOfATemplateOfAClassStringIsACheck' => [
                'code' => '<?php
                    interface IStorage {
                        /**
                         * @template T of IStorage
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $this
                         */
                        public function instanceOfStorage(string $class): bool;
                    }

                    interface ISharedStorage extends IStorage {
                        public function share(): void;
                    }

                    /** @param class-string<IStorage> $type */
                    function f(IStorage $storage, string $type): void {
                        if ($storage->instanceOfStorage($type)) {
                            /** @psalm-check-type-exact $storage = IStorage */;
                        } else {
                            /** @psalm-check-type-exact $storage = IStorage */;
                        }
                    }

                    /** @param class-string<ISharedStorage> $type */
                    function g(IStorage $storage, string $type): void {
                        if ($storage->instanceOfStorage($type)) {
                            $storage->share();
                        }
                    }

                    /** @param class-string<IStorage> $type */
                    function h(?IStorage $storage, string $type): void {
                        if ($storage !== null && $storage->instanceOfStorage($type)) {
                            return;
                        }

                        /** @psalm-check-type-exact $storage = IStorage|null */;
                    }',
            ],
            'assertIfTrueThisOfATemplateOfAClassStringOfATemplateIsACheck' => [
                'code' => '<?php
                    interface Node {
                        /**
                         * @template T of Node
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $this
                         */
                        public function is(string $class): bool;
                    }

                    /**
                     * @template U of Node
                     * @param U $node
                     * @param class-string<U> $type
                     */
                    function f(Node $node, string $type): void {
                        if ($node->is($type)) {
                            echo "matched";
                        } else {
                            /** @psalm-check-type-exact $node = U */;
                        }
                    }

                    /**
                     * @template U of Node
                     * @param class-string<U> $type
                     * @return U|null
                     */
                    function g(Node $node, string $type): ?Node {
                        return $node->is($type) ? $node : null;
                    }',
            ],
            'assertIfTrueThisOfATemplateOfAStringThatIsNoClassStringIsACheck' => [
                'code' => '<?php
                    interface IStorage {
                        /**
                         * @template T of IStorage
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $this
                         */
                        public function instanceOfStorage(string $class): bool;
                    }

                    function f(IStorage $storage, string $type): void {
                        if ($storage->instanceOfStorage($type)) {
                            echo "matched";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion'],
            ],
            'assertIfTrueOfATemplateOfAClassStringOfAFunctionIsACheck' => [
                'code' => '<?php
                    interface Node {}

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @psalm-assert-if-true T $node
                     */
                    function isA(Node $node, string $class): bool {
                        return $node instanceof $class;
                    }

                    /** @param class-string<Node> $type */
                    function f(Node $node, string $type): void {
                        if (isA($node, $type)) {
                            echo "matched";
                        } else {
                            /** @psalm-check-type-exact $node = Node */;
                        }
                    }

                    function g(Node $node, Node $other): void {
                        if (isA($node, get_class($other))) {
                            echo "matched";
                        }
                    }',
            ],
            'assertIfTrueOfATemplateOfTheClassOfAnotherObjectInNamedArgumentsIsACheck' => [
                'code' => '<?php
                    interface Node {}

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @psalm-assert-if-true T $node
                     */
                    function isA(Node $node, string $class): bool {
                        return $node instanceof $class;
                    }

                    function f(Node $node, Node $other): void {
                        if (isA(class: get_class($other), node: $node)) {
                            echo "matched";
                        } else {
                            echo "no";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertIfFalseOfATemplateOfAClassStringOfAFunctionIsACheck' => [
                'code' => '<?php
                    interface Node {}
                    interface Branch extends Node {}

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @psalm-assert-if-false T $node
                     */
                    function isNotA(Node $node, string $class): bool {
                        return !$node instanceof $class;
                    }

                    /** @param class-string<Branch> $type */
                    function f(Node $node, string $type): void {
                        if (isNotA($node, $type)) {
                            /** @psalm-check-type-exact $node = Node */;
                        } else {
                            /** @psalm-check-type-exact $node = Branch */;
                        }
                    }',
            ],
            'negatedAssertIfTrueOfATemplateOfAClassStringOfAStaticCallIsACheck' => [
                'code' => '<?php
                    interface Node {}
                    interface Branch extends Node {}

                    final class Checker {
                        /**
                         * @template T of Node
                         * @param class-string<T> $class
                         * @psalm-assert-if-true !T $node
                         */
                        public static function isNot(Node $node, string $class): bool {
                            return !$node instanceof $class;
                        }
                    }

                    /** @param class-string<Branch> $type */
                    function f(Node $node, string $type): void {
                        if (Checker::isNot($node, $type)) {
                            /** @psalm-check-type-exact $node = Node */;
                        } else {
                            /** @psalm-check-type-exact $node = Branch */;
                        }
                    }',
            ],
            'assertIfTrueOfATemplateOfOneOfSeveralLiteralClassStringsIsACheck' => [
                'code' => '<?php
                    interface Node {}
                    final class Leaf implements Node {}
                    final class Stem implements Node {}

                    final class Checker {
                        /**
                         * @template T of Node
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $node
                         */
                        public static function is(Node $node, string $class): bool {
                            return $node instanceof $class;
                        }
                    }

                    /**
                     * @param Leaf|Stem $node
                     * @param Leaf::class|Stem::class $type
                     */
                    function f(Node $node, string $type): void {
                        if (Checker::is($node, $type)) {
                            echo "matched";
                        } else {
                            /** @psalm-check-type-exact $node = Leaf|Stem */;
                        }
                    }',
            ],
            'assertIfTrueOfATemplateOfAClassStringOfOneClassIsAFact' => [
                'code' => '<?php
                    interface Node {}
                    final class Leaf implements Node {}
                    final class Stem implements Node {}
                    enum Suit implements Node {
                        case Hearts;
                    }

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @psalm-assert-if-true T $node
                     */
                    function isA(Node $node, string $class): bool {
                        return $node instanceof $class;
                    }

                    /**
                     * @param Leaf|Stem $node
                     * @param class-string<Leaf> $type
                     */
                    function f(Node $node, string $type): void {
                        if (!isA($node, $type)) {
                            /** @psalm-check-type-exact $node = Stem */;
                        }
                    }

                    /** @param Leaf|Stem $node */
                    function g(Node $node, Leaf $other): void {
                        if (!isA($node, get_class($other))) {
                            /** @psalm-check-type-exact $node = Stem */;
                        }
                    }

                    /**
                     * @param Suit|Stem $node
                     * @param class-string<Suit> $type
                     */
                    function h(Node $node, string $type): void {
                        if (!isA($node, $type)) {
                            /** @psalm-check-type-exact $node = Stem */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertIfTrueOfATemplateBoundedByATemplateOfAClassStringIsAFact' => [
                'code' => '<?php
                    interface Node {}
                    final class Leaf implements Node {}
                    final class Stem implements Node {}

                    /**
                     * @template T of Node
                     * @template U of T
                     * @param class-string<T> $base
                     * @param U $sample
                     * @psalm-assert-if-true U $node
                     */
                    function matches(string $base, Node $sample, Node $node): bool {
                        return $node instanceof $base && $node instanceof $sample;
                    }

                    /**
                     * @param class-string<Node> $base
                     * @param Leaf|Stem $node
                     */
                    function f(string $base, Leaf $leaf, Node $node): void {
                        if (!matches($base, $leaf, $node)) {
                            /** @psalm-check-type-exact $node = Stem */;
                        }
                    }',
            ],
            'assertIfTrueOfATemplateOfALiteralClassStringNextToACallableOfAClassStringIsAFact' => [
                'code' => '<?php
                    interface Node {}
                    class Open implements Node {}

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @param callable(class-string<T>):void $log
                     * @psalm-assert-if-true T $node
                     */
                    function matches(?Node $node, string $class, callable $log): bool {
                        $log($class);
                        return $node instanceof $class;
                    }

                    /** @param callable(class-string<Node>):void $log */
                    function f(?Open $node, callable $log): void {
                        if (matches($node, Open::class, $log)) {
                            return;
                        }

                        /** @psalm-check-type-exact $node = null */;
                    }',
            ],
            'assertOfATemplateOfAClassStringIsACheck' => [
                'code' => '<?php
                    interface Node {}
                    class Open implements Node {}
                    final class Leaf implements Node {}
                    final class Stem implements Node {}

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @psalm-assert T $node
                     */
                    function assertIs(Node $node, string $class): void {
                        if (!$node instanceof $class) {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @psalm-assert !T $node
                     */
                    function assertIsNot(Node $node, string $class): void {
                        if ($node instanceof $class) {
                            throw new Exception();
                        }
                    }

                    final class Checker {
                        /**
                         * @template T of Node
                         * @param class-string<T> $class
                         * @psalm-assert !T $node
                         */
                        public static function assertIsNot(Node $node, string $class): void {
                            if ($node instanceof $class) {
                                throw new Exception();
                            }
                        }

                        /**
                         * @template T of Node
                         * @param class-string<T> $class
                         * @psalm-assert T $node
                         */
                        public function assertIs(Node $node, string $class): void {
                            if (!$node instanceof $class) {
                                throw new Exception();
                            }
                        }
                    }

                    final class Guard {
                        /**
                         * @template T of Node
                         * @param class-string<T> $class
                         * @psalm-assert T $node
                         */
                        public function __construct(Node $node, string $class) {
                            if (!$node instanceof $class) {
                                throw new Exception();
                            }
                        }
                    }

                    /** @param class-string<Open> $type */
                    function f(Open $node, string $type): void {
                        assertIs($node, $type);
                        /** @psalm-check-type-exact $node = Open */;
                    }

                    /** @param class-string<Open> $type */
                    function g(Open $node, string $type): void {
                        assertIsNot($node, $type);
                        /** @psalm-check-type-exact $node = Open */;
                    }

                    /** @param class-string<Open> $type */
                    function h(Open $node, string $type): void {
                        Checker::assertIsNot($node, $type);
                        /** @psalm-check-type-exact $node = Open */;
                    }

                    /** @param class-string<Open> $type */
                    function i(Open $node, string $type, Checker $checker): void {
                        $checker->assertIs($node, $type);
                        /** @psalm-check-type-exact $node = Open */;
                    }

                    /** @param class-string<Open> $type */
                    function j(Open $node, string $type): void {
                        new Guard($node, $type);
                        /** @psalm-check-type-exact $node = Open */;
                    }

                    /** @param Leaf|Stem $node */
                    function k(Node $node): void {
                        assertIsNot($node, Leaf::class);
                        /** @psalm-check-type-exact $node = Stem */;
                    }

                    /**
                     * @param Leaf|Stem $node
                     * @param class-string<Leaf> $type
                     */
                    function l(Node $node, string $type): void {
                        assertIs($node, $type);
                        /** @psalm-check-type-exact $node = Leaf */;
                    }',
            ],
            'assertThisTypeCombined' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert FooType $this
                         */
                        public function assertFoo() : void {
                            if (!$this instanceof FooType) {
                                throw new \Exception();
                            }
                        }

                        /**
                         * @psalm-assert BarType $this
                         */
                        public function assertBar() : void {
                            if (!$this instanceof BarType) {
                                throw new \Exception();
                            }
                        }
                    }

                    interface FooType {
                        public function foo(): void;
                    }

                    interface BarType {
                        public function bar(): void;
                    }

                    function takesType(Type $t) : void {
                        $t->assertFoo();
                        $t->assertBar();
                        $t->foo();
                        $t->bar();
                    }',
            ],
            'assertThisTypeCombinedInsideMethod' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert FooType $this
                         */
                        public function assertFoo() : void {
                            if (!$this instanceof FooType) {
                                throw new \Exception();
                            }
                        }

                        /**
                         * @psalm-assert BarType $this
                         */
                        public function assertBar() : void {
                            if (!$this instanceof BarType) {
                                throw new \Exception();
                            }
                        }

                        function takesType(Type $t) : void {
                            $t->assertFoo();
                            $t->assertBar();
                            $t->foo();
                            $t->bar();
                        }
                    }

                    interface FooType {
                        public function foo(): void;
                    }

                    interface BarType {
                        public function bar(): void;
                    }
',
            ],
            'assertThisTypeSimpleCombined' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert FooType $this
                         */
                        public function assertFoo() : void {
                            if (!$this instanceof FooType) {
                                throw new \Exception();
                            }
                            return;
                        }

                        /**
                         * @psalm-assert BarType $this
                         */
                        public function assertBar() : void {
                            if (!$this instanceof BarType) {
                                throw new \Exception();
                            }
                            return;
                        }
                    }

                    interface FooType {
                        public function foo(): void;
                    }

                    interface BarType {
                        public function bar(): void;
                    }

                    /** @param Type&FooType $t */
                    function takesType(Type $t) : void {
                        $t->assertBar();
                        $t->foo();
                        $t->bar();
                    }',
            ],
            'assertThisTypeIfTrueCombined' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert-if-true FooType $this
                         */
                        public function assertFoo() : bool {
                            return $this instanceof FooType;
                        }

                        /**
                         * @psalm-assert-if-true BarType $this
                         */
                        public function assertBar() : bool {
                            return $this instanceof BarType;
                        }
                    }

                    interface FooType {
                        public function foo(): void;
                    }

                    interface BarType {
                        public function bar(): void;
                    }

                    function takesType(Type $t) : void {
                        if ($t->assertFoo() && $t->assertBar()) {
                            $t->foo();
                            $t->bar();
                        }
                    }',
            ],
            'assertThisTypeSimpleAndIfTrueCombined' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert BarType $this
                         * @psalm-assert-if-true FooType $this
                         */
                        public function isFoo() : bool {
                            if (!$this instanceof BarType) {
                                throw new \Exception();
                            }
                            return $this instanceof FooType;
                        }
                    }

                    interface FooType {
                        public function foo(): void;
                    }

                    interface BarType {
                        public function bar(): void;
                    }

                    function takesType(Type $t) : void {
                        if ($t->isFoo()) {
                            $t->foo();
                        }
                        $t->bar();
                    }',
            ],
            'assertThisTypeSwitchTrue' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert-if-true FooType $this
                         */
                        public function isFoo() : bool {
                            return $this instanceof FooType;
                        }
                    }

                    class FooType extends Type {
                        public function bar(): void {}
                    }

                    function takesType(Type $t) : void {
                        switch (true) {
                            case $t->isFoo():
                                $t->bar();
                        }
                    }',
            ],
            'assertNotArray' => [
                'code' => '<?php
                    /**
                     * @param  mixed $value
                     * @psalm-assert !array $value
                     */
                    function myAssertNotArray($value) : void {}

                     /**
                     * @param  mixed $value
                     * @psalm-assert !iterable $value
                     */
                    function myAssertNotIterable($value) : void {}

                    /**
                     * @param  int|array $v
                     */
                    function takesIntOrArray($v) : int {
                        myAssertNotArray($v);
                        return $v;
                    }

                    /**
                     * @param  int|iterable $v
                     */
                    function takesIntOrIterable($v) : int {
                        myAssertNotIterable($v);
                        return $v;
                    }',
            ],
            'assertIfTrueOnProperty' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    class B {
                        private ?A $a = null;

                        public function bar() : void {
                            if ($this->assertProperty()) {
                                $this->a->foo();
                            }
                        }

                        /**
                         * @psalm-assert-if-true !null $this->a
                         */
                        public function assertProperty() : bool {
                            return $this->a !== null;
                        }
                    }',
            ],
            'assertIfFalseOnProperty' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    class B {
                        private ?A $a = null;

                        public function bar() : void {
                            if ($this->assertProperty()) {
                                $this->a->foo();
                            }
                        }

                        /**
                         * @psalm-assert-if-false null $this->a
                         */
                        public function assertProperty() : bool {
                            return $this->a !== null;
                        }
                    }',
            ],
            'assertIfTrueOnPropertyNegated' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    class B {
                        private ?A $a = null;

                        public function bar() : void {
                            if (!$this->assertProperty()) {
                                $this->a->foo();
                            }
                        }

                        /**
                         * @psalm-assert-if-true null $this->a
                         */
                        public function assertProperty() : bool {
                            return $this->a !== null;
                        }
                    }',
            ],
            'assertIfFalseOnPropertyNegated' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    class B {
                        private ?A $a = null;

                        public function bar() : void {
                            if (!$this->assertProperty()) {
                                $this->a->foo();
                            }
                        }

                        /**
                         * @psalm-assert-if-false !null $this->a
                         */
                        public function assertProperty() : bool {
                            return $this->a !== null;
                        }
                    }',
            ],
            'assertIfTrueAndAssertIfFalseOnSeveralProperties' => [
                'code' => '<?php
                    final class Foo {
                        /**
                         * @param string[]|null $arr
                         */
                        public function __construct(private readonly ?string $str, private readonly ?array $arr) {}

                        /**
                         * @psalm-assert-if-true string $this->str
                         * @psalm-assert-if-true null $this->arr
                         * @psalm-assert-if-false null $this->str
                         * @psalm-assert-if-false string[] $this->arr
                         */
                        public function hasString(): bool {
                            return $this->str !== null;
                        }

                        /**
                         * @return string[]
                         */
                        public function get(): array {
                            if ($this->hasString()) {
                                return [$this->str];
                            } else {
                                return $this->arr;
                            }
                        }

                        /**
                         * @return string[]
                         */
                        public function getNegated(): array {
                            if (!$this->hasString()) {
                                return $this->arr;
                            }

                            return [$this->str];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertIfTrueAndAssertIfFalseOnSameVariable' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true string $s
                     * @psalm-assert-if-false null $s
                     */
                    function isString(?string $s): bool {
                        return $s !== null;
                    }

                    $s = rand(0, 1) ? "a" : null;

                    if (isString($s)) {
                        $a = $s;
                        $b = null;
                    } else {
                        $a = "";
                        $b = $s;
                    }',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'null',
                ],
            ],
            'assertIfTrueAndAssertIfFalseOfLiterals' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true "A" $value
                     * @psalm-assert-if-false "B" $value
                     */
                    function isA(string $value): bool {
                        return $value === "A";
                    }

                    /** @return "A"|"B" */
                    function f(string $value): string {
                        if (isA($value)) {
                            return $value;
                        } else {
                            return $value;
                        }
                    }',
            ],
            'severalAssertIfFalse' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function anySet(?int $a, ?int $b): bool {
                        return $a !== null || $b !== null;
                    }

                    $a = rand(0, 1) ? 1 : null;
                    $b = rand(0, 1) ? 1 : null;

                    if (anySet($a, $b)) {
                        $set = [$a, $b];
                        $unset = [null, null];
                    } else {
                        $set = [1, 1];
                        $unset = [$a, $b];
                    }',
                'assertions' => [
                    '$set===' => 'list{1|null, 1|null}',
                    '$unset===' => 'list{null, null}',
                ],
            ],
            'assertIfTrueAndAssertIfFalseOfACallComparedWithFalse' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true string $s
                     * @psalm-assert-if-true null $i
                     * @psalm-assert-if-false null $s
                     * @psalm-assert-if-false int $i
                     */
                    function hasString(?string $s, ?int $i): bool {
                        return $s !== null;
                    }

                    function f(?string $s, ?int $i): int {
                        if (hasString($s, $i) === false) {
                            return $i;
                        }

                        return strlen($s);
                    }

                    function g(?string $s, ?int $i): int {
                        if (!(hasString($s, $i) === true)) {
                            return $i;
                        }

                        return strlen($s);
                    }',
            ],
            'assertIfTrueAndAssertIfFalseInBooleanOr' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true string $s
                     * @psalm-assert-if-true null $i
                     * @psalm-assert-if-false null $s
                     * @psalm-assert-if-false int $i
                     */
                    function hasString(?string $s, ?int $i): bool {
                        return $s !== null;
                    }

                    function f(?string $s, ?int $i, bool $flag): int {
                        if ($flag || hasString($s, $i)) {
                            return 0;
                        }

                        return $i;
                    }',
            ],
            'assertPropertyVisibleOutside' => [
                'code' => '<?php
                    class A {
                        public ?int $x = null;

                        public function maybeAssignX() : void {
                            if (rand(0, 0) == 0) {
                                $this->x = 0;
                            }
                        }

                        /**
                         * @psalm-assert !null $this->x
                         */
                        public function assertProperty() : void {
                            if (is_null($this->x)) {
                                throw new RuntimeException();
                            }
                        }
                    }

                    $a = new A();
                    $a->maybeAssignX();
                    $a->assertProperty();
                    echo (2 * $a->x);',
            ],
            'parseAssertion' => [
                'code' => '<?php
                    /**
                     * @psalm-assert array<string, string[]> $data
                     * @param mixed $data
                     */
                    function isArrayOfStrings($data): void {}

                    function foo(array $arr) : void {
                        isArrayOfStrings($arr);
                        foreach ($arr as $a) {
                            foreach ($a as $b) {
                                echo $b;
                            }
                        }
                    }',
            ],
            'noExceptionOnShortArrayAssertion' => [
                'code' => '<?php
                    /**
                     * @param mixed[] $a
                     */
                    function one(array $a): void {
                      isInts($a);
                    }

                    /**
                     * @psalm-assert int[] $value
                     * @param mixed $value
                     */
                    function isInts($value): void {}',
            ],
            'simpleArrayAssertion' => [
                'code' => '<?php
                    /**
                     * @psalm-assert array $data
                     * @param mixed $data
                     */
                    function isArray($data): void {}

                    /**
                     * @param iterable<string> $arr
                     * @return array<string>
                     */
                    function foo(iterable $arr) : array {
                        isArray($arr);
                        return $arr;
                    }',
            ],
            'listAssertion' => [
                'code' => '<?php
                    /**
                     * @psalm-assert list $data
                     * @param mixed $data
                     */
                    function isList($data): void {}

                    /**
                     * @param array<string> $arr
                     * @return list<string>
                     */
                    function foo(array $arr) : array {
                        isList($arr);
                        return $arr;
                    }',
            ],
            'scanAssertionTypes' => [
                'code' => '<?php
                    /**
                     * @param mixed $_p
                     * @psalm-assert-if-true Exception $_p
                     * @psalm-assert-if-false Error $_p
                     * @psalm-assert Throwable $_p
                     */
                    function f($_p): bool {
                        return true;
                    }

                    $q = null;
                    if (rand(0, 1) && f($q)) {}
                    if (!f($q)) {}',
            ],
            'assertDifferentTypeOfArray' => [
                'code' => '<?php
                    /**
                     * @psalm-assert list{string, string} $value
                     * @param mixed $value
                     */
                    function isStringTuple($value): void {
                        if (!is_array($value)
                            || !isset($value[0])
                            || !isset($value[1])
                            || !is_string($value[0])
                            || !is_string($value[1])
                        ) {
                            throw new \Exception("bad");
                        }
                    }

                    $s = "Hello World!";

                    $parts = explode(":", $s, 2);

                    isStringTuple($parts);

                    echo $parts[0];
                    echo $parts[1];',
            ],
            'assertStringOrIntOnString' => [
                'code' => '<?php
                    /**
                     * @param mixed $v
                     * @psalm-assert string|int $v
                     */
                    function assertStringOrInt($v) : void {}

                    function gimmeAString(?string $v): string {
                        /** @psalm-suppress TypeDoesNotContainType */
                        assertStringOrInt($v);

                        return $v;
                    }',
            ],
            'assertIfTrueWithSpace' => [
                'code' => '<?php
                    /**
                     * @param mixed $data
                     * @return bool
                     * @psalm-assert-if-true array{type: string} $data
                     */
                    function isBar($data) {
                        return isset($data["type"]);
                    }

                    /**
                     * @param mixed $data
                     * @return string
                     */
                    function doBar($data) {
                        if (isBar($data)) {
                            return $data["type"];
                        }

                        throw new \Exception();
                    }',
            ],
            'assertOnNestedProperty' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class B {
                        public ?array $arr = null;

                        public function __construct(?array $arr) {
                            $this->arr = $arr;
                        }
                    }

                    /** @psalm-immutable */
                    class A {
                        public B $b;
                        public function __construct(B $b) {
                            $this->b = $b;
                        }

                        /** @psalm-assert-if-true !null $this->b->arr */
                        public function hasArray() : bool {
                            return $this->b->arr !== null;
                        }
                    }

                    function foo(A $a) : void {
                        if ($a->hasArray()) {
                            echo count($a->b->arr);
                        }
                    }',
            ],
            'assertOnNestedMethod' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class B {
                        private ?array $arr = null;

                        public function __construct(?array $arr) {
                            $this->arr = $arr;
                        }

                        public function getArray() : ?array {
                            return $this->arr;
                        }
                    }

                    /** @psalm-immutable */
                    class A {
                        public B $b;
                        public function __construct(B $b) {
                            $this->b = $b;
                        }

                        /** @psalm-assert-if-true !null $this->b->getarray() */
                        public function hasArray() : bool {
                            return $this->b->getArray() !== null;
                        }
                    }

                    function foo(A $a) : void {
                        if ($a->hasArray()) {
                            echo count($a->b->getArray());
                        }
                    }',
            ],
            'assertOnThisMethod' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class A {
                        private ?array $arr = null;

                        public function __construct(?array $arr) {
                            $this->arr = $arr;
                        }

                        /** @psalm-assert-if-true !null $this->getarray() */
                        public function hasArray() : bool {
                            return $this->arr !== null;
                        }

                        public function getArray() : ?array {
                            return $this->arr;
                        }
                    }

                    function foo(A $a) : void {
                        if (!$a->hasArray()) {
                            return;
                        }

                        echo count($a->getArray());
                    }',
            ],
            'assertIfTrueOnAMethodCallGivenAParameter' => [
                'code' => '<?php
                    final class Translations {
                        /** @param array<string, string> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $this->translations[$locale] ?? null;
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-assert-if-true !null $this->get($locale)
                         */
                        public function has(string $locale): bool {
                            return isset($this->translations[$locale]);
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-assert-if-true !null $this->get("en")
                         */
                        public function hasEnglish(): bool {
                            return isset($this->translations["en"]);
                        }

                        public function set(string $locale, string $text): void {
                            $this->translations[$locale] = $text;
                        }
                    }

                    function getLocale(): string {
                        return "en";
                    }

                    $t = new Translations(["en" => "Hello"]);
                    $locale = getLocale();
                    $en = $t->has($locale) ? $t->get($locale) : "none";
                    $de = $t->has($locale) ? $t->get("de") : "none";
                    $fr = $t->has("fr") ? $t->get("fr") : "none";
                    $english = $t->hasEnglish() ? $t->get("en") : "none";',
                'assertions' => [
                    '$en===' => 'string',
                    '$de===' => 'null|string',
                    '$fr===' => 'string',
                    '$english===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertIfTrueOnAMethodCallGivenAParameterHoldsForANamedArgument' => [
                'code' => '<?php
                    final class Translations {
                        /** @param array<string, array<string, string>> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $this->translations[$locale]["default"] ?? null;
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-assert-if-true !null $this->get($locale)
                         */
                        public function hasIn(string $domain, string $locale): bool {
                            return isset($this->translations[$locale][$domain]);
                        }
                    }

                    $t = new Translations(["en" => ["default" => "Hello"]]);
                    $named = $t->hasIn(locale: "en", domain: "default") ? $t->get("en") : "none";
                    $positional = $t->hasIn("default", "en") ? $t->get("en") : "none";
                    $other = $t->hasIn(locale: "en", domain: "default") ? $t->get("default") : "none";',
                'assertions' => [
                    '$named===' => 'string',
                    '$positional===' => 'string',
                    '$other===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertIfTrueOnAMethodCallGivenParametersWrittenWithSpaces' => [
                'code' => '<?php
                    final class Store {
                        /** @param array<string, array<string, string>> $values */
                        public function __construct(private array $values) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $ns, string $key): ?string {
                            return $this->values[$ns][$key] ?? null;
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-assert-if-true !null $this->get($ns, $key)
                         */
                        public function has(string $ns, string $key): bool {
                            return isset($this->values[$ns][$key]);
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-assert-if-true !null $this->get(\'my app\', $key)
                         */
                        public function hasInMyApp(string $key): bool {
                            return isset($this->values["my app"][$key]);
                        }
                    }

                    function getName(): string {
                        return "a";
                    }

                    $s = new Store([]);
                    $a = getName();
                    $b = getName();
                    $same = $s->has($a, $b) ? $s->get($a, $b) : "";
                    $swapped = $s->has($a, $b) ? $s->get($b, $a) : "";
                    $app = $s->hasInMyApp($b) ? $s->get("my app", $b) : "";',
                'assertions' => [
                    '$same===' => 'string',
                    '$swapped===' => 'null|string',
                    '$app===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'preventErrorWhenAssertingOnArrayUnion' => [
                'code' => '<?php
                    /**
                     * @psalm-assert array<string,string|object> $data
                     */
                    function validate(array $data): void {}',
            ],
            'nonEmptyList' => [
                'code' => '<?php
                    /**
                     * @psalm-assert non-empty-list $array
                     *
                     * @param mixed  $array
                     */
                    function isNonEmptyList($array): void {}

                    /**
                     * @psalm-param mixed $value
                     *
                     * @psalm-return non-empty-list<mixed>
                     */
                    function consume1($value): array {
                        isNonEmptyList($value);
                        return $value;
                    }

                    /**
                     * @psalm-param list<string> $values
                     */
                    function consume2(array $values): void {
                        isNonEmptyList($values);
                        foreach ($values as $str) {}
                        echo $str;
                    }',
            ],
            'assertedNonEmptyArrayOfAShapeAListOrAnIterable' => [
                'code' => '<?php
                    /** @psalm-assert non-empty-array $value */
                    function assertNonEmpty(mixed $value): void {
                        if (!is_array($value) || $value === []) {
                            throw new Exception();
                        }
                    }

                    /** @param list<int> $list */
                    function ofList(array $list): void {
                        assertNonEmpty($list);
                        /** @psalm-check-type-exact $list = non-empty-list<int> */;
                    }

                    /** @param list{0?: int, 1?: string} $list */
                    function ofSealedList(array $list): void {
                        assertNonEmpty($list);
                        /** @psalm-check-type-exact $list = list{0: int, 1?: string} */;
                    }

                    /** @param array{a?: int, b?: string} $shape */
                    function ofShape(array $shape): void {
                        assertNonEmpty($shape);
                        /** @psalm-check-type-exact $shape = array{a: int, b?: string}|array{a?: int, b: string} */;
                    }

                    /** @param array{a?: int, ...<string, int>} $shape */
                    function ofUnsealedShape(array $shape): void {
                        assertNonEmpty($shape);
                        /** @psalm-check-type-exact $shape = non-empty-array{a?: int, ...<string, int>} */;
                    }

                    /** @param iterable<string, int> $iterable */
                    function ofIterable(iterable $iterable): void {
                        assertNonEmpty($iterable);
                        /** @psalm-check-type-exact $iterable = non-empty-array<string, int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonEmptyListOfStrings' => [
                'code' => '<?php
                    /**
                     * @psalm-assert non-empty-list<string> $array
                     *
                     * @param mixed  $array
                     */
                    function isNonEmptyListOfStrings($array): void {}

                    /**
                     * @psalm-param list<string> $values
                     */
                    function consume2(array $values): void {
                        isNonEmptyListOfStrings($values);
                        foreach ($values as $str) {}
                        echo $str;
                    }',
            ],
            'assertResource' => [
                'code' => '<?php
                    /**
                     * @param  mixed $foo
                     * @psalm-assert resource $foo
                     */
                    function assertResource($foo) : void {
                        if (!is_resource($foo)) {
                            throw new \Exception("bad");
                        }
                    }
                    /**
                     * @param mixed $value
                     *
                     * @return resource
                     */
                    function consume($value)
                    {
                        assertResource($value);

                        return $value;
                    }',
            ],
            'parseLongAssertion' => [
                'code' => '<?php
                    /**
                     * @psalm-assert array{
                     *      extensions: array<string, array{
                     *          version?: string,
                     *          type?: "bundled"|"pecl",
                     *          require?: list<string>,
                     *          env?: array<string, array{
                     *              deps?: list<string>,
                     *              buildDeps?: list<string>,
                     *              configure?: string
                     *          }>
                     *      }>
                     * } $data
                     *
                     * @param mixed $data
                     */
                    function assertStructure($data): void {}',
            ],
            'intersectArraysAfterAssertion' => [
                'code' => '<?php
                    /**
                     * @psalm-assert array{foo: string} $v
                     */
                    function hasFoo(array $v): void {}

                    /**
                     * @psalm-assert array{bar: int} $v
                     */
                    function hasBar(array $v): void {}

                    function process(array $data): void {
                        hasFoo($data);
                        hasBar($data);

                        echo sprintf("%s %d", $data["foo"], $data["bar"]);
                    }',
            ],
            'assertedShapeWithANestedOptionalKeyNarrowsBothLevels' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert array{k: int|null, next?: array{k: int|null}} $value
                     */
                    function assertShape($value): void {}

                    /** @return array{k: int|string, next?: array{k: int|string}} */
                    function get(): array {
                        throw new RuntimeException();
                    }
                    $e = get();
                    assertShape($e);',
                'assertions' => [
                    '$e===' => 'array{k: int, next?: array{k: int}}',
                ],
            ],
            'assertedShapeWithAnOptionalKeyKeepsTheKeyTheArrayHas' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert array{k?: int} $value
                     */
                    function assertShape($value): void {}

                    /** @return array{k: int|string} */
                    function get(): array {
                        throw new RuntimeException();
                    }
                    $e = get();
                    assertShape($e);',
                'assertions' => [
                    '$e===' => 'array{k: int}',
                ],
            ],
            'assertedListWithAnOptionalElementNarrowsIt' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert list{0: int|null, 1?: int|null} $value
                     */
                    function assertShape($value): void {}

                    /** @return list{0: int|string, 1?: int|string} */
                    function get(): array {
                        throw new RuntimeException();
                    }
                    $e = get();
                    assertShape($e);',
                'assertions' => [
                    '$e===' => 'list{0: int, 1?: int}',
                ],
            ],
            'assertedShapeKeepsTheNarrowedTypeOfAKey' => [
                'code' => '<?php
                    /** @psalm-assert array<array<int, string|bool>> $rows */
                    function assertRows(array $rows): void {}

                    /** @param array{a: array<int, int|string>} $rows */
                    function f(array $rows): string {
                        assertRows($rows);

                        return implode(",", array_map("strtoupper", $rows["a"]));
                    }

                    /** @return array{a: array<int, int|string>, b?: array<int, int|string>} */
                    function getRows(): array {
                        return ["a" => []];
                    }

                    $rows = getRows();
                    assertRows($rows);',
                'assertions' => [
                    '$rows===' => 'array{a: array<int, string>, b?: array<int, string>}',
                ],
            ],
            'assertedUnionInAShapeKeepsStatic' => [
                'code' => '<?php
                    /** @psalm-assert array{A|B} $pair */
                    function assertAOrB(array $pair): void {}

                    /** @psalm-assert array<int, A|B> $items */
                    function assertAllAOrB(array $items): void {}

                    class P {
                        /** @param array{static} $pair */
                        public function first(array $pair): static {
                            assertAOrB($pair);

                            return $pair[0];
                        }

                        /**
                         * @param array<int, static> $items
                         * @return array<int, static>
                         */
                        public function all(array $items): array {
                            assertAllAOrB($items);

                            return $items;
                        }
                    }
                    class A extends P {}
                    class B extends P {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertedCallableOrObjectShapeInAShapeKeepsStatic' => [
                'code' => '<?php
                    /** @psalm-assert array{callable} $pair */
                    function assertCallable(array $pair): void {}

                    /** @psalm-assert array{object{a: int}} $pair */
                    function assertHasA(array $pair): void {}

                    class P {
                        /** @param array{static} $pair */
                        public function first(array $pair): static {
                            assertCallable($pair);

                            return $pair[0];
                        }

                        /** @param array{static} $pair */
                        public function second(array $pair): static {
                            assertHasA($pair);

                            return $pair[0];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertedIterableKeepsAnEqualValueType' => [
                'code' => '<?php
                    interface A {}
                    interface I {}
                    interface J {}
                    interface K {}

                    /** @psalm-assert iterable<J, A|K> $items */
                    function assertItems(iterable $items): void {}

                    /** @return iterable<I, A|K> */
                    function getItems(): iterable {
                        return [];
                    }

                    $items = getItems();
                    assertItems($items);',
                'assertions' => [
                    '$items===' => 'iterable<I&J, A|K>',
                ],
            ],
            'assertListIsIterableOfStrings' => [
                'code' => '<?php
                    /**
                     * @psalm-assert iterable<string> $value
                     *
                     * @param mixed  $value
                     *
                     * @throws InvalidArgumentException
                     */
                    function allString($value): void {}

                    function takesAnArray(array $a): void {
                        $keys = array_keys($a);
                        allString($keys);
                    }',
            ],
            'assertListIsListOfStrings' => [
                'code' => '<?php
                    /**
                     * @psalm-assert list<string> $value
                     *
                     * @param mixed  $value
                     *
                     * @throws InvalidArgumentException
                     */
                    function allString($value): void {}

                    function takesAnArray(array $a): void {
                        $keys = array_keys($a);
                        allString($keys);
                    }',
            ],
            'multipleAssertIfTrue' => [
                'code' => '<?php
                    /**
                     * @param mixed $a
                     * @param mixed $b
                     * @psalm-assert-if-true string $a
                     * @psalm-assert-if-true string $b
                     */
                    function assertAandBAreStrings($a, $b): bool {
                        if (!is_string($a)) { return false;}
                        if (!is_string($b)) { return false;}

                        return true;
                    }

                    /**
                     * @param mixed $a
                     * @param mixed $b
                     */
                    function test($a, $b): string {
                        if (!assertAandBAreStrings($a, $b)) {
                            throw new \Exception();
                        }

                        return substr($a, 0, 1) . substr($b, 0, 1);
                    }',
            ],
            'convertConstStringType' => [
                'code' => '<?php
                    class A {
                        const T1 = 1;
                        const T2 = 2;

                        /**
                         * @param self::T* $t
                         */
                        public static function bar(int $t):void {}

                        /**
                         * @psalm-assert-if-true self::T* $t
                         */
                        public static function isValid(int $t): bool {
                            return in_array($t, [self::T1, self::T2], true);
                        }
                    }

                    function takesA(int $a) : void {
                        if (A::isValid($a)) {
                            A::bar($a);
                        }
                    }',
            ],
            'multipleAssertIfTrueOnSameVariable' => [
                'code' => '<?php
                    class A {}

                    function foo(string|null|A $a) : A {
                        if (isComputed($a)) {
                            return $a;
                        }

                        throw new Exception("bad");
                    }

                    /**
                     * @psalm-assert-if-true !null $value
                     * @psalm-assert-if-true !string $value
                     */
                    function isComputed(mixed $value): bool {
                        return $value !== null && !is_string($value);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertStaticSelf' => [
                'code' => '<?php
                    final class C {
                        /** @var null|int */
                        private static $q = null;

                        /** @psalm-assert int self::$q */
                        private static function prefillQ(): void {
                            self::$q = 123;
                        }

                        public static function getQ(): int {
                            self::prefillQ();
                            return self::$q;
                        }
                    }
                ?>',
            ],
            'assertIfTrueStaticSelf' => [
                'code' => '<?php
                    final class C {
                        /** @var null|int */
                        private static $q = null;

                        /** @psalm-assert-if-true int self::$q */
                        private static function prefillQ(): bool {
                            if (rand(0,1)) {
                                self::$q = 123;
                                return true;
                            }
                            return false;
                        }

                        public static function getQ(): int {
                            if (self::prefillQ()) {
                                return self::$q;
                            }
                            return -1;
                        }
                    }
                ?>',
            ],
            'assertIfFalseStaticSelf' => [
                'code' => '<?php
                    final class C {
                        /** @var null|int */
                        private static $q = null;

                        /** @psalm-assert-if-false int self::$q */
                        private static function prefillQ(): bool {
                            if (rand(0,1)) {
                                self::$q = 123;
                                return false;
                            }
                            return true;
                        }

                        public static function getQ(): int {
                            if (self::prefillQ()) {
                                return -1;
                            }
                            return self::$q;
                        }
                    }
                ?>',
            ],
            'assertStaticByInheritedMethod' => [
                'code' => '<?php
                    class A {
                        /** @var null|int */
                        protected static $q = null;

                        /** @psalm-assert int self::$q */
                        protected static function prefillQ(): void {
                            self::$q = 123;
                        }
                    }

                    class B extends A {
                        public static function getQ(): int {
                            self::prefillQ();
                            return self::$q;
                        }
                    }
                ?>',
            ],
            'assertInheritedStatic' => [
                'code' => '<?php
                    class A {
                        /** @var null|int */
                        protected static $q = null;
                    }

                    class B extends A {
                        /** @psalm-assert int self::$q */
                        protected static function prefillQ(): void {
                            self::$q = 123;
                        }
                        public static function getQ(): int {
                            self::prefillQ();
                            return self::$q;
                        }
                    }
                ?>',
            ],
            'assertStaticOnUnrelatedClass' => [
                'code' => '<?php
                    class A {
                        /** @var null|int */
                        public static $q = null;
                    }

                    class B {
                        /** @psalm-assert int A::$q */
                        private static function prefillQ(): void {
                            A::$q = 123;
                        }
                        public static function getQ(): int {
                            self::prefillQ();
                            return A::$q;
                        }
                    }
                ?>',
            ],
            'assertIfTrueSelfStaticPropertyOutsideTheClass' => [
                'code' => '<?php
                    final class S {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null self::$s */
                        public static function has(): bool { return self::$s !== null; }
                    }
                    function direct(): int {
                        if (S::has()) { return strlen(S::$s); }
                        return 0;
                    }',
            ],
            'assertIfTrueSelfStaticPropertyThroughSubclass' => [
                'code' => '<?php
                    class A {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null self::$s */
                        public static function has(): bool { return self::$s !== null; }
                    }
                    final class B extends A {}
                    function f(): int {
                        if (B::has()) { return strlen(B::$s) + strlen(A::$s); }
                        return 0;
                    }',
            ],
            'assertIfTrueSelfStaticPropertyThroughSubclassInsideIt' => [
                'code' => '<?php
                    class A {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null self::$s */
                        public static function has(): bool { return self::$s !== null; }
                    }
                    final class B extends A {
                        public static function f(): int {
                            if (self::has()) { return strlen(self::$s); }
                            return 0;
                        }
                        public static function g(): int {
                            if (B::has()) { return strlen(self::$s); }
                            return 0;
                        }
                    }',
            ],
            'assertIfTrueStaticStaticPropertyOnStaticTypedObject' => [
                'code' => '<?php
                    class S {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null static::$s */
                        public function has(): bool { return static::$s !== null; }
                        final public function __construct() {}
                        public static function make(): static { return new static(); }
                        public function f(): int {
                            $o = static::make();
                            if ($o->has()) { return strlen(static::$s); }
                            return 0;
                        }
                    }',
            ],
            'assertIfTrueStaticStaticPropertyOutsideTheClass' => [
                'code' => '<?php
                    class S {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null static::$s */
                        public static function has(): bool { return static::$s !== null; }
                    }
                    function direct(): int {
                        if (S::has()) { return strlen(S::$s); }
                        return 0;
                    }',
            ],
            'assertIfFalseSelfStaticPropertyOutsideTheClass' => [
                'code' => '<?php
                    final class S {
                        public static ?string $s = null;
                        /** @psalm-assert-if-false null self::$s */
                        public static function has(): bool { return self::$s !== null; }
                    }
                    function negated(): int {
                        if (!S::has()) { return 0; }
                        return strlen(S::$s);
                    }',
            ],
            'assertSelfStaticPropertyOutsideTheClass' => [
                'code' => '<?php
                    final class S {
                        public static ?string $s = null;
                        /** @psalm-assert !null self::$s */
                        public static function init(): void { self::$s = "a"; }
                    }
                    function f(): int {
                        S::init();
                        return strlen(S::$s);
                    }',
            ],
            'assertSelfStaticPropertyOfConstructorOutsideTheClass' => [
                'code' => '<?php
                    final class S {
                        public static ?string $s = null;
                        /** @psalm-assert !null self::$s */
                        public function __construct() { self::$s = "a"; }
                    }
                    function f(): int {
                        new S();
                        return strlen(S::$s);
                    }',
            ],
            'assertIfTrueSelfStaticPropertyOnFinalObject' => [
                'code' => '<?php
                    final class S {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null static::$s */
                        public function has(): bool { return self::$s !== null; }
                    }
                    function f(S $o): int {
                        if ($o->has()) { return strlen(S::$s); }
                        return 0;
                    }',
            ],
            'assertIfTrueParentStaticPropertyOutsideTheClass' => [
                'code' => '<?php
                    class A {
                        public static ?string $s = null;
                    }
                    final class B extends A {
                        /** @psalm-assert-if-true !null parent::$s */
                        public static function has(): bool { return parent::$s !== null; }
                    }
                    function f(): int {
                        if (B::has()) { return strlen(A::$s); }
                        return 0;
                    }',
            ],
            'assertIfTrueSelfStaticPropertyOfTraitOutsideTheClass' => [
                'code' => '<?php
                    trait T {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null self::$s */
                        public static function has(): bool { return self::$s !== null; }
                    }
                    final class S {
                        use T;
                    }
                    function f(): int {
                        if (S::has()) { return strlen(S::$s); }
                        return 0;
                    }',
            ],
            'assertIfTrueStaticStaticPropertyOnForwardingCall' => [
                'code' => '<?php
                    class S {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null static::$s */
                        public static function has(): bool { return static::$s !== null; }
                        public static function f(): int {
                            if (static::has()) { return strlen(static::$s); }
                            return 0;
                        }
                    }',
            ],
            'implicitComplexAssertionNoCrash' => [
                'code' => '<?php
                    class Foo {
                        private string $status = "";

                        public function assertValidStatusTransition(string $status): void
                        {
                            if (
                                ("canceled" === $this->status && "complete" === $status)
                                || ("canceled" === $this->status && "pending" === $status)
                                || ("complete" === $this->status && "canceled" === $status)
                                || ("complete" === $this->status && "pending" === $status)
                            ) {
                                throw new \LogicException();
                            }
                        }
                    }',
            ],
            'assertArrayIteratorIsIterableOfStrings' => [
                'code' => '<?php
                    /**
                     * @psalm-assert iterable<string> $value
                     * @param mixed $value
                     *
                     * @return void
                     */
                    function assertAllString($value) : void {
                        throw new \Exception(\var_export($value, true));
                    }

                    /**
                     * @param ArrayIterator<string, mixed> $value
                     *
                     * @return ArrayIterator<string, string>
                     */
                    function preserveContainerAllArrayIterator($value) {
                        assertAllString($value);
                        return $value;
                    }',
            ],
            'implicitReflectionParameterAssertion' => [
                'code' => '<?php
                    $method = new ReflectionMethod(stdClass::class);
                    $parameters = $method->getParameters();
                    foreach ($parameters as $parameter) {
                        if ($parameter->hasType()) {
                            $parameter->getType()->__toString();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
            ],
            'reflectionNameTypeClassStringIfNotBuiltin' => [
                'code' => '<?php
                    /** @return class-string|\'self\'|\'static\'|\'parent\'|null */
                    function getPropertyType(\ReflectionProperty $reflectionItem): ?string {
                        $type = $reflectionItem->getType();
                        return ($type instanceof \ReflectionNamedType) && !$type->isBuiltin() ? $type->getName() : null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'reflectionNameTypeClassStringCanDifferFromAClass' => [
                'code' => '<?php
                    final class Envelope {}

                    function check(\ReflectionNamedType $type): bool {
                        if ($type->isBuiltin()) {
                            return false;
                        }

                        $class = $type->getName();

                        return Envelope::class !== $class && $class != Envelope::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringNextToLiteralStringCanDifferFromAClass' => [
                'code' => '<?php
                    class Envelope {}

                    /** @param \'self\'|class-string<Envelope> $name */
                    function check(string $name): void {
                        if ($name !== Envelope::class) {
                            echo $name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'withHasTypeCall' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Param {
                        /**
                         * @psalm-assert-if-true ReflectionType $this->getType()
                         */
                        public function hasType() : bool {
                            return true;
                        }

                        public function getType() : ?ReflectionType {
                            return null;
                        }
                    }

                    function takesParam(Param $p) : void {
                        if ($p->hasType()) {
                            echo $p->getType()->__toString();
                        }
                    }',
            ],
            'assertOnGenericMethodResolvesClassTemplate' => [
                'code' => '<?php
                    final class Item {}

                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /** @return T|null */
                        public function first() { throw new LogicException(); }

                        /** @psalm-assert-if-false null $this->first() */
                        public function isNotEmpty(): bool { return true; }
                    }

                    /** @param Box<Item> $box */
                    function check(Box $box): void {
                        if ($box->isNotEmpty()) {
                            $x = $box->first();
                            /** @psalm-check-type-exact $x = Item */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnType'],
            ],
            'assertOnConditionalReturnResolvesLikeCallWithoutArguments' => [
                'code' => '<?php
                    final class Item {}

                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /**
                         * @template D
                         * @param D|(Closure(): D)|null $default
                         * @return ($default is Closure ? D : (D|T))
                         */
                        public function first($default = null) { throw new LogicException(); }

                        /** @psalm-assert-if-false null $this->first() */
                        public function isNotEmpty(): bool { return true; }
                    }

                    /** @param Box<Item> $box */
                    function check(Box $box): void {
                        if ($box->isNotEmpty()) {
                            $x = $box->first();
                            /** @psalm-check-type-exact $x = Item */;
                        } else {
                            $y = $box->first();
                            /** @psalm-check-type-exact $y = null */;
                        }
                    }',
            ],
            'assertOnIfThisIsMethodKeepsDeclaredReturnType' => [
                'code' => '<?php
                    final class Item {}

                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /**
                         * @template U
                         * @psalm-if-this-is Box<U>
                         * @param (Closure(): U)|null $default
                         * @return U|null
                         */
                        public function first($default = null) { throw new LogicException(); }

                        /** @psalm-assert-if-false null $this->first() */
                        public function isNotEmpty(): bool { return true; }
                    }

                    /** @param Box<Item> $box */
                    function check(Box $box): string {
                        if ($box->isNotEmpty()) {
                            $x = $box->first();
                            // must stay possibly null: the declared type is kept, not resolved to never
                            return $x === null ? "empty" : "item";
                        }

                        return "empty";
                    }',
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnType'],
            ],
            'memoizedCallWithUnboundMethodTemplateResolvesClassTemplate' => [
                'code' => '<?php
                    final class Item {}

                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    class Box {
                        /**
                         * @template U
                         * @return T|null
                         */
                        public function first() { throw new LogicException(); }

                        /** @return T */
                        public function firstOrFail() {
                            if ($this->first() === null) {
                                throw new LogicException();
                            }
                            $x = $this->first();
                            /** @psalm-check-type-exact $x = T */;
                            return $x;
                        }

                        /** @psalm-assert-if-false null $this->first() */
                        public function isNotEmpty(): bool { return true; }
                    }

                    /**
                     * @psalm-immutable
                     * @template V
                     * @extends Box<list<V>>
                     */
                    final class ListBox extends Box {}

                    /** @param Box<Item> $box */
                    function check(Box $box): void {
                        if ($box->first() === null) {
                            throw new LogicException();
                        }
                        $x = $box->first();
                        /** @psalm-check-type-exact $x = Item */;
                    }

                    /** @param ListBox<Item> $box */
                    function checkInherited(ListBox $box): void {
                        if ($box->first() === null) {
                            throw new LogicException();
                        }
                        $x = $box->first();
                        /** @psalm-check-type-exact $x = list<Item> */;
                    }

                    /** @param Box<Item> $box */
                    function checkAsserted(Box $box): void {
                        if ($box->isNotEmpty()) {
                            $x = $box->first();
                            /** @psalm-check-type-exact $x = Item */;
                        }
                    }',
            ],
            'memoizedCallWithUnboundMethodTemplateResolvesDefaultedOne' => [
                'code' => '<?php
                    final class Item {}

                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /**
                         * @template D
                         * @template U
                         * @param D $default
                         * @return T|D
                         */
                        public function first($default = null) { throw new LogicException(); }
                    }

                    /** @param Box<Item> $box */
                    function check(Box $box): void {
                        if ($box->first() === null) {
                            throw new LogicException();
                        }
                        $x = $box->first();
                        /** @psalm-check-type-exact $x = Item */;
                    }',
            ],
            'memoizedCallBindsUnboundMethodTemplateToNever' => [
                'code' => '<?php
                    final class Item {}

                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /** @param T $item */
                        public function __construct(public mixed $item) {}

                        /**
                         * @template U
                         * @return T|U|null
                         */
                        public function first() { throw new LogicException(); }
                    }

                    $box = new Box(new Item());
                    if ($box->first() === null) {
                        throw new LogicException();
                    }
                    $x = $box->first();',
                'assertions' => [
                    '$x===' => 'Item',
                ],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'memoizedCallKeepsUnboundMethodTemplateThatWouldMakeItNever' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /** @param T $item */
                        public function __construct(public mixed $item) {}

                        /**
                         * @template U
                         * @return U
                         */
                        public function only() { throw new LogicException(); }

                        /** @psalm-assert !null $this->only() */
                        public function assertNotEmpty(): void {}

                        /** @psalm-assert-if-true !null $this->only() */
                        public function isNotEmpty(): bool { return true; }
                    }

                    $box = new Box(1);
                    if (!$box->isNotEmpty()) {
                        throw new LogicException();
                    }
                    $x = $box->only();
                    $box = new Box(1);
                    $box->assertNotEmpty();
                    $y = $box->only();',
                'assertions' => [
                    '$x===' => 'U:fn-box::only as mixed',
                    '$y===' => 'U:fn-box::only as mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertTemplatedIterable' => [
                'code' => '<?php
                    class Foo{}

                    /**
                     * @return array<Foo>
                     */
                    function foo(array $foos) : array {
                        allIsInstanceOf($foos, Foo::class);
                        return $foos;
                    }

                    /**
                     * @template ExpectedType of object
                     *
                     * @param mixed $value
                     * @param class-string<ExpectedType> $class
                     * @psalm-assert iterable<ExpectedType> $value
                     */
                    function allIsInstanceOf($value, $class): void {}',
            ],
            'assertionOfAnIterableOfIntsNarrowsAnArrayOrNull' => [
                'code' => '<?php
                    /**
                     * @param mixed $var
                     * @psalm-assert iterable<int> $var
                     */
                    function assertIterableOfInts($var): void {}

                    /** @param list<int>|null $a */
                    function f(?array $a, array $b): void {
                        assertIterableOfInts($a);
                        assertIterableOfInts($b);
                        /** @psalm-check-type-exact $a = list<int> */;
                        /** @psalm-check-type-exact $b = array<array-key, int> */;
                    }',
            ],
            'templatedAssertionOfAnIterableOfASubclassNarrowsAnArrayOfItsParent' => [
                'code' => '<?php
                    class A {}
                    final class B extends A {}

                    /**
                     * @template T of object
                     * @param mixed $value
                     * @param class-string<T> $class
                     * @psalm-assert iterable<T> $value
                     */
                    function allIsInstanceOf($value, string $class): void {}

                    /** @param array<A> $a */
                    function f(array $a): void {
                        allIsInstanceOf($a, B::class);
                        /** @psalm-check-type-exact $a = array<array-key, B> */;
                    }',
            ],
            'implicitReflectionPropertyAssertion' => [
                'code' => '<?php
                    $class = new ReflectionClass(stdClass::class);
                    $properties = $class->getProperties();
                    foreach ($properties as $property) {
                        if ($property->hasType()) {
                            $property->getType()->allowsNull();
                        }
                    }',
                    'assertions' => [],
                    'ignored_issues' => [],
                    'php_version' => '7.4',
            ],
            'onPropertyOfImmutableArgument' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class Aclass {
                        public ?string $b;
                        public function __construct(?string $b) {
                            $this->b = $b;
                        }
                    }

                    /** @psalm-assert !null $item->b */
                    function c(\Aclass $item): void {
                        if (null === $item->b) {
                            throw new \InvalidArgumentException("");
                        }
                    }

                    /** @var \Aclass $a */
                    c($a);
                    echo strlen($a->b);',
            ],
            'inTrueOnPropertyOfImmutableArgument' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class A {
                        public ?int $b;
                        public function __construct(?int $b) {
                            $this->b = $b;
                        }
                    }

                    /** @psalm-assert-if-true !null $item->b */
                    function c(A $item): bool {
                        return null !== $item->b;
                    }

                    function check(int $a): void {}

                    /** @var A $a */

                    if (c($a)) {
                        check($a->b);
                    }',
            ],
            'inFalseOnPropertyOfAImmutableArgument' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class A {
                        public ?int $b;
                        public function __construct(?int $b) {
                            $this->b = $b;
                        }
                    }

                    /** @psalm-assert-if-false !null $item->b */
                    function c(A $item): bool {
                        return null === $item->b;
                    }

                    function check(int $a): void {}

                    /** @var A $a */

                    if (!c($a)) {
                        check($a->b);
                    }',
            ],
            'ifTrueOnNestedPropertyOfArgument' => [
                'code' => '<?php
                    class B {
                        public ?string $c;
                        public function __construct(?string $c) {
                            $this->c = $c;
                        }
                    }

                    /** @psalm-immutable */
                    class Aclass {
                        public B $b;
                        public function __construct(B $b) {
                            $this->b = $b;
                        }
                    }

                    /** @psalm-assert-if-true !null $item->b->c */
                    function c(\Aclass $item): bool {
                        return null !== $item->b->c;
                    }

                    $a = new \Aclass(new \B(null));
                    if (c($a)) {
                        echo strlen($a->b->c);
                    }',
            ],
            'ifFalseOnNestedPropertyOfArgument' => [
                'code' => '<?php
                    class B {
                        public ?string $c;
                        public function __construct(?string $c) {
                            $this->c = $c;
                        }
                    }

                    /** @psalm-immutable */
                    class Aclass {
                        public B $b;
                        public function __construct(B $b) {
                            $this->b = $b;
                        }
                    }

                    /** @psalm-assert-if-false !null $item->b->c */
                    function c(\Aclass $item): bool {
                        return null !== $item->b->c;
                    }

                    $a = new \Aclass(new \B(null));
                    if (!c($a)) {
                        echo strlen($a->b->c);
                    }',
            ],
            'assertOnKeyedArrayWithClassStringOffset' => [
                'code' => '<?php

                    class A
                    {
                        function test(): void
                        {
                            $a = [stdClass::class => ""];

                            /** @var array<class-string, mixed> $b */
                            $b = [];

                            $this->assertSame($a, $b);
                        }

                        /**
                         * @template T
                         * @param T      $expected
                         * @param mixed  $actual
                         * @psalm-assert =T $actual
                         */
                        public function assertSame($expected, $actual): void
                        {
                            return;
                        }
                    }',
            ],
            'assertOnKeyedArrayWithSpecialCharsInNames' => [
                'code' => '<?php

                    class Foo {
                        /** @var array<string, int> */
                        public array $bar;

                        /**
                         * @param array<string, int> $bar
                         */
                        public function __construct(array $bar) {
                            $this->bar = $bar;
                        }
                    }

                    $expected = [
                        "#[]" => 21,
                        "<<>>" => 6,
                    ];

                    $foo = new Foo($expected);
                    assertSame($expected, $foo->bar);

                    /**
                     * @psalm-template ExpectedType
                     * @psalm-param ExpectedType $expected
                     * @psalm-param mixed $actual
                     * @psalm-assert =ExpectedType $actual
                     */
                    function assertSame($expected, $actual): void {
                        if ($expected !== $actual) {
                            throw new Exception("Expected doesn\'t match actual");
                        }
                    }',
            ],
            'dontForgetAssertionAfterIrrelevantNonMutationFreeCall' => [
                'code' => '<?php
                    class Foo
                    {
                        public ?string $bar = null;

                        public function nonMutationFree(): void {}
                    }

                    /**
                     * @psalm-assert-if-true !null $foo->bar
                     * @psalm-mutation-free
                     */
                    function assertBarNotNull(Foo $foo): bool
                    {
                        return $foo->bar !== null;
                    }

                    $foo = new Foo();

                    if (assertBarNotNull($foo)) {
                        $foo->nonMutationFree();
                        requiresString($foo->bar);
                    }

                    function requiresString(string $_str): void {}
                ',
            ],
            'referencesDontBreakAssertions' => [
                'code' => '<?php
                    /** @var string|null */
                    $foo = "";
                    $bar = &$foo;
                    $baz = &$foo;

                    if (assertNotNull($foo)) {
                        requiresString($foo);
                    }

                    /**
                     * @param mixed $foo
                     * @psalm-assert-if-true !null $foo
                     */
                    function assertNotNull($foo): bool
                    {
                        return $foo !== null;
                    }

                    function requiresString(string $_str): void {}
                ',
            ],
            'applyAssertionsToReferences' => [
                'code' => '<?php
                    /** @var string|null */
                    $foo = "";
                    $bar = &$foo;

                    if (assertNotNull($foo)) {
                        requiresString($bar);
                    }

                    /**
                     * @param mixed $foo
                     * @psalm-assert-if-true !null $foo
                     */
                    function assertNotNull($foo): bool
                    {
                        return $foo !== null;
                    }

                    function requiresString(string $_str): void {}
                ',
            ],
            'applyAssertionsFromReferences' => [
                'code' => '<?php
                    /** @var string|null */
                    $foo = "";
                    $bar = &$foo;

                    if (assertNotNull($bar)) {
                        requiresString($foo);
                    }

                    /**
                     * @param mixed $foo
                     * @psalm-assert-if-true !null $foo
                     */
                    function assertNotNull($foo): bool
                    {
                        return $foo !== null;
                    }

                    function requiresString(string $_str): void {}
                ',
            ],
            'applyAssertionsOnPropertiesToReferences' => [
                'code' => '<?php
                    class Foo
                    {
                        public ?string $bar = null;
                    }

                    /**
                     * @psalm-assert-if-true !null $foo->bar
                     */
                    function assertBarNotNull(Foo $foo): bool
                    {
                        return $foo->bar !== null;
                    }

                    $foo = new Foo();
                    $bar = &$foo;

                    if (assertBarNotNull($foo)) {
                        requiresString($bar->bar);
                    }

                    function requiresString(string $_str): void {}
                ',
            ],
            'applyAssertionsOnPropertiesFromReferences' => [
                'code' => '<?php
                    class Foo
                    {
                        public ?string $bar = null;
                    }

                    /**
                     * @psalm-assert-if-true !null $foo->bar
                     */
                    function assertBarNotNull(Foo $foo): bool
                    {
                        return $foo->bar !== null;
                    }

                    $foo = new Foo();
                    $bar = &$foo;

                    if (assertBarNotNull($bar)) {
                        requiresString($foo->bar);
                    }

                    function requiresString(string $_str): void {}
                ',
            ],
            'applyAssertionsOnPropertiesToReferencesWithConditionalOperator' => [
                'code' => '<?php
                    class Foo
                    {
                        public ?string $bar = null;
                    }

                    /**
                     * @psalm-assert-if-true !null $foo->bar
                     */
                    function assertBarNotNull(Foo $foo): bool
                    {
                        return $foo->bar !== null;
                    }

                    $foo = new Foo();
                    $bar = &$foo;

                    requiresString(assertBarNotNull($foo) ? $bar->bar : "bar");

                    function requiresString(string $_str): void {}
                ',
            ],
            'assertInArrayWithTemplateDontCrash' => [
                'code' => '<?php
                    class A{
                        /**
                         * @template T
                         * @param array<T> $objects
                         * @return array<T>
                         */
                        private function uniquateObjects(array $objects) : array
                        {
                            $uniqueObjects = [];
                            foreach ($objects as $object) {
                                if (in_array($object, $uniqueObjects, true)) {
                                    continue;
                                }
                                $uniqueObjects[] = $object;
                            }

                            return $uniqueObjects;
                        }
                    }
                ',
            ],
            'assertionOnMagicProperty' => [
                'code' => '<?php
                    /**
                     * @property ?string $b
                     */
                    class A {
                        /** @psalm-mutation-free */
                        public function __get(string $key) {return "";}
                        public function __set(string $key, string $value): void {}
                    }

                    $a = new A;

                    /** @psalm-assert-if-true  string $arg->b */
                    function assertString(A $arg): bool {return $arg->b !== null;}

                    if (assertString($a)) {
                        requiresString($a->b);
                    }

                    function requiresString(string $_str): void {}
                ',
            ],
            'assertionOnPhpDocPropertyWithAllowDynamicProperties' => [
                'code' => '<?php
                    /** @property ?string $maybe */
                    #[\AllowDynamicProperties]
                    class Bag {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    function readValue(Bag $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'assertionOnPhpDocPropertyWithInheritedAllowDynamicProperties' => [
                'code' => '<?php
                    #[\AllowDynamicProperties]
                    class ParentBag {}

                    /** @property ?string $maybe */
                    class Bag extends ParentBag {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    function readValue(Bag $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'assertionOnPhpDocPropertyWithCountableIntersection' => [
                'code' => '<?php
                    /** @property ?string $maybe */
                    #[\AllowDynamicProperties]
                    class Bag {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag&Countable $a): bool { return $a->maybe !== null; }

                    function readValue(Bag&Countable $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'assertionOnPhpDocPropertyOfArrayObject' => [
                'code' => '<?php
                    /**
                     * @property ?string $maybe
                     * @extends ArrayObject<string, string|null>
                     */
                    class Bag extends ArrayObject {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    function readValue(Bag $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImmutableDependency'],
            ],
            'assertionOnMagicPropertyWithInheritedMutationFreeGet' => [
                'code' => '<?php
                    class ParentBag {
                        /** @psalm-capabilities read-props */
                        public function __get(string $key): ?string { return null; }
                    }

                    /** @property ?string $maybe */
                    class Bag extends ParentBag {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    function readValue(Bag $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
            ],
            'assertionOnAPropertyTheCallerCannotSeeIsDroppedWithoutAnIssue' => [
                'code' => '<?php
                    final class Token
                    {
                        private ?string $value = null;

                        public function set(string $v): void { $this->value = $v; }

                        /** @psalm-assert-if-true !null $t->value */
                        public static function isFilled(Token $t): bool { return $t->value !== null; }

                        /** @psalm-assert !null $t->value */
                        public static function assertFilled(Token $t): void {
                            if ($t->value === null) {
                                throw new RuntimeException();
                            }
                        }

                        public static function length(Token $t): int
                        {
                            return self::isFilled($t) ? strlen($t->value) : 0;
                        }
                    }

                    function describe(Token $t): string
                    {
                        return Token::isFilled($t) ? "filled" : "empty";
                    }

                    function check(Token $t): void
                    {
                        Token::assertFilled($t);
                    }

                    final class WithGet
                    {
                        protected ?string $value = null;

                        public function __get(string $name): ?string {
                            return rand(0, 1) ? "a" : null;
                        }

                        /** @psalm-assert-if-true !null $t->value */
                        public static function isFilled(WithGet $t): bool { return $t->value !== null; }
                    }

                    function describeWithGet(WithGet $t): string
                    {
                        return WithGet::isFilled($t) ? "filled" : "empty";
                    }',
            ],
            'assertionOnAPropertyTheCallerSeesOrReadsThroughAMutationFreeGet' => [
                'code' => '<?php
                    /** @property ?string $maybe */
                    class Bag {
                        protected ?string $maybe = null;

                        /** @psalm-capabilities read-props */
                        public function __get(string $key): ?string { return null; }

                        /** @psalm-assert-if-true !null $a->maybe */
                        public static function hasValue(Bag $a): bool { return $a->maybe !== null; }

                        public function readInside(Bag $a): string {
                            return self::hasValue($a) ? $a->maybe : "";
                        }
                    }

                    final class ChildBag extends Bag {
                        public function readInChild(Bag $a): string {
                            return self::hasValue($a) ? $a->maybe : "";
                        }
                    }

                    function readOutside(Bag $a): string {
                        return Bag::hasValue($a) ? $a->maybe : "";
                    }',
            ],
            'assertionOnMagicPropertyWithTraitMutationFreeGet' => [
                'code' => '<?php
                    trait BagGetter {
                        /** @psalm-capabilities read-props */
                        public function __get(string $key): ?string { return null; }
                    }

                    /** @property ?string $maybe */
                    class Bag {
                        use BagGetter;
                    }

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    function readValue(Bag $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
            ],
            'assertionOnMagicPropertyWithMutationFreeGetOfInterface' => [
                'code' => '<?php
                    interface Getter {
                        /** @psalm-mutation-free */
                        public function __get(string $key): ?string;
                    }

                    /** @property ?string $maybe */
                    abstract class Bag implements Getter {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    function readValue(Bag $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
            ],
            'assertionOnMagicPropertyWithMutationFreeGetOfIntersection' => [
                'code' => '<?php
                    interface Getter {
                        /** @psalm-mutation-free */
                        public function __get(string $key): ?string;
                    }

                    /** @property ?string $maybe */
                    #[\AllowDynamicProperties]
                    class Bag {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag&Getter $a): bool { return $a->maybe !== null; }

                    function readValue(Bag&Getter $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'assertionOnMagicPropertyWithPureAndImpureGetOfIntersection' => [
                'code' => '<?php
                    interface Getter {
                        public function __get(string $key): ?string;
                    }

                    /** @property ?string $maybe */
                    class Bag {
                        /** @psalm-mutation-free */
                        public function __get(string $key): ?string { return null; }
                    }

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag&Getter $a): bool { return $a->maybe !== null; }

                    function readValue(Bag&Getter $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'assertionOnMagicPropertyWithMutationFreeGetAndTemplateIntersection' => [
                'code' => '<?php
                    interface Getter {
                        public function __get(string $key): ?string;
                    }

                    /** @property ?string $maybe */
                    class Bag {
                        /** @psalm-mutation-free */
                        public function __get(string $key): ?string { return null; }
                    }

                    /**
                     * @template T of Getter
                     * @param Bag&T $a
                     * @psalm-assert-if-true !null $a->maybe
                     */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    /**
                     * @template T of Getter
                     * @param Bag&T $a
                     */
                    function readValue(Bag $a): string {
                        return hasValue($a) ? $a->maybe : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'assertionOnPropertyReturnedByMethod' => [
                'code' => '<?php
                    class a {
                        public ?int $id = null;
                        /**
                         * @psalm-mutation-free
                         *
                         * @psalm-assert-if-true !null $this->id
                         */
                        public function isExists(): bool {
                            return $this->id !== null;
                        }
                    }

                    class b {
                        public ?int $id = null;
                        public function __construct(private a $a) {
                            if ($this->getA()->isExists()) {
                                /** @psalm-check-type-exact $this->id = ?int */
                            }
                        }
                        public function getA(): a { return $this->a; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertWithEmptyStringOnKeyedArray' => [
                'code' => '<?php
                    class A
                    {
                        function test(): void
                        {
                            $a = ["" => ""];

                            /** @var array<string, mixed> $b */
                            $b = [];

                            $this->assertSame($a, $b);
                        }

                        /**
                         * @template T
                         * @param T      $expected
                         * @param mixed $actual
                         * @psalm-assert =T $actual
                         */
                        public function assertSame($expected, $actual): void
                        {
                            return;
                        }
                    }
                ',
            ],
            'assertNonEmptyStringWithLowercaseString' => [
                'code' => '<?php

                    /** @psalm-assert non-empty-string $input */
                    function assertLowerCase(string $input): void { throw new \Exception($input . " irrelevant"); }

                    /**
                     * @param lowercase-string $input
                     * @return non-empty-lowercase-string
                     */
                    function makeLowerNonEmpty(string $input): string
                    {
                        assertLowerCase($input);

                        return $input;
                    }',
            ],
            'assertOneOfValuesWithinArray' => [
                'code' => '<?php

                    /**
                     * @template T
                     * @param mixed $input
                     * @param array<array-key,T> $values
                     * @psalm-assert =T $input
                     */
                    function assertOneOf($input, array $values): void {}

                    /** @param "a" $value */
                    function consumeSpecificStringValue(string $value): void {}

                    /** @param literal-string $value */
                    function consumeLiteralStringValue(string $value): void {}

                    function consumeAnyIntegerValue(int $value): void {}

                    function consumeAnyFloatValue(float $value): void {}

                    /** @var string $string */
                    $string;

                    /** @var string $anotherString */
                    $anotherString;

                    /** @var null|string $nullableString */
                    $nullableString;

                    /** @var mixed $maybeInt */
                    $maybeInt;
                    /** @var mixed $maybeFloat */
                    $maybeFloat;

                    assertOneOf($string, ["a"]);
                    consumeSpecificStringValue($string);

                    assertOneOf($anotherString, ["a", "b", "c"]);
                    consumeLiteralStringValue($anotherString);

                    assertOneOf($nullableString, ["a", "b", "c"]);
                    assertOneOf($nullableString, ["a", "c"]);

                    assertOneOf($maybeInt, [1, 2, 3]);
                    consumeAnyIntegerValue($maybeInt);

                    assertOneOf($maybeFloat, [1.5, 2.5, 3.5]);
                    consumeAnyFloatValue($maybeFloat);

                    /** @var "a"|"b"|"c" $abc */
                    $abc;

                    /** @param "a"|"b" $aOrB */
                    function consumeAOrB(string $aOrB): void {}
                    assertOneOf($abc, ["a", "b"]);
                    consumeAOrB($abc);
                ',
            ],
            'assertDocblockTypeContradictionCorrectType' => [
                'code' => '<?php
                    function takesAnInt(int $i): void {}

                    function takesAFloat(float $i): void {}

                    $foo = rand() / 2;

                    /** @psalm-suppress TypeDoesNotContainType */
                    if (is_int($foo) || !is_float($foo)) {
                        takesAnInt($foo);
                        exit;
                    }

                    takesAFloat($foo);',
            ],
            'assertOnPropertyValue' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        public array $foo = [];
                    };


                    /** @psalm-assert array{a:1} $o->foo */
                    function change(Foo $o): void
                    {
                        $o->foo = ["a" => 1];
                    }
                    $o = new Foo;
                    change($o);
                    PHP,
                'assertions' => [
                    '$o->foo===' => 'array{a: 1}',
                ],
            ],
            'assertionOfBackedEnumValuesWithValueOf' => [
                'code' => '<?php
                    enum StringEnum: string
                    {
                        case FOO = "foo";
                        case BAR = "bar";
                        case BAZ = "baz";
                    }

                    enum IntEnum: int
                    {
                        case FOO = 1;
                        case BAR = 2;
                        case BAZ = 3;
                    }

                    /** @psalm-assert value-of<StringEnum::BAR|StringEnum::FOO> $foo */
                    function assertSomeString(string $foo): void
                    {}

                    /** @psalm-assert value-of<IntEnum::BAR|IntEnum::FOO> $foo */
                    function assertSomeInt(int $foo): void
                    {}

                    /** @psalm-assert value-of<StringEnum|IntEnum> $foo */
                    function assertAnyEnumValue(string|int $foo): void
                    {}

                    /** @param "foo"|"bar" $foo */
                    function takesSomeStringFromEnum(string $foo): StringEnum
                    {
                        return StringEnum::from($foo);
                    }

                    /** @param 1|2 $foo */
                    function takesSomeIntFromEnum(int $foo): IntEnum
                    {
                        return IntEnum::from($foo);
                    }

                    /** @var non-empty-string $string */
                    $string = null;
                    /** @var positive-int $int */
                    $int = null;

                    assertSomeString($string);
                    takesSomeStringFromEnum($string);

                    assertSomeInt($int);
                    takesSomeIntFromEnum($int);

                    /** @var string|int $potentialEnumValue */
                    $potentialEnumValue = null;
                    assertAnyEnumValue($potentialEnumValue);
                ',
                'assertions' => [
                    '$potentialEnumValue===' => "'bar'|'baz'|'foo'|1|2|3",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertStringIsNonEmptyString' => [
                'code' => '<?php
                    /** @var string $str */;
                    /** @var string|int $stringOrInt */;

                    if (isNonEmptyString($str)) {
                        /** @psalm-check-type-exact $str = non-empty-string */;
                    } else {
                        /** @psalm-check-type-exact $str = string */;
                    }

                    if (isNonEmptyString($stringOrInt)) {
                        /** @psalm-check-type-exact $stringOrInt = non-empty-string */;
                    } else {
                        /** @psalm-check-type-exact $stringOrInt = string|int */;
                    }

                    /**
                     * @param mixed $_str
                     * @psalm-assert-if-true non-empty-string $_str
                     */
                    function isNonEmptyString($_str): bool
                    {
                        return true;
                    }
                    ',
            ],
            'assertStringIsNonEmptyStringInNamespace' => [
                'code' => '<?php
                    namespace X;
                    /** @var string $str */;
                    /** @var string|int $stringOrInt */;

                    if (isNonEmptyString($str)) {
                        /** @psalm-check-type-exact $str = non-empty-string */;
                    } else {
                        /** @psalm-check-type-exact $str = string */;
                    }

                    if (isNonEmptyString($stringOrInt)) {
                        /** @psalm-check-type-exact $stringOrInt = non-empty-string */;
                    } else {
                        /** @psalm-check-type-exact $stringOrInt = string|int */;
                    }

                    /**
                     * @param mixed $_str
                     * @psalm-assert-if-true non-empty-string $_str
                     */
                    function isNonEmptyString($_str): bool
                    {
                        return true;
                    }
                    ',
            ],
            'closedInheritanceOfAConcreteClassKeepsTheClassItself' => [
                'code' => '<?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BarClass extends BaseClass {}

                    function f(BaseClass $v): void {
                        if (!$v instanceof FooClass) {
                            /** @psalm-check-type-exact $v = BarClass|BaseClass */
                        }
                    }',
            ],
            'closedInheritanceOfAnAbstractClassDoesNotKeepTheClassItself' => [
                'code' => '<?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    abstract class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BarClass extends BaseClass {}

                    function f(BaseClass $v): void {
                        if (!$v instanceof FooClass) {
                            /** @psalm-check-type-exact $v = BarClass */
                        }
                    }',
            ],
            'assertObjectWithClosedInheritance' => [
                'code' => '<?php
                    /**
                     * @psalm-inheritors FirstChoice|SecondChoice|ThirdChoice
                     */
                    interface Choice
                    {
                    }

                    final class FirstChoice implements Choice
                    {
                    }

                    final class SecondChoice implements Choice
                    {
                    }

                    final class ThirdChoice implements Choice
                    {
                    }

                    /**
                     * @psalm-assert-if-true FirstChoice $choice
                     */
                    function isFirstChoice(Choice $choice): bool
                    {
                        return $choice instanceof FirstChoice;
                    }

                    /**
                     * @psalm-assert-if-true SecondChoice $choice
                     */
                    function isSecondChoice(Choice $choice): bool
                    {
                        return $choice instanceof SecondChoice;
                    }

                    function testFirstChoice(Choice $choice): void
                    {
                        if (isFirstChoice($choice)) {
                            /** @psalm-check-type-exact $choice = FirstChoice */
                        } else {
                            /** @psalm-check-type-exact $choice = SecondChoice|ThirdChoice */
                        }
                    }

                    function testFirstAndSecondChoice(Choice $choice): void
                    {
                        if (isFirstChoice($choice)) {
                            /** @psalm-check-type-exact $choice = FirstChoice */
                        } elseif (isSecondChoice($choice)) {
                            /** @psalm-check-type-exact $choice = SecondChoice */
                        } else {
                            /** @psalm-check-type-exact $choice = ThirdChoice */
                        }
                    }',
            ],
            'assertObjectWithClosedInheritanceWithMatch' => [
                'code' => '<?php
                    /**
                     * @psalm-inheritors FirstChoice|SecondChoice|ThirdChoice
                     */
                    interface Choice
                    {
                    }

                    final class FirstChoice implements Choice {}
                    final class SecondChoice implements Choice {}
                    final class ThirdChoice implements Choice {}

                    /**
                     * @psalm-assert-if-true FirstChoice $choice
                     */
                    function isFirstChoice(Choice $choice): bool
                    {
                        return $choice instanceof FirstChoice;
                    }

                    /**
                     * @psalm-assert-if-true SecondChoice $choice
                     */
                    function isSecondChoice(Choice $choice): bool
                    {
                        return $choice instanceof SecondChoice;
                    }

                    function testFirstChoice(FirstChoice $_first): string
                    {
                        return "first";
                    }

                    function testSecondOrThirdChoice(SecondChoice|ThirdChoice $_first): string
                    {
                        return "second or third";
                    }

                    function getLabel(Choice $choice): string
                    {
                        return match (true) {
                            isFirstChoice($choice) => testFirstChoice($choice),
                            default => testSecondOrThirdChoice($choice),
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertTemplatedObjectWithClosedInheritance' => [
                'code' => '<?php
                    /**
                     * @template-covariant E
                     * @template-covariant A
                     * @psalm-inheritors Left<E> | Right<A>
                     */
                    interface Either {
                        /** @psalm-assert-if-true Left<E> $this */
                        public function isLeft(): bool;

                        /** @psalm-assert-if-true Right<A> $this */
                        public function isRight(): bool;
                    }

                    /**
                     * @template E
                     * @implements Either<E, never>
                     */
                    final class Left implements Either {
                        public function isLeft(): bool
                        {
                            return true;
                        }
                        public function isRight(): bool
                        {
                            return false;
                        }
                    }

                    /**
                     * @template A
                     * @implements Either<never, A>
                     */
                    final class Right implements Either {
                        public function isLeft(): bool
                        {
                            return false;
                        }
                        public function isRight(): bool
                        {
                            return true;
                        }
                    }

                    /**
                     * @template E
                     * @template A
                     * @param Either<E, A> $either
                     * @psalm-assert-if-true Left<E> $either
                     */
                    function isLeft(Either $either): bool
                    {
                        return $either instanceof Left;
                    }

                    /**
                     * @template E
                     * @template A
                     * @param Either<E, A> $either
                     * @psalm-assert-if-true Right<A> $either
                     */
                    function isRight(Either $either): bool
                    {
                        return $either instanceof Right;
                    }

                    /**
                     * @return Either<OutOfRangeException, int>
                     */
                    function getEither(): Either
                    {
                        throw new RuntimeException("???");
                    }

                    /**
                     * @param Left<OutOfRangeException> $_left
                     */
                    function testLeft(Left $_left): void {}

                    /**
                     * @param Right<int> $_right
                     */
                    function testRight(Right $_right): void {}

                    /** @param Either<OutOfRangeException, int> $either */
                    function isLeftFunctionIfElse(Either $either): void
                    {
                        if (isLeft($either)) {
                            /** @psalm-check-type-exact $either = Left<OutOfRangeException> */
                            testLeft($either);
                        } else {
                            /** @psalm-check-type-exact $either = Right<int> */
                            testRight($either);
                        }
                    }

                    /** @param Either<OutOfRangeException, int> $either */
                    function isRightFunctionIfElse(Either $either): void
                    {
                        if (isRight($either)) {
                            testRight($either);
                            /** @psalm-check-type-exact $either = Right<int> */
                        } else {
                            /** @psalm-check-type-exact $either = Left<OutOfRangeException> */
                            testLeft($either);
                        }
                    }

                    /** @param Either<OutOfRangeException, int> $either */
                    function testRightFunctionTernary(Either $either): void
                    {
                        isRight($either) ? testRight($either) : testLeft($either);
                    }

                    /** @param Either<OutOfRangeException, int> $either */
                    function testLeftFunctionTernary(Either $either): void
                    {
                        isLeft($either) ? testLeft($either) : testRight($either);
                    }

                    /** @param Either<OutOfRangeException, int> $either */
                    function isLeftMethodIfElse(Either $either): void
                    {
                        if ($either->isLeft()) {
                            /** @psalm-check-type-exact $either = Left<OutOfRangeException> */
                            testLeft($either);
                        } else {
                            /** @psalm-check-type-exact $either = Right<int> */
                            testRight($either);
                        }
                    }

                    /** @param Either<OutOfRangeException, int> $either */
                    function isRightMethodIfElse(Either $either): void
                    {
                        if ($either->isRight()) {
                            testRight($either);
                            /** @psalm-check-type-exact $either = Right<int> */
                        } else {
                            /** @psalm-check-type-exact $either = Left<OutOfRangeException> */
                            testLeft($either);
                        }
                    }

                    /** @param Either<OutOfRangeException, int> $either */
                    function testRightMethodTernary(Either $either): void
                    {
                        $either->isRight() ? testRight($either) : testLeft($either);
                    }

                    /** @param Either<OutOfRangeException, int> $either */
                    function testLeftMethodTernary(Either $either): void
                    {
                        $either->isLeft() ? testLeft($either) : testRight($either);
                    }',
            ],
            'negatedInstanceofClosedInheritanceTooFewTemplateParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @psalm-inheritors A|B
                     */
                    interface I {}
                    /** @implements I<int, string> */
                    final class A implements I {}
                    /** @implements I<int, string> */
                    final class B implements I {}

                    /** @param I<int> $x */
                    function f(I $x): void {
                        if (!$x instanceof A) {
                            /** @psalm-check-type-exact $x = B */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'negatedInstanceofClosedInheritanceTooFewTemplateParamsUsesAsType' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @template-covariant U of string
                     * @psalm-inheritors A<T, U> | B<T, U>
                     */
                    interface I {}
                    /**
                     * @template-covariant T
                     * @template-covariant U of string
                     * @implements I<T, U>
                     */
                    final class A implements I {}
                    /**
                     * @template-covariant T
                     * @template-covariant U of string
                     * @implements I<T, U>
                     */
                    final class B implements I {}

                    /** @param I<int> $x */
                    function f(I $x): void {
                        if (!$x instanceof A) {
                            /** @psalm-check-type-exact $x = B<int, string> */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam', 'InheritorViolation'],
            ],
            'inheritorsNamedByAnImportedTypeAliasAreNarrowed' => [
                'code' => '<?php
                    /** @psalm-type Allowed = A|B */
                    class Types {}

                    /**
                     * @psalm-import-type Allowed from Types
                     * @psalm-inheritors Allowed
                     */
                    interface I {}
                    class A implements I {}
                    class B implements I {}

                    function f(I $x): void {
                        if (!$x instanceof A) {
                            /** @psalm-check-type-exact $x = B */;
                        }
                    }',
            ],
            'assertedTemplateOfAConstructedObjectIsWhatWasGivenToIt' => [
                'code' => '<?php
                    class A {}

                    /** @template T of object */
                    final class Same {
                        /** @param T $o */
                        public function __construct(public object $o) {}

                        /** @psalm-assert-if-true =T $x */
                        public function is(object $x): bool {
                            return $x instanceof $this->o;
                        }
                    }

                    function any(object $o, object $p): object {
                        if ((new ReflectionClass($p))->isInstance($o)) {
                            return $o;
                        }

                        $same = new Same($p);
                        if ($same->is($o)) {
                            return $o;
                        }
                        return $p;
                    }

                    function ofAClass(object $o): void {
                        $same = new Same(new A);
                        if ($same->is($o)) {
                            /** @psalm-check-type-exact $o = A */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertedTemplateOfAConstructedObjectGivenNothingSaysNothing' => [
                'code' => '<?php
                    /** @template T */
                    final class Set {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T $x */
                        public function add($x): void {
                            $this->items[] = $x;
                        }

                        /** @psalm-assert-if-true T $x */
                        public function has(mixed $x): bool {
                            return in_array($x, $this->items, true);
                        }

                        /** @psalm-assert-if-false T $x */
                        public function lacks(mixed $x): bool {
                            return !in_array($x, $this->items, true);
                        }

                        /** @psalm-assert-if-true !T $x */
                        public function isOther(mixed $x): bool {
                            return !in_array($x, $this->items, true);
                        }

                        /** @psalm-assert T $x */
                        public function check(mixed $x): void {}
                    }

                    function f(int|string $v): void {
                        $set = new Set();
                        if ($set->has($v)) {
                            /** @psalm-check-type-exact $v = int|string */;
                        } else {
                            /** @psalm-check-type-exact $v = int|string */;
                        }
                        if ($set->lacks($v)) {
                            /** @psalm-check-type-exact $v = int|string */;
                        }
                        if ($set->isOther($v)) {
                            /** @psalm-check-type-exact $v = int|string */;
                        }
                        $set->check($v);
                        /** @psalm-check-type-exact $v = int|string */;

                        $set->add(1);
                        $set->check($v);
                        /** @psalm-check-type-exact $v = 1 */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedInstanceofClosedInheritanceKeepsTheIntersection' => [
                'code' => '<?php
                    /** @psalm-inheritors A|B */
                    interface I {}
                    class A implements I {}
                    class B implements I {}

                    interface Tagged {
                        public function tag(): string;
                    }

                    /** @param I&Countable $x */
                    function f(I $x): int {
                        if (!$x instanceof A) {
                            /** @psalm-check-type-exact $x = B&Countable */
                            return $x->count();
                        }
                        return 0;
                    }

                    /** @param I&Countable&Tagged $x */
                    function g(I $x): string {
                        if (!$x instanceof B) {
                            /** @psalm-check-type-exact $x = A&Countable&Tagged */
                            return $x->tag();
                        }
                        return "";
                    }',
            ],
            'negatedInstanceofClosedInheritanceOfAGenericKeepsTheIntersection' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors A<T>|B<T>
                     */
                    interface I {}
                    /**
                     * @template T
                     * @implements I<T>
                     */
                    class A implements I {}
                    /**
                     * @template T
                     * @implements I<T>
                     */
                    class B implements I {}

                    /** @param I<int>&Countable $x */
                    function f(I $x): int {
                        if (!$x instanceof A) {
                            /** @psalm-check-type-exact $x = B<int>&Countable */
                            return $x->count();
                        }
                        return 0;
                    }',
            ],
            'negatedInstanceofClosedInheritanceKeepsTheTypeArguments' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors Leaf|Tree
                     */
                    interface Node {
                        /** @return T */
                        public function getValue(): mixed;
                    }
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Leaf implements Node {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}
                        public function getValue(): mixed { return $this->value; }
                    }
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Tree implements Node {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}
                        public function getValue(): mixed { return $this->value; }
                    }

                    /** @param Node<int> $node */
                    function f(Node $node): int {
                        if (!$node instanceof Tree) {
                            /** @psalm-check-type-exact $node = Leaf<int> */
                            return $node->getValue();
                        }
                        return 0;
                    }

                    /** @param Node<int>&Countable $node */
                    function g(Node $node): void {
                        if (!$node instanceof Tree) {
                            /** @psalm-check-type-exact $node = Leaf<int>&Countable */;
                        }
                    }

                    /** @param Node<*> $node */
                    function h(Node $node): void {
                        if (!$node instanceof Tree) {
                            /** @psalm-check-type-exact $node = Leaf<*> */;
                        }
                    }

                    function i(Node $node): void {
                        if (!$node instanceof Tree) {
                            /** @psalm-check-type-exact $node = Leaf */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'negatedInstanceofClosedInheritanceMapsTheTypeArgumentsToTheTemplatesOfTheInheritor' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     * @psalm-inheritors Swapped|Fewer|More|Wrapped|Fixed|Indirect|None
                     */
                    interface Map {}
                    /**
                     * @template V
                     * @template K
                     * @implements Map<K, V>
                     */
                    final class Swapped implements Map {}
                    /**
                     * @template V
                     * @implements Map<int, V>
                     */
                    class Fewer implements Map {}
                    /**
                     * @template K
                     * @template Extra
                     * @template V
                     * @implements Map<K, V>
                     */
                    final class More implements Map {}
                    /**
                     * @template K
                     * @template V
                     * @implements Map<K, list<V>>
                     */
                    final class Wrapped implements Map {}
                    /**
                     * @template Extra
                     * @implements Map<int, string>
                     */
                    final class Fixed implements Map {}
                    /**
                     * @template T
                     * @extends Fewer<T>
                     */
                    final class Indirect extends Fewer {}
                    /** @implements Map<int, string> */
                    final class None implements Map {}

                    final class Other {}

                    /** @param Map<int, string>|Other $map */
                    function f(object $map): void {
                        if (!$map instanceof Other) {
                            /** @psalm-check-type-exact $map = Fewer<string>|Fixed|Indirect<string>|More|None|Swapped<string, int>|Wrapped */;
                        }
                    }',
            ],
            'negatedInstanceofClosedInheritanceKeepsAnInheritorWhoseTypeArgumentsAreNotAllKnown' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors ListHolder
                     */
                    interface Holder {}
                    /**
                     * @template U of object
                     * @implements Holder<list<U>>
                     */
                    final class ListHolder implements Holder {}

                    final class Other {}

                    /** @param Holder<list<object>> $_holder */
                    function takesHolder(Holder $_holder): void {}

                    /** @param Holder<list<object>>|Other $value */
                    function f(object $value): void {
                        if (!$value instanceof Other) {
                            takesHolder($value);
                        }
                    }',
            ],
            'negatedInstanceofClosedInheritanceKeepsTheTypeArgumentsTheListWrites' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors Leaf<T>|Tree|Fixed<string>
                     */
                    interface Node {}
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Leaf implements Node {}
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Tree implements Node {}
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Fixed implements Node {}

                    final class Other {}

                    /** @param Node<int>|Other $node */
                    function f(object $node): void {
                        if (!$node instanceof Other) {
                            /** @psalm-check-type-exact $node = Fixed<string>|Leaf<int>|Tree<int> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InheritorViolation'],
            ],
            'negatedInstanceofClosedInheritanceKeepsTheProjectionsOfTheTypeArguments' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors W<T>|X
                     */
                    interface Wr {
                        /** @param T $t */
                        public function set($t): void;
                    }
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class W implements Wr {}
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class X implements Wr {}

                    /** @param Wr<covariant int> $n */
                    function covariant(Wr $n): void {
                        if (!$n instanceof X) {
                            /** @psalm-check-type-exact $n = W<covariant int> */;
                        }
                    }

                    /** @param Wr<contravariant int> $n */
                    function contravariant(Wr $n): void {
                        if (!$n instanceof X) {
                            /** @psalm-check-type-exact $n = W<contravariant int> */;
                        }
                    }

                    /** @param Wr<*> $n */
                    function star(Wr $n): void {
                        if (!$n instanceof X) {
                            /** @psalm-check-type-exact $n = W<*> */;
                        }
                    }

                    /** @param Wr<int> $n */
                    function invariant(Wr $n): void {
                        if (!$n instanceof X) {
                            /** @psalm-check-type-exact $n = W<int> */;
                        }
                    }',
            ],
            'negatedInstanceofClosedInheritanceCombinesTheInheritorsOfOneClass' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @psalm-inheritors W<T>|W<5>|X
                     */
                    interface Wr {
                        /** @return T */
                        public function get();
                    }
                    /**
                     * @template-covariant T
                     * @implements Wr<T>
                     */
                    abstract class W implements Wr {}
                    /**
                     * @template-covariant T
                     * @implements Wr<T>
                     */
                    abstract class X implements Wr {}

                    /** @param Wr<int> $n */
                    function f(Wr $n): void {
                        if (!$n instanceof X) {
                            /** @psalm-check-type-exact $n = W<int> */;
                            if ($n->get() === 6) {}
                        }
                    }',
            ],
            'negatedInstanceofClosedInheritanceMakesAStarOfAnotherProjectionThanTheListWrites' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors R<covariant T>|Y
                     */
                    interface Wr {
                        /** @param T $t */
                        public function set($t): void;
                    }
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class R implements Wr {}
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class Y implements Wr {}

                    /** @param Wr<contravariant int> $n */
                    function contravariant(Wr $n): void {
                        if (!$n instanceof Y) {
                            /** @psalm-check-type-exact $n = R<*> */;
                        }
                    }

                    /** @param Wr<covariant int> $n */
                    function covariant(Wr $n): void {
                        if (!$n instanceof Y) {
                            /** @psalm-check-type-exact $n = R<covariant int> */;
                        }
                    }

                    /** @param Wr<int> $n */
                    function invariant(Wr $n): void {
                        if (!$n instanceof Y) {
                            /** @psalm-check-type-exact $n = R<covariant int> */;
                        }
                    }',
            ],
            'negatedInstanceofClosedInheritanceGivesAStarTheBoundOfTheTemplateOfTheInheritor' => [
                'code' => '<?php
                    interface Shape {}
                    /**
                     * @template T
                     * @psalm-inheritors Sq<T>|Z
                     */
                    interface Wr {
                        /** @return T */
                        public function get();
                    }
                    /**
                     * @template T of Shape
                     * @implements Wr<T>
                     */
                    abstract class Sq implements Wr {}
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class Z implements Wr {}

                    /** @param Wr<*> $n */
                    function s(Wr $n): void {
                        if (!$n instanceof Z) {
                            $g = $n->get();
                            /** @psalm-check-type-exact $g = Shape */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InheritorViolation'],
            ],
            'negatedInstanceofClosedInheritanceOfAClassKeepsTheTypeArguments' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors A|B
                     */
                    class Base {}
                    /**
                     * @template T
                     * @extends Base<T>
                     */
                    final class A extends Base {}
                    /**
                     * @template T
                     * @extends Base<T>
                     */
                    final class B extends Base {}

                    /** @param Base<int> $base */
                    function f(Base $base): void {
                        if (!$base instanceof A) {
                            /** @psalm-check-type-exact $base = B<int>|Base<int> */;
                        }
                    }',
            ],
            'negatedInstanceofClosedInheritanceKeepsAnInferredTypeArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors Leaf|Tree
                     */
                    interface Node {}
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Leaf implements Node {}
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Tree implements Node {}

                    /**
                     * @template T
                     * @param T $value
                     * @return Node<T>
                     */
                    function make($value): Node {
                        throw new Exception((string) json_encode($value));
                    }

                    /** @param Node<int|string> $_node */
                    function takesWider(Node $_node): void {}

                    function notNull(int $i): void {
                        $node = $i ? make($i) : null;
                        if ($node !== null) {
                            takesWider($node);
                        }
                    }

                    function notTree(int $i): void {
                        $node = make($i);
                        if (!$node instanceof Tree) {
                            takesWider($node);
                        }
                    }',
            ],
            'instanceofAnInheritorKeepsAnInferredTypeArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors Leaf|Tree
                     */
                    interface Node {}
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Leaf implements Node {}
                    /**
                     * @template T
                     * @implements Node<T>
                     */
                    final class Tree implements Node {}

                    /**
                     * @template T
                     * @param T $value
                     * @return Node<T>
                     */
                    function make($value): Node {
                        throw new Exception((string) json_encode($value));
                    }

                    /** @param Node<int|string> $_node */
                    function takesWider(Node $_node): void {}

                    function isLeaf(int $i): void {
                        $node = make($i);
                        if ($node instanceof Leaf) {
                            takesWider($node);
                        }
                    }',
            ],
            'assertArrayListIfTrueFalseCompareTrue' => [
                'code' => '<?php
                    /**
                     * @param array<string, string|int|float>|list<string> $arg
                     * @return bool
                     *
                     * @psalm-assert-if-false array<string, string|int|float> $arg
                     * @psalm-assert-if-true list<string> $arg
                     */
                    function is_array_or_list($arg) {
                        // should be array_is_list($arg), but tests run in non-PHP 8 environment
                        if (array_values($arg) === $arg) {
                            return true;
                        }
                        return false;
                    }
                    /**
                     * @param list<string> $arg
                     * @return void
                     */
                    function takesAList($arg) {}
                    /**
                     * @param array<string, string|int|float> $arg
                     * @return void
                     */
                    function takesAnArray($arg) {}
                    /**
                     * @var array<string, string|int|float>|list<string> $foo
                     */
                    $foo;
                    if (is_array_or_list($foo) === true) {
                        takesAList($foo);
                    } else {
                        takesAnArray($foo);
                    }',
            ],
            'assertArrayListIfTrueFalseCompareTruthy' => [
                'code' => '<?php
                    /**
                     * @param array<string, string|int|float>|list<string> $arg
                     * @return bool
                     *
                     * @psalm-assert-if-false array<string, string|int|float> $arg
                     * @psalm-assert-if-true list<string> $arg
                     */
                    function is_array_or_list($arg) {
                        // should be array_is_list($arg), but tests run in non-PHP 8 environment
                        if (array_values($arg) === $arg) {
                            return true;
                        }
                        return false;
                    }
                    /**
                     * @param list<string> $arg
                     * @return void
                     */
                    function takesAList($arg) {}
                    /**
                     * @param array<string, string|int|float> $arg
                     * @return void
                     */
                    function takesAnArray($arg) {}
                    /**
                     * @var array<string, string|int|float>|list<string> $foo
                     */
                    $foo;
                    if (is_array_or_list($foo)) {
                        takesAList($foo);
                    } else {
                        takesAnArray($foo);
                    }',
            ],
            'assertArrayListIfTrueFalseCompareNotTrue' => [
                'code' => '<?php
                    /**
                     * @param array<string, string|int|float>|list<string> $arg
                     * @return bool
                     *
                     * @psalm-assert-if-false array<string, string|int|float> $arg
                     * @psalm-assert-if-true list<string> $arg
                     */
                    function is_array_or_list($arg) {
                        if (array_values($arg) === $arg) {
                            return true;
                        }
                        return false;
                    }
                    /**
                     * @param list<string> $arg
                     * @return void
                     */
                    function takesAList($arg) {}
                    /**
                     * @param array<string, string|int|float> $arg
                     * @return void
                     */
                    function takesAnArray($arg) {}
                    /**
                     * @var array<string, string|int|float>|list<string> $foo
                     */
                    $foo;
                    if (is_array_or_list($foo) !== true) {
                        takesAnArray($foo);
                    } else {
                        takesAList($foo);
                    }',
            ],
            'assertArrayListIfTrueFalseCompareFalse' => [
                'code' => '<?php
                    /**
                     * @param array<string, string|int|float>|list<string> $arg
                     * @return bool
                     *
                     * @psalm-assert-if-false array<string, string|int|float> $arg
                     * @psalm-assert-if-true list<string> $arg
                     */
                    function is_array_or_list($arg) {
                        if (array_values($arg) === $arg) {
                            return true;
                        }
                        return false;
                    }
                    /**
                     * @param list<string> $arg
                     * @return void
                     */
                    function takesAList($arg) {}
                    /**
                     * @param array<string, string|int|float> $arg
                     * @return void
                     */
                    function takesAnArray($arg) {}
                    /**
                     * @var array<string, string|int|float>|list<string> $foo
                     */
                    $foo;
                    if (is_array_or_list($foo) === false) {
                        takesAnArray($foo);
                    } else {
                        takesAList($foo);
                    }',
            ],
            'assertArrayListIfTrueFalseCompareNotFalse' => [
                'code' => '<?php
                    /**
                     * @param array<string, string|int|float>|list<string> $arg
                     * @return bool
                     *
                     * @psalm-assert-if-false array<string, string|int|float> $arg
                     * @psalm-assert-if-true list<string> $arg
                     */
                    function is_array_or_list($arg) {
                        if (array_values($arg) === $arg) {
                            return true;
                        }
                        return false;
                    }
                    /**
                     * @param list<string> $arg
                     * @return void
                     */
                    function takesAList($arg) {}
                    /**
                     * @param array<string, string|int|float> $arg
                     * @return void
                     */
                    function takesAnArray($arg) {}
                    /**
                     * @var array<string, string|int|float>|list<string> $foo
                     */
                    $foo;
                    if (is_array_or_list($foo) !== false) {
                        takesAList($foo);
                    } else {
                        takesAnArray($foo);
                    }',
            ],
            'assertArrayListIfTrueFalseCompareFalsy' => [
                'code' => '<?php
                    /**
                     * @param array<string, string|int|float>|list<string> $arg
                     * @return bool
                     *
                     * @psalm-assert-if-false array<string, string|int|float> $arg
                     * @psalm-assert-if-true list<string> $arg
                     */
                    function is_array_or_list($arg) {
                        if (array_values($arg) === $arg) {
                            return true;
                        }
                        return false;
                    }
                    /**
                     * @param list<string> $arg
                     * @return void
                     */
                    function takesAList($arg) {}
                    /**
                     * @param array<string, string|int|float> $arg
                     * @return void
                     */
                    function takesAnArray($arg) {}
                    /**
                     * @var array<string, string|int|float>|list<string> $foo
                     */
                    $foo;
                    if (!is_array_or_list($foo)) {
                        takesAnArray($foo);
                    } else {
                        takesAList($foo);
                    }',
            ],
            'assertArrayArrayIfTrueFalseCompareFalsy' => [
                'code' => '<?php
                    /**
                     * @param array<string, string>|array<int, float> $arg
                     * @return bool
                     *
                     * @psalm-suppress InvalidReturnType
                     *
                     * @psalm-assert-if-false array<string, string> $arg
                     * @psalm-assert-if-true array<int, float> $arg
                     */
                    function is_array_a_or_b($arg) {}
                    /**
                     * @param array<string, string> $arg
                     * @return void
                     */
                    function takesAnArrayA($arg) {}
                    /**
                     * @param array<int, float> $arg
                     * @return void
                     */
                    function takesAnArrayB($arg) {}
                    /**
                     * @var array<string, string>|array<int, float> $foo
                     */
                    $foo;
                    if (!is_array_a_or_b($foo)) {
                        takesAnArrayA($foo);
                    } else {
                        takesAnArrayB($foo);
                    }',
            ],
            'assertListListIfTrueFalseCompareFalsy' => [
                'code' => '<?php
                    /**
                     * @param list<string>|list<int> $arg
                     * @return bool
                     *
                     * @psalm-suppress InvalidReturnType
                     *
                     * @psalm-assert-if-false list<string> $arg
                     * @psalm-assert-if-true list<int> $arg
                     */
                    function is_list_string_or_int($arg) {}
                    /**
                     * @param list<string> $arg
                     * @return void
                     */
                    function takesAListString($arg) {}
                    /**
                     * @param list<int> $arg
                     * @return void
                     */
                    function takesAListInt($arg) {}
                    /**
                     * @var list<string>|list<int> $foo
                     */
                    $foo;
                    if (!is_list_string_or_int($foo)) {
                        takesAListString($foo);
                    } else {
                        takesAListInt($foo);
                    }',
            ],
            'assertKeyedArrayKeyedArrayIfTrueFalseCompareFalsy' => [
                'code' => '<?php
                    /**
                     * @param array{hello: string}|array{world: string} $arg
                     * @return bool
                     *
                     * @psalm-suppress InvalidReturnType
                     *
                     * @psalm-assert-if-false array{hello: string} $arg
                     * @psalm-assert-if-true array{world: string} $arg
                     */
                    function is_array_a_or_b($arg) {}
                    /**
                     * @param array{hello: string} $arg
                     * @return void
                     */
                    function takesAnArrayA($arg) {}
                    /**
                     * @param array{world: string} $arg
                     * @return void
                     */
                    function takesAnArrayB($arg) {}
                    /**
                     * @var array{hello: string}|array{world: string} $foo
                     */
                    $foo;
                    if (!is_array_a_or_b($foo)) {
                        takesAnArrayA($foo);
                    } else {
                        takesAnArrayB($foo);
                    }',
            ],
            'assertTemplateKeyedArrayTemplateKeyedArrayIfTrueFalseCompareFalsy' => [
                'code' => '<?php
                    /**
                     * @template Ta of array{hello: string}
                     * @template Tb of array{world: string}
                     * @param Ta|Tb $arg
                     * @return bool
                     *
                     * @psalm-suppress InvalidReturnType
                     *
                     * @psalm-assert-if-false Ta $arg
                     * @psalm-assert-if-true Tb $arg
                     */
                    function is_array_a_or_b($arg) {}
                    /**
                     * @param array{hello: string} $arg
                     * @return void
                     */
                    function takesAnArrayA($arg) {}
                    /**
                     * @param array{world: string} $arg
                     * @return void
                     */
                    function takesAnArrayB($arg) {}
                    /**
                     * @var array{hello: string}|array{world: string} $foo
                     */
                    $foo;
                    if (!is_array_a_or_b($foo)) {
                        takesAnArrayA($foo);
                    } else {
                        takesAnArrayB($foo);
                    }',
            ],
            'iterableToNonEmptyList' => [
                'code' => '<?php
                final class WhateverAssert
                {
                    /**
                     * @param mixed $value
                     * @psalm-assert non-empty-list $value
                     */
                    public static function doAssert($value): void
                    {}
                }

                /** @var iterable<mixed,string> $iterable */
                $iterable = [];

                WhateverAssert::doAssert($iterable);',
                'assertions' => [
                    '$iterable===' => 'non-empty-list<string>',
                ],
            ],
            'privateParentMethodDoesNotGiveItsAssertionToAMethodOfTheSameName' => [
                'code' => '<?php
                    class P {
                        /** @psalm-assert string $x */
                        private function check(mixed $x): void {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }

                        public function go(mixed $x): string {
                            $this->check($x);
                            return $x;
                        }
                    }

                    class C extends P {
                        public function check(mixed $x): void {}
                    }

                    function get(): mixed {
                        return 1;
                    }

                    $x = get();
                    (new C())->check($x);',
                'assertions' => [
                    '$x===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'privateTraitAliasOfTheParentDoesNotGiveItsAssertionToAMethodOfTheSameName' => [
                'code' => '<?php
                    trait T {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }

                        /** @psalm-assert string $x */
                        private function secret(mixed $x): void {
                            $this->check($x);
                        }
                    }

                    class P {
                        use T { check as private aliasCheck; secret as aliasSecret; }

                        public function go(mixed $x, mixed $y): void {
                            $this->aliasCheck($x);
                            $this->aliasSecret($y);
                        }
                    }

                    class C extends P {
                        public function aliasCheck(mixed $x): void {}
                        public function aliasSecret(mixed $x): void {}
                    }

                    function get(): mixed {
                        return 1;
                    }

                    $x = get();
                    (new C())->aliasCheck($x);
                    $y = get();
                    (new C())->aliasSecret($y);

                    class Mid extends P {}

                    class D extends Mid {
                        public function aliasCheck(mixed $x): void {}
                        public function aliasSecret(mixed $x): void {}
                    }

                    $x2 = get();
                    (new D())->aliasCheck($x2);
                    $y2 = get();
                    (new D())->aliasSecret($y2);',
                'assertions' => [
                    '$x===' => 'mixed',
                    '$y===' => 'mixed',
                    '$x2===' => 'mixed',
                    '$y2===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.3',
            ],
            'constructorDoesNotInheritTheAssertionOfTheParentConstructor' => [
                'code' => '<?php
                    class A {
                        /** @psalm-assert string $x */
                        public function __construct(mixed $x) {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }
                    }

                    class B extends A {
                        public function __construct(mixed $x) {}
                    }

                    class C extends B {
                        public function __construct(mixed $x, mixed $y) {
                            parent::__construct($x);
                            /** @psalm-check-type-exact $x = mixed */;
                            A::__construct($y);
                            /** @psalm-check-type-exact $y = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionOfAMethodTheParentTakesFromATraitIsInherited' => [
                'code' => '<?php
                    trait T {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }
                    }

                    class P {
                        use T;
                    }

                    class C extends P {
                        #[Override]
                        public function check(mixed $x): void {
                            parent::check($x);
                        }
                    }

                    function f(C $c, mixed $x): string {
                        $c->check($x);
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionOfAGenericParentInterfaceMethodIsInheritedByTheInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface I {
                        /** @psalm-assert T $x */
                        public function check(mixed $x): void;
                    }

                    /** @extends I<int> */
                    interface J extends I {
                        #[Override]
                        public function check(mixed $x): void;
                    }

                    function f(J $j, mixed $x): int {
                        $j->check($x);
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionOfAParentInterfaceMethodIsInheritedByTheInterface' => [
                'code' => '<?php
                    interface I {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void;
                        /** @psalm-assert-if-true int $x */
                        public function is(mixed $x): bool;
                    }

                    interface J extends I {
                        #[Override]
                        public function check(mixed $x): void;
                        #[Override]
                        public function is(mixed $x): bool;
                    }

                    function f(J $j, mixed $x, mixed $y): string {
                        if ($j->is($y)) {
                            echo $y + 1;
                        }

                        $j->check($x);
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionIsInheritedFromAGrandparentAndAnInterfaceOfTheParent' => [
                'code' => '<?php
                    interface I {
                        /** @psalm-assert-if-true int $x */
                        public function is(mixed $x): bool;
                    }

                    abstract class A {
                        /** @psalm-assert string $x */
                        abstract public function check(mixed $x): void;
                    }

                    abstract class B extends A implements I {}

                    class C extends B {
                        #[Override]
                        public function check(mixed $x): void {}
                        #[Override]
                        public function is(mixed $x): bool {
                            return is_int($x);
                        }
                    }

                    class D extends C {}

                    function f(D $d, mixed $x, mixed $y): string {
                        if ($d->is($y)) {
                            echo $y + 1;
                        }

                        $d->check($x);
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionOfAnAbstractTraitMethodIsInheritedByTheMethodImplementingIt' => [
                'code' => '<?php
                    trait T {
                        /** @psalm-assert string $x */
                        abstract public function check(mixed $x): void;
                    }

                    class C {
                        use T;

                        public function check(mixed $x): void {}
                    }

                    function f(C $c, mixed $x): string {
                        $c->check($x);
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.1',
            ],
            'assertFromInheritedDocBlock' => [
                'code' => '<?php
                    namespace Namespace1 {

                    /** @template InstanceType */
                    interface PluginManagerInterface
                    {
                        /** @psalm-assert InstanceType $value */
                        public function validate(mixed $value): void;
                    }

                    /**
                     * @template InstanceType
                     * @template-implements PluginManagerInterface<InstanceType>
                     */
                    abstract class AbstractPluginManager implements PluginManagerInterface
                    {
                    }

                    /**
                     * @template InstanceType of object
                     * @template-extends AbstractPluginManager<InstanceType>
                     */
                    abstract class AbstractSingleInstancePluginManager extends AbstractPluginManager
                    {
                        public function validate(mixed $value): void
                        {
                        }
                    }
                }

                namespace Namespace2 {
                    use InvalidArgumentException;use Namespace1\AbstractSingleInstancePluginManager;
                    use Namespace1\AbstractPluginManager;
                    use stdClass;

                    /** @template-extends AbstractSingleInstancePluginManager<stdClass> */
                    final class Qoo extends AbstractSingleInstancePluginManager
                    {
                    }

                    /** @template-extends AbstractPluginManager<callable> */
                    final class Ooq extends AbstractPluginManager
                    {
                        public function validate(mixed $value): void
                        {
                        }
                    }
                }

                namespace {
                    $baz = new \Namespace2\Qoo();

                    /** @var mixed $object */
                    $object = null;
                    $baz->validate($object);

                    $ooq = new \Namespace2\Ooq();
                    /** @var mixed $callable */
                    $callable = null;
                    $ooq->validate($callable);
                }
                ',
                'assertions' => [
                    '$object===' => 'stdClass',
                    '$callable===' => 'callable[impure]',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectShapeAssertion' => [
                'code' => '<?php
                    /** @psalm-assert object{foo:string,bar:int} $value */
                    function assertObjectShape(mixed $value): void
                    {}

                    /** @var mixed $value */
                    $value = null;
                    assertObjectShape($value);
                ',
                'assertions' => [
                    '$value===' => 'object{foo:string, bar:int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionAboutAPropertyOfAPropertyArgument' => [
                'code' => '<?php
                    final class HasP {
                        public ?string $p = null;
                    }

                    final class Holder {
                        public function __construct(public HasP $h) {}
                    }

                    /**
                     * @psalm-assert-if-true !null $h->p
                     */
                    function hasP(HasP $h): bool { return $h->p !== null; }

                    /**
                     * @psalm-assert-if-false !null $h->p
                     */
                    function lacksP(HasP $h): bool { return $h->p === null; }

                    /**
                     * @psalm-assert !null $h->p
                     */
                    function assertHasP(HasP $h): void { if ($h->p === null) { throw new Exception(); } }

                    function ifTrue(Holder $hd): string {
                        return hasP($hd->h) ? $hd->h->p : "";
                    }

                    function ifFalse(Holder $hd): string {
                        return lacksP($hd->h) ? "" : $hd->h->p;
                    }

                    function asserted(Holder $hd): string {
                        assertHasP($hd->h);

                        return $hd->h->p;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertOfAMethodCalledInTheArgumentOfASelfCall' => [
                'code' => '<?php
                    class Entity {
                        public ?int $id = null;

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert !null $this->id
                         */
                        public function getIdAssert(): int {
                            return 1;
                        }

                        public function viaSelf(): void {
                            self::consume($this->getIdAssert());
                        }

                        public function viaStatic(): void {
                            static::consume($this->getIdAssert());
                        }

                        public function consume(int $id): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertOfAMethodCalledInTheArgumentOfAParentOrNamedClassCall' => [
                'code' => '<?php
                    class Base {
                        public function consume(int $id): void {}
                    }

                    class Entity extends Base {
                        public ?int $id = null;

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert !null $this->id
                         */
                        public function getIdAssert(): int {
                            return 1;
                        }

                        public function viaParent(): void {
                            parent::consume($this->getIdAssert());
                        }

                        public function viaName(): void {
                            Entity::consume($this->getIdAssert());
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertNonEmptyArrayOnAPossiblyEmptyArray' => [
                'code' => '<?php
                    /**
                     * @psalm-assert non-empty-array $things
                     */
                    function exceptionIfEmpty(array $things): void {
                        if (!$things) {
                            throw new Exception("empty");
                        }
                    }

                    /** @var array<int, string> $arr */
                    $arr = [];
                    exceptionIfEmpty($arr);',
                'assertions' => [
                    '$arr===' => 'non-empty-array<int, string>',
                ],
            ],
            'assertUnionWithAnAlternativeThatCannotBeTheValue' => [
                'code' => '<?php
                    /**
                     * @param mixed $subject
                     * @psalm-assert object|class-string|trait-string|interface-string $subject
                     */
                    function assertCanHaveMethods($subject): void
                    {
                        if (is_object($subject)
                            || (is_string($subject)
                                && (class_exists($subject) || trait_exists($subject) || interface_exists($subject)))
                        ) {
                            return;
                        }

                        throw new InvalidArgumentException("Invalid argument");
                    }

                    function consume(string $class): void
                    {
                        assertCanHaveMethods($class);
                        /** @psalm-check-type-exact $class = class-string|trait-string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'callAssertingThreePropertiesIsNotRedundantIfOnlyTheThirdChangesAType' => [
                'code' => <<<'PHP'
                    <?php
                    final class Triple {
                        public ?int $a = null;
                        public ?int $b = null;
                        public ?int $c = null;

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert !null $this->a
                         * @psalm-assert !null $this->b
                         * @psalm-assert !null $this->c
                         */
                        public function assertAll(): void {
                            if ($this->a === null || $this->b === null || $this->c === null) {
                                throw new Exception();
                            }
                        }

                        public function test(): void {
                            if ($this->a === null || $this->b === null) {
                                return;
                            }

                            $this->assertAll();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callAssertingSeveralPropertiesIsNotRedundantIfOneOfThemChangesAType' => [
                'code' => <<<'PHP'
                    <?php
                    final class Pair {
                        public ?int $a = null;
                        public ?int $b = null;

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert !null $this->a
                         * @psalm-assert !null $this->b
                         */
                        public function assertBoth(): void {
                            if ($this->a === null || $this->b === null) {
                                throw new Exception();
                            }
                        }

                        public function test(): int {
                            if ($this->a === null) {
                                return 0;
                            }

                            $this->assertBoth();

                            return $this->b;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertedPropertyNamedLikeTheArgumentIndexIsKept' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public readonly ?int $p0, public readonly ?int $p1) {}
                    }

                    /** @psalm-assert-if-true int $a->p0 */
                    function ifTrue(A $a): bool { return $a->p0 !== null; }

                    /** @psalm-assert-if-false int $a->p0 */
                    function ifFalse(A $a): bool { return $a->p0 === null; }

                    /** @psalm-assert-if-true int $b->p1 */
                    function second(int $x, A $b): bool { return $b->p1 !== null; }

                    function g(A $x): int { if (ifTrue($x)) { return $x->p0; } return 0; }

                    function h(A $x): int { if (!ifFalse($x)) { return $x->p0; } return 0; }

                    function j(A $y): int { if (second(1, $y)) { return $y->p1; } return 0; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertedPropertyNamedLikeTheArgumentIndexIsKeptByAssert' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public readonly ?int $p0) {}
                    }

                    /** @psalm-assert int $a->p0 */
                    function always(A $a): void { assert($a->p0 !== null); }

                    function i(A $x): int { always($x); return $x->p0; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callAssertingSeveralArgumentsIsNotRedundantIfOneOfThemChangesAType' => [
                'code' => '<?php
                    /**
                     * @psalm-assert string $a
                     * @psalm-assert int $b
                     */
                    function assertBoth(mixed $a, mixed $b): void {}

                    function f(string $a, mixed $b): void {
                        assertBoth($a, $b);
                        /** @psalm-check-type-exact $b = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertAnOffsetOfAnArgument' => [
                'code' => '<?php
                    final class Obj {}

                    /**
                     * @psalm-assert Obj $context["obj"]
                     */
                    function assertObj(array $context): void {
                        if (!isset($context["obj"]) || !$context["obj"] instanceof Obj) {
                            throw new InvalidArgumentException("Object is not set");
                        }
                    }

                    /**
                     * @psalm-assert-if-true Obj $context["obj"]
                     */
                    function hasObj(array $context): bool {
                        return isset($context["obj"]) && $context["obj"] instanceof Obj;
                    }

                    /**
                     * @psalm-assert-if-false Obj $context["obj"]
                     */
                    function lacksObj(array $context): bool {
                        return !isset($context["obj"]) || !$context["obj"] instanceof Obj;
                    }

                    function first(array $context): void {
                        assertObj($context);
                        $first = $context["obj"];
                        /** @psalm-check-type-exact $first = Obj */;
                    }

                    function second(array $context): void {
                        if (hasObj($context)) {
                            $second = $context["obj"];
                            /** @psalm-check-type-exact $second = Obj */;
                        }
                    }

                    function third(array $context): void {
                        if (!lacksObj($context)) {
                            $third = $context["obj"];
                            /** @psalm-check-type-exact $third = Obj */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'UnusedVariable'],
            ],
            'assertAnOffsetOfAnArgumentGivenByNameOrAfterAPositionalOne' => [
                'code' => '<?php
                    final class Obj {}

                    /**
                     * @psalm-assert Obj $context["obj"]
                     */
                    function assertCtx(array $context, int $flag = 0): void {
                        if (!isset($context["obj"]) || !$context["obj"] instanceof Obj) {
                            throw new InvalidArgumentException("Object is not set");
                        }
                    }

                    /**
                     * @psalm-assert-if-true Obj $context["obj"]
                     */
                    function hasCtx(array $context, int $flag = 0): bool {
                        return isset($context["obj"]) && $context["obj"] instanceof Obj;
                    }

                    function f3(array $a): void {
                        assertCtx($a, flag: 1);
                        $v3 = $a["obj"];
                        /** @psalm-check-type-exact $v3 = Obj */;
                    }

                    function f4(array $a): void {
                        assertCtx(context: $a);
                        $v4 = $a["obj"];
                        /** @psalm-check-type-exact $v4 = Obj */;
                    }

                    function f5(array $a): void {
                        if (hasCtx(flag: 1, context: $a)) {
                            $v5 = $a["obj"];
                            /** @psalm-check-type-exact $v5 = Obj */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'UnusedVariable'],
            ],
            'assertAnOffsetOfAVariadicParameterDoesNotNarrowTheArgument' => [
                'code' => '<?php
                    final class Obj {}

                    /**
                     * @psalm-assert array{obj: Obj} $ctx[0]
                     */
                    function variadic(array ...$ctx): void {}

                    function f(array $a): void {
                        variadic($a);
                    }

                    function g(array $a): void {
                        variadic($a);
                        /** @psalm-check-type-exact $a = array<array-key, mixed> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'assertAnOffsetGivenByAVariableThatIsNoParameterDoesNotNarrowTheArgument' => [
                'code' => '<?php
                    final class Obj {}

                    /**
                     * @psalm-assert Obj $context[$key]
                     */
                    function assertObj(array $context): void {}

                    function f(array $b): void {
                        $key = "foo";
                        assertObj($b);
                        /** @psalm-check-type-exact $b = array<array-key, mixed> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock'],
            ],
            'assertionOfAParentMethodCalledInATrait' => [
                'code' => '<?php
                    class Checked {
                        protected ?int $value = null;

                        /** @psalm-assert !null $this->value */
                        protected function assertValue(): void {
                            if ($this->value === null) {
                                throw new Exception();
                            }
                        }
                    }

                    trait T {
                        public function value(): int {
                            parent::assertValue();

                            return $this->value;
                        }
                    }

                    final class A extends Checked {
                        use T;
                    }',
            ],
            'assertOnThisPropertyOfAConstructorIsNotReportedOnNew' => [
                'code' => '<?php
                    class Holder {
                        public ?int $v = null;

                        /** @psalm-assert int $this->v */
                        public function __construct(int $v) {
                            $this->v = $v;
                        }
                    }

                    $holder = new Holder(1);',
            ],
            'newDoesNotAssertTheCallersThisProperty' => [
                'code' => '<?php
                    class Holder {
                        public ?int $v = null;

                        /** @psalm-assert int $this->v */
                        public function __construct(int $v) {
                            $this->v = $v;
                        }
                    }

                    class Caller {
                        public ?int $v = null;

                        public function test(): ?int {
                            $this->v = null;
                            new Holder(1);
                            $v = $this->v;
                            return $v;
                        }
                    }',
            ],
            'staticCallOfAnotherClassDoesNotAssertTheCallersThisProperty' => [
                'code' => '<?php
                    class Holder {
                        /** @psalm-assert int $this->v */
                        public static function assertSet(): void {}

                        /** @psalm-assert-if-true int $this->v */
                        public static function isSet(): bool {
                            return true;
                        }
                    }

                    class Caller {
                        public ?int $v = null;

                        public function test(): void {
                            $this->v = null;
                            Holder::assertSet();
                            /** @psalm-check-type-exact $this->v = null */;
                            if (Holder::isSet()) {
                                /** @psalm-check-type-exact $this->v = null */;
                            }
                        }
                    }',
            ],
            'callOnAnObjectWithoutIdDoesNotAssertTheCallersThisProperty' => [
                'code' => '<?php
                    class Holder {
                        public ?int $v = null;

                        /** @psalm-assert int $this->v */
                        public function set(int $v): void {
                            $this->v = $v;
                        }
                    }

                    class Caller {
                        public ?int $v = null;

                        public function test(): ?int {
                            $this->v = null;
                            self::holder()->set(1);
                            $v = $this->v;
                            return $v;
                        }

                        public static function holder(): Holder {
                            return new Holder();
                        }
                    }',
            ],
            'parentCallAssertsThis' => [
                'code' => '<?php
                    interface Marker {}

                    class Holder {
                        public ?int $v = null;

                        /** @psalm-assert int $this->v */
                        public function set(int $v): void {
                            $this->v = $v;
                        }

                        /** @psalm-assert-if-true Marker $this */
                        public function isMarker(): bool {
                            return $this instanceof Marker;
                        }
                    }

                    class Child extends Holder {
                        public function test(): void {
                            parent::set(1);
                            /** @psalm-check-type-exact $this->v = int */;
                            if (!parent::isMarker()) {
                                return;
                            }
                            /** @psalm-check-type $this = Child&Marker */;
                        }
                    }',
            ],
            'selfCallAssertsThisInAConditional' => [
                'code' => '<?php
                    interface Marker {}

                    class Holder {
                        public ?int $v = null;

                        /** @psalm-assert-if-true Marker $this */
                        public function isMarker(): bool {
                            return $this instanceof Marker;
                        }

                        /** @psalm-assert-if-false null $this->v */
                        public function hasNoValue(): bool {
                            return $this->v === null;
                        }
                    }

                    class Child extends Holder {
                        public function test(): void {
                            if (self::isMarker()) {
                                /** @psalm-check-type $this = Child&Marker */;
                            }
                            if (!self::hasNoValue()) {
                                /** @psalm-check-type-exact $this->v = null */;
                            }
                        }
                    }',
            ],
            'invalidAssertionOfAFunctionIsSuppressedAtTheCall' => [
                'code' => '<?php
                    class Foo {
                        public ?int $v = null;
                    }

                    /** @psalm-assert-if-true int $nope */
                    function isTrue(mixed $_m): bool {
                        return true;
                    }

                    /** @psalm-assert-if-false int $nope */
                    function isFalse(mixed $_m): bool {
                        return false;
                    }

                    /** @psalm-assert-if-true Foo $this */
                    function isThis(): bool {
                        return true;
                    }

                    /** @psalm-assert int $nope->v */
                    function assertNotAnArgument(object $_o): void {}

                    /** @psalm-assert int $o->v */
                    function assertProperty(mixed $o): void {}

                    function test(mixed $m): void {
                        /** @psalm-suppress InvalidDocblock */
                        if (isTrue($m)) {}
                        /** @psalm-suppress InvalidDocblock */
                        if (isFalse($m)) {}
                        /** @psalm-suppress InvalidDocblock */
                        if (isThis()) {}
                        /** @psalm-suppress InvalidDocblock */
                        assertNotAnArgument(new Foo());
                        $i = 1;
                        /** @psalm-suppress InvalidDocblock */
                        assertProperty($i);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceMethodOfAnotherClassCalledStaticallyDoesNotAssertTheCallersThis' => [
                'code' => '<?php
                    interface Marker {}

                    class Other {
                        public ?int $v = null;

                        /** @psalm-assert int $this->v */
                        public function set(): void {}

                        /** @psalm-assert-if-true Marker $this */
                        public function isMarker(): bool {
                            return true;
                        }
                    }

                    class Caller {
                        public ?int $v = null;

                        public function test(): void {
                            $this->v = null;
                            Other::set();
                            /** @psalm-check-type-exact $this->v = null */;
                            if (Other::isMarker()) {
                                /** @psalm-check-type-exact $this = Caller&static */;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['NonStaticSelfCall', 'InvalidStaticInvocation'],
            ],
            'staticCallOnSeveralClassesAssertsWhatEachOfThemAsserts' => [
                'code' => '<?php
                    class Other {
                        public static function isString(mixed $_x): bool {
                            return true;
                        }

                        /** @psalm-assert-if-true int $x */
                        public static function isInt(mixed $x): bool {
                            return is_int($x);
                        }
                    }

                    class Other2 {
                        public static function isInt(mixed $_x): bool {
                            return true;
                        }
                    }

                    class Other3 {
                        /** @psalm-assert-if-true int $x */
                        public static function isInt(mixed $x): bool {
                            return is_int($x);
                        }
                    }

                    class Caller {
                        /** @psalm-assert-if-true string $x */
                        public function isString(mixed $x): bool {
                            return is_string($x);
                        }

                        public function test(bool $flag, mixed $x): void {
                            $class = $flag ? self::class : Other::class;
                            if ($class::isString($x)) {
                                /** @psalm-check-type-exact $x = mixed */;
                            }
                            $static = $flag ? Other2::class : Other::class;
                            if ($static::isInt($x)) {
                                /** @psalm-check-type-exact $x = mixed */;
                            }
                            $asserting = $flag ? Other3::class : Other::class;
                            if ($asserting::isInt($x)) {
                                /** @psalm-check-type-exact $x = int */;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyInAssertedUnion' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert empty|true $value
                     */
                    function trueOrIsEmpty($value): void {}

                    /** @param mixed $s */
                    function f($s): void {
                        trueOrIsEmpty($s);
                        /** @psalm-check-type-exact $s = \'\'|\'0\'|0|0.0|array<never, never>|bool|null */;
                    }',
            ],
            'emptyInAssertedGeneric' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert iterable<empty> $value
                     */
                    function allIsEmpty($value): void {}

                    /** @return list<mixed> */
                    function get(): array {
                        return [];
                    }
                    $l = get();
                    allIsEmpty($l);',
                'assertions' => [
                    '$l===' => "list<''|'0'|0|array<never, never>|false|float(0)|null>",
                ],
            ],
            'emptyOrNullInAssertedGeneric' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert iterable<empty|null> $value
                     */
                    function allNullOrIsEmpty($value): void {}

                    /** @return list<int|bool> */
                    function get(): array {
                        return [];
                    }
                    $l = get();
                    allNullOrIsEmpty($l);',
                'assertions' => [
                    '$l===' => 'list<0|false>',
                ],
            ],
            'nullableEmptyInAssertion' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert iterable<?empty> $value
                     */
                    function allNullOrIsEmpty($value): void {}

                    /** @return list<mixed> */
                    function get(): array {
                        return [];
                    }
                    $l = get();
                    allNullOrIsEmpty($l);',
                'assertions' => [
                    '$l===' => "list<''|'0'|0|array<never, never>|false|float(0)|null>",
                ],
            ],
            'falsyInAssertedUnion' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert falsy|int $value
                     */
                    function intOrFalsy($value): void {}

                    /** @param mixed $s */
                    function f($s): void {
                        intOrFalsy($s);
                        /** @psalm-check-type-exact $s = \'\'|\'0\'|0.0|array<never, never>|false|int|null */;
                    }',
            ],
            'classNamedFalsyInAssertedUnion' => [
                'code' => '<?php
                    namespace Ns;

                    class falsy {}

                    /**
                     * @param mixed $value
                     * @psalm-assert \Ns\falsy|null $value
                     */
                    function nullOrFalsyObject($value): void {}

                    /** @return falsy|int|null */
                    function get() {
                        return null;
                    }
                    $s = get();
                    nullOrFalsyObject($s);',
                'assertions' => [
                    '$s===' => 'Ns\falsy|null',
                ],
            ],
            'keyNamedEmptyInAssertedShape' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert array{empty: int, falsy: string} $value
                     */
                    function isShape($value): void {}

                    /** @return array<string, int|string> */
                    function get(): array {
                        return [];
                    }
                    $a = get();
                    isShape($a);',
                'assertions' => [
                    '$a===' => 'array{empty: int, falsy: string}',
                ],
            ],
            'emptyInInlineAliasOfAssertionIsNever' => [
                'code' => '<?php
                    /**
                     * @psalm-type NoItems = iterable<empty>
                     */
                    final class A {
                        /**
                         * @param mixed $value
                         * @psalm-assert NoItems $value
                         */
                        public static function hasNoItems($value): void {}
                    }

                    /** @return list<mixed> */
                    function get(): array {
                        return [];
                    }
                    $l = get();
                    A::hasNoItems($l);',
                'assertions' => [
                    '$l===' => 'array<never, never>',
                ],
            ],
            'arrayOfEmptyInAssertion' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert array<empty, empty> $value
                     */
                    function allEmpty($value): void {}

                    /** @return array<array-key, mixed> */
                    function get(): array {
                        return [];
                    }
                    $a = get();
                    allEmpty($a);',
                'assertions' => [
                    '$a===' => "array<''|0, ''|'0'|0|array<never, never>|false|float(0)|null>",
                ],
            ],
            'constantsNamedEmptyAndFalsyInAssertion' => [
                'code' => '<?php
                    final class K {
                        const empty = 1;
                        const falsy = 2;
                    }

                    /**
                     * @param mixed $value
                     * @psalm-assert K::empty|K::falsy $value
                     */
                    function isK($value): void {}

                    /** @param mixed $v */
                    function f($v): void {
                        isK($v);
                        /** @psalm-check-type-exact $v = 1|2 */;
                    }',
            ],
            'methodCallOnSeveralTypesAssertsOnTheVariablesAsTheyWereBeforeTheCall' => [
                'code' => '<?php
                    class Model {
                        public ?int $id = null;

                        /** @psalm-assert !null $this->id */
                        public function assertId(): void {
                            if ($this->id === null) {
                                throw new RuntimeException();
                            }
                        }
                    }

                    final class A extends Model {}
                    final class B extends Model {}

                    function f(A|B $model): void {
                        $model->assertId();
                        /** @psalm-check-type-exact $model->id = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnATemplateBoundedByAUnionAssertsWhatAnyTypeOfTheBoundAsserts' => [
                'code' => '<?php
                    interface Named {}

                    final class A implements Named {
                        /** @psalm-assert int $x */
                        public function check(mixed $x): void {
                            if (!is_int($x)) {
                                throw new RuntimeException();
                            }
                        }

                        /** @psalm-assert-if-true int $x */
                        public function accepts(mixed $x): bool {
                            return is_int($x);
                        }
                    }

                    final class B implements Named {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void {
                            if (!is_string($x)) {
                                throw new RuntimeException();
                            }
                        }

                        /** @psalm-assert-if-true string $x */
                        public function accepts(mixed $x): bool {
                            return is_string($x);
                        }
                    }

                    /**
                     * @template T of A|B
                     * @param T $t
                     */
                    function ofTemplate($t, mixed $x, int|string|null $y): void {
                        $t->check($x);
                        /** @psalm-check-type-exact $x = int|string */;
                        if ($t->accepts($y)) {
                            /** @psalm-check-type-exact $y = int|string */;
                        }
                    }

                    /**
                     * @template U of A|B|null
                     * @template T of U
                     * @param T $t
                     */
                    function ofNullableTemplate($t, mixed $x): void {
                        $t?->check($x);
                        /** @psalm-check-type-exact $x = mixed */;
                        if ($t !== null) {
                            $t->check($x);
                            /** @psalm-check-type-exact $x = int|string */;
                        }
                    }

                    /**
                     * @template T of A|B
                     * @param T&Named $t
                     * @param Named&T $u
                     */
                    function ofIntersection($t, $u, mixed $x, mixed $y): void {
                        $t->check($x);
                        /** @psalm-check-type-exact $x = int|string */;
                        $u->check($y);
                        /** @psalm-check-type-exact $y = int|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnATemplateBoundedByNullAssertsWhatTheObjectAsserts' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert int $x */
                        public function check(mixed $x): void {
                            if (!is_int($x)) {
                                throw new RuntimeException();
                            }
                        }
                    }

                    /**
                     * @template T of A|null
                     * @param T $t
                     */
                    function f($t, mixed $x): void {
                        $t->check($x);
                        /** @psalm-check-type-exact $x = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullReference'],
                'php_version' => '8.0',
            ],
            'methodCallOnANullableTypeAssertsWhatItAsserts' => [
                'code' => '<?php
                    class Model {
                        public ?int $id = null;
                        public ?string $name = null;

                        /** @psalm-assert !null $this->id */
                        public function assertId(): void {
                            if ($this->id === null) {
                                throw new RuntimeException();
                            }
                        }

                        /**
                         * @psalm-assert !null $this->id
                         * @psalm-assert !null $this->name
                         */
                        public function assertIdAndName(): void {
                            if ($this->id === null || $this->name === null) {
                                throw new RuntimeException();
                            }
                        }

                        public function forget(): void {
                            $this->id = null;
                        }
                    }

                    final class A extends Model {}
                    final class B extends Model {}

                    function f(?A $model): int {
                        $model->assertId();
                        return $model->id;
                    }

                    function g(A|B|null $model): int {
                        $model->assertId();
                        return $model->id;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullReference'],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesAssertsOnlyWhatEachOfThemAsserts' => [
                'code' => '<?php
                    final class A {
                        public ?int $id = null;

                        /** @psalm-assert !null $this->id */
                        public function check(): void {
                            if ($this->id === null) {
                                throw new RuntimeException();
                            }
                        }

                        /** @psalm-assert int $x */
                        public function checkInt(mixed $x): void {
                            if (!is_int($x)) {
                                throw new RuntimeException();
                            }
                        }
                    }

                    final class B {
                        public ?int $id = null;

                        public function check(): void {}

                        public function checkInt(mixed $_x): void {}
                    }

                    function f(A|B $model, B|A $other, ?int $x): void {
                        $model->check();
                        $id = $model->id;
                        /** @psalm-check-type-exact $id = int|null */;
                        $other->check();
                        $id = $other->id;
                        /** @psalm-check-type-exact $id = int|null */;
                        $model->checkInt($x);
                        /** @psalm-check-type-exact $x = int|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesAssertsIfTrueOnlyWhatEachOfThemAsserts' => [
                'code' => '<?php
                    final class A {
                        public ?int $id = null;

                        /** @psalm-assert-if-true !null $this->id */
                        public function hasId(): bool {
                            return $this->id !== null;
                        }
                    }

                    final class B {
                        public ?int $id = null;

                        public function hasId(): bool {
                            return true;
                        }
                    }

                    final class C {
                        public ?int $id = null;

                        /** @psalm-assert-if-true !null $this->id */
                        public function hasId(): bool {
                            return $this->id !== null;
                        }
                    }

                    function f(A|B $model, B|A $other, A|C $asserting): void {
                        if ($model->hasId()) {
                            $id = $model->id;
                        /** @psalm-check-type-exact $id = int|null */;
                        }
                        if ($other->hasId()) {
                            $id = $other->id;
                        /** @psalm-check-type-exact $id = int|null */;
                        }
                        if ($asserting->hasId()) {
                            /** @psalm-check-type-exact $asserting->id = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralGenericTypesAssertsIfTrueTheUnionOfWhatEachOfThemAsserts' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box {
                        /** @param list<TValue> $items */
                        public function __construct(private array $items) {}

                        /**
                         * @return TValue|null
                         * @psalm-mutation-free
                         */
                        public function first(): mixed {
                            return $this->items[0] ?? null;
                        }

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert-if-true TValue $this->first()
                         */
                        public function isNotEmpty(): bool {
                            return $this->items !== [];
                        }

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert-if-false TValue $this->first()
                         */
                        public function isEmpty(): bool {
                            return $this->items === [];
                        }
                    }

                    /** @param Box<DateTime>|Box<DateTimeImmutable> $b */
                    function f(Box $b): void {
                        if ($b->isNotEmpty()) {
                            $_first = $b->first();
                            /** @psalm-check-type-exact $_first = DateTime|DateTimeImmutable */;
                        } else {
                            $_first = $b->first();
                            /** @psalm-check-type-exact $_first = DateTime|DateTimeImmutable|null */;
                        }
                        if ($b->isEmpty()) {
                            $_first = $b->first();
                            /** @psalm-check-type-exact $_first = DateTime|DateTimeImmutable|null */;
                        } else {
                            $_first = $b->first();
                            /** @psalm-check-type-exact $_first = DateTime|DateTimeImmutable */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesAssertsAUnionOnlyWhenEachOfThemAssertsAType' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert-if-true int $x */
                        public function check(mixed $x): bool { return is_int($x); }
                    }

                    final class B {
                        /** @psalm-assert-if-true string $x */
                        public function check(mixed $x): bool { return is_string($x); }
                    }

                    final class C {
                        public function check(mixed $_x): bool { return true; }
                    }

                    function f(A|B $o, A|B $other, A|B|C $some, int|string|null $x, int|string|null $y): void {
                        if ($o->check($x) && $other->check($x)) {
                            /** @psalm-check-type-exact $x = int|string */;
                        } else {
                            /** @psalm-check-type-exact $x = int|string|null */;
                        }
                        if ($some->check($y)) {
                            /** @psalm-check-type-exact $y = int|string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesAssertsEveryTagOfEachOfThemInAnyOrder' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true positive-int $x
                         * @psalm-assert-if-true int $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x > 0; }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-true non-empty-string $x
                         * @psalm-assert-if-true string $x
                         */
                        public function check(mixed $x): bool { return is_string($x) && $x !== ""; }
                    }

                    final class C {
                        /**
                         * @psalm-assert-if-true int $x
                         * @psalm-assert-if-true positive-int $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x > 0; }
                    }

                    final class D {
                        /**
                         * @psalm-assert-if-true string $x
                         * @psalm-assert-if-true non-empty-string $x
                         */
                        public function check(mixed $x): bool { return is_string($x) && $x !== ""; }
                    }

                    final class E {
                        /**
                         * @psalm-assert-if-false positive-int $x
                         * @psalm-assert-if-false int $x
                         */
                        public function check(mixed $x): bool { return !is_int($x) || $x <= 0; }
                    }

                    final class F {
                        /**
                         * @psalm-assert-if-false non-empty-string $x
                         * @psalm-assert-if-false string $x
                         */
                        public function check(mixed $x): bool { return !is_string($x) || $x === ""; }
                    }

                    final class G {
                        /**
                         * @psalm-assert-if-false int $x
                         * @psalm-assert-if-false positive-int $x
                         */
                        public function check(mixed $x): bool { return !is_int($x) || $x <= 0; }
                    }

                    final class H {
                        /**
                         * @psalm-assert-if-false string $x
                         * @psalm-assert-if-false non-empty-string $x
                         */
                        public function check(mixed $x): bool { return !is_string($x) || $x === ""; }
                    }

                    function f(A|B $narrowFirst, C|D $wideFirst, int|string|null $x, int|string|null $y): void {
                        if ($narrowFirst->check($x)) {
                            /** @psalm-check-type-exact $x = non-empty-string|positive-int */;
                        } else {
                            /** @psalm-check-type-exact $x = int|string|null */;
                        }
                        if ($wideFirst->check($y)) {
                            /** @psalm-check-type-exact $y = non-empty-string|positive-int */;
                        } else {
                            /** @psalm-check-type-exact $y = int|string|null */;
                        }
                    }

                    function g(E|F $narrowFirst, G|H $wideFirst, int|string|null $x, int|string|null $y): void {
                        if ($narrowFirst->check($x)) {
                            /** @psalm-check-type-exact $x = int|string|null */;
                        } else {
                            /** @psalm-check-type-exact $x = non-empty-string|positive-int */;
                        }
                        if ($wideFirst->check($y)) {
                            /** @psalm-check-type-exact $y = int|string|null */;
                        } else {
                            /** @psalm-check-type-exact $y = non-empty-string|positive-int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesAssertsAllTagsOfOneNextToTheSingleTagOfAnother' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true positive-int $x
                         * @psalm-assert-if-true int $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x > 0; }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-true string $x
                         */
                        public function check(mixed $x): bool { return is_string($x); }
                    }

                    function f(A|B $o, B|A $other, int|string|null $x, int|string|null $y): void {
                        if ($o->check($x)) {
                            /** @psalm-check-type-exact $x = positive-int|string */;
                        } else {
                            /** @psalm-check-type-exact $x = int|string|null */;
                        }
                        if ($other->check($y)) {
                            /** @psalm-check-type-exact $y = positive-int|string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesAssertsTagsOfWhichNeitherContainsTheOther' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true Countable $x
                         * @psalm-assert-if-true Traversable $x
                         */
                        public function check(mixed $x): bool { return $x instanceof Countable && $x instanceof Traversable; }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-true stdClass $x
                         */
                        public function check(mixed $x): bool { return $x instanceof stdClass; }
                    }

                    function f(A|B $o, object $x): void {
                        if ($o->check($x)) {
                            /** @psalm-check-type-exact $x = Countable&Traversable|stdClass */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesAssertsEveryTagOfEachOfThemOnAnAssignedResult' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true positive-int $x
                         * @psalm-assert-if-true int $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x > 0; }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-true non-empty-string $x
                         * @psalm-assert-if-true string $x
                         */
                        public function check(mixed $x): bool { return is_string($x) && $x !== ""; }
                    }

                    final class C {
                        /**
                         * @psalm-assert-if-true int $x
                         * @psalm-assert-if-true positive-int $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x > 0; }
                    }

                    final class D {
                        /**
                         * @psalm-assert-if-true string $x
                         * @psalm-assert-if-true non-empty-string $x
                         */
                        public function check(mixed $x): bool { return is_string($x) && $x !== ""; }
                    }

                    function f(A|B $narrowFirst, C|D $wideFirst, int|string|null $x, int|string|null $y): void {
                        if ($ok = $narrowFirst->check($x)) {
                            /** @psalm-check-type-exact $x = non-empty-string|positive-int */;
                        }
                        if ($ok = $wideFirst->check($y)) {
                            /** @psalm-check-type-exact $y = non-empty-string|positive-int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesAssertsTheStrongestOfManyTags' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true int<1, max> $x
                         * @psalm-assert-if-true int<2, max> $x
                         * @psalm-assert-if-true int<3, max> $x
                         * @psalm-assert-if-true int<4, max> $x
                         * @psalm-assert-if-true int<5, max> $x
                         * @psalm-assert-if-true int<6, max> $x
                         * @psalm-assert-if-true int<7, max> $x
                         * @psalm-assert-if-true int<8, max> $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x >= 8; }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-true int<min, -1> $x
                         * @psalm-assert-if-true int<min, -2> $x
                         * @psalm-assert-if-true int<min, -3> $x
                         * @psalm-assert-if-true int<min, -4> $x
                         * @psalm-assert-if-true int<min, -5> $x
                         * @psalm-assert-if-true int<min, -6> $x
                         * @psalm-assert-if-true int<min, -7> $x
                         * @psalm-assert-if-true int<min, -8> $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x <= -8; }
                    }

                    final class C {
                        /**
                         * @psalm-assert-if-true int<8, max> $x
                         * @psalm-assert-if-true int<7, max> $x
                         * @psalm-assert-if-true int<6, max> $x
                         * @psalm-assert-if-true int<5, max> $x
                         * @psalm-assert-if-true int<4, max> $x
                         * @psalm-assert-if-true int<3, max> $x
                         * @psalm-assert-if-true int<2, max> $x
                         * @psalm-assert-if-true int<1, max> $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x >= 8; }
                    }

                    final class D {
                        /**
                         * @psalm-assert-if-true int<min, -8> $x
                         * @psalm-assert-if-true int<min, -7> $x
                         * @psalm-assert-if-true int<min, -6> $x
                         * @psalm-assert-if-true int<min, -5> $x
                         * @psalm-assert-if-true int<min, -4> $x
                         * @psalm-assert-if-true int<min, -3> $x
                         * @psalm-assert-if-true int<min, -2> $x
                         * @psalm-assert-if-true int<min, -1> $x
                         */
                        public function check(mixed $x): bool { return is_int($x) && $x <= -8; }
                    }

                    function f(A|B $strongestLast, C|D $strongestFirst, int $x, int $y): void {
                        if ($strongestLast->check($x)) {
                            /** @psalm-check-type-exact $x = int<8, max>|int<min, -8> */;
                        }
                        if ($strongestFirst->check($y)) {
                            /** @psalm-check-type-exact $y = int<8, max>|int<min, -8> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesKeepsTheValuesThatOverlappingShapeTagsAllAllow' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true array{a: int, b: int|string}|null $x
                         * @psalm-assert-if-true array{a: int|string, b: string}|null $x
                         */
                        public function check(mixed $x): bool { return true; }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-true bool $x
                         */
                        public function check(mixed $x): bool { return true; }
                    }

                    final class C {
                        /**
                         * @psalm-assert-if-true array{a: int|string, b: string}|null $x
                         * @psalm-assert-if-true array{a: int, b: int|string}|null $x
                         */
                        public function check(mixed $x): bool { return true; }
                    }

                    final class D {
                        /**
                         * @psalm-assert-if-true array<string, array{a: int, b: int|string}|null> $x
                         * @psalm-assert-if-true array<string, array{a: int|string, b: string}|null> $x
                         */
                        public function check(mixed $x): bool { return true; }
                    }

                    function f(A|B $o, C|B $reversed, D|B $nested, mixed $x, mixed $y, mixed $z): void {
                        if ($o->check($x)) {
                            /** @psalm-check-type-exact $x = array{a: int|string, b: string}|bool|null */;
                        }
                        if ($reversed->check($y)) {
                            /** @psalm-check-type-exact $y = array{a: int, b: int|string}|bool|null */;
                        }
                        if ($nested->check($z)) {
                            /** @psalm-check-type-exact $z = array<string, array{a: int|string, b: string}|null>|bool */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesDoesNotCountAStringCastAsContainingATag' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true int|Stringable $x
                         * @psalm-assert-if-true int|string $x
                         */
                        public function check(mixed $x): bool { return true; }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-true string $x
                         */
                        public function check(mixed $x): bool { return true; }
                    }

                    function f(A|B $o, mixed $x): void {
                        if ($o->check($x)) {
                            /** @psalm-check-type-exact $x = int|string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnSeveralClassesAssertsIfTrueTheUnionOfWhatEachOfThemAsserts' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert-if-true int $x */
                        public static function check(mixed $x): bool {
                            return is_int($x);
                        }
                    }

                    final class B {
                        /** @psalm-assert-if-true string $x */
                        public static function check(mixed $x): bool {
                            return is_string($x);
                        }
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function f(string $class, int|string|null $x): void {
                        if ($class::check($x)) {
                            /** @psalm-check-type-exact $x = int|string */;
                        } else {
                            /** @psalm-check-type-exact $x = int|string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesKeepsWhatTheirDifferentAssertIfFalseLeave' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @psalm-mutation-free
                         * @return T|null
                         */
                        public function first(): mixed {
                            return null;
                        }

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert-if-true null $this->first()
                         * @psalm-assert-if-false (T is null ? mixed : T) $this->first()
                         */
                        public function isEmpty(): bool {
                            return true;
                        }
                    }

                    /** @param Box<string|null> $b */
                    function single(Box $b): void {
                        if ($b->isEmpty()) {
                            return;
                        }
                        $_first = $b->first();
                        /** @psalm-check-type-exact $_first = string|null */;
                    }

                    /** @param Box<string|null>|Box<int|null> $b */
                    function union(Box $b): void {
                        if ($b->isEmpty()) {
                            return;
                        }
                        $_first = $b->first();
                        /** @psalm-check-type-exact $_first = int|string|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesDoesNotNegateTheAssertIfTrueOnlySomeMake' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true string $x
                         * @psalm-assert-if-true int $y
                         */
                        public function check(mixed $x, mixed $y, mixed $_z): bool {
                            return is_string($x) && is_int($y);
                        }
                    }

                    final class B {
                        /** @psalm-assert-if-true string $x */
                        public function check(mixed $x, mixed $_y, mixed $_z): bool {
                            return is_string($x);
                        }
                    }

                    final class C {
                        /**
                         * @psalm-assert-if-true string $x
                         * @psalm-assert-if-true int $y
                         * @psalm-assert-if-false int $z
                         */
                        public function check(mixed $x, mixed $y, mixed $z): bool {
                            return is_string($x) && is_int($y);
                        }
                    }

                    final class D {
                        /**
                         * @psalm-assert-if-true string $x
                         * @psalm-assert-if-false int $z
                         */
                        public function check(mixed $x, mixed $_y, mixed $z): bool {
                            return is_string($x);
                        }
                    }

                    function f(A|B $o, C|D $withIfFalse, int|string $x, int|string $y, int|string $z): void {
                        if ($o->check($x, $y, $z)) {
                            /** @psalm-check-type-exact $x = string */;
                        } else {
                            /** @psalm-check-type-exact $x = int|string */;
                        }
                        if ($withIfFalse->check($x, $y, $z)) {
                            /** @psalm-check-type-exact $z = string */;
                        } else {
                            /** @psalm-check-type-exact $x = int|string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesDoesNotNegateTheAssertIfFalseOnlySomeMake' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-assert-if-true string $x
                         * @psalm-assert-if-false int $y
                         * @psalm-assert-if-false int $z
                         */
                        public function check(mixed $x, mixed $y, mixed $z): bool {
                            return is_string($x);
                        }
                    }

                    final class B {
                        /**
                         * @psalm-assert-if-true string $x
                         * @psalm-assert-if-false int $y
                         */
                        public function check(mixed $x, mixed $y, mixed $_z): bool {
                            return is_string($x);
                        }
                    }

                    final class C {
                        /**
                         * @psalm-assert-if-true string $x
                         * @psalm-assert-if-false int $y
                         */
                        public function check(mixed $x, mixed $y, mixed $_z): bool {
                            return is_string($x);
                        }
                    }

                    function f(A|B $o, B|C $same, int|string $x, int|string $y, int|string $z): void {
                        if ($o->check($x, $y, $z)) {
                            /** @psalm-check-type-exact $y = int|string */;
                        } else {
                            /** @psalm-check-type-exact $x = int */;
                            /** @psalm-check-type-exact $y = int */;
                        }
                        if ($same->check($x, $y, $z)) {
                            /** @psalm-check-type-exact $y = string */;
                        } else {
                            /** @psalm-check-type-exact $y = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnSeveralClassesKeepsWhatTheirDifferentAssertIfFalseLeave' => [
                'code' => '<?php
                    final class NullOrString {
                        /**
                         * @psalm-assert-if-true null $v
                         * @psalm-assert-if-false ?string $v
                         */
                        public static function isNothing(mixed $v): bool {
                            return $v === null;
                        }
                    }

                    final class NullOrInt {
                        /**
                         * @psalm-assert-if-true null $v
                         * @psalm-assert-if-false ?int $v
                         */
                        public static function isNothing(mixed $v): bool {
                            return $v === null;
                        }
                    }

                    final class OnlyNull {
                        /** @psalm-assert-if-true null $v */
                        public static function isNothing(mixed $v): bool {
                            return $v === null;
                        }
                    }

                    final class StringIfNotNull {
                        /**
                         * @psalm-assert-if-true null $v
                         * @psalm-assert-if-false string $v
                         */
                        public static function isNothing(mixed $v): bool {
                            return $v === null;
                        }
                    }

                    final class AlsoStringIfNotNull {
                        /**
                         * @psalm-assert-if-true null $v
                         * @psalm-assert-if-false string $v
                         */
                        public static function isNothing(mixed $v): bool {
                            return $v === null;
                        }
                    }

                    /**
                     * @param class-string<NullOrString>|class-string<NullOrInt> $different
                     * @param class-string<NullOrString>|class-string<OnlyNull> $oneWithoutIfFalse
                     * @param class-string<StringIfNotNull>|class-string<AlsoStringIfNotNull> $same
                     */
                    function f(
                        string $different,
                        string $oneWithoutIfFalse,
                        string $same,
                        int|string|null $a,
                        int|string|null $b,
                        int|string|null $c,
                    ): void {
                        if ($different::isNothing($a)) {
                            /** @psalm-check-type-exact $a = null */;
                        } else {
                            /** @psalm-check-type-exact $a = int|string|null */;
                        }
                        if (!$oneWithoutIfFalse::isNothing($b)) {
                            /** @psalm-check-type-exact $b = int|string|null */;
                        }
                        if ($same::isNothing($c)) {
                            /** @psalm-check-type-exact $c = null */;
                        } else {
                            /** @psalm-check-type-exact $c = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnSeveralClassesAssertsOnTheVariablesAsTheyWereBeforeTheCall' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert int $x */
                        public static function checkInt(mixed $x): void {
                            if (!is_int($x)) {
                                throw new RuntimeException();
                            }
                        }
                    }

                    final class B {
                        /** @psalm-assert int $x */
                        public static function checkInt(mixed $x): void {
                            if (!is_int($x)) {
                                throw new RuntimeException();
                            }
                        }
                    }

                    final class C {
                        public static function checkInt(mixed $_x): void {}
                    }

                    /**
                     * @param class-string<A>|class-string<B> $asserting
                     * @param class-string<A>|class-string<C> $class
                     */
                    function f(string $asserting, string $class, ?int $x, ?int $y): void {
                        $asserting::checkInt($x);
                        /** @psalm-check-type-exact $x = int */;
                        $class::checkInt($y);
                        /** @psalm-check-type-exact $y = int|null */;
                    }',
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
            'assertionAboutAPropertyOfAVariableThatIsNotAParameter' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;
                    }

                    /** @psalm-assert !null $other->name */
                    function assertName(?User $user = null): void {}

                    function f(User $u): void {
                        assertName($u);
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25 - Variable $other is not an argument so cannot be asserted',
            ],
            'assertionNamingAClassThatDoesNotExist' => [
                'code' => '<?php
                    /** @psalm-assert Missing $value */
                    function assertMissing(mixed $value): void {}',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:30',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionalAssertionNamingAClassThatDoesNotExist' => [
                'code' => '<?php
                    /** @psalm-assert-if-true Missing $value */
                    function isMissing(mixed $value): bool {
                        return is_object($value);
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:30',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertionOfStaticWithTooManyTemplateParams' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @psalm-assert static<int, string> $other */
                        public function assertSame(object $other): void {}
                    }',
                'error_message' => 'Box<int, string>&static has too many template params, expecting 1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionalAssertionOfStaticWithMissingTemplateParams' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    final class Map {
                        /** @psalm-assert-if-true static<int> $other */
                        public function isSame(object $other): bool {
                            return $other instanceof static;
                        }
                    }',
                'error_message' => 'Map has missing template params, expecting 2',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertionOfStaticWithATemplateParamOutsideItsBound' => [
                'code' => '<?php
                    /** @template T of int */
                    final class Box {
                        /** @psalm-assert static<string> $other */
                        public function assertSame(object $other): void {}
                    }',
                'error_message' => 'Extended template param T of Box<string>&static expects type int, type string given',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertionOfStaticInATraitHasTheTemplateParamsOfTheClassUsingIt' => [
                'code' => '<?php
                    trait Sameness {
                        /** @psalm-assert static<int> $other */
                        public function assertSame(object $other): void {}
                    }

                    final class Counter {
                        use Sameness;
                    }',
                'error_message' => 'Counter<int>&static has too many template params, expecting 0',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertionOfParentWithTooManyTemplateParams' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {}

                    /** @extends Base<int> */
                    final class Child extends Base {
                        /** @psalm-assert parent<int, string> $other */
                        public function assertBase(object $other): void {}
                    }',
                'error_message' => 'Base<int, string> has too many template params, expecting 1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertionOfAUnionWithAReceiverThatAssertsNothing' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert string $x */
                        public function check(mixed $x): void {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }
                    }

                    final class B {
                        public function check(mixed $x): void {}
                    }

                    function check(A|B $o, mixed $x): string {
                        $o->check($x);
                        return $x;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertionOfAUnionWithACallableObject' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert string $x */
                        public function __invoke(mixed $x): void {
                            if (!is_string($x)) {
                                throw new Exception();
                            }
                        }
                    }

                    /** @param callable-object|A $o */
                    function check(object $o, mixed $x): string {
                        $o->__invoke($x);
                        return $x;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['TooManyArguments'],
                'php_version' => '8.0',
            ],
            'methodCallOnSeveralTypesRedundantForEachOfThem' => [
                'code' => '<?php
                    class Model {
                        public ?int $id = null;

                        /** @psalm-assert !null $this->id */
                        public function assertId(): void {
                            if ($this->id === null) {
                                throw new RuntimeException();
                            }
                        }
                    }

                    final class A extends Model {}
                    final class B extends Model {}

                    function f(A|B $model): void {
                        $model->assertId();
                        $model->assertId();
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:33',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noInferredAssertionAfterABranchThatReturns' => [
                'code' => '<?php
                    function assertUnlessBig(?int $a, ?int $b): void {
                        if ($a === null) {
                            throw new Exception();
                        } elseif ($a > 3) {
                            return;
                        }
                        if ($b === null) {
                            throw new Exception();
                        }
                    }

                    function f(?int $b): int {
                        assertUnlessBig(5, $b);
                        return $b;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAReferenceTheNextConditionChanges' => [
                'code' => '<?php
                    function load(?string &$v): bool {
                        $v = null;
                        return false;
                    }

                    function assertLoaded(?string &$a): void {
                        if ($a === null) {
                            throw new Exception();
                        }
                        if (load($a)) {
                            throw new Exception();
                        }
                    }

                    function f(?string $a): string {
                        assertLoaded($a);
                        return $a;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAReferenceTheNextConditionAssigns' => [
                'code' => '<?php
                    function assertAssigned(?string &$a, ?string $b): void {
                        if ($a === null) {
                            throw new Exception();
                        }
                        if (($a = null) === $b) {
                            throw new Exception();
                        }
                    }

                    function f(?string $a): string {
                        assertAssigned($a, "b");
                        return $a;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAPropertyTheNextConditionChanges' => [
                'code' => '<?php
                    final class A {
                        private ?string $b = null;

                        private function close(): bool {
                            $this->b = null;
                            return false;
                        }

                        private function assertOpen(): void {
                            if ($this->b === null) {
                                throw new Exception();
                            }
                            if ($this->close()) {
                                throw new Exception();
                            }
                        }

                        public function run(): string {
                            $this->assertOpen();
                            return $this->b;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAPropertyTheNextConditionAssigns' => [
                'code' => '<?php
                    final class A {
                        private ?string $b = null;

                        private function assertAssigned(?string $c, bool $d): void {
                            if ($this->b === null) {
                                throw new Exception();
                            }
                            if (($this->b = $c) === null && $d) {
                                throw new Exception();
                            }
                        }

                        public function run(?string $c): string {
                            $this->assertAssigned($c, false);
                            return $this->b;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAReferenceAnotherBranchChanges' => [
                'code' => '<?php
                    function assertElse(?int &$a): void {
                        if ($a === null) {
                            throw new Exception();
                        } else {
                            $a = null;
                        }
                    }

                    function f(?int $a): int {
                        assertElse($a);
                        return $a;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAPropertyAnotherBranchChanges' => [
                'code' => '<?php
                    final class A {
                        private ?string $b = null;

                        private function close(): void {
                            $this->b = null;
                        }

                        private function assertOpen(): void {
                            if ($this->b === null) {
                                throw new Exception();
                            } else {
                                $this->close();
                            }
                        }

                        public function run(): string {
                            $this->assertOpen();
                            return $this->b;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAParameterAnotherBranchAssigns' => [
                'code' => '<?php
                    function assertElse(?int $a, ?int $b, ?int $c): void {
                        if ($a === null) {
                            throw new Exception();
                        } else {
                            $b = $c;
                        }
                        if ($b === null) {
                            throw new Exception();
                        }
                    }

                    function f(?int $b): int {
                        assertElse(1, $b, 2);
                        return $b;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAParameterAnotherBranchAssignsThroughAnArray' => [
                'code' => '<?php
                    function assertElse(?int $a, ?int $b): void {
                        if ($a === null) {
                            throw new Exception();
                        } else {
                            $holder = [&$b];
                            $holder[0] = 2;
                        }
                        if ($b === null) {
                            throw new Exception();
                        }
                    }

                    function f(?int $b): int {
                        assertElse(1, $b);
                        return $b;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAParameterAnotherBranchAssignsInAClosure' => [
                'code' => '<?php
                    function assertElse(?int $a, ?int $b): void {
                        if ($a === null) {
                            throw new Exception();
                        } else {
                            $set = function () use (&$b): void {
                                $b = 2;
                            };
                            $set();
                        }
                        if ($b === null) {
                            throw new Exception();
                        }
                    }

                    function f(?int $b): int {
                        assertElse(1, $b);
                        return $b;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAPropertyAnotherBranchAssignsThroughAReference' => [
                'code' => '<?php
                    final class A {
                        private ?string $b = null;

                        private function assertOpen(): void {
                            if ($this->b === null) {
                                throw new Exception();
                            } else {
                                $b = &$this->b;
                                $b = null;
                            }
                        }

                        public function run(): string {
                            $this->assertOpen();
                            return $this->b;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionOfAnElseifAfterAnotherBranch' => [
                'code' => '<?php
                    function assertElseif(?int $a, ?int $b): void {
                        if ($a === null) {
                            throw new Exception();
                        } elseif ($a === 1) {
                            echo $a;
                        } elseif ($b === null) {
                            throw new Exception();
                        }
                    }

                    function f(?int $b): int {
                        assertElseif(1, $b);
                        return $b;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noInferredAssertionAboutAParameterAnElseifAssigns' => [
                'code' => '<?php
                    function assertElseif(?int $a, ?int $b, ?int $c): void {
                        if ($a === null) {
                            throw new Exception();
                        } elseif (($b = $c) === 3) {
                            throw new Exception();
                        }
                        if ($b === null) {
                            throw new Exception();
                        }
                    }

                    function f(?int $b): int {
                        assertElseif(1, $b, 2);
                        return $b;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'assertNonEmptyArrayOnAnEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param mixed $x
                     * @psalm-assert non-empty-array $x
                     */
                    function assertNonEmpty($x): void {}

                    $a = [];
                    assertNonEmpty($a);',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'assertedShapeWithARequiredKeyOfAnotherTypeThanAnOptionalKeyIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert array{k: string} $value
                     */
                    function assertShape($value): void {}

                    /** @param array{k?: int} $e */
                    function f(array $e): void {
                        assertShape($e);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25',
            ],
            'assertIfTrueOfAMemoizedMethodComparedWithFalseThenTheMethodIsNeverTrue' => [
                'code' => '<?php
                    final class Name {
                        public string $s = "";

                        /**
                         * @psalm-assert-if-true non-empty-string $this->s
                         * @psalm-capabilities read-props
                         */
                        public function isSet(): bool {
                            return $this->s !== "";
                        }
                    }

                    function g(Name $n): void {
                        if (false === $n->isSet()) {
                            if ($n->isSet()) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'assertIfFalseOfAMemoizedMethodComparedWithTrue' => [
                'code' => '<?php
                    final class Numbers {
                        /** @var list<int> */
                        public array $items = [];

                        /**
                         * @return list<int>
                         * @psalm-capabilities read-props
                         */
                        public function getAll(): array {
                            return $this->items;
                        }

                        /**
                         * @psalm-assert-if-false non-empty-list<int> $this->getAll()
                         * @psalm-capabilities read-props
                         */
                        public function isEmpty(): bool {
                            return !$this->items;
                        }

                        /**
                         * @psalm-assert-if-false non-empty-list<int> $this->items
                         * @psalm-capabilities read-props
                         */
                        public function hasNoItems(): bool {
                            return !$this->items;
                        }
                    }

                    /**
                     * @param non-empty-list<int> $numbers
                     * @psalm-pure
                     */
                    function takesNonEmpty(array $numbers): int {
                        return count($numbers);
                    }

                    function f(Numbers $n): void {
                        if (true === $n->isEmpty()) {
                            echo takesNonEmpty($n->getAll());
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'severalAssertIfFalseDoNotAllFailWhereTheCallIsTrue' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function anySet(?int $a, ?int $b): bool {
                        return $a !== null || $b !== null;
                    }

                    function f(?int $a, ?int $b): int {
                        if (anySet($a, $b)) {
                            return $a;
                        }

                        return 0;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'severalAssertIfFalseDoNotAllFailWhereTheCallIsIdenticalToTrue' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function anySet(?int $a, ?int $b): bool {
                        return $a !== null || $b !== null;
                    }

                    function f(?int $a, ?int $b): int {
                        if (anySet($a, $b) !== false) {
                            return $a;
                        }

                        return 0;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'severalAssertIfFalseDoNotAllFailWhereTheAssignedCallIsTrue' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function anySet(?int $a, ?int $b): bool {
                        return $a !== null || $b !== null;
                    }

                    function f(?int $a, ?int $b): int {
                        if ($r = anySet($a, $b)) {
                            return $a;
                        }

                        return 0;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'severalAssertIfTrueOfACallThatIsAlwaysTrueComparedWithFalse' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true int $a
                     * @psalm-assert-if-true int $b
                     * @return true
                     */
                    function checked(?int $a, ?int $b): bool {
                        return true;
                    }

                    function f(?int $a, ?int $b): void {
                        if (false === checked($a, $b)) {
                            return;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'assertClassStringOfUnrelatedClassIntersectionIsContradiction' => [
                'code' => '<?php
                    interface I {
                        public static function i(): string;
                    }
                    class A {}
                    class B {}

                    /** @psalm-assert-if-true class-string<I&B> $c */
                    function isIB(string $c): bool {
                        return is_a($c, I::class, true) && is_a($c, B::class, true);
                    }

                    /** @param class-string<A> $c */
                    function f(string $c): void {
                        if (isIB($c)) {
                            $c::i();
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'assertObjectOfUnrelatedClassIntersectionIsContradiction' => [
                'code' => '<?php
                    interface I {
                        public function i(): void;
                    }
                    class A {}
                    class B {}

                    /** @psalm-assert-if-true I&B $o */
                    function isIB(object $o): bool {
                        return $o instanceof I && $o instanceof B;
                    }

                    function h(A $o): void {
                        if (isIB($o)) {
                            $o->i();
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'assertIfFalseOfAnArgumentWithoutIdDoesNotFailWhereTheAssignedCallIsTrue' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function anySet(?int $a, ?int $b): bool {
                        return $a !== null || $b !== null;
                    }

                    function f(?int $b): int {
                        if ($r = anySet(rand(0, 1) ? 1 : null, $b)) {
                            return $b;
                        }

                        return 0;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'assertIfFalseOfAnArgumentWithoutIdDoesNotFailWhereTheCallIsTrue' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-false null $a
                     * @psalm-assert-if-false null $b
                     */
                    function anySet(?int $a, ?int $b): bool {
                        return $a !== null || $b !== null;
                    }

                    function f(?int $b): int {
                        if (anySet(rand(0, 1) ? 1 : null, $b)) {
                            return $b;
                        }

                        return 0;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'assertIterableIntersectionOnAnArray' => [
                'code' => '<?php
                    /**
                     * @psalm-assert iterable&Countable $x
                     */
                    function assertCountable(mixed $x): void {}

                    /** @param array<int> $x */
                    function f(array $x): void {
                        assertCountable($x);
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertionOfAnIterableOfIntsOnAListOfIntsIsRedundant' => [
                'code' => '<?php
                    $a = [1, 2, 4, 5];

                    /**
                     * @param mixed $var
                     * @psalm-assert iterable<int> $var
                     */
                    function assertIterableOfInts($var): void {}

                    assertIterableOfInts($a);',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:21 - Type list{1, 2, 4, 5} for $a is always iterable<mixed, int',
            ],
            'assertionOfAnArrayOfIntsOnADocblockListOfIntsIsRedundantGivenTheDocblock' => [
                'code' => '<?php
                    /**
                     * @param mixed $var
                     * @psalm-assert array<int> $var
                     */
                    function assertArrayOfInts($var): void {}

                    /** @param list<int> $a */
                    function f(array $a): void {
                        assertArrayOfInts($a);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25',
            ],
            'assertIterableIntersectionOnAnIntersection' => [
                'code' => '<?php
                    /**
                     * @psalm-assert iterable&Countable $x
                     */
                    function assertCountable(mixed $x): void {}

                    function f(Countable&Traversable $x): void {
                        assertCountable($x);
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'assertListOnANonEmptyStringKeyedArrayIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param mixed $v
                     * @psalm-assert-if-true list<int> $v
                     */
                    function isIntList($v): bool {
                        return true;
                    }

                    /** @param non-empty-array<string, mixed> $a */
                    function f(array $a): void {
                        if (isIntList($a)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'assertIfFalseOfANullsafeMethodCallDoesNotHoldWhereItIsFalsy' => [
                'code' => '<?php
                    final class M {
                        /** @psalm-assert-if-true non-falsy-string $a */
                        public function isText(string $a): bool {
                            return $a !== "" && $a !== "0";
                        }
                        /** @psalm-assert-if-false non-falsy-string $a */
                        public function isNotText(string $a): bool {
                            return $a === "" || $a === "0";
                        }
                    }

                    /** @param non-falsy-string $s */
                    function useText(string $s): void {}

                    function f(string $s, ?M $m): void {
                        if (!$m?->isNotText($s)) {
                            useText($s);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertOfAMethodCalledTwiceInTheArgumentsOfASelfCall' => [
                'code' => '<?php
                    class Entity {
                        public ?int $id = null;

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert !null $this->id
                         */
                        public function getIdAssert(): int {
                            return 1;
                        }

                        public function viaSelf(): void {
                            self::consume($this->getIdAssert(), $this->getIdAssert());
                        }

                        public function consume(int $id, int $other): void {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'assertAnOffsetOfAnArgumentIsIgnoredForANamedArgument' => [
                'code' => <<<'PHP'
                    <?php
                    final class Obj {
                        public function m(): int {
                            return 1;
                        }
                    }

                    /**
                     * @psalm-assert Obj $context['obj']
                     * @param array{obj?: mixed} $context
                     */
                    function assertObj(array $other, array $context): void {
                        if (!isset($context['obj']) || !$context['obj'] instanceof Obj) {
                            throw new InvalidArgumentException('Object is not set');
                        }
                    }

                    /**
                     * @param array{obj?: mixed} $a
                     * @param array{obj?: mixed} $b
                     */
                    function f(array $a, array $b): int {
                        assertObj(context: $a, other: $b);

                        return $b['obj']->m();
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:25:12 - Possibly undefined array key',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'assertNonEmptyArrayOnANonEmptyArray' => [
                'code' => '<?php
                    /**
                     * @psalm-assert non-empty-array $things
                     */
                    function exceptionIfEmpty(array $things): void {
                        if (!$things) {
                            throw new Exception("empty");
                        }
                    }

                    /** @param non-empty-array<int, string> $arr */
                    function f(array $arr): void {
                        exceptionIfEmpty($arr);
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'assertIfTrueSelfStaticPropertyIsNotOfTheCallerClass' => [
                'code' => '<?php
                    final class S {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null self::$s */
                        public static function has(): bool { return self::$s !== null; }
                    }
                    final class Other {
                        public static ?string $s = null;
                        public static function f(): int {
                            if (S::has()) { return strlen(self::$s); }
                            return 0;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assertSelfStaticPropertyIsNotOfTheCallerClass' => [
                'code' => '<?php
                    final class S {
                        public static ?string $s = null;
                        /** @psalm-assert !null self::$s */
                        public static function init(): void { self::$s = "a"; }
                    }
                    final class Other {
                        public static ?string $s = null;
                        public static function f(): int {
                            S::init();
                            return strlen(self::$s);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assertIfTrueSelfStaticPropertyIsNotARedeclaredOne' => [
                'code' => '<?php
                    class A {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null self::$s */
                        public static function has(): bool { return self::$s !== null; }
                    }
                    final class B extends A {
                        public static ?string $s = null;
                        public static function f(): int {
                            if (self::has()) { return strlen(self::$s); }
                            return 0;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'assertIfTrueStaticStaticPropertyOnObjectOfOpenClass' => [
                'code' => '<?php
                    class S {
                        public static ?string $s = null;
                        /** @psalm-assert-if-true !null static::$s */
                        public function has(): bool { return static::$s !== null; }
                    }
                    function f(S $o): int {
                        if ($o->has()) { return strlen(S::$s); }
                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'negatedInstanceofOfAClosedClassEliminatesItsInheritors' => [
                'code' => '<?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BarClass extends BaseClass {}

                    function f(BaseClass $v): void {
                        if (!$v instanceof BaseClass) {
                            echo "impossible";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'negatedInstanceofClosedInheritanceKeepsACovariantArgumentFromBeingWritten' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors W<T>|X
                     */
                    interface Wr {
                        /** @param T $t */
                        public function set($t): void;
                    }
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class W implements Wr {}
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class X implements Wr {}

                    /** @param Wr<covariant int> $n */
                    function h(Wr $n): void {
                        if (!$n instanceof X) {
                            $n->set(1);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'negatedInstanceofClosedInheritanceKeepsAStarOfAnotherProjectionThanTheListWritesFromBeingWritten' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-inheritors R<covariant T>|Y
                     */
                    interface Wr {
                        /** @param T $t */
                        public function set($t): void;
                    }
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class R implements Wr {}
                    /**
                     * @template T
                     * @implements Wr<T>
                     */
                    abstract class Y implements Wr {}

                    /** @param Wr<contravariant int> $n */
                    function g(Wr $n): void {
                        if (!$n instanceof Y) {
                            $n->set(1);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'assertArrayKeyExistsNeedsParametersForBothVariables' => [
                'code' => '<?php
                    /** @psalm-assert array-key-exists $array[$missing] */
                    function check(string $key, array $array): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Assertion on array[$missing] needs both of its variables to be parameters',
            ],
            'staticInAnAssertionOnAnInterfaceReceiverIsTheInterface' => [
                'code' => '<?php
                    interface Comparable {
                        /** @psalm-assert-if-true static $object */
                        public function equals(object $object): bool;
                    }

                    final class Money implements Comparable {
                        public int $amount = 0;

                        public function equals(object $object): bool {
                            return true;
                        }
                    }

                    function total(Comparable $left, object $right): int {
                        if ($left->equals($right)) {
                            return $right->amount;
                        }

                        return 0;
                    }',
                'error_message' => 'NoInterfaceProperties - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:36',
            ],
            'assertionAboutAPropertyAnObjectShapeDoesNotHave' => [
                'code' => '<?php
                    /**
                     * @param object{hasFoo: bool} $obj
                     * @psalm-assert-if-true true $obj->missing
                     */
                    function validate(object $obj): bool {
                        return $obj->hasFoo;
                    }

                    /** @var object{hasFoo: bool} $shape */
                    $shape = (object) ["hasFoo" => true];

                    validate($shape);',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21 - Property missing is not defined on variable shape so the assertion cannot be applied',
            ],
            'assertInstanceOfMultipleInterfaces' => [
                'code' => '<?php
                    class A {
                        public function bar() : void {}
                    }
                    interface I1 {
                        public function foo1(): void;
                    }
                    interface I2 {
                        public function foo2(): void;
                    }
                    class B extends A implements I1, I2 {
                        public function foo1(): void {}
                        public function foo2(): void {}
                    }

                    function assertInstanceOfInterfaces(A $var): void {
                        if (!$var instanceof I1 && !$var instanceof I2) {
                            throw new \Exception();
                        }
                    }

                    function takesA(A $a): void {
                        assertInstanceOfInterfaces($a);
                        $a->bar();
                        $a->foo1();
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'assertIfTrueNoAnnotation' => [
                'code' => '<?php
                    function isValidString(?string $myVar) : bool {
                        return $myVar !== null && $myVar[0] === "a";
                    }

                    $myString = rand(0, 1) ? "abacus" : null;

                    if (isValidString($myString)) {
                        echo "Ma chaine " . $myString;
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'assertIfFalseOfThisOfAFunction' => [
                'code' => '<?php
                    /** @psalm-assert-if-false int $this */
                    function f(): bool {
                        return true;
                    }

                    if (f()) {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Assertion of $this can be done only on method of a class',
            ],
            'assertIfFalseNoAnnotation' => [
                'code' => '<?php
                    function isInvalidString(?string $myVar) : bool {
                        return $myVar === null || $myVar[0] !== "a";
                    }

                    $myString = rand(0, 1) ? "abacus" : null;

                    if (isInvalidString($myString)) {
                        // do something
                    } else {
                        echo "Ma chaine " . $myString;
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'assertIfTrueMethodCall' => [
                'code' => '<?php
                    class C {
                        /**
                         * @param mixed $p
                         * @psalm-assert-if-true int $p
                         */
                        public function isInt($p): bool {
                            return is_int($p);
                        }
                        /**
                         * @param mixed $p
                         */
                        public function doWork($p): void {
                            if ($this->isInt($p)) {
                                strlen($p);
                            }
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'assertIfTrueOnAMethodCallGivenAParameterIsForgottenWhenTheArgumentChanges' => [
                'code' => '<?php
                    final class Translations {
                        /** @param array<string, string> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $this->translations[$locale] ?? null;
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-assert-if-true !null $this->get($locale)
                         */
                        public function has(string $locale): bool {
                            return isset($this->translations[$locale]);
                        }

                        public function set(string $locale, string $text): void {
                            $this->translations[$locale] = $text;
                        }
                    }

                    function f(Translations $t, string $locale): string {
                        if ($t->has($locale)) {
                            $locale = "de";
                            return $t->get($locale);
                        }
                        return "none";
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertIfTrueOnAMethodCallGivenAParameterIsForgottenWhenTheObjectChanges' => [
                'code' => '<?php
                    final class Translations {
                        /** @param array<string, string> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $this->translations[$locale] ?? null;
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-assert-if-true !null $this->get($locale)
                         */
                        public function has(string $locale): bool {
                            return isset($this->translations[$locale]);
                        }

                        public function set(string $locale, string $text): void {
                            $this->translations[$locale] = $text;
                        }
                    }

                    function f(Translations $t, string $locale): string {
                        if ($t->has($locale)) {
                            $t->set("de", "Hallo");
                            return $t->get($locale);
                        }
                        return "none";
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertOnAMethodCallGivenAnArgumentThatIsNotAParameter' => [
                'code' => '<?php
                    final class Translations {
                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $locale === "" ? null : $locale;
                        }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-assert-if-true !null $this->get($language)
                         */
                        public function has(string $locale): bool {
                            return $locale !== "";
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - Assertion on $this->get($language) needs each argument to be a parameter or a literal',
            ],
            'assertIfTrueOnAMethodCallOnAParameterOfAMethodIsReported' => [
                'code' => '<?php
                    final class Box {
                        /** @psalm-mutation-free */
                        public function get(string $k): ?string {
                            return $k === "a" ? "x" : null;
                        }
                    }

                    final class Checker {
                        /**
                         * @psalm-pure
                         * @psalm-assert-if-true !null $c->get($k)
                         */
                        public function has(Box $c, string $k): bool {
                            return $c->get($k) !== null;
                        }
                    }

                    function f(Checker $checker, Box $c, string $k): ?string {
                        return $checker->has($c, $k) ? $c->get($k) : "";
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:32 - Property get($k) is not defined on variable c so the assertion cannot be applied',
            ],
            'assertIfTrueOnAMethodCallOnAParameterOfAFunctionIsReportedWithTheParameter' => [
                'code' => '<?php
                    final class Box {
                        /** @psalm-mutation-free */
                        public function get(string $k): ?string {
                            return $k === "a" ? "x" : null;
                        }
                    }

                    /**
                     * @psalm-pure
                     * @psalm-assert-if-true !null $c->get($k)
                     */
                    function has(Box $c, string $k): bool {
                        return $c->get($k) !== null;
                    }

                    function f(Box $c, string $k): ?string {
                        return has($c, $k) ? $c->get($k) : "";
                    }',
                'error_message' => 'Property get($k) is not defined on variable c so the assertion cannot be applied',
            ],
            'assertIfStaticTrueMethodCall' => [
                'code' => '<?php
                    class C {
                        /**
                         * @param mixed $p
                         * @psalm-assert-if-true int $p
                         */
                        public static function isInt($p): bool {
                            return is_int($p);
                        }
                        /**
                         * @param mixed $p
                         */
                        public function doWork($p): void {
                            if ($this->isInt($p)) {
                                strlen($p);
                            }
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'noFatalForUnknownAssertClass' => [
                'code' => '<?php
                    interface Foo {}

                    class Bar implements Foo {
                        public function sayHello(): void {
                            echo "Hello";
                        }
                    }

                    /**
                     * @param mixed $value
                     * @param class-string $type
                     * @psalm-assert SomeUndefinedClass $value
                     */
                    function assertInstanceOf($value, string $type): void {
                        // some code
                    }

                    // Returns concreate implementation of Foo, which in this case is Bar
                    function getImplementationOfFoo(): Foo {
                        return new Bar();
                    }

                    $bar = getImplementationOfFoo();
                    assertInstanceOf($bar, Bar::class);

                    $bar->sayHello();',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'assertValueImpossible' => [
                'code' => '<?php
                    /**
                     * @psalm-assert "foo"|"bar"|"foo-bar" $s
                     */
                    function assertFooBar(string $s) : void {
                    }

                    $a = "";
                    assertFooBar($a);',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'sortOfReplacementForAssert' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @param mixed $_b
                     * @psalm-assert true $_b
                     */
                    function myAssert($_b) : void {
                        if ($_b !== true) {
                            throw new \Exception("bad");
                        }
                    }

                    function bar(?string $s) : string {
                        myAssert($s);
                        return $s;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'assertScalarAndEmpty' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert scalar $value
                     * @psalm-assert !empty $value
                     */
                    function assertScalarNotEmpty($value) : void {}

                    /** @param scalar $s */
                    function takesScalar($s) : void {}

                    /**
                     * @param mixed $bar
                     */
                    function foo($bar) : void {
                        assertScalarNotEmpty($bar);
                        takesScalar($bar);

                        if ($bar) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src'
                                    . DIRECTORY_SEPARATOR . 'somefile.php:19:29',
            ],
            'assertOneOfStrings' => [
                'code' => '<?php
                    /**
                     * @psalm-assert "a"|"b" $s
                     */
                    function foo(string $s) : void {}

                    function takesString(string $s) : void {
                        foo($s);
                        if ($s === "c") {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'assertThisType' => [
                'code' => '<?php
                    class Type {
                        /**
                         * @psalm-assert FooType $this
                         */
                        public function isFoo() : bool {
                            if (!$this instanceof FooType) {
                                throw new \Exception();
                            }

                            return true;
                        }
                    }

                    class FooType extends Type {
                        public function bar(): void {}
                    }

                    function takesType(Type $t) : void {
                        $t->bar();
                        $t->isFoo();
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'assertIfTrueThisOfATemplateOfALiteralClassStringIsRedundant' => [
                'code' => '<?php
                    interface IStorage {
                        /**
                         * @template T of IStorage
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $this
                         */
                        public function instanceOfStorage(string $class): bool;
                    }

                    interface ISharedStorage extends IStorage {}

                    function f(ISharedStorage $storage): void {
                        if ($storage->instanceOfStorage(ISharedStorage::class)) {
                            echo "matched";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'assertIfTrueOfATemplateOfTheClassOfTheSameObjectIsRedundant' => [
                'code' => '<?php
                    interface Node {}

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @psalm-assert-if-true T $node
                     */
                    function isA(Node $node, string $class): bool {
                        return $node instanceof $class;
                    }

                    function f(Node $node): void {
                        if (isA($node, get_class($node))) {
                            echo "matched";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'assertIfTrueOfATemplateOfTheClassOfTheSameObjectInNamedArgumentsIsRedundant' => [
                'code' => '<?php
                    interface Node {}

                    /**
                     * @template T of Node
                     * @param class-string<T> $class
                     * @psalm-assert-if-true T $node
                     */
                    function isA(Node $node, string $class): bool {
                        return $node instanceof $class;
                    }

                    function f(Node $node): void {
                        if (isA(class: get_class($node), node: $node)) {
                            echo "matched";
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertIfTrueOfATemplateOfTheClassOfTheSameObjectInNamedArgumentsOfAMethodIsRedundant' => [
                'code' => '<?php
                    interface Node {}

                    final class Nodes {
                        /**
                         * @template T of Node
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $node
                         */
                        public static function isA(Node $node, string $class): bool {
                            return $node instanceof $class;
                        }
                    }

                    function f(Node $node): void {
                        if (Nodes::isA(class: get_class($node), node: $node)) {
                            echo "matched";
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertIfTrueThisOfATemplateOfTheClassOfTheSameObjectIsRedundant' => [
                'code' => '<?php
                    interface Node {
                        /**
                         * @template T of Node
                         * @param class-string<T> $class
                         * @psalm-assert-if-true T $this
                         */
                        public function is(string $class): bool;
                    }

                    function f(Node $node): void {
                        if ($node->is(get_class($node))) {
                            echo "matched";
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'invalidUnionAssertion' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @psalm-assert null|!ExpectedType $value
                         */
                        public static function foo($value);
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'assertNotEmptyOnBool' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert !empty $value
                     */
                    function assertNotEmpty($value) : void {}

                    function foo(bool $bar) : void {
                        assertNotEmpty($bar);
                        if ($bar) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'withoutHasTypeCall' => [
                'code' => '<?php
                    $method = new ReflectionMethod(stdClass::class);
                    $parameters = $method->getParameters();
                    foreach ($parameters as $parameter) {
                        $parameter->getType()->__toString();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedMethod'],
            ],
            'forgetAssertionAfterRelevantNonMutationFreeCall' => [
                'code' => '<?php
                    class Foo
                    {
                        public ?string $bar = null;

                        public function nonMutationFree(): void
                        {
                            $this->bar = null;
                        }
                    }

                    /**
                     * @psalm-assert-if-true !null $foo->bar
                     */
                    function assertBarNotNull(Foo $foo): bool
                    {
                        return $foo->bar !== null;
                    }

                    $foo = new Foo();

                    if (assertBarNotNull($foo)) {
                        $foo->nonMutationFree();
                        requiresString($foo->bar);
                    }

                    function requiresString(string $_str): void {}
                ',
                'error_message' => 'PossiblyNullArgument',
            ],
            'forgetAssertionAfterRelevantNonMutationFreeCallOnReference' => [
                'code' => '<?php
                    class Foo
                    {
                        public ?string $bar = null;

                        public function nonMutationFree(): void
                        {
                            $this->bar = null;
                        }
                    }

                    /**
                     * @psalm-assert-if-true !null $foo->bar
                     */
                    function assertBarNotNull(Foo $foo): bool
                    {
                        return $foo->bar !== null;
                    }

                    $foo = new Foo();
                    $fooRef = &$foo;

                    if (assertBarNotNull($foo)) {
                        $fooRef->nonMutationFree();
                        requiresString($foo->bar);
                    }

                    function requiresString(string $_str): void {}
                ',
                'error_message' => 'PossiblyNullArgument',
            ],
            'forgetAssertionAfterReferenceModification' => [
                'code' => '<?php
                    class Foo
                    {
                        public ?string $bar = null;
                    }

                    /**
                     * @psalm-assert-if-true !null $foo->bar
                     */
                    function assertBarNotNull(Foo $foo): bool
                    {
                        return $foo->bar !== null;
                    }

                    $foo = new Foo();
                    $barRef = &$foo->bar;

                    if (assertBarNotNull($foo)) {
                        $barRef = null;
                        requiresString($foo->bar);
                    }

                    function requiresString(string $_str): void {}
                ',
                'error_message' => 'NullArgument',
                'error_levels' => ['UnsupportedPropertyReferenceUsage'],
            ],
            'assertionOnMagicPropertyWithoutMutationFreeGet' => [
                'code' => '<?php
                    /**
                     * @property ?string $b
                     */
                    class A {
                        public function __get(string $key) {return "";}
                        public function __set(string $key, string $value): void {}
                    }

                    $a = new A;

                    /** @psalm-assert-if-true  string $arg->b */
                    function assertString(A $arg): bool {return $arg->b !== null;}

                    if (assertString($a)) {
                        requiresString($a->b);
                    }

                    function requiresString(string $_str): void {}
                ',
                'error_message' => 'A::__get needs more than read-props',
            ],
            'assertionOnMagicPropertyWithInheritedImpureGet' => [
                'code' => '<?php
                    class ParentBag {
                        public function __get(string $key): ?string { return null; }
                    }

                    /** @property ?string $maybe */
                    #[\AllowDynamicProperties]
                    class Bag extends ParentBag {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    function readValue(Bag $a): bool { return hasValue($a); }',
                'error_message' => 'Bag::__get needs more than read-props, so the assertion cannot be applied',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'assertionOnMagicPropertyWithImpureGetOfInterface' => [
                'code' => '<?php
                    interface Getter {
                        public function __get(string $key): ?string;
                    }

                    /** @property ?string $maybe */
                    #[\AllowDynamicProperties]
                    abstract class Bag implements Getter {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return $a->maybe !== null; }

                    function readValue(Bag $a): bool { return hasValue($a); }',
                'error_message' => 'Bag::__get needs more than read-props, so the assertion cannot be applied',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'assertionOnMagicPropertyWithImpureGetOfIntersection' => [
                'code' => '<?php
                    interface Getter {
                        public function __get(string $key): ?string;
                    }

                    /** @property ?string $maybe */
                    #[\AllowDynamicProperties]
                    class Bag {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag&Getter $a): bool { return $a->maybe !== null; }

                    function readValue(Bag&Getter $a): bool { return hasValue($a); }',
                'error_message' => 'Getter::__get needs more than read-props, so the assertion cannot be applied',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'assertionOnAProtectedPropertyReadThroughAnImpureGet' => [
                'code' => '<?php
                    /** @property ?string $p */
                    final class Own {
                        protected ?string $p = null;

                        public function __get(string $name): ?string {
                            return rand(0, 1) ? "a" : null;
                        }
                    }

                    /** @psalm-assert-if-true !null $a->p */
                    function has(Own $a): bool {
                        return $a->p !== null;
                    }

                    function f(Own $a): string {
                        return has($a) ? $a->p : "";
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'assertionOnAPrivatePropertyOfAParentReadFromAChildThroughAnImpureGet' => [
                'code' => '<?php
                    /** @property ?string $p */
                    class Own {
                        private ?string $p = null;

                        public function __get(string $name): ?string {
                            return rand(0, 1) ? "a" : null;
                        }

                        /** @psalm-assert-if-true !null $a->p */
                        public static function has(Own $a): bool {
                            return $a->p !== null;
                        }
                    }

                    final class Child extends Own {
                        public function read(Own $a): string {
                            return self::has($a) ? $a->p : "";
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'assertionOnPhpDocPropertyWithoutGetterOrPermission' => [
                'code' => '<?php
                    /** @property ?string $maybe */
                    class Bag {}

                    /** @psalm-assert-if-true !null $a->maybe */
                    function hasValue(Bag $a): bool { return isset($a->maybe); }

                    function readValue(Bag $a): bool { return hasValue($a); }',
                'error_message' => 'Bag has no __get(), and the @property is only readable'
                    . ' with #[AllowDynamicProperties] or usePhpDocPropertiesWithoutMagicCall',
            ],
            'randomValueFromMagicGetterIsNotMutationFree' => [
                'code' => '<?php
                    /**
                     * @property int<1, 10> $b
                     */
                    class A {
                        /** @psalm-mutation-free */
                        public function __get(string $key)
                        {
                            if ($key === "b") {
                                return random_int(1, 10);
                            }

                            return null;
                        }

                        public function __set(string $key, string $value): void
                        {
                            throw new \Exception("Setting not supported!");
                        }
                    }

                    $a = new A;

                    /** @psalm-assert-if-true =1 $arg->b */
                    function assertBIsOne(A $arg): bool
                    {
                        return $arg->b === 1;
                    }

                    if (assertBIsOne($a)) {
                        takesOne($a->b);
                    }

                    /** @param 1 $_arg */
                    function takesOne(int $_arg): void {}
                ',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:40',
            ],
            'assertionAboutAPropertyOfANullableStaticPropertyArgument' => [
                'code' => '<?php
                    final class HasP {
                        public ?string $p = null;
                    }

                    final class Holder {
                        public static ?HasP $sh = null;
                    }

                    /**
                     * @psalm-assert-if-true !null $h->p
                     */
                    function hasP(?HasP $h): bool { return $h !== null && $h->p !== null; }

                    if (hasP(Holder::$sh)) {}',
                'error_message' => 'Variable Holder::$sh is not an object so the assertion cannot be applied',
            ],
            'assertUnionOfTypesThatCannotBeTheValue' => [
                'code' => '<?php
                    /** @psalm-assert int|float $x */
                    function assertNumber(mixed $x): void {}

                    function consume(string $s): void {
                        assertNumber($s);
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'callAssertingSeveralPropertiesIsRedundantIfAllOfThemAre' => [
                'code' => <<<'PHP'
                    <?php
                    final class Pair {
                        public ?int $a = null;
                        public ?int $b = null;

                        /**
                         * @psalm-mutation-free
                         * @psalm-assert !null $this->a
                         * @psalm-assert !null $this->b
                         */
                        public function assertBoth(): void {
                            if ($this->a === null || $this->b === null) {
                                throw new Exception();
                            }
                        }

                        public function test(): void {
                            if ($this->a === null || $this->b === null) {
                                return;
                            }

                            $this->assertBoth();
                        }
                    }
                    PHP,
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propertyAssertionWithNamedArgumentsDoesNotNarrowTheArgumentAtThePositionOfItsParameter' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;
                    }

                    /** @psalm-assert-if-true !null $user->name */
                    function isNamed(User $fallback, User $user): bool {
                        return $user->name !== null && $fallback->name === null;
                    }

                    function f(User $a, User $b): int {
                        if (isNamed(user: $a, fallback: $b)) {
                            return strlen($a->name) + strlen($b->name);
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:62',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertAnOffsetOfAnArgumentDoesNotAssertAnotherOffset' => [
                'code' => '<?php
                    final class Obj {}

                    /**
                     * @psalm-assert Obj $context["obj"]
                     */
                    function assertObj(array $context): void {
                        if (!isset($context["obj"]) || !$context["obj"] instanceof Obj) {
                            throw new InvalidArgumentException("Object is not set");
                        }
                    }

                    function check(array $context): Obj {
                        assertObj($context);

                        return $context["other"];
                    }',
                'error_message' => 'MixedReturnStatement',
            ],
        ];
    }
}
