<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\Variable;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_fill;
use function array_map;
use function array_slice;
use function implode;
use function range;

use const DIRECTORY_SEPARATOR;

final class MatchTest extends TestCase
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
            'matchFalseNarrowsTheVariablesOfItsConditions' => [
                'code' => '<?php
                    function narrowed(int|string $x): int {
                        return match (false) {
                            is_string($x) => $x,
                            default => 0,
                        };
                    }

                    function narrowedByTheArmBeforeIt(int|string $x): int {
                        return match (false) {
                            is_int($x) => 1,
                            default => $x,
                        };
                    }

                    function comparison(int $i): string {
                        return match (false) {
                            $i > 3 => "small",
                            default => "big",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchFalseOverExhaustiveTypeChecksHasNoImpossibleArm' => [
                'code' => '<?php
                    function f(int|string $x): int|string {
                        return match (false) {
                            is_string($x) => $x,
                            is_int($x) => $x,
                        };
                    }

                    function g(int|string $x): int|string {
                        return match (true) {
                            !is_string($x) => $x,
                            !is_int($x) => $x,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchFalseArmWithSeveralConditions' => [
                'code' => '<?php
                    function f(int $a, int $b): int {
                        return match (false) {
                            $a > 0, $b > 0 => 1,
                            default => 2,
                        };
                    }

                    /** @param int|string $x */
                    function g($x, bool $flag): string {
                        return match (false) {
                            is_int($x), $flag => (string) $x,
                            default => "",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'exhaustiveMatchOverAnEnumWithMoreCasesThanTheMaximumShapedArraySize' => [
                'code' => '<?php
                    enum Id: string {
                        ' . implode("\n", array_map(static fn(int $i): string => "case ID_$i = \"$i\";", range(1, 105))) . '
                    }

                    function label(Id $id): string {
                        return match ($id) {
                            ' . implode("\n", array_map(static fn(int $i): string => "Id::ID_$i => \"label $i\",", range(1, 105))) . '
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchAssignsVarInEveryArm' => [
                'code' => '<?php
                    $case = rand(0, 2);

                    match ($case) {
                        0 => $o = 1,
                        1 => $o = 2,
                        default => $o = 3,
                    };

                    $r = $o;',
                'assertions' => [
                    '$r===' => '1|2|3',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchAssignsVarWithThrowingDefault' => [
                'code' => '<?php
                    $case = rand(0, 2);

                    match ($case) {
                        0 => $o = 1,
                        1 => $o = 2,
                        default => throw new RuntimeException("x"),
                    };

                    $r = $o;',
                'assertions' => [
                    '$r===' => '1|2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'manyArmsLeaveTheOtherValuesToTheDefault' => [
                'code' => '<?php
                    $s = ["a", "b", "c", "d", "e", "f"][rand(0, 5)];

                    $r = match ($s) {
                        "a" => 1,
                        "b" => 2,
                        "c" => 3,
                        "d" => 4,
                        default => $s,
                    };',
                'assertions' => [
                    '$r===' => '\'e\'|\'f\'|1|2|3|4',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedTernaryWithAThrowingBranchAssignsVarInTheParent' => [
                'code' => '<?php
                    function pick(bool $a, bool $b): int {
                        $a ? ($value = 1) : ($b ? ($value = 2) : throw new RuntimeException("none"));

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedTernaryAssignsVarInEveryBranch' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);
                    $d = (bool) rand(0, 1);

                    $c ? $o = 1 : ($d ? $o = 2 : $o = 3);

                    $r = $o;',
                'assertions' => [
                    '$r===' => '1|2|3',
                ],
            ],
            'ternaryAssignsVarWithThrowingBranch' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);

                    $c ? $o = 1 : throw new RuntimeException("x");

                    $r = $o;',
                'assertions' => [
                    '$r===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'subjectIsOneOfTheArmValuesAfterAMatchWithoutDefault' => [
                'code' => '<?php
                    function f(string $type): int {
                        $id = match ($type) {
                            "organization" => 1,
                            "prof", "masterprice" => 2,
                        };

                        return $id;
                    }

                    function g(string $type): string {
                        $id = match ($type) {
                            "organization" => 1,
                            "prof" => 2,
                        };

                        return $type;
                    }

                    function getOwnerType(): string {
                        return "";
                    }

                    $type = getOwnerType();
                    match ($type) {
                        "organization" => 1,
                        "prof", "masterprice" => 2,
                    };
                    $kept = $type;

                    $other = getOwnerType();
                    match ($other) {
                        "organization" => 1,
                        default => 2,
                    };
                    $unchanged = $other;',
                'assertions' => [
                    '$kept===' => "'masterprice'|'organization'|'prof'",
                    '$unchanged===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'switchTruthy' => [
                'code' => '<?php
                    class A {
                       public ?string $a = null;
                       public ?string $b = null;
                    }

                    function f(A $obj): string {
                        return match (true) {
                            $obj->a !== null => $obj->a,
                            $obj->b !== null => $obj->b,
                            default => throw new \InvalidArgumentException("$obj->a or $obj->b must be set"),
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'defaultAboveCase' => [
                'code' => '<?php
                    function foo(string $a) : string {
                        return match ($a) {
                            "a" => "hello",
                            default => "yellow",
                            "b" => "goodbye",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'allMatchedNoRedundantCondition' => [
                'code' => '<?php
                    function foo() : string {
                        $a = rand(0, 1) ? "a" : "b";
                        return match ($a) {
                            "a" => "hello",
                            "b" => "goodbye",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getClassWithMethod' => [
                'code' => '<?php
                    interface Foo {}

                    class Bar implements Foo
                    {
                        public function hello(): string
                        {
                            return "a";
                        }
                    }

                    function foo(Foo $value): string {
                        return match (get_class($value)) {
                            Bar::class => $value->hello(),
                            default => "b",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'MatchWithCount' => [
                'code' => '<?php
                    /**
                     * @return non-empty-array
                     */
                    function test(array $array): array
                    {
                        return match (\count($array)) {
                            0 => throw new \InvalidArgumentException,
                            default => $array,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'multipleIdenticalChecksInOneArm' => [
                'code' => '<?php
                    function foo(?string $t1, string $t2): string
                    {
                        return match ($t1 ?? $t2) {
                            "type1", "type2", "type3" => "1 or 2 or 3",
                            "type4", "type5", "type6" => "4 or 5 or 6",
                            default => "rest",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'multipleInstanceOfConditionsInOneArm' => [
                'code' => '<?php
                    interface Foo {}
                    class A implements Foo {}
                    class B implements Foo {}
                    class C {}

                    function baz(A|B $_): int {
                        return 1;
                    }

                    function bar(Foo $foo): int {
                        return match (true) {
                            $foo instanceof A, $foo instanceof B => baz($foo),
                            $foo instanceof C => 3,
                            default => 0,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'multipleTypeCheckConditionsInOneArm' => [
                'code' => '<?php
                    function baz(int|string $_): int {
                        return 1;
                    }

                    function bar(mixed $foo): int {
                        return match (true) {
                            is_string($foo), is_int($foo) => baz($foo),
                            default => 0,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchOnConstClassFetch' => [
                'code' => '<?php
                    final class Obj1 {
                        public string $propFromObj1 = "str";
                    }
                    final class Obj2 {
                        public int $propFromObj2 = 42;
                    }

                    function process(Obj1|Obj2 $obj): int|string
                    {
                        return match ($obj::class) {
                            Obj1::class => $obj->propFromObj1,
                            Obj2::class => $obj->propFromObj2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullCoalesce' => [
                'code' => <<<'PHP'
                    <?php
                    function foo(): bool { return false; }
                    $match = match (foo()) {
                        false => null,
                        true => 1,
                    } ?? 2;
                    PHP,
                'assertions' => [
                    '$match' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueArmWithSeveralConditionsHasNoRedundantCast' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string|\Stringable $level): string {
                        return match (true) {
                            \is_string($level),
                            $level instanceof \Stringable => (string) $level,
                        };
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueArmWithSeveralConditionsUnionType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string|\Stringable|int $level */
                    $level = $_GET['a'];
                    $a = match (true) {
                        \is_string($level),
                        $level instanceof \Stringable => $level,
                        default => null,
                    };
                    $b = match (true) {
                        $level instanceof \Stringable, \is_int($level), \is_string($level) => $level,
                    };
                    $c = match (true) {
                        \is_string($level), \is_int($level) => $level,
                    };
                    PHP,
                'assertions' => [
                    '$a' => 'Stringable|null|string',
                    '$b' => 'Stringable|int|string',
                    '$c' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchTrueArmWithSeveralMethodCalls' => [
                'code' => '<?php
                    interface Environment {
                        public function isProduction(): bool;
                        public function isBackup(): bool;
                        public function isAcceptance(): bool;
                    }

                    function baseUrl(Environment $environment): string {
                        return match (true) {
                            $environment->isProduction(),
                            $environment->isBackup(),
                            $environment->isAcceptance() => "https://x.example",
                            default => "https://y.example",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallableInMatchSubject' => [
                'code' => <<<'PHP'
                    <?php
                    echo match (count(...)) { default => 0 };
                    echo match (gettype(...)) { default => 0 };
                    echo match (get_class(...)) { default => 0 };
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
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
            'matchFalseArmDoesNotNarrowTheOtherCases' => [
                'code' => '<?php
                    function f(int|string $x): int {
                        return match (false) {
                            is_string($x) => $x,
                            default => $x,
                        };
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseComparedToACallOutsideAConditionReportsTheCall' => [
                'code' => '<?php
                    function f(int $x): void {
                        $ok = false === is_int($x);
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseComparedToAnImpossibleCallOutsideAConditionReportsTheCall' => [
                'code' => '<?php
                    function g(string $x): void {
                        $ok = false === is_int($x);
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchFalseImpossibleArmIsReported' => [
                'code' => '<?php
                    function f(int $x): int {
                        return match (false) {
                            is_int($x) => $x,
                            default => 0,
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchOverAnEnumWithMoreCasesThanTheMaximumShapedArraySizeMissingOne' => [
                'code' => '<?php
                    enum Id: string {
                        ' . implode("\n", array_map(static fn(int $i): string => "case ID_$i = \"$i\";", range(1, 105))) . '
                    }

                    function label(Id $id): string {
                        return match ($id) {
                            ' . implode("\n", array_map(static fn(int $i): string => "Id::ID_$i => \"label $i\",", range(1, 104))) . '
                        };
                    }',
                'error_message' => 'values enum(Id::ID_105',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nestedTernaryAssignsVarInOnlySomeBranches' => [
                'code' => '<?php
                    $c = (bool) rand(0, 1);
                    $d = (bool) rand(0, 1);

                    $c ? $o = 1 : ($d ? $o = 2 : 3);

                    echo $o;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'matchAssignsVarInOnlySomeArms' => [
                'code' => '<?php
                    $case = rand(0, 2);

                    match ($case) {
                        0 => $o = 1,
                        1 => 2,
                        default => $o = 3,
                    };

                    echo $o;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getClassArgWrongClass' => [
                'code' => '<?php
                    class A {}

                    class B {}

                    $a = rand(0, 10) ? new A() : new B();

                    $a = match (get_class($a)) {
                        A::class => $a->barBar(),
                    };',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getClassMissingClass' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    $a = rand(0, 10) ? new A() : new B();

                    $a = match (get_class($a)) {
                        C::class => 5,
                    };',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'allMatchedDefaultImpossible' => [
                'code' => '<?php
                    function foo() : string {
                        $a = rand(0, 1) ? "a" : "b";
                        return match ($a) {
                            "a" => "hello",
                            "b" => "goodbye",
                            default => "impossible",
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'allMatchedAnotherImpossible' => [
                'code' => '<?php
                    function foo() : string {
                        $a = rand(0, 1) ? "a" : "b";
                        return match ($a) {
                            "a" => "hello",
                            "b" => "goodbye",
                            "c" => "impossible",
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'notAllEnumsMet' => [
                'code' => '<?php
                    /**
                     * @param "foo"|"bar" $foo
                     */
                    function foo(string $foo): string {
                        return match ($foo) {
                            "foo" => "foo",
                        };
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'notAllLiteralsMetAfterManyArms' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b"|"c"|"d"|"e"|"f" $s
                     */
                    function foo(string $s): int {
                        return match ($s) {
                            "a" => 1,
                            "b" => 2,
                            "c" => 3,
                            "d" => 4,
                            "f" => 6,
                        };
                    }',
                'error_message' => 'UnhandledMatchCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:39 - This match expression is not exhaustive - consider values \'e',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'notAllConstEnumsMet' => [
                'code' => '<?php
                    class Airport {
                        const JFK = "jfk";
                        const LHR = "lhr";
                        const LGA = "lga";

                        /**
                         * @param self::* $airport
                         */
                        public static function getName(string $airport): string {
                            return match ($airport) {
                                self::JFK => "John F Kennedy Airport",
                                self::LHR => "London Heathrow",
                            };
                        }
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'paradoxWithDuplicateValue' => [
                'code' => '<?php
                    function foo(int $i) : void {
                        echo match ($i) {
                            1 => 0,
                            1 => 1,
                        };
                    };',
                'error_message' => 'ParadoxicalCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'paradoxWithDuplicateValueAfterManyArms' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        echo match ($s) {
                            "a" => 0,
                            "b" => 1,
                            "c" => 2,
                            "d" => 3,
                            "b" => 4,
                            default => 5,
                        };
                    };',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchArmConditionIssueIsLocatedAtTheCondition' => [
                'code' => '<?php
                    function f(int $i): int {
                        return match ($i) {
                            1 => 1,
                            2, "b" => 2,
                            default => 3,
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noCrashWithEmptyMatch' => [
                'code' => '<?php
                    function foo(int $i) {
                        match ($i) {

                        };
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'exitIsLikeThrow' => [
                'code' => '<?php
                    /**
                     * @param 1|2|3 $i
                     */
                    function foo(int $i): void {
                        $a = match ($i) {
                            1 => exit(),
                            2, 3 => $i,
                        };
                        $a === "aaa";
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchTrueImpossible' => [
                'code' => '<?php
                    $foo = new \stdClass();
                    $a = match (true) {
                        $foo instanceof \stdClass => 1,
                        $foo instanceof \Exception => 1,
                    };',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'multipleInstanceOfConditionsNotMetInOneArm' => [
                'code' => '<?php
                    interface Foo {}
                    class A implements Foo {}
                    class B implements Foo {}
                    class C {}

                    function baz(C $_): int {
                        return 1;
                    }

                    function bar(Foo $foo): int {
                        return match (true) {
                            $foo instanceof A, $foo instanceof B => baz($foo),
                            $foo instanceof C => 3,
                            default => 0,
                        };
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    public function testArmThatIsNeverReachedIsReportedOnceWhereItIs(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class B {}
                final class C {}

                function defaultAfterTheOnlyClass(B $b): int {
                    return match (true) {
                        $b instanceof B => 1,
                        default => 0,
                    };
                }
                function armAfterTheOnlyClass(B $b): int {
                    return match (true) {
                        $b instanceof B => 1,
                        $b instanceof C => 2,
                        default => 3,
                    };
                }
                /** @param "a"|"b" $a */
                function defaultAfterEveryValue(string $a): int {
                    return match ($a) {
                        "a" => 1,
                        "b" => 2,
                        default => 3,
                    };
                }
                function exhaustive(B|C $b): int {
                    return match (true) {
                        $b instanceof B => 1,
                        $b instanceof C => 2,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [8, 36, 'TypeDoesNotContainType'],
                [14, 25, 'TypeDoesNotContainType'],
                [23, 36, 'DocblockTypeContradiction'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testConditionInTheBodyOfAnArmIsReportedAtTheCondition(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {}

                function f(int $i, A $a, int $j): int {
                    return match ($i) {
                        1 => $a instanceof A ? 1 : 0,
                        2 => $j ?? 0,
                        3 => (static function () use ($a): int {
                            if ($a instanceof A) {
                                return 1;
                            }
                            return 0;
                        })(),
                        default => 2,
                    };
                }
                function afterAnArmOfSeveralValues(int $x, int $a, int $c, A $y, bool $z): bool {
                    return match ($x) {
                        $a, $c => true,
                        default => $y instanceof A && $z,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [6, 30, 'RedundantCondition'],
                [7, 30, 'RedundantCondition'],
                [9, 33, 'RedundantCondition'],
                [20, 36, 'RedundantCondition'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testConditionWrittenInAnArmConditionKeepsItsReport(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public function n(): int { return 1; }
                }

                function ternary(A $a, bool $flag): int {
                    return match (true) {
                        ($a instanceof A ? $flag : false) => 1,
                        default => 0,
                    };
                }
                function coalesce(int $subject, int $i): int {
                    return match ($subject) {
                        $i ?? 5 => 1,
                        default => 0,
                    };
                }
                function nullsafe(int $subject, A $a): int {
                    return match ($subject) {
                        $a?->n() => 1,
                        default => 0,
                    };
                }
                function nestedMatch(A $a, int $left, int $right): int {
                    return match ($left) {
                        match ($right) { 1 => $a instanceof A ? 1 : 0, default => 2 } => 1,
                        default => 0,
                    };
                }
                function inACatch(int $x, A $a): int {
                    return match ($x) {
                        (static function () use ($a): int {
                            try {
                                throw new RuntimeException();
                            } catch (RuntimeException) {
                                return $a instanceof A ? 1 : 2;
                            }
                        })() => 1,
                        default => 2,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [8, 52, 'TypeDoesNotContainType'],
                [14, 31, 'TypeDoesNotContainNull'],
                [20, 25, 'TypeDoesNotContainNull'],
                [26, 69, 'TypeDoesNotContainType'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testSuppressionOfAnArmThatAlwaysMatchesIsUnused(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {}

                function f(A $a): int {
                    /** @psalm-suppress RedundantCondition */
                    return match (true) {
                        $a instanceof A => 1,
                        default => 0,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [8, 36, 'TypeDoesNotContainType'],
                [5, 41, 'UnusedPsalmSuppress'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testBodyOfAnArmOfSeveralValuesIsCheckedOncePerValue(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(int $x, bool $y): bool {
                    return match ($x) {
                        1, 2 => $x === 1 && $y,
                        default => false,
                    };
                }
                function g(int $x): int {
                    return match ($x) {
                        1, 2 => (static function () use ($x): int {
                            if ($x === 1) {
                                return 1;
                            }
                            return 2;
                        })(),
                        default => 3,
                    };
                }
                function ternary(int $x): int {
                    return match ($x) {
                        1, 2 => $x === 1 ? 10 : 20,
                        default => 30,
                    };
                }
                function ternaryTrueForBoth(int $x): int {
                    return match ($x) {
                        1, 2 => ($x + 1) !== 3 ? 10 : 20,
                        default => 30,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // known false positives: the body is analysed once per value, and each check fails for one of them
        self::assertSame(
            [
                [4, 33, 'TypeDoesNotContainType'],
                [11, 33, 'TypeDoesNotContainType'],
                [21, 49, 'TypeDoesNotContainType'],
                [21, 33, 'TypeDoesNotContainType'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMatchTrueArmConditionIssueIsReportedOnceAtTheCondition(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(int $i): int {
                    return match (true) {
                        $i > 0,
                        is_string($i) => 1,
                        default => 2,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [[5, 25, 'TypeDoesNotContainType']],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->column_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testConditionOfAMatchWithMoreArmsThanTheMaximumShapedArraySizeIsNotNarrowedByThoseBefore(): void
    {
        // narrowing the subject of each condition by every condition before it takes cubic time in the number of arms
        $hook = new class implements AfterExpressionAnalysisInterface {
            /** @var list<string> */
            public static array $subject_types = [];

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                $expr = $event->getExpr();

                if ($expr instanceof Identical && $expr->left instanceof Variable && $expr->left->name === 'id') {
                    $type = $event->getStatementsSource()->getNodeTypeProvider()->getType($expr->left);
                    self::$subject_types[] = $type ? $type->getId() : 'unknown';
                }

                return null;
            }
        };

        $hook::$subject_types = [];

        $this->testConfig->throw_exception = false;
        $this->testConfig->max_shaped_array_size = 2;
        $this->testConfig->eventDispatcher->after_expression_checks[] = $hook::class;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                enum Id: int {
                    case ID_1 = 1;
                    case ID_2 = 2;
                    case ID_3 = 3;
                    case ID_4 = 4;
                    case ID_5 = 5;
                }

                function label(Id $id): int {
                    return match ($id) {
                        Id::ID_1 => 1,
                        Id::ID_2 => 2,
                        Id::ID_3 => 3,
                        Id::ID_4 => 4,
                    };
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['UnhandledMatchCondition'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
        // the conditions of all arms are analysed last, after the arms themselves
        self::assertSame(
            array_fill(0, 4, 'enum(Id::ID_1)|enum(Id::ID_2)|enum(Id::ID_3)|enum(Id::ID_4)'),
            array_slice($hook::$subject_types, -4),
        );
    }
}
