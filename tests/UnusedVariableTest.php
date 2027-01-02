<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function in_array;
use function range;
use function str_repeat;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

final class UnusedVariableTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testArgumentsOfANewAbstractClassAreNotEvaluated(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                abstract class A {}

                function f(): int {
                    $x = 1;

                    try {
                        new A($x = "changed");
                    } catch (Error) {
                    }

                    return $x;
                }

                echo f();',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['AbstractInstantiation'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testNewAbstractClassReportsOnlyTheInstantiationWhenItsArgumentUsesAVariable(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                abstract class A {
                    public function __construct(string $foo) {
                        echo $foo;
                    }
                }

                $foo = "foo";

                new A($foo);',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['AbstractInstantiation'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testStaticCallOnUndefinedClassReportsOnlyTheClassWhenItsArgumentUsesAVariable(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $foo = "foo";

                return Missing::config(["foo" => $foo]);',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['UndefinedClass'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMixedAssignmentWithAnOriginPastTheWalkHasNoOriginHint(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function takesArrays(array $near, array $far) : void {
                    $v0 = $far;
                    ' . implode("\n                    ", array_map(
                static fn(int $i): string => '$v' . $i . ' = $v' . ($i - 1) . ';',
                range(1, 250),
            )) . '
                    $d = rand(0, 1) ? $near : $v250;
                    foreach ($d as $a) {}
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $mixed_assignments = array_values(array_filter(
            IssueBuffer::getIssuesDataForFile($file_path),
            static fn(IssueData $issue): bool => $issue->type === 'MixedAssignment' && $issue->line_from === 255,
        ));

        self::assertCount(1, $mixed_assignments);
        self::assertNull($mixed_assignments[0]->other_references);
    }

    /**
     * Analysing taints, the key of an item bound by reference flows into the array: this must not hide the uses of the
     * array the binding creates
     */
    #[DataProvider('providerArrayCreatedByAReferenceUnderAComputedKey')]
    public function testArrayCreatedByAReferenceUnderAComputedKeyIsUsed(string $binding): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Keys {
                    public const FIRST = "first";
                    public string $name = "name";
                    public function get(string $key): string { return $this->name . $key; }
                }

                /**
                 * @param array{key: string} $row
                 * @param list<string> $list
                 */
                function f(string $p, Keys $o, array $row, array $list): int {
                    $unused = 1;
                    ' . $binding . '

                    return count($created);
                }',
        );
        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context(), false);

        $messages = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if (!in_array($issue->type, ['UnsupportedReferenceUsage', 'UnusedParam'], true)
                && !str_starts_with($issue->message, '$bound ')
            ) {
                $messages[] = $issue->type . ': ' . $issue->message;
            }
        }

        self::assertSame(['UnusedVariable: $unused is never referenced or the value is not used'], $messages);
    }

    /**
     * @return array<string, array{string}>
     * @psalm-pure
     */
    public static function providerArrayCreatedByAReferenceUnderAComputedKey(): array
    {
        return [
            'functionCall' => ['$bound = &$created[strtolower($p)]; $bound = 1;'],
            'concatenation' => ['$bound = &$created[$p . "x"]; $bound = 1;'],
            'interpolation' => ['$bound = &$created["x$p"]; $bound = 1;'],
            'methodCall' => ['$bound = &$created[$o->get($p)]; $bound = 1;'],
            'ternary' => ['$bound = &$created[$p === "" ? "empty" : $p]; $bound = 1;'],
            'cast' => ['$bound = &$created[(int) $p]; $bound = 1;'],
            'property' => ['$bound = &$created[$o->name]; $bound = 1;'],
            'constant' => ['$bound = &$created[Keys::FIRST]; $bound = 1;'],
            'arrayItem' => ['$bound = &$created[$row["key"]]; $bound = 1;'],
            'underALiteralKey' => ['$bound = &$created["x"][strtolower($p)]; $bound = 1;'],
            'aboveALiteralKey' => ['$bound = &$created[strtolower($p)]["x"]; $bound = 1;'],
            'underAnotherComputedKey' => ['$bound = &$created[$p . "x"][$p . "y"]; $bound = 1;'],
            'underAnAppendedItem' => ['$bound = &$created[][strtolower($p)]; $bound = 1;'],
            'definedInABranch' => [
                'if ($p !== "") { $created = ["x" => 1]; } $bound = &$created[strtolower($p)]; $bound = 1;',
            ],
            'createdInALoop' => [
                'foreach ($list as $key) { $bound = &$created[strtolower($key)]; $bound = 1; echo count($created); }
                $created = [];',
            ],
        ];
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->project_analyzer->getCodebase()->reportUnusedVariables();
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'assignmentAfterAClosureCapturesTheVariableByReferenceIsUsed' => [
                'code' => '<?php
                    function f(): void {
                        /** @var null|callable */
                        $previous = null;

                        $previous = set_error_handler(static function () use (&$previous): bool {
                            return is_callable($previous) && (bool) $previous(...func_get_args());
                        });
                    }',
            ],
            'incrementAfterAClosureCapturesTheVariableByReferenceIsUsed' => [
                'code' => '<?php
                    function f(): int {
                        $n = 0;
                        $c = function () use (&$n): int {
                            return $n;
                        };
                        $n++;

                        return $c();
                    }',
            ],
            'assignmentAfterAClosureReadingTheVariableByReferenceInAnOperationIsUsed' => [
                'code' => '<?php
                    function f(): string {
                        $s = "";
                        $l = [];
                        $k = 0;
                        $c = function () use (&$s, &$l, &$k): string {
                            $s .= "x";
                            $l[] = 1;
                            $get = fn(): int => $k;

                            return $s . count($l) . $get();
                        };
                        $s = "y";
                        $l = [2];
                        $k = 4;

                        return $c();
                    }',
            ],
            'assignmentAfterAClosureReadingTheVariableByReferenceByItsNameIsUsed' => [
                'code' => '<?php
                    function viaCompact(): array {
                        $n = 0;
                        $c = function () use (&$n): array {
                            $n = 1;
                            return compact("n");
                        };
                        $n = 5;
                        return $c();
                    }

                    function viaVariableVariable(string $name): int {
                        $n = 0;
                        $c = function () use (&$n, $name): int {
                            $n = 1;
                            /** @var int */
                            return $$name;
                        };
                        $n = 5;
                        return $c();
                    }

                    function viaDefinedVars(): array {
                        $n = 0;
                        $c = function () use (&$n): array {
                            $n = 1;
                            return get_defined_vars();
                        };
                        $n = 5;
                        return $c();
                    }',
            ],
            'assignmentAfterAClosureTestingTheVariableByReferenceInACoalescingAssignmentIsUsed' => [
                'code' => '<?php
                    function f(): void {
                        $n = null;
                        $c = function () use (&$n): void {
                            $n ??= print("computed");
                        };
                        $c();
                        $n = 3;
                        $c();
                    }',
            ],
            'assignmentAfterAClosureWhoseNestedClosureReadsTheVariableByReferenceIsUsed' => [
                'code' => '<?php
                    function nestedReadsByReference(): int {
                        $n = 0;
                        $c = function () use (&$n): int {
                            $g = function () use (&$n): int {
                                return $n;
                            };
                            return $g();
                        };
                        $n = 5;
                        return $c();
                    }

                    function nestedReadsByReferenceInAnArrowFunction(): int {
                        $n = 0;
                        $c = function () use (&$n): int {
                            $g = function () use (&$n): int {
                                $f = fn(): int => $n;
                                return $f();
                            };
                            return $g();
                        };
                        $n = 5;
                        return $c();
                    }',
            ],
            'assignmentAfterAClosureReadingTheVariableByReferenceInANestedScopeThatSeesItIsUsed' => [
                'code' => '<?php
                    function viaArrowFunction(): int {
                        $n = 0;
                        $c = function () use (&$n): int {
                            $f = fn(): int => $n;
                            return $f();
                        };
                        $n = 5;
                        return $c();
                    }

                    function viaNestedClosureUse(): int {
                        $n = 0;
                        $c = function () use (&$n): int {
                            $g = function () use ($n): int {
                                return $n;
                            };
                            return $g();
                        };
                        $n = 5;
                        return $c();
                    }

                    /** @param array<int, int> $a */
                    function viaDestructuringOffset(array $a): array {
                        $n = 0;
                        $c = function () use (&$n, $a): array {
                            [$a[$n]] = [1];
                            return $a;
                        };
                        $n = 5;
                        return $c();
                    }',
            ],
            'operandsOfAXorOfNonBoolsAreUsed' => [
                'code' => '<?php
                    function exactlyOne(?string $email, ?string $phone): bool {
                        $one = ($email xor $phone);
                        return $one;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedReturnStatement'],
            ],
            'variableAssignedTheResultOfAVoidFunctionIsUsedWhereItIsRead' => [
                'code' => '<?php
                    /** @return void */
                    function bookmark() {}

                    function run(): string {
                        $type = bookmark();
                        return $type === null ? "none" : "some";
                    }',
                'assertions' => [],
                'ignored_issues' => ['AssignmentToVoid', 'TypeDoesNotContainType'],
            ],
            'variableAssignedTheResultOfAVoidMethodInALoopIsUsedWhereItIsRead' => [
                'code' => '<?php
                    final class Page {
                        /** @return void */
                        public function before() {}

                        public function run(int $n): void {
                            for ($i = 0; $i < $n; $i++) {
                                $result = $this->before();
                                if ($result === false) {
                                    return;
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['AssignmentToVoid', 'TypeDoesNotContainType', 'DocblockTypeContradiction'],
            ],
            'varAnnotationOnForeachInsideAnotherLoopIsNotUnnecessary' => [
                'code' => '<?php
                    /** @param list<iterable<int, array<array-key, string|null>>> $sets */
                    function g(array $sets): void {
                        foreach ($sets as $rows) {
                            /** @var string $a */
                            foreach ($rows as ["a" => $a]) {
                                echo $a;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'varAnnotationOnDestructuringNarrowsPreviousDefinition' => [
                'code' => '<?php
                    /** @param array{a: string|null} $arr */
                    function c(array $arr, string $a): void {
                        echo $a;
                        /** @var string $a */
                        ["a" => $a] = $arr;
                        echo $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'keyedDestructuringIntoAReferenceUsesIt' => [
                'code' => '<?php
                    /** @param array{b: string} $row */
                    function f(array $row): void {
                        $x = 1;
                        $y = &$x;
                        ["b" => $y] = $row;
                        echo $x;
                    }',
            ],
            'varAnnotationOnDestructuringForeachNarrowsPreviousDefinition' => [
                'code' => '<?php
                    /** @param list<iterable<int, array<array-key, string|null>>> $sets */
                    function d(array $sets): void {
                        $a = "";
                        echo $a;
                        foreach ($sets as $rows) {
                            /** @var string $a */
                            foreach ($rows as ["a" => $a]) {
                                echo $a;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'varAnnotationOnForeachDefinesPossiblyUndefinedVariable' => [
                'code' => '<?php
                    function p(string $s): void {
                        if (rand(0, 1)) {
                            $prev = $s;
                        }
                        /** @var string $prev */
                        foreach ([1, 2] as $x) {
                            echo $prev . $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'varAnnotationOnPossiblyUndefinedVariableIsNotUnnecessary' => [
                'code' => '<?php
                    function f(string $s): void {
                        if (rand(0, 1)) {
                            $a = $s;
                        }
                        /** @var string $a */
                        echo $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'varAnnotationInACatchOnAVariableOfTheTryIsNotUnnecessary' => [
                'code' => '<?php
                    function parse(): int { return 1; }

                    function convert(): void {
                        try {
                            $input = parse();
                            parse();
                        } catch (Exception $_) {
                            /** @var int $input */
                            echo $input;
                        }
                    }',
            ],
            'varAnnotationOnNestedDestructuringForeachNarrowsPreviousDefinition' => [
                'code' => '<?php
                    /** @param list<array{0: array{0: string|null}}> $rows */
                    function r3(array $rows, string $a): void {
                        echo $a;
                        /** @var string $a */
                        foreach ($rows as [[$a]]) {
                            echo $a;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'argumentsOfAMagicStaticMethodAreNotThoseOfThePrivateMethodItHides' => [
                'code' => '<?php
                    /** @method static int load(string $id) */
                    final class Repository {
                        private static function load(int $a, int $b): int { return $a + $b; }

                        public static function __callStatic(string $name, array $args): int {
                            return self::load(1, 2);
                        }
                    }

                    echo Repository::load("a");',
            ],
            'argumentsOfCloneWithAreUsed' => [
                'code' => '<?php
                    final class Foo {
                        public int $x = 0;
                    }
                    function withX(Foo $foo, string $name): Foo {
                        $x = 5;
                        $copy = clone($foo, ["x" => $x]);
                        $y = 6;
                        $copy = clone($copy, [$name => $y]);
                        $properties = ["x" => 7];
                        $copy = clone($copy, $properties);
                        return $copy;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'methodNameOfAStaticCallOnAStringIsUsed' => [
                'code' => '<?php
                    function f(string $class): void {
                        $name = "run";
                        $class::$name();
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidStringClass'],
            ],
            'methodNameOfAStaticCallOnAnUndefinedClassIsUsed' => [
                'code' => '<?php
                    $name = "run";
                    /** @psalm-suppress UndefinedClass */
                    MissingLibrary::$name();',
            ],
            'variableIncrementedInTheConditionOfAnIfInALoopIsUsed' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $items
                     */
                    function increment(int $remainder, array $items): array {
                        if ($remainder > 0) {
                            $i = 0;

                            foreach ($items as &$item) {
                                if ($i++ >= $remainder) {
                                    break;
                                }

                                $item++;
                            }
                        }

                        return $items;
                    }',
            ],
            'variableUsedInArgumentOfStaticCallOnUndefinedClass' => [
                'code' => '<?php
                    $foo = "foo";

                    return Missing::config(["foo" => $foo]);',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
            ],
            'variableUsedInArgumentOfStaticCallOnUndefinedClassInFunction' => [
                'code' => '<?php
                    function f(string $a): string {
                        $b = strtoupper($a);

                        return Missing::config($b);
                    }

                    echo f("x");',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'MixedReturnStatement', 'MixedInferredReturnType'],
            ],
            'variableUsedInArgumentOfAParentCallWithoutParent' => [
                'code' => '<?php
                    final class NoParent {
                        public function go(): void {
                            $foo = "foo";

                            parent::config(["foo" => $foo]);
                        }
                    }

                    (new NoParent())->go();',
                'assertions' => [],
                'ignored_issues' => ['ParentNotFound'],
                'php_version' => '8.1',
            ],
            'variableUsedInAClosureGivenToAParentCallWithoutParent' => [
                'code' => '<?php
                    final class NoParent {
                        public function go(): void {
                            $foo = "foo";
                            $bar = "bar";

                            parent::config(fn(): string => $foo, function () use ($bar): string { return $bar; });
                        }
                    }

                    (new NoParent())->go();',
                'assertions' => [],
                'ignored_issues' => ['ParentNotFound'],
                'php_version' => '8.1',
            ],
            'variableCompactedInArgumentOfAParentCallWithoutParent' => [
                'code' => '<?php
                    final class NoParent {
                        public function go(): void {
                            $foo = "foo";

                            parent::config(implode(",", compact("foo")));
                        }
                    }

                    (new NoParent())->go();',
                'assertions' => [],
                'ignored_issues' => ['ParentNotFound'],
                'php_version' => '8.1',
            ],
            'variableUsedAsMethodNameOfAParentCallWithoutParent' => [
                'code' => '<?php
                    final class NoParent {
                        public function go(): void {
                            $name = "config";

                            parent::{$name}();
                        }
                    }

                    (new NoParent())->go();',
                'assertions' => [],
                'ignored_issues' => ['ParentNotFound'],
                'php_version' => '8.1',
            ],
            'variableUsedAsMethodNameOfAParentFirstClassCallableWithoutParent' => [
                'code' => '<?php
                    final class NoParent {
                        public function go(): void {
                            $name = "config";

                            echo get_debug_type(parent::{$name}(...));
                        }
                    }

                    (new NoParent())->go();',
                'assertions' => [],
                'ignored_issues' => ['ParentNotFound'],
                'php_version' => '8.1',
            ],
            'variableUsedInArgumentOfAParentCallOfATraitUsedByAClassWithoutParent' => [
                'code' => '<?php
                    class Base {
                        public static function config(string $foo): void {
                            echo $foo;
                        }
                    }

                    trait Configures {
                        public static function configure(): void {
                            $foo = "foo";

                            parent::config($foo);
                        }
                    }

                    final class WithParent extends Base {
                        use Configures;
                    }

                    final class WithoutParent {
                        use Configures;
                    }

                    WithParent::configure();
                    WithoutParent::configure();',
                'assertions' => [],
                'ignored_issues' => ['ParentNotFound'],
                'php_version' => '8.1',
            ],
            'variableUsedInArgumentOfASelfCallOutsideAClass' => [
                'code' => '<?php
                    function f(): void {
                        $foo = "foo";

                        self::config($foo);
                    }

                    f();',
                'assertions' => [],
                'ignored_issues' => ['NonStaticSelfCall'],
                'php_version' => '8.1',
            ],
            'variableUsedInArgumentOfNewParentWithoutParent' => [
                'code' => '<?php
                    final class NoParent {
                        public function go(): void {
                            $foo = "foo";

                            new parent($foo);
                        }
                    }

                    (new NoParent())->go();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'variableUsedInArgumentOfNewSelfOutsideAClass' => [
                'code' => '<?php
                    function f(): void {
                        $foo = "foo";

                        new self($foo);
                    }

                    f();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'argumentsOfAMissingClassAreNotEvaluated' => [
                'code' => '<?php
                    interface I {}

                    final class NoParent {
                        public function newInterface(): int {
                            $x = 1;

                            try {
                                new I($x = "changed");
                            } catch (Error) {
                            }

                            return $x;
                        }

                        public function newParent(): int {
                            $x = 1;

                            try {
                                new parent($x = "changed");
                            } catch (Error) {
                            }

                            return $x;
                        }
                    }

                    echo (new NoParent())->newInterface() + (new NoParent())->newParent();',
                'assertions' => [],
                'ignored_issues' => ['InterfaceInstantiation'],
                'php_version' => '8.1',
            ],
            'variableUsedInArgumentOfANewInterface' => [
                'code' => '<?php
                    interface I {}

                    function f(): void {
                        $foo = "foo";

                        new I($foo);
                    }

                    f();',
                'assertions' => [],
                'ignored_issues' => ['InterfaceInstantiation'],
                'php_version' => '8.1',
            ],
            'paramWrittenToAnArrayInAnImpossibleBranchIsUsed' => [
                'code' => '<?php
                    function f(int $v): void {
                        $a = ["test" => null];

                        if ($a["test"] !== null) {
                            $a["x"] = $v;
                        }

                        echo $a["test"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'assignmentBeforeABreakInTheElseIsReadAfterTheIf' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list, string $needle): string {
                        if (count($list) === 1) {
                            $found = $list[0];
                        } else {
                            foreach ($list as $item) {
                                if ($item === $needle) {
                                    $found = $item;
                                    break;
                                }
                            }
                        }

                        return is_string($found ?? null) ? "found" : "";
                    }',
            ],
            'assignmentBeforeABreakInTheIfIsReadAfterTheElse' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list, string $needle, bool $b): string {
                        if ($b) {
                            foreach ($list as $item) {
                                if ($item === $needle) {
                                    $found = $item;
                                    break;
                                }
                            }
                        } else {
                            $found = "a";
                        }

                        return is_string($found ?? null) ? "found" : "";
                    }',
            ],
            'assignmentsBeforeBreaksInTheElseAreReadAfterTheIf' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list, string $needle, bool $b): string {
                        if ($b) {
                            $found = "a";
                        } else {
                            foreach ($list as $item) {
                                if ($item === $needle) {
                                    $found = $item;
                                    break;
                                }

                                if ($item === "") {
                                    $found = "empty";
                                    break;
                                }
                            }
                        }

                        return is_string($found ?? null) ? "found" : "";
                    }',
            ],
            'assignmentInACatchInTheElseifIsReadAfterTheIf' => [
                'code' => '<?php
                    function load(): void {
                        if (rand(0, 1) === 1) {
                            throw new RuntimeException("x");
                        }
                    }

                    function f(bool $a, bool $b): ?bool {
                        if ($a) {
                            if ($b) {
                                $searched = false;
                            }
                        } elseif ($b) {
                            try {
                                load();
                            } catch (Exception $e) {
                                $searched = false;
                            }
                        }

                        return is_bool($searched ?? null) ? true : null;
                    }',
            ],
            'arrowFunctionParamNamedLikeAPossiblyUndefinedVariableDoesNotUseIt' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names, bool $b): int {
                        if ($b) {
                            $name = "x";
                            echo $name;
                        }

                        $found = array_filter($names, static fn(string $name): bool => $name !== "");

                        return count($found);
                    }',
            ],
            'closureParamInAnArrowFunctionNamedLikeAPossiblyUndefinedVariableDoesNotUseIt' => [
                'code' => '<?php
                    function f(bool $b): Closure {
                        if ($b) {
                            $x = 1;
                            echo $x;
                        }

                        return fn(): Closure => function (int $x): int {
                            return $x + 1;
                        };
                    }',
            ],
            'objectAClosureIsCalledOnIsUsed' => [
                'code' => '<?php
                    final class A {
                        public int $value = 1;
                    }

                    function f(Closure $closure, A $given): void {
                        $a = new A();
                        $closure->call($a);
                        $closure->call($given);
                    }',
            ],
            'possiblyUndefinedVariableReadInAnArrowFunctionIsUsed' => [
                'code' => '<?php
                    function f(bool $b): ?int {
                        if ($b) {
                            $x = 1;
                        }

                        /** @psalm-suppress PossiblyUndefinedVariable */
                        $f = fn(): ?int => $x;

                        return $f();
                    }',
            ],
            'variablesCapturedThroughAnArrowFunctionAreUsed' => [
                'code' => '<?php
                    function f(): Closure {
                        $a = 1;
                        $b = 2;
                        $c = 3;
                        $x = 4;

                        return fn(): array => [
                            fn(int $x): int => $x + $a,
                            function () use ($b): int {
                                return $b;
                            },
                            new class ($c) {
                                public function __construct(public int $c) {}
                            },
                            $x,
                        ];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'incrementInTheKeyOfAnArrayItemIsReadByTheValue' => [
                'code' => '<?php
                    function f(): array {
                        $i = 0;
                        $a = [];
                        $a[$i++] = $i;

                        return $a;
                    }',
            ],
            'variableReadInTheKeyOfAnArrayItemWhoseValueAssignsIt' => [
                'code' => '<?php
                    function f(int $x): array {
                        $a = [];
                        $a[$x + 1] = $x = 5;

                        return $a + [$x];
                    }',
            ],
            'incrementInTheKeyOfAnArrayItemIsReadByTheNextIteration' => [
                'code' => '<?php
                    function fill(int $start, int $count): array {
                        $result = [];
                        if ($start < 0) {
                            $result[$start] = "x";
                            $start = 0;
                            $count--;
                        }
                        while ($count > 0) {
                            $result[$start++] = "x";
                            $count--;
                        }
                        return $result;
                    }',
            ],
            'arrowFunctionParamNamedLikeAVariableOfAPreviousIterationDoesNotUseIt' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names, array $xs): int {
                        $n = 0;
                        foreach ($xs as $_) {
                            $found = array_filter($names, static fn(string $name): bool => $name !== "");
                            $n += count($found);
                            $name = "x";
                            echo $name;
                        }

                        return $n;
                    }',
            ],
            'closureParamInAnArrowFunctionNamedLikeAVariableOfAPreviousIterationDoesNotUseIt' => [
                'code' => '<?php
                    function f(array $xs): ?Closure {
                        $r = null;
                        foreach ($xs as $_) {
                            $r = fn(): Closure => function (int $x): int {
                                return $x + 1;
                            };
                            $x = 1;
                            echo $x;
                        }

                        return $r;
                    }',
            ],
            'variableOfAPreviousIterationReadInAnArrowFunctionIsUsed' => [
                'code' => '<?php
                    function f(array $xs): mixed {
                        $r = null;
                        foreach ($xs as $_) {
                            /** @psalm-suppress PossiblyUndefinedVariable */
                            $f = fn() => $x;
                            $r = $f();
                            $x = 1;
                        }

                        return $r;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
                'php_version' => '8.0',
            ],
            'assignmentUsedAfterBreakTwoFromSwitchInInfiniteWhile' => [
                'code' => '<?php
                    final class Step {
                        public function code(): string {
                            return random_int(0, 1) === 1 ? "a" : "b";
                        }

                        public function previous(): Step {
                            return new Step();
                        }
                    }

                    function build(Step $step, bool $flag): string {
                        $label = "";
                        if ($flag) {
                            $label = "changed";
                            while (true) {
                                switch ($step->code()) {
                                    case "a":
                                        break;
                                    default:
                                        break 2;
                                }
                                $step = $step->previous();
                            }
                        }

                        return $label;
                    }',
            ],
            'assignmentUsedAfterBreakTwoFromSwitchInInfiniteFor' => [
                'code' => '<?php
                    function buildWithFor(int $mode, bool $flag): string {
                        $label = "";
                        if ($flag) {
                            $label = "changed";
                            for (;;) {
                                switch ($mode) {
                                    case 0:
                                        break;
                                    default:
                                        break 2;
                                }
                            }
                        }

                        return $label;
                    }',
            ],
            'assignmentUsedAfterBreakTwoInFirstCaseOfInfiniteWhile' => [
                'code' => '<?php
                    function buildWithEarlierBreak(int $mode, bool $flag): string {
                        $label = "";
                        if ($flag) {
                            $label = "changed";
                            while (true) {
                                switch ($mode) {
                                    case 0:
                                        break 2;
                                    default:
                                        break;
                                }
                            }
                        }

                        return $label;
                    }',
            ],
            'assignmentUsedAfterBreakTwoInFirstCaseOfInfiniteFor' => [
                'code' => '<?php
                    function buildWithEarlierForBreak(int $mode, bool $flag): string {
                        $label = "";
                        if ($flag) {
                            $label = "changed";
                            for (;;) {
                                switch ($mode) {
                                    case 0:
                                        break 2;
                                    default:
                                        break;
                                }
                            }
                        }

                        return $label;
                    }',
            ],
            'continueTwoDoesNotDiscardBreakTwoInAnotherCase' => [
                'code' => '<?php
                    function eventuallyBreaks(int $mode, bool $flag): string {
                        $label = "";
                        if ($flag) {
                            $label = "changed";
                            while (true) {
                                switch ($mode) {
                                    case 0:
                                        break 2;
                                    default:
                                        continue 2;
                                }
                            }
                        }

                        return $label;
                    }',
            ],
            'phpstanVarSetsTheTypeOfTheAssignedVariable' => [
                'code' => '<?php
                    /** @phpstan-var list<string> $a */
                    $a = json_decode("[]", true);

                    /** @phpstan-var list<int> */
                    $b = json_decode("[]", true);

                    echo json_encode([$a, $b]);',
                'assertions' => [
                    '$a' => 'list<string>',
                    '$b' => 'list<int>',
                ],
            ],
            'knownVarTypeOfPhpstanVarIsNotUnnecessary' => [
                'code' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @phpstan-var string */
                    $a = foo();

                    /** @phpstan-var string $b */
                    $b = foo();

                    /** @return string[] */
                    function bar() : array {
                        return ["hello"];
                    }

                    /** @phpstan-var string $s */
                    foreach (bar() as $s) {
                        echo $s;
                    }

                    /** @return Generator<int, int, string, void> */
                    function gen(): Generator {
                        /** @phpstan-var string $x */
                        $x = yield 1;
                        echo $x;
                    }

                    echo $a, $b;',
            ],
            'counterDecrementedOnlyInTheSecondPassOfALoopIsUsed' => [
                'code' => '<?php
                    /** @param string[] $tokens */
                    function go(array $tokens): array {
                        $messages = [];
                        $pending = 0;

                        foreach ($tokens as $token) {
                            if (str_starts_with($token, ")")) {
                                if ($pending === 0) {
                                    $messages[] = $token;
                                    continue;
                                }
                                $pending--;
                            } else {
                                $pending++;
                            }
                        }

                        return $messages;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'counterDecrementedOnlyInTheSecondPassOfAForLoopIsUsed' => [
                'code' => '<?php
                    /** @param list<bool> $flags */
                    function go(array $flags): void {
                        $depth = 0;

                        for ($i = 0; $i < count($flags); $i++) {
                            if ($flags[$i]) {
                                if ($depth === 0) {
                                    echo "closing without opening";
                                } else {
                                    $depth--;
                                }
                            } else {
                                $depth++;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'counterDecrementedOnlyInTheSecondPassOfADoWhileLoopIsUsed' => [
                'code' => '<?php
                    /** @param list<bool> $flags */
                    function go(array $flags): void {
                        $depth = 0;
                        $i = 0;

                        do {
                            if ($flags[$i]) {
                                if ($depth === 0) {
                                    echo "closing without opening";
                                } else {
                                    $depth--;
                                }
                            } else {
                                $depth++;
                            }
                            $i++;
                        } while ($i < count($flags));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'counterDecrementedAfterAGreaterThanZeroCheckInAForeachIsUsed' => [
                'code' => '<?php
                    /** @param list<bool> $flags */
                    function go(array $flags): void {
                        $depth = 0;

                        foreach ($flags as $flag) {
                            if ($flag) {
                                if ($depth > 0) {
                                    $depth--;
                                }
                            } else {
                                $depth++;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'counterDecrementedOnlyInTheSecondPassOfNestedLoopsIsUsed' => [
                'code' => '<?php
                    /** @param list<list<bool>> $rows */
                    function go(array $rows): void {
                        $depth = 0;

                        foreach ($rows as $row) {
                            foreach ($row as $flag) {
                                if ($flag) {
                                    if ($depth === 0) {
                                        echo "closing without opening";
                                    } else {
                                        $depth--;
                                    }
                                } else {
                                    $depth++;
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectForeachValueUsedAfterItIsReassigned' => [
                'code' => '<?php
                    class D { public int $n = 0; }

                    function impure(D $o): D { return $o; }

                    function f(): void {
                        foreach ([new D()] as $x) {
                            $x = impure($x);
                            echo $x->n;
                        }
                    }',
            ],
            'itemReadTwoIterationsLaterInALoopAssigningTheForeachValue' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list, ?string $s): void {
                        $a = null;
                        $b = null;
                        $items = ["key" => null];
                        foreach ($list as $value) {
                            echo $b ?? "none";
                            $a = $s;
                            $b = $items["key"];
                            $value = trim($value);
                            $items["key"] = $value;
                        }
                        echo (string) $a;
                    }',
            ],
            'objectLoopVarCarriedToTheNextIteration' => [
                'code' => '<?php
                    class D { public int $n = 0; }

                    function f(): void {
                        $prev = null;
                        foreach ([new D(), new D()] as $x) {
                            if ($prev) {
                                echo $prev->n;
                            }
                            $prev = $x;
                        }
                    }',
            ],
            'staticPropertiesInDestructuringAreNotVariables' => [
                'code' => '<?php
                    abstract class Foo {
                        protected static string $foo;
                        protected static string $bar;

                        public static function bar(): void {
                            [self::$foo] = static::baz();
                            ["k" => self::$bar] = static::qux();
                        }

                        /** @return array{string} */
                        abstract protected static function baz(): array;

                        /** @return array{k: string} */
                        abstract protected static function qux(): array;
                    }',
            ],
            'keyOfAnArrayItemPassedByReferenceIsUsed' => [
                'code' => '<?php
                    /** @param array<string, list<int>> $a */
                    function by_name(array $a): array {
                        $k = "x";
                        sort($a[$k]);
                        return $a;
                    }',
            ],
            'variablesOfAllCatchesAreUsedWhenTryAlwaysReturns' => [
                'code' => '<?php
                    function test(): void
                    {
                        try {
                            return;
                        } catch (\RuntimeException $exception) {
                            $exception = new \LogicException("test", 0, $exception);
                        } catch (Throwable $exception) {
                            $exception = new \InvalidArgumentException("test 2", 0, $exception);
                        }

                        echo $exception->getMessage();
                    }',
            ],
            'callOfCallableNarrowedFromClassStringOrCallable' => [
                'code' => '<?php
                    /**
                     * @param class-string|(callable(int, int): int)|array{0: class-string|(callable(int, int): int)} $item
                     */
                    function process(string|callable|array $item): mixed {
                        if (!is_array($item)) {
                            $item = [$item];
                        }
                        if (is_callable($item[0])) {
                            $func = $item[0];
                            return $func(1, 2);
                        }
                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayOffset' => [
                'code' => '<?php
                    $a = 0;

                    $arr = ["hello"];

                    echo $arr[$a];',
            ],
            'unset' => [
                'code' => '<?php
                    $a = 0;

                    $arr = ["hello"];

                    unset($arr[$a]);',
            ],
            'impureDestructor' => [
                'code' => '<?php
                    class ImpureDestructor {
                        /** @psalm-impure */
                        public function __destruct() {
                            echo "destructed";
                        }
                    }

                    $object = new ImpureDestructor();',
            ],
            'eval' => [
                'code' => '<?php
                    if (rand()) {
                        $v = "";
                        eval($v);
                    }',
            ],
            'usedVariables' => [
                'code' => '<?php
                    /** @return string */
                    function foo() {
                        $a = 5;
                        $b = [];
                        $c[] = "hello";
                        class Foo {
                            public function __construct(string $_i) {}
                        }
                        $d = "Foo";
                        $e = "arg";
                        $f = new $d($e);
                        return $a . implode(",", $b) . $c[0] . get_class($f);
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'PossiblyUndefinedVariable',
                    'MixedArrayAccess',
                    'MixedOperand',
                    'MixedAssignment',
                    'InvalidStringClass',
                ],
            ],
            'assignmentChainLongerThan200NodesIsUsed' => [
                'code' => '<?php
                    function f(): int {
                        $v0 = rand(0, 1);
                        ' . implode("\n                        ", array_map(
                    static fn(int $i): string => '$v' . $i . ' = $v' . ($i - 1) . ' + 1;',
                    range(1, 250),
                )) . '
                        return $v250;
                    }',
            ],
            'varDefinedInIfWithReference' => [
                'code' => '<?php
                    $a = 5;
                    if (rand(0, 1)) {
                        $b = "hello";
                    } else {
                        $b = "goodbye";
                    }
                    echo $a . $b;',
            ],
            'varRedefinedInIfWithReference' => [
                'code' => '<?php
                    $a = (string) 5;

                    if (rand(0, 1)) {
                        $a = (string) 6;
                    }

                    echo $a;',
            ],
            'byrefInForeachLoopWithReference' => [
                'code' => '<?php
                    $a = [1, 2, 3];
                    foreach ($a as &$b) {
                        $b = $b + 1;
                    }
                    echo $a[0];',
            ],
            'offsetBoundToAnOffsetInALoopWithAContinue' => [
                'code' => '<?php
                    function f(array $items, array $a, array $b, bool $c, bool $d): array {
                        foreach ($items as $_) {
                            echo $c && $d ? "c and d" : "";

                            if ($c) {
                                continue;
                            }

                            $a[0] = &$b[0];
                        }

                        return [$a, $b];
                    }',
            ],
            'valueWrittenTwiceUnderAComputedKeyIsUsed' => [
                'code' => '<?php
                    /** @param list<string> $types */
                    function f(array $types): array {
                        $rules = [];
                        foreach ($types as $type) {
                            $rules[$type] = ["id" => $type];
                            $doc = file_get_contents($type);
                            $rules[$type]["help"]["markdown"] = $doc;
                            $rules[$type]["help"]["text"] = $doc;
                        }
                        return $rules;
                    }',
            ],
            'foreachVarSetInValue' => [
                'code' => '<?php
                    /** @param string[] $arr */
                    function foo(array $arr) : void {
                        $a = null;
                        foreach ($arr as $a) { }
                        if ($a !== null) {}
                    }',
            ],
            'definedInSecondBranchOfCondition' => [
                'code' => '<?php
                    if (rand(0, 1) && $a = rand(0, 1)) {
                        echo $a;
                    }',
            ],
            'booleanOr' => [
                'code' => '<?php
                    function foo(int $a, int $b): bool {
                        return $a || $b;
                    }',
            ],
            'paramUsedInIf' => [
                'code' => '<?php
                    function foo(string $a): void {
                        if (rand(0, 1)) {
                            echo $a;
                        }
                    }',
            ],
            'paramUsedInAnArrayUnionOfItsItem' => [
                'code' => '<?php
                    /** @param array{db: array{host: string}} $config */
                    function port(array $config): int {
                        $db = $config["db"] + ["port" => 3306];
                        return $db["port"];
                    }',
            ],
            'dummyByRefVar' => [
                'code' => '<?php
                    function foo(string &$a = null, string $b = null): void {
                        if ($a !== null) {
                            echo $a;
                        }
                        if ($b !== null) {
                            echo $b;
                        }
                    }

                    function bar(): void {
                        foo($dummy_byref_var, "hello");
                    }

                    bar();',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'foreachReassigned' => [
                'code' => '<?php
                    /**
                     * @param list<int> $arr
                     */
                    function foo(array $arr) : void {
                        $a = false;

                        foreach ($arr as $b) {
                            $a = true;
                            echo $b;
                        }

                        echo $a;
                    }',
            ],
            'doWhileReassigned' => [
                'code' => '<?php
                    $a = 5;

                    do {
                        echo $a;
                        $a = $a - rand(-3, 3);
                    } while ($a > 3);',
            ],
            'loopTypeChangedInIfAndContinueWithReference' => [
                'code' => '<?php
                    $a = false;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = true;
                            continue;
                        }

                        $a = false;
                    }

                    echo $a;',
            ],
            'loopReassignedInIfAndContinueWithReferenceAfter' => [
                'code' => '<?php
                    $a = 5;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = 7;
                            continue;
                        }

                        $a = 3;
                    }

                    echo $a;',
            ],
            'loopReassignedInIfAndContinueWithReferenceBeforeAndAfter' => [
                'code' => '<?php
                    $a = 5;

                    echo $a;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = 7;
                            continue;
                        }

                        $a = 3;
                    }

                    echo $a;',
            ],
            'variableOnlyReadByACoalesceInALoopThatAssignsItLater' => [
                'code' => '<?php
                    function text(): string {
                        return rand(0, 1) ? "a" : "b";
                    }

                    function coalesce(): void {
                        while (rand(0, 1)) {
                            echo $x ?? "";

                            if (rand(0, 1)) {
                                $x = text();
                            }
                        }
                    }

                    function ternary(): void {
                        while (rand(0, 1)) {
                            echo isset($x) ? $x : "";

                            if (rand(0, 1)) {
                                $x = text();
                            }
                        }
                    }',
            ],
            'loopReassigned' => [
                'code' => '<?php
                    $a = false;

                    while(rand(0, 1)) {
                        $a = true;
                    }

                    echo $a;',
            ],
            'valueOfAnIterationReadByTheNextOneAfterAContinue' => [
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function f(array $tokens): void {
                        $line = "";
                        foreach ($tokens as $token) {
                            echo $line;
                            $line = "a";
                            if ($token === "b") {
                                continue;
                            }
                            $line = $token;
                        }
                    }',
            ],
            'valueOfAnIterationReadByTheNextOneAfterAnException' => [
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function f(array $tokens): void {
                        $line = "";
                        foreach ($tokens as $token) {
                            echo $line;
                            try {
                                $line = "a";
                                g($token);
                                $line = $token;
                            } catch (Exception) {
                            }
                        }
                    }
                    /** @throws Exception */
                    function g(string $token): void {
                        if ($token === "b") {
                            throw new Exception();
                        }
                        echo $token;
                    }',
            ],
            'valueOfAnIterationReadByTheNextOneAfterAnInnerLoop' => [
                'code' => '<?php
                    /** @param list<list<string>> $lines */
                    function f(array $lines): void {
                        $last = "";
                        foreach ($lines as $tokens) {
                            echo $last;
                            $last = "none";
                            foreach ($tokens as $token) {
                                $last = "one";
                                if ($token === "b") {
                                    break;
                                }
                                $last = $token;
                            }
                        }
                    }',
            ],
            'valueOfAnIterationReadByTheNextOneAfterASwitch' => [
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function f(array $tokens): void {
                        $state = "start";
                        foreach ($tokens as $token) {
                            echo $state;
                            switch ($token) {
                                case "a":
                                    $state = "a";
                                    // no break
                                case "b":
                                    echo $token;
                                    break;
                                default:
                                    $state = "other";
                            }
                        }
                    }',
            ],
            'valueAssignedInATryOfANestedLoopAndTakenFromAListIsDefined' => [
                'code' => '<?php
                    final class Job { public string $name = ""; }
                    final class Alias {}
                    final class Group {
                        /** @return list<Job|Alias> */
                        public function getJobs(): array { return []; }
                    }
                    final class Names {
                        public function normalize(string $name): string { return strtolower($name); }
                    }
                    final class Jobs {
                        /** @return array<string, Job> */
                        public function getNew(): array { return []; }
                        /** @throws InvalidArgumentException */
                        public function get(string $name): Job {
                            if ($name === "") {
                                throw new InvalidArgumentException();
                            }
                            return new Job();
                        }
                    }
                    final class Groups {
                        /** @return iterable<int, Group> */
                        public static function of(Names $names, Job $job): iterable {
                            echo $names->normalize($job->name);
                            yield new Group();
                        }
                    }
                    final class Runner {
                        public function __construct(private readonly Jobs $jobs, private readonly Names $names) {}

                        public function run(): void {
                            foreach ($this->jobs->getNew() as $job) {
                                $visited = [strtolower($job->name) => true];
                                $pending = [$job];
                                while ($pending) {
                                    $current = array_pop($pending);
                                    foreach (Groups::of($this->names, $current) as $group) {
                                        foreach ($group->getJobs() as $next) {
                                            if (!$next instanceof Job) {
                                                continue;
                                            }
                                            $name = $this->names->normalize($next->name);
                                            if (isset($visited[$name])) {
                                                continue;
                                            }
                                            $visited[$name] = true;
                                            try {
                                                $found = $this->jobs->get($name);
                                            } catch (InvalidArgumentException) {
                                                continue;
                                            }
                                            $pending[] = $found;
                                        }
                                    }
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullAConditionExcludedBeforeACopyInANestedLoopDoesNotReachTheNextIteration' => [
                'code' => '<?php
                    final class Node { public ?Node $parent = null; }
                    function change(Node $node, int $key): ?Node { return $key === 1 ? $node : null; }
                    function typeOf(Node $node): ?Node { return $node->parent; }

                    /** @param list<int> $keys */
                    function f(Node $node, Node $type, array $keys): void {
                        while (true) {
                            echo spl_object_id($type);
                            if ($node->parent === null) {
                                break;
                            }
                            $parent_type = typeOf($node->parent);
                            if ($parent_type === null) {
                                return;
                            }
                            foreach ($keys as $key) {
                                $new = change($parent_type, $key);
                                if ($new !== null) {
                                    $parent_type = $new;
                                }
                            }
                            $type = $parent_type;
                            $node = $node->parent;
                        }
                    }',
            ],
            'valueOfAnIterationReadByTheNextOneAfterAShortCircuit' => [
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function f(array $tokens): void {
                        $last = "";
                        $length = 0;
                        foreach ($tokens as $token) {
                            echo $last, $length;
                            $last = "a";
                            $token !== "" && ($last = $token) !== "b" && print("c");
                            $length = $token === "d" ? ($last = "e") : "f";
                        }
                    }',
            ],
            'ifVarReassignedInBranchWithUse' => [
                'code' => '<?php
                    $a = true;

                    if (rand(0, 1)) {
                        $a = false;
                    }

                    if ($a) {
                        echo "cool";
                    }',
            ],
            'elseVarReassignedInBranchAndReference' => [
                'code' => '<?php
                    $a = false;

                    if (rand(0, 1)) {
                        // do nothing
                    } else {
                        $a = true;
                        //echo $a;
                    }

                    if ($a) {
                        echo "cool";
                    }',
            ],
            'switchVarReassignedInBranch' => [
                'code' => '<?php
                    $a = false;

                    switch (rand(0, 2)) {
                        case 0:
                            $a = true;
                    }

                    if ($a) {
                        echo "cool";
                    }',
            ],
            'switchVarDefinedInAllBranches' => [
                'code' => '<?php
                    switch (rand(0, 2)) {
                        case 0:
                            $a = true;
                            break;

                        default:
                            $a = false;
                    }

                    if ($a) {
                        echo "cool";
                    }',
            ],
            'switchVarConditionalAssignmentWithReference' => [
                'code' => '<?php
                    switch (rand(0, 4)) {
                        case 0:
                            if (rand(0, 1)) {
                                $a = 0;
                                break;
                            }

                        default:
                            $a = 1;
                    }

                    echo $a;',
            ],
            'throwWithMessageCall' => [
                'code' => '<?php
                    function dangerous(): void {
                        throw new \Exception("bad");
                    }

                    function callDangerous(): void {
                        try {
                            dangerous();
                        } catch (Exception $e) {
                            echo $e->getMessage();
                        }
                    }',
            ],
            'throwWithMessageCallAndAssignmentAndReference' => [
                'code' => '<?php
                    function dangerous(): string {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }

                        return "hello";
                    }

                    function callDangerous(): void {
                        $s = null;

                        try {
                            $s = dangerous();
                        } catch (Exception $e) {
                            echo $e->getMessage();
                        }

                        if ($s !== null) {}
                    }',
            ],
            'throwWithMessageCallAndAssignmentInCatchAndReference' => [
                'code' => '<?php
                    function dangerous(): string {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }

                        return "hello";
                    }

                    function callDangerous(): void {
                        $s = null;

                        try {
                            dangerous();
                        } catch (Exception $e) {
                            echo $e->getMessage();
                            $s = "hello";
                        }

                        if ($s) {}
                    }',
            ],
            'throwWithMessageCallAndAssignmentInTryAndCatchAndReference' => [
                'code' => '<?php
                    function dangerous(): string {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }

                        return "hello";
                    }

                    function callDangerous(): void {
                        try {
                            $s = dangerous();
                        } catch (Exception $e) {
                            echo $e->getMessage();
                            $s = "hello";
                        }

                        if ($s) {}
                    }',
            ],
            'throwWithMessageCallAndNestedAssignmentInTryAndCatchAndReference' => [
                'code' => '<?php
                    function dangerous(): string {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }

                        return "hello";
                    }

                    function callDangerous(): void {
                        $s = null;

                        if (rand(0, 1)) {
                            $s = "hello";
                        } else {
                            try {
                                $t = dangerous();
                            } catch (Exception $e) {
                                echo $e->getMessage();
                                $t = "hello";
                            }

                            if ($t) {
                                $s = $t;
                            }
                        }

                        if ($s) {}
                    }',
            ],
            'throwWithReturnInOneCatch' => [
                'code' => '<?php
                    class E1 extends Exception {}

                    function dangerous(): void {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }
                    }

                    function callDangerous(): void {
                        try {
                            dangerous();
                            $s = true;
                        } catch (E1 $e) {
                            echo $e->getMessage();
                            $s = false;
                        } catch (Exception $e) {
                            return;
                        }

                        if ($s) {}
                    }',
            ],
            'loopWithIfRedefinition' => [
                'code' => '<?php
                    $i = false;

                    foreach ([1, 2, 3] as $a) {
                        if (rand(0, 1)) {
                            $i = true;
                        }

                        echo $a;
                    }

                    if ($i) {}',
            ],
            'unknownMethodCallWithVar' => [
                'code' => '<?php
                    /** @psalm-suppress MixedMethodCall */
                    function passesByRef(object $a): void {
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        $a->passedByRef($b);
                    }',
            ],
            'usedMethodCallVariable' => [
                'code' => '<?php
                    function reindex(array $arr, string $methodName): array {
                        $ret = [];

                        foreach ($arr as $element) {
                            $ret[$element->$methodName()] = true;
                        }

                        return $ret;
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment',
                    'MixedMethodCall',
                    'MixedArrayOffset',
                ],
            ],
            'globalVariableUsage' => [
                'code' => '<?php
                    $a = "hello";
                    function example() : void {
                        global $a;
                        echo $a;
                        $a = "hello";
                    }
                    example();',
            ],
            'globalAssignedAfterTheFunctionReadingIt' => [
                'code' => '<?php
                    function example(bool $b): void {
                        if ($b) {
                            global $a;
                            echo (string) $a;
                        }
                    }
                    $a = "hello";
                    example(true);',
            ],
            'globalReadInAMethodOrAClosure' => [
                'code' => '<?php
                    $a = "hello";
                    $b = "hello";
                    class A {
                        public static function example(): void {
                            /** @var string $a */
                            global $a;
                            echo $a;
                        }
                    }
                    $closure = function (): void {
                        global $b;
                        echo $b;
                    };
                    $b = "bye";
                    A::example();
                    $closure();',
            ],
            'globalReadThroughGlobals' => [
                'code' => '<?php
                    $a = "hello";
                    function example(): void {
                        echo (string) $GLOBALS["a"];
                    }
                    example();',
            ],
            'varOfAnotherVariableAboveStatic' => [
                'code' => '<?php
                    function f(int $value): void {
                        $b = $value;
                        /** @var positive-int $b */
                        static $a = 1;
                        echo $a, $b;
                    }',
            ],
            'varOfAnotherVariableAboveGlobal' => [
                'code' => '<?php
                    function f(int $value): void {
                        $b = $value;
                        /** @var positive-int $b */
                        global $argc;
                        echo $argc, $b;
                    }',
            ],
            'globalReadThroughGlobalsByAVariableName' => [
                'code' => '<?php
                    $a = "hello";
                    /** @param non-empty-string $name */
                    function example(string $name): void {
                        echo (string) $GLOBALS[$name];
                    }
                    example("a");',
            ],
            'variableNamingAGlobalIsUsed' => [
                'code' => '<?php
                    function bindByParam(string $name): void {
                        global $$name;
                    }

                    function bindByExpression(): void {
                        $prefix = "x";
                        global ${$prefix . "y"};
                    }',
            ],
            'globalReadInAFileWithANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    $a = "hello";
                    function example(): void {
                        echo (string) $GLOBALS["a"];
                    }
                    example();',
            ],
            'staticVar' => [
                'code' => '<?php
                    function use_static() : void {
                        static $token;
                        if (!$token) {
                            $token = rand(1, 10);
                        }
                        echo "token is $token\n";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedOperand'],
            ],
            'staticVarUsedLater' => [
                'code' => '<?php
                    function use_static() : int {
                        static $x = null;
                        if ($x) {
                            return (int) $x;
                        }
                        $x = rand(0, 1);
                        return -1;
                    }',
            ],
            'variableABranchThatThrowsAssignsIsUsedInTheCatch' => [
                'code' => '<?php
                    function import(string $path): string
                    {
                        try {
                            if (!is_file($path)) {
                                $reason = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException) {
                            return $reason;
                        }

                        return "imported";
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable'],
                'php_version' => '8.0',
            ],
            'variableABranchThatThrowsInANestedTryAssignsIsUsedInTheOuterCatch' => [
                'code' => '<?php
                    function risky(): void {
                        if (rand(0, 1) === 1) {
                            throw new LogicException();
                        }
                    }

                    function load(string $name): void {
                        try {
                            if ($name !== "") {
                                try {
                                    if ($name === "get") {
                                        $name = "other";
                                        throw new RuntimeException();
                                    }
                                } catch (RuntimeException $e) {
                                }

                                risky();
                                return;
                            }
                        } catch (LogicException $e) {
                            echo $name;
                        }
                    }

                    load((string) getmypid());',
            ],
            'tryCatchWithUseInIf' => [
                'code' => '<?php
                    function example_string() : string {
                        if (rand(0, 1) > 0) {
                            return "value";
                        }
                        throw new Exception("fail");
                    }

                    function main() : void {
                        try {
                            $s = example_string();
                            if (!$s) {
                                echo "Failed to get string\n";
                            }
                        } catch (Exception $e) {
                            $s = "fallback";
                        }
                        printf("s is %s\n", $s);
                    }',
            ],
            'loopTypeChangedInIfAndBreakWithReference' => [
                'code' => '<?php
                    $a = 1;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = 2;
                            break;
                        }

                        $a = 3;
                    }

                    echo $a;',
            ],
            'loopReassignedInIfAndBreakWithReferenceAfter' => [
                'code' => '<?php
                    $a = 5;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = 7;
                            break;
                        }

                        $a = 3;
                    }

                    echo $a;',
            ],
            'loopSetIfNullWithBreakAndReference' => [
                'code' => '<?php
                    $a = null;

                    while (rand(0, 1)) {
                        if ($a !== null) {
                            $a = 4;
                            break;
                        }

                        $a = 5;
                    }

                    echo $a;',
            ],
            'loopSetIfNullWithContinueAndReference' => [
                'code' => '<?php
                    $a = null;

                    while (rand(0, 1)) {
                        if ($a !== null) {
                            $a = 4;
                            continue;
                        }

                        $a = 5;
                    }

                    echo $a;',
            ],
            'loopAssignmentAfterReferenceSimple' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        echo $a;
                        $a = 1;
                    }',
            ],
            'loopAssignmentAfterReferenceWithContinue' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        echo $a;
                        $a = 1;
                        continue;
                    }',
            ],
            'loopAssignmentAfterReferenceWithConditionalAssignmentWithContinue' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        echo $a;

                        if (rand(0, 1)) {
                            $a = 1;
                        }

                        continue;
                    }',
            ],
            'loopAssignmentAfterReferenceWithContinueInIf' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        echo $a;

                        if (rand(0, 1)) {
                            $a = 1;
                            continue;
                        }
                    }',
            ],
            'loopAssignmentAfterReferenceWithContinueInSwitch' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        switch (rand(0, 1)) {
                            case 0:
                                $a = 1;
                                break;
                        }
                    }

                    echo $a;',
            ],
            'loopAssignmentAfterReferenceWithContinueInSwitch2' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            switch (rand(0, 1)) {
                                case 0:
                                    $a = 1;
                                    break;
                            }
                        }

                    }

                    echo $a;',
            ],
            'listVarAssignmentInIf' => [
                'code' => '<?php
                    $a = "a";
                    $b = "b";

                    if (rand(0, 1)) {
                        list($a, $b) = explode(".", "c.d");
                    }

                    echo $a;
                    echo $b;',
            ],
            'variableKeyOfADestructuringIsUsed' => [
                'code' => '<?php
                    /** @param array{a: int, b: int} $arr */
                    function f(array $arr): int {
                        $ak = "a";
                        $bk = "b";
                        [$ak => $a, $bk => $b] = $arr;

                        return $a + $b;
                    }',
            ],
            'arrayVarAssignmentInFunctionAndReturned' => [
                'code' => '<?php
                    /**
                     * @param array{string} $arr
                     */
                    function far(array $arr): string {
                        [$a] = $arr;

                        return $a;
                    }',
            ],
            'arrayUnpackInForeach' => [
                'code' => '<?php
                    /**
                     * @param list<array{string, string}> $arr
                     */
                    function far(array $arr): void {
                        foreach ($arr as [$a, $b]) {
                            echo $a;
                            echo $b;
                        }
                    }',
            ],
            'arraySubAppend' => [
                'code' => '<?php
                    $rules = [0, 1, 2];
                    $report = ["runs" => []];
                    foreach ($rules as $rule) {
                        $report["runs"][] = $rule;
                    }
                    echo(count($report));',
            ],
            'arrayAssignmentInFunctionCoerced' => [
                'code' => '<?php
                    class A {
                        public int $a = 0;
                        public int $b = 1;

                        function setPhpVersion(string $version): void {
                            [$a, $b] = explode(".", $version);

                            $this->a = (int) $a;
                            $this->b = (int) $b;
                        }
                    }
                    ',
            ],
            'varCheckAfterNestedAssignmentAndBreak' => [
                'code' => '<?php
                    $a = false;

                    if (rand(0, 1)) {
                        while (rand(0, 1)) {
                            $a = true;
                            break;
                        }
                    }

                    if ($a) {}',
            ],
            'varCheckAfterNestedAssignmentAndBreakInIf' => [
                'code' => '<?php
                    $a = false;

                    if (rand(0, 1)) {
                        while (rand(0, 1)) {
                            if (rand(0, 1)) {
                                $a = true;
                                break;
                            }
                        }
                    }

                    if ($a) {}',
            ],
            'breakInSwitchStatementIf' => [
                'code' => '<?php
                    $a = 0;

                    while (rand(0, 1)) {
                        switch (rand(0, 1)) {
                            default:
                                echo $a;

                                if (rand(0, 1)) {
                                    $a = 5;
                                    break;
                                }
                        }
                    }',
            ],
            'breakInSwitchStatementIfWithSecondCase' => [
                'code' => '<?php
                    $a = 0;

                    while (rand(0, 1)) {
                        switch (rand(0, 1)) {
                            case 0:
                                $a = 1;
                                break;

                            default:
                                echo $a;

                                if (rand(0, 1)) {
                                    $a = 5;
                                    break;
                                }
                        }
                    }',
            ],
            'echoVarWithAdditionOp' => [
                'code' => '<?php
                    $a = 5;

                    while (rand(0, 1)) {
                        echo($a += 1);
                    }',
            ],
            'echoVarWithIncrement' => [
                'code' => '<?php
                    function foo(int $i) : void {
                        echo $i;
                    }

                    $a = 5;

                    while (rand(0, 1)) {
                        foo(++$a);
                    }',
            ],
            'incrementOfAStringReadsTheValueAssignedBefore' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $s
                     * @return int|float
                     */
                    function next1(string $s) {
                        $n = $s;
                        $n++;
                        return $n;
                    }',
            ],
            'prefixIncrementInTheFirstOperandOfAndIsUsedThroughItsResult' => [
                'code' => '<?php
                    function f(int $a): void {
                        if (++$a && rand(0, 1) === 1) {
                            echo "a";
                        }
                    }',
            ],
            'prefixDecrementInALaterOperandOfAndIsUsedThroughItsResult' => [
                'code' => '<?php
                    function f(int $a): void {
                        if (rand(0, 1) === 1 && --$a) {
                            echo "a";
                        }
                    }',
            ],
            'prefixIncrementOfAStringIsUsedThroughItsResult' => [
                'code' => '<?php
                    /** @param numeric-string $s */
                    function printNext(string $s): void {
                        $out = ++$s;
                        echo $out;
                    }

                    /** @param numeric-string $s */
                    function printNextAtOnce(string $s): void {
                        echo ++$s;
                    }',
            ],
            'afterMethodExistsCheck' => [
                'code' => '<?php
                    class A {
                        /**
                         * @param array<string, string> $options
                         */
                        public function __construct(array $options) {
                            $this->setOptions($options);
                        }

                        /**
                         * @param array<string, string> $options
                         */
                        protected function setOptions(array $options): void
                        {
                            foreach ($options as $key => $value) {
                                $normalized = ucfirst($key);
                                $method     = "set" . $normalized;

                                if (method_exists($this, $method)) {
                                    $this->$method($value);
                                }
                            }
                        }
                    }

                    new A(["bar" => "bat"]);',
            ],
            'instanceofVarUse' => [
                'code' => '<?php
                    interface Foo { }

                    function returnFoo(): Foo {
                        return new class implements Foo { };
                    }

                    $interface = Foo::class;

                    if (returnFoo() instanceof $interface) {
                        exit;
                    }',
            ],
            'usedVariableInDoWhile' => [
                'code' => '<?php
                    $i = 5;
                    do {
                        echo "hello";
                    } while (--$i > 0);
                    echo $i;',
            ],
            'callableReferencesItself' => [
                'code' => '<?php
                    /** @psalm-suppress UnusedParam */
                    function foo(callable $c) : void {}
                    $listener = function () use (&$listener) : void {
                        foo($listener);
                    };
                    foo($listener);',
            ],
            'newVariableConstructor' => [
                'code' => '<?php
                    /**
                     * @param class-string<ArrayObject> $type
                     */
                    function bar(string $type) : ArrayObject {
                        $data = [["foo"], ["bar"]];

                        /** @psalm-suppress UnsafeInstantiation */
                        return new $type($data[0]);
                    }',
            ],
            'byRefVariableUsedInAddition' => [
                'code' => '<?php
                    $i = 0;
                    $a = function () use (&$i) : void {
                        $i = 1;
                    };
                    $a();
                    echo $i;',
            ],
            'regularVariableClosureUseInAddition' => [
                'code' => '<?php
                    $i = 0;
                    $a = function () use ($i) : int {
                        return $i + 1;
                    };
                    $a();',
            ],
            'superGlobalInFunction' => [
                'code' => '<?php
                    function example1() : void {
                        $_SESSION = [];
                    }
                    function example2() : int {
                        return (int) $_SESSION["str"];
                    }',
            ],
            'usedInArray' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedMethodCall
                     * @psalm-suppress MissingParamType
                     */
                    function foo($a) : void {
                        $b = "b";
                        $a->bar([$b]);
                    }',
            ],
            'paramUsedInsideLoop' => [
                'code' => '<?php
                    function foo(int $counter) : void {
                        foreach ([1, 2, 3] as $_) {
                            echo ($counter = $counter + 1);
                            echo rand(0, 1) ? 1 : 0;
                        }
                    }',
            ],
            'useParamInsideIfLoop' => [
                'code' => '<?php
                    function foo() : void {
                        $a = 1;

                        if (rand(0, 1)) {
                            while (rand(0, 1)) {
                                $a = 2;
                            }
                        }

                        echo $a;
                    }',
            ],
            'useVariableInsideTry' => [
                'code' => '<?php
                    $foo = false;

                    try {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }

                        $foo = rand(0, 1);

                        if ($foo) {}
                    } catch (Exception $e) {}

                    if ($foo !== false && $foo !== 0) {}',
            ],
            'useTryAssignedVariableInsideFinally' => [
                'code' => '<?php
                    $var = "";
                    try {
                        if (rand(0, 1)) {
                            throw new \Exception();
                        }
                        $var = "hello";
                    } finally {
                        if ($var !== "") {
                            echo $var;
                        }
                    }',
            ],
            'useTryAssignedVariableInFinallyWhenCatchExits' => [
                'code' => '<?php
                    /**
                     * @return resource
                     */
                    function getStream() {
                        throw new \Exception();
                    }

                    $stream = null;

                    try {
                        $stream = getStream();
                        \file_put_contents("./foobar", $stream);
                    } catch (\Exception $e) {
                        throw new \Exception("Something went wrong");
                    } finally {
                        if ($stream) {
                            \fclose($stream);
                        }
                    }',
            ],
            'varUsedInloop' => [
                'code' => '<?php
                    class A {
                        public static function getA() : ?A {
                            return rand(0, 1) ? new A : null;
                        }
                    }

                    function foo(?A $a) : void {
                        while ($a) {
                            echo get_class($a);
                            $a = A::getA();
                        }
                    }',
            ],
            'varPassedByRef' => [
                'code' => '<?php
                    function foo(array $returned) : array {
                        $ancillary = &$returned;
                        $ancillary["foo"] = 5;
                        return $returned;
                    }',
            ],
            'usedAsMethodName' => [
                'code' => '<?php
                    class A {
                        public static function foo() : void {}
                    }

                    function foo() : void {
                        $method = "foo";
                        A::$method();
                    }',
            ],
            'usedAsClassConstFetch' => [
                'code' => '<?php
                    class A {
                        const bool something = false;

                        public function foo() : void {
                            $var = "something";

                            if (rand(0, 1)) {
                                static::{$var};
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'usedAsEnumFetch' => [
                'code' => '<?php
                    enum E {
                        case C;
                    }

                    class A {
                        public function foo() : void {
                            $var = "C";

                            if (rand(0, 1)) {
                                E::{$var};
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'usedAsStaticPropertyAssign' => [
                'code' => '<?php
                    class A {
                        private static bool $something = false;

                        public function foo() : void {
                            $var = "something";

                            if (rand(0, 1)) {
                                static::${$var} = true;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeStaticAccess'],
            ],
            'usedAsStaticPropertyFetch' => [
                'code' => '<?php
                    class A {
                        private static bool $something = false;

                        public function foo() : void {
                            $var = "something";

                            if (rand(0, 1)) {
                                static::${$var};
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeStaticAccess'],
            ],
            'usedAsStaticPropertyFetchOnAClassKnownByClassExists' => [
                'code' => '<?php
                    function foo(): void {
                        if (class_exists("Foo")) {
                            $var = "something";
                            print_r(Foo::$$var);
                        }
                    }',
            ],
            'usedAsStaticPropertyFetchOnAClassString' => [
                'code' => '<?php
                    /** @param class-string $class */
                    function foo(string $class): void {
                        $var = "something";
                        print_r($class::$$var);
                    }',
            ],
            'setInLoopThatsAlwaysEntered' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<int> $a
                     */
                    function getLastNum(array $a): int {
                        foreach ($a as $num) {
                            $last = $num;
                        }
                        return $last;
                    }',
            ],
            'usedStrtolowerInArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $row
                     */
                    function foo(array $row, string $s) : array {
                        $row["a" . strtolower($s)] += 1;
                        return $row;
                    }',
            ],
            'pureWithReflectionMethodSetValue' => [
                'code' => '<?php
                    function foo(object $mock) : void {
                        $m = new \ReflectionProperty($mock, "bar");
                        $m->setValue([get_class($mock) => "hello"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
            ],
            'defineBeforeAssignmentInConditional' => [
                'code' => '<?php
                    $i = null;

                    if (rand(0, 1) || ($i = rand(0, 1))) {
                        echo $i;
                    }',
            ],
            'definedInFirstAssignmentInConditional' => [
                'code' => '<?php
                    if (($b = rand(0, 1)) || rand(0, 1)) {
                        echo $b;
                    }',
            ],
            'noUnusedVariableWhenUndefinedMethod' => [
                'code' => '<?php
                    class A {}

                    function foo(A $a) : void {
                        $i = 0;

                        /** @psalm-suppress UndefinedMethod */
                        $a->bar($i);
                    }',
            ],
            'noUnusedVariableAfterRedeclaredInCatch' => [
                'code' => '<?php
                    $path = "";

                    echo $path;

                    try {
                        // do nothing
                    } catch (\Exception $exception) {
                        $path = "hello";
                    }

                    echo $path;',
            ],
            'assignedInElseif' => [
                'code' => '<?php
                    function bar(): int {
                        if (rand(0, 1) === 0) {
                            $foo = 0;
                        } elseif ($foo = rand(0, 10)) {
                            return 5;
                        }

                        return $foo;
                    }',
            ],
            'refineForeachVarType' => [
                'code' => '<?php
                    function foo() : array {
                        return ["hello"];
                    }

                    /** @var string $s */
                    foreach (foo() as $s) {
                        echo $s;
                    }',
            ],
            'doWhileReassignedInConditional' =>  [
                'code' => '<?php
                    $index = 0;

                    do {
                      echo $index;
                    } while (($index = $index +  1) < 10);',
            ],
            'tryCatchInsaneRepro' => [
                'code' => '<?php
                    function maybeThrows() : string {
                        return "hello";
                    }

                    function b(bool $a): void {
                        if (!$a) {
                            return;
                        }

                        $b = "";

                        try {
                            $b = maybeThrows();
                            echo $b;
                        } catch (\Exception $e) {}

                        echo $b;
                    }',
            ],
            'tryCatchInsaneReproNoFirstBoolCheck' => [
                'code' => '<?php
                    function maybeThrows() : string {
                        return "hello";
                    }

                    function b(): void {
                        $b = "";

                        try {
                            $b = maybeThrows();
                            echo $b;
                        } catch (\Exception $e) {}

                        echo $b;
                    }',
            ],
            'referenceToAnItemReboundInALoopStillWritesToTheArrayAfterIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $data
                     * @param list<string> $path
                     */
                    function set(array &$data, array $path, string $value): void {
                        $cursor = &$data["root"];

                        foreach ($path as $key) {
                            $cursor = &$cursor[$key];
                        }

                        $cursor = $value;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'ReferenceReusedFromConfusingScope'],
            ],
            'arrayCreatedByAReferenceToAnItemUnderAVariableKeyIsUsed' => [
                'code' => '<?php
                    function bound(string $p): array {
                        $n = &$created[$p];
                        $n = 1;

                        return $created;
                    }

                    function nested(string $p): array {
                        $n = &$created["a"][$p];
                        $n = 1;

                        return $created;
                    }

                    /** @param list<string> $list */
                    function loop(array $list): array {
                        foreach ($list as $p) {
                            $n = &$created[$p];
                            $n = 1;
                            unset($n);
                        }

                        return $created ?? [];
                    }

                    function captured(string $p): Closure {
                        $n = &$created[$p];
                        $n = 1;

                        return fn(): array => $created;
                    }',
            ],
            'valueOverwrittenInATryAndReadInTheCatchStaysUsed' => [
                'code' => '<?php
                    /** @param list<string> $lines */
                    function import(array $lines): void {
                        foreach ($lines as $line) {
                            $ok = true;

                            try {
                                $ok = false;
                                $ok = $line === "";
                                echo $line;
                            } catch (Exception $e) {
                                echo $ok;
                            }
                        }
                    }',
            ],
            'valueOverwrittenInTheCatchOfANestedTryIsUsedByTheOuterCatch' => [
                'code' => '<?php
                    function f(): void {
                        $x = 1;

                        try {
                            try {
                                throw new LogicException();
                            } catch (RuntimeException $e) {
                                $x = 2;
                                $x = 3;
                                echo $x;
                            }
                        } catch (Exception $e) {
                            echo $x;
                        }
                    }',
            ],
            'tryWithWhile' => [
                'code' => '<?php
                    function foo(): void {
                        $done = false;

                        while (!$done) {
                            try {
                                $done = true;
                            } catch (\Exception $e) {
                            }
                        }
                    }',
            ],
            'tryWithWhileWithoutTry' => [
                'code' => '<?php
                    function foo(): void {
                        $done = false;

                        while (!$done) {
                            $done = true;
                        }
                    }',
            ],
            'usedInCatchAndTryWithReturnInTry' => [
                'code' => '<?php
                    function foo() : ?string {
                        $a = null;

                        try {
                            $a = "hello";
                            echo $a;
                        } catch (Exception $e) {
                            return $a;
                        }

                        return $a;
                    }

                    function dangerous() : string {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }
                        return "hello";
                    }',
            ],
            'useTryAndCatchAssignedVariableInsideFinally' => [
                'code' => '<?php
                    function foo() : void {
                        try {
                            // do something dangerous
                            $a = 5;
                        } catch (Exception $e) {
                            $a = 4;
                            throw new Exception("bad");
                        } finally {
                            /** @psalm-suppress PossiblyUndefinedVariable */
                            echo $a;
                        }
                    }',
            ],
            'useVariableOverwrittenInTheCatchInsideFinally' => [
                'code' => <<<'PHP'
                    <?php
                    function mightThrow(): void {}

                    $step = 0;
                    try {
                        mightThrow();
                    } catch (Exception) {
                        $step = 1;
                        mightThrow();
                        $step = 2;
                    } finally {
                        echo $step;
                    }
                    PHP,
            ],
            'usedVarInCatchAndAfter' => [
                'code' => '<?php
                    function foo() : void {
                       if (rand(0, 1)) {
                            throw new \Exception("bad");
                       }
                    }

                    $a = null;

                    try {
                        foo();
                        $a = "hello";
                    } catch (\Exception $e) {
                        echo $a;
                    }

                    echo $a;',
            ],
            'unusedForeach' => [
                'code' => '<?php
                    /**
                     * @param array<int, string> $test
                     */
                    function foo(array $test) : void {
                        foreach($test as $key => $_testValue) {
                            echo $key;
                        }
                    }',
            ],
            'usedAfterMixedVariableAssignment' => [
                'code' => '<?php
                    function foo(array $arr): array {
                        $c = "c";
                        /** @psalm-suppress MixedArrayAssignment */
                        $arr["a"]["b"][$c] = 1;
                        return $arr;
                    }',
            ],
            'binaryOpIncrementInElse' => [
                'code' => '<?php
                    function foo(int $i, string $alias) : void {
                        echo $alias ?: $i++;
                        echo $i;
                    }',
            ],
            'binaryOpIncrementInCond' => [
                'code' => '<?php
                    function foo(int $i, string $alias) : void {
                        echo $i++ ?: $alias;
                        echo $i;
                    }',
            ],
            'binaryOpIncrementInIf' => [
                'code' => '<?php
                    function foo(int $i, string $alias) : void {
                        echo rand(0, 1) ? $i++ : $alias;
                        echo $i;
                    }',
            ],
            'usedInNewCall' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedMethodCall
                     * @psalm-suppress MixedArgument
                     * @psalm-suppress PossiblyNullArgument
                     * @param mixed $mixed
                     * @param mixed|null $mixed_or_null
                     */
                    function foo($mixed, $mixed_or_null): void {
                        $mixed->foo(new Exception($mixed_or_null));
                    }',
            ],
            'validMixedAnnotation' => [
                'code' => '<?php
                    function keys(): array {
                        return ["foo", "bar"];
                    }

                    /** @var mixed $k */
                    foreach (keys() as $k) {
                        echo gettype($k);
                    }',
            ],
            'byRefVariableAfterAssignmentToArray' => [
                'code' => '<?php
                    $a = [1, 2, 3];
                    $b = &$a[1];
                    $b = 5;
                    print_r($a);',
            ],
            'byRefVariableAfterAssignmentToProperty' => [
                'code' => '<?php
                    class A {
                        public string $value = "";
                        public function writeByRef(string $value): void {
                            $update =& $this->value;
                            $update = $value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedPropertyReferenceUsage'],
            ],
            'createdAndUsedInCondition' => [
                'code' => '<?php
                    class A {
                        public function foo() : bool {
                            return true;
                        }
                    }

                    function getA() : ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    if (rand(0, 1)) {
                        if (!($a = getA()) || $a->foo()) {}
                        return;
                    }

                    if (!($a = getA()) || $a->foo()) {}',
            ],
            'usedInUndefinedFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedReturnStatement
                     */
                    function test(): string {
                        $s = "a";
                        /** @psalm-suppress UndefinedFunction */
                        return undefined_function($s);
                    }',
            ],
            'useVariableVariable' => [
                'code' => '<?php
                    $variables = ["a" => "b", "c" => "d"];

                    foreach ($variables as $name => $value) {
                        ${$name} = $value;
                    }',
            ],
            'usedLoopVariable' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        if ($a < 20) {
                            $a = $a + 1;
                            echo "hello";
                            continue;
                        }
                        echo "goodbye";
                        break;
                    }',
            ],
            'usedForVariable' => [
                'code' => '<?php
                    $a = 0;
                    for ($i = 0; $i < 1000; $i++) {
                        if (rand(0, 1)) {
                            $a = $a + 1;
                            continue;
                        }
                        break;
                    }

                    echo $a;',
            ],
            'usedForVariableMinusString' => [
                'code' => '<?php
                    function foo(string $limit) : void {
                        /**
                         * @psalm-suppress InvalidOperand
                         */
                        for ($i = $limit; $i > 0; $i--) {
                            echo $i . "\n";
                        }
                    }',
            ],
            'usedForVariablePlusString' => [
                'code' => '<?php
                    function foo(string $limit) : void {
                        /**
                         * @psalm-suppress InvalidOperand
                         */
                        for ($i = $limit; $i < 50; $i++) {
                            echo $i . "\n";
                        }
                    }',
            ],
            'breakInForeachInsideSwitch' => [
                'code' => '<?php
                    function foo(string $b) : void {
                        switch ($b){
                            case "foo":
                                $a = null;
                                foreach ([1,2,3] as $f){
                                    if ($f == 2) {
                                        $a = $f;
                                        break;
                                    }
                                }
                                echo $a;
                        }
                    }',
            ],
            'passedByRefSimpleUndefinedBefore' => [
                'code' => '<?php
                    takes_ref($a);

                    function takes_ref(?array &$p): void {
                        $p = [0];
                    }',
            ],
            'passedByRefSimpleDefinedBefore' => [
                'code' => '<?php
                    $a = [];
                    takes_ref($a);

                    function takes_ref(?array &$p): void {
                        $p = [0];
                    }',
            ],
            'passedByRefSimpleDefinedBeforeWithExtract' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        while (rand(0, 1)) {
                            /** @psalm-suppress MixedArgument */
                            extract($arr);
                            $a = [];
                            takes_ref($a);
                        }
                    }

                    /**
                     * @param mixed $p
                     * @psalm-suppress UnusedParam
                     */
                    function takes_ref(&$p): void {}',
            ],
            'passedByRefArrayOffset' => [
                'code' => '<?php
                    $a = [
                        "a" => [1],
                        "b" => [2]
                    ];

                    foreach (["a"] as $e){
                        takes_ref($a[$e]);
                    }

                    /** @param array<string|int> $p */
                    function takes_ref(array &$p): void {
                        echo implode(",", $p);
                    }',
            ],
            'doWhileWithBreak' => [
                'code' => '<?php
                    function foo(): void {
                        $f = false;

                        do {
                            if (rand(0,1)) {
                                $f = true;
                                break;
                            }
                        } while (rand(0,1));

                        if ($f) {}
                    }',
            ],
            'usedParamInWhileAddition' => [
                'code' => '<?php
                    function foo(int $index): void {
                        while ($index++ <= 100) {
                            //
                        }
                    }',
            ],
            'usedParamInWhileDirectly' => [
                'code' => '<?php
                    function foo(int $index): void {
                        while (100 >= $index = nextNumber($index)) {
                            // ...
                        }
                    }

                    function nextNumber(int $eee): int {
                        return $eee + 1;
                    }',
            ],
            'usedParamInWhileIndirectly' => [
                'code' => '<?php
                    function foo(int $i): void {
                        $index = $i;
                        while (100 >= $index = nextNumber($index)) {
                            // ...
                        }
                    }

                    function nextNumber(int $i): int {
                        return $i + 1;
                    }',
            ],
            'doArrayIncrement' => [
                'code' => '<?php
                    /**
                     * @param list<int> $keys
                     * @param int $key
                     */
                    function error2(array $keys, int $key): int
                    {
                        if ($key === 1) {}

                        do {
                            $nextKey = $keys[++$key] ?? null;
                        } while ($nextKey === null);

                        return $nextKey;
                    }',
            ],
            'variableUsedIndirectly' => [
                'code' => '<?php
                    $a = 0;

                    while (rand(0,1)){
                        $b = $a + 1;
                        echo $b;
                        $a = $b;
                    }',
            ],
            'arrayMapClosureWithParamType' => [
                'code' => '<?php
                    $a = [1, 2, 3];

                    $b = array_map(
                        function(int $i) {
                            return $i * 3;
                        },
                        $a
                    );

                    foreach ($b as $c) {
                        echo $c;
                    }',
            ],
            'arrayMapClosureWithoutParamType' => [
                'code' => '<?php
                    $a = [1, 2, 3];

                    $b = array_map(
                        function($i) {
                            return $i * 3;
                        },
                        $a
                    );

                    foreach ($b as $c) {
                        echo $c;
                    }',
            ],
            'unusedArrayAdditionWithArrayChecked' => [
                'code' => '<?php
                    $a = [];

                    while (rand(0,1)) {
                        $a[] = 1;
                    }

                    if ($a) {}',
            ],
            'usedArrayRecursiveAddition' => [
                'code' => '<?php
                    $a = [];

                    while (rand(0,1)) {
                        $a[] = $a;
                    }

                    print_r($a);',
            ],
            'usedImmutableProperty' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Clause {
                        /**
                         * @var array<int, int>
                         */
                        public $b = [];
                    }

                    function foo(Clause $c, int $var): void {
                        $new_b = $c->b;

                        if (isset($c->b[0])) {
                            $new_b[$var] = 0;
                        }

                        if ($new_b) {}
                    }',
            ],
            'issetOfAPropertyAndAnOffsetByItKeepsThePropertyTypeOutsideIt' => [
                'code' => '<?php
                    final class A {
                        public ?string $p = null;
                        public static ?string $s = null;
                    }

                    /** @param array<string, int> $map */
                    function f(A $a, array $map): void {
                        if (isset($a->p, $map[$a->p])) {
                            echo $map[$a->p];
                        } elseif ($a->p === null) {
                            echo "unset";
                        }
                    }

                    /** @param array<string, int> $map */
                    function g(array $map): void {
                        if (isset(A::$s, $map[A::$s])) {
                            echo $map[A::$s];
                        }
                    }

                    /** @param array<string, int> $map */
                    function h(A $a, array $map): bool {
                        $found = isset($a->p, $map[$a->p]);
                        return $found || $a->p === null;
                    }',
            ],
            'arrayAssignOpAdditionInsideLoop' => [
                'code' => '<?php
                    /**
                     * @param array<string, string> $arr0
                     * @param array<string, string> $arr1
                     * @param array<string, string> $arr2
                     * @return void
                     */
                    function parp(array $arr0, array $arr1, array $arr2) {
                        $arr3 = $arr0;

                        foreach ($arr1 as $a) {
                            echo $a;
                            $arr3 += $arr2;
                        }

                        if ($arr3) {}
                    }',
            ],
            'arrayAdditionInsideLoop' => [
                'code' => '<?php
                    /**
                     * @param array<string, string> $arr0
                     * @param array<string, string> $arr1
                     * @param array<string, string> $arr2
                     * @return void
                     */
                    function parp(array $arr0, array $arr1, array $arr2) {
                        $arr3 = $arr0;

                        foreach ($arr1 as $a) {
                            echo $a;
                            $arr3 = $arr3 + $arr2;
                        }

                        if ($arr3) {}
                    }',
            ],
            'checkValueBeforeAdding' => [
                'code' => '<?php
                    class T {
                        public bool $b = false;
                    }

                    function foo(
                        ?T $t
                    ): void {
                        if (!$t) {
                            $t = new T();
                        } elseif (rand(0, 1)) {
                            //
                        }

                        if ($t->b) {}
                    }',
            ],
            'loopOverUnknown' => [
                'code' => '<?php
                    /** @psalm-suppress MixedAssignment */
                    function foo(Traversable $t) : void {
                        foreach ($t as $u) {
                            if ($u instanceof stdClass) {}
                        }
                    }',
            ],
            'loopWithRequire' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UnresolvableInclude
                     */
                    function foo(string $delta_file) : void {
                        while (rand(0, 1)) {
                            /**
                             * @var array<string, mixed>
                             */
                            $diff_call_map = require($delta_file);

                            foreach ($diff_call_map as $key => $_) {
                                $cased_key = strtolower($key);
                                echo $cased_key;
                            }
                        }
                    }',
            ],
            'loopAgain' => [
                'code' => '<?php
                    /** @param non-empty-list<string> $lines */
                    function parse(array $lines) : array {
                        $last = 0;
                        foreach ($lines as $k => $line) {
                            if (rand(0, 1)) {
                                $last = $k;
                            } elseif (rand(0, 1)) {
                                $last = 0;
                            } elseif ($last !== 0) {
                                $lines[$last] .= $line;
                            }
                        }

                        return $lines;
                    }',
            ],
            'varAnnotationOfATemplateBoundByAnUnboundedTemplateIsNotUnnecessary' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U of T
                     * @param T $t
                     * @param U $u
                     * @return array{T, U}
                     */
                    function f($t, $u): array {
                        /** @var T $a */
                        $a = $t;
                        /** @var U $b */
                        $b = $u;

                        return [$a, $b];
                    }',
            ],
            'necessaryVarAnnotation' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        /** @var int $key */
                        foreach ($arr as $key => $_) {
                            echo $key;
                        }
                    }',
            ],
            'continuingEducation' => [
                'code' => '<?php
                    function breakUpPathIntoParts(): void {
                        $b = false;

                        while (rand(0, 1)) {
                            if ($b) {
                                if (rand(0, 1)) {
                                    $b = 0;
                                }

                                echo "hello";

                                continue;
                            }

                            $b = true;
                        }
                    }',
            ],
            'usedInBinaryOp' => [
                'code' => '<?php
                    function foo(int $a, int $b) : int {
                        $a |= $b;
                        return $a;
                    }',
            ],
            'reassignedInFinally' => [
                'code' => '<?php
                    function getRows(int $s) : void {
                        try {}
                        finally {
                            $s = $s + 3;
                        }

                        echo $s;
                    }',
            ],
            'finallyAssignmentUsedAfterABreakOutOfASwitch' => [
                'code' => '<?php
                    function f(string $s): void {
                        switch ($s) {
                            case "A":
                                try {
                                    break;
                                } finally {
                                    $fin = 1;
                                }
                            default:
                                $fin = 2;
                        }

                        echo $fin;
                    }',
            ],
            'divAssignOp' => [
                'code' => '<?php
                    function hslToRgb(float $hue): float {
                        $hue /= 360;

                        return $hue;
                    }',
            ],
            'concatAssignOp' => [
                'code' => '<?php
                    function hslToRgb(string $hue): string {
                        $hue .= "hello";

                        return $hue;
                    }',
            ],
            'possiblyUndefinedVariableUsed' => [
                'code' => '<?php
                    function foo(string $a): void {
                        if ($a === "a") {
                            $hue = "hello";
                        } elseif ($a === "b") {
                            $hue = "goodbye";
                        }

                        /** @psalm-suppress PossiblyUndefinedVariable */
                        echo $hue;
                    }',
            ],
            'possiblyUndefinedVariableUsedInUnknownMethod' => [
                'code' => '<?php
                    function foo(string $a, object $b): void {
                        if ($a === "a") {
                            $hue = "hello";
                        } elseif ($a === "b") {
                            $hue = "goodbye";
                        }

                        /**
                         * @psalm-suppress PossiblyUndefinedVariable
                         * @psalm-suppress MixedMethodCall
                         */
                        $b->foo($hue);
                    }',
            ],
            'usedAsArrayKey' => [
                'code' => '<?php
                    function hslToRgb(string $hue, string $lightness): array {
                        $arr = [$hue => $lightness];
                        return $arr;
                    }',
            ],
            'assignToGlobalVar' => [
                'code' => '<?php
                    /** @psalm-suppress MixedAssignment */
                    function foo(array $args) : void {
                        foreach ($args as $key => $value) {
                            $_GET[$key] = $value;
                        }
                    }',
            ],
            'assignToArrayTwice' => [
                'code' => '<?php
                    function foo(string $c): void {
                        $arr = [$c];
                        $arr[] = 1;

                        foreach ($arr as $e) {
                            echo $e;
                        }
                    }',
            ],
            'classPropertyThing' => [
                'code' => '<?php
                    function foo(): string {
                        $notice  = "i";
                        $notice .= "j";
                        $notice .= "k";
                        $notice .= "l";
                        $notice .= "m";
                        $notice .= "n";
                        $notice .= "o";
                        $notice .= "p";
                        $notice .= "q";
                        $notice .= "r";
                        $notice .= "s";

                        return $notice;
                    }',
            ],
            'usedInIsset' => [
                'code' => '<?php
                    function foo(int $i): void {
                        if ($i === 0) {
                            $j = "hello";
                        } elseif ($i === 1) {
                            $j = "goodbye";
                        }

                        if (isset($j)) {
                            echo $j;
                        }
                    }',
            ],
            'byRefNestedArrayParam' => [
                'code' => '<?php
                    function foo(array &$arr): void {
                        $b = 5;
                        $arr[0] = $b;
                    }',
            ],
            'byRefDeeplyNestedArrayParam' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<non-empty-list<int>> $arr
                     * @param-out non-empty-list<non-empty-list<int>> $arr
                     */
                    function foo(array &$arr): void {
                        $b = 5;
                        $arr[0][0] = $b;
                    }',
            ],
            'nestedReferencesToByRefParam' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<non-empty-list<int>> $arr
                     * @param-out non-empty-list<non-empty-list<int>> $arr
                     */
                    function foo(array &$arr): void {
                        $a = &$arr[0];
                        $b = &$a[0];
                        $b = 5;
                    }',
            ],
            'byRefNestedArrayInForeach' => [
                'code' => '<?php
                    function foo(array $arr): array {
                        /**
                         * @psalm-suppress MixedAssignment
                         * @psalm-suppress MixedArrayAssignment
                         */
                        foreach ($arr as &$element) {
                            $b = 5;
                            $element[0] = $b;
                        }

                        return $arr;
                    }',
            ],
            'instantArrayAssignment' => [
                'code' => '<?php
                    function foo(string $b) : array {
                        $arr["foo"] = $b;

                        return $arr;
                    }',
            ],
            'explodeSource' => [
                'code' => '<?php
                    $start = microtime();
                    $start = explode(" ", $start);
                    /**
                     * @psalm-suppress InvalidOperand
                     */
                    $start = $start[1] + $start[0];
                    echo $start;',
            ],
            'csvByRefForeach' => [
                'code' => '<?php
                    function foo(string $value) : array {
                        $arr = str_getcsv($value);

                        foreach ($arr as &$element) {
                            $element = $element !== null ?: "foo";
                        }

                        return $arr;
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'memoryFree' => [
                'code' => '<?php
                    function verifyLoad(string $free) : void {
                        $free = explode("\n", $free);

                        $parts_mem = preg_split("/\s+/", $free[1]);

                        $free_mem = $parts_mem[3];
                        $total_mem = $parts_mem[1];

                        /** @psalm-suppress InvalidOperand */
                        $used_mem  = ($total_mem - $free_mem) / $total_mem;

                        echo $used_mem;
                    }',
            ],
            'returnNotBool' => [
                'code' => '<?php
                    function verifyLoad(bool $b) : bool {
                        $c = !$b;
                        return $c;
                    }',
            ],
            'sourcemaps' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedAssignment
                     * @psalm-suppress MixedArgument
                     * @param iterable<mixed, int> $keys
                     */
                    function foo(iterable $keys, int $colno) : void {
                        $i = 0;
                        $key = 0;
                        $index = 0;

                        foreach ($keys as $index => $key) {
                            if ($key === $colno) {
                                $i = $index;
                                break;
                            } elseif ($key > $colno) {
                                $i = $index;
                                break;
                            }
                        }

                        echo $i;
                        echo $index;
                        echo $key;
                    }',
            ],
            'whileLoopVarUpdatedInWhileLoop' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $arr */
                    function foo(array $arr) : void {
                        while ($a = array_pop($arr)) {
                            if ($a === 4) {
                                $arr = array_merge($arr, ["a", "b", "c"]);
                                continue;
                            }

                            echo "here";
                        }
                    }',
            ],
            'usedThroughParamByRef' => [
                'code' => '<?php
                    $arr = [];

                    $populator = function(array &$arr): void {
                        $arr[] = 5;
                    };

                    $populator($arr);

                    print_r($arr);',
            ],
            'maybeUndefinedCheckedWithEmpty' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        if (rand(0, 1)) {
                            $maybe_undefined = $arr;
                        }

                        if (empty($maybe_undefined)) {
                            $maybe_undefined = [0];
                        }

                        print_r($maybe_undefined);
                    }',
            ],
            'maybeUndefinedCheckedWithEmptyOrRand' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        if (rand(0, 1)) {
                            $maybe_undefined = $arr;
                        }

                        if (empty($maybe_undefined) || rand(0, 1)) {
                            $maybe_undefined = [0];
                        }

                        print_r($maybe_undefined);
                    }',
            ],
            'maybeUndefinedCheckedWithNotIsset' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        if (rand(0, 1)) {
                            $maybe_undefined = $arr;
                        }

                        if (!isset($maybe_undefined)) {
                            $maybe_undefined = [0];
                        }

                        print_r($maybe_undefined);
                    }',
            ],
            'maybeUndefinedCheckedWithImplicitIsset' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        if (rand(0, 1)) {
                            $maybe_undefined = $arr;
                        }

                        $maybe_undefined = $maybe_undefined ?? [0];

                        print_r($maybe_undefined);
                    }',
            ],
            'usedInGlobalAfterAssignOp' => [
                'code' => '<?php
                    $total = 0;
                    $foo = &$total;

                    $total = 5;

                    echo $foo;',
            ],
            'takesByRefThing' => [
                'code' => '<?php
                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $c = 5;
                        }

                        takesByRef($c);
                        echo $c;
                    }

                    /**
                     * @psalm-param-out int $c
                     */
                    function takesByRef(?int &$c) : void {
                        $c = 7;
                    }',
            ],
            'clips' => [
                'code' => '<?php declare(strict_types=1);
                    function foo(array $clips) : void {
                        /** @psalm-suppress MixedAssignment */
                        foreach ($clips as &$clip) {
                            /** @psalm-suppress MixedArgument */
                            if (!empty($clip)) {
                                $legs = explode("/", $clip);
                                $clip_id = $clip = $legs[1];

                                if ((is_numeric($clip_id) || $clip = (new \Exception($clip_id)))) {}

                                print_r($clips);
                            }
                        }
                    }',
            ],
            'validator' => [
                'code' => '<?php
                    /**
                     * @param bool $b
                     */
                    function validate($b, string $source) : void {
                        /** @var bool|string $b */
                        if (!is_bool($b)) {
                            $source = $b;
                            $b = false;
                        }

                        /**
                         * test to ensure $b is only type bool and not bool|string anymore
                         * after we set $b = false; inside the condition above
                         * @psalm-suppress TypeDoesNotContainType
                         */
                        if (!is_bool($b)) {
                            echo "this should not happen";
                        }

                        print_r($source);
                    }',
            ],
            'printOfAnArgumentThatMayNotBeReturned' => [
                'code' => '<?php
                    function show(bool $b, bool $return): void {
                        print_r($b, $return);
                        var_export($b, false);
                    }',
            ],
            'implicitSpread' => [
                'code' => '<?php
                    function validate(bool $b, bool $c) : void {
                        $d = [$b, $c];
                        print_r(...$d);
                    }',
            ],
            'explicitSpread' => [
                'code' => '<?php
                    function f(): array {
                        $s = [1, 2, 3];
                        $b = ["a", "b", "c"];

                        $r = [...$s, ...$b];
                        return $r;
                    }',
            ],
            'paramUnpackedAsAnInvalidOperandIsUsed' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidOperand */
                    function firstRow(iterable $rows): array {
                        $all = [...$rows];
                        return $all;
                    }
                ',
            ],
            'getDefinedVarsUsesEveryVariableOfTheScope' => [
                'code' => '<?php
                    function context(int $page, string $title): array {
                        $limit = 10;
                        return get_defined_vars();
                    }',
            ],
            'compactUsesTheVariablesItMayRead' => [
                'code' => '<?php
                    function inAnArray(): array {
                        $a = 1;
                        $b = 2;
                        return compact(["a", ["b"]]);
                    }

                    function anyName(string $name): array {
                        $a = 1;
                        return compact($name);
                    }

                    function literalAndAnyName(string $name): array {
                        $a = 1;
                        $b = 2;
                        return compact("a", $name);
                    }

                    function oneOfTwoNames(bool $first): array {
                        $a = 1;
                        $b = 2;
                        return compact($first ? "a" : "b");
                    }

                    /** @param list<string> $names */
                    function anyNames(array $names): array {
                        $a = 1;
                        return compact($names);
                    }

                    /** @param list<string> $names */
                    function unpackedNames(array $names): array {
                        $a = 1;
                        return compact(...$names);
                    }',
            ],
            'funcGetArgs' => [
                'code' => '<?php
                    function validate(bool $b, bool $c) : void {
                        /** @psalm-suppress MixedArgument */
                        print_r(...func_get_args());
                    }',
            ],
            'nullCoalesce' => [
                'code' => '<?php
                    function foo (?bool $b, int $c): void {
                        $b ??= $c;

                        echo $b;
                    }',
            ],
            'arrowFunctionImplicitlyUsedVar' => [
                'code' => '<?php
                    function test(Exception $e): callable {
                        return fn() => $e->getMessage();
                    }',
            ],
            'useImmutableGetIteratorInForeach' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @psalm-suppress MissingTemplateParam
                     */
                    class A implements IteratorAggregate
                    {
                        /**
                         * @return Iterator<int>
                         */
                        public function getIterator() {
                            yield from [1, 2, 3];
                        }
                    }

                    $a = new A();

                    foreach ($a as $v) {
                        echo $v;
                    }',
            ],
            'castToBoolAndDouble' => [
                'code' => '<?php
                    function string_to_bool(string $a): bool {
                        $b = (bool)$a;
                        return $b;
                    }

                    function string_to_float(string $a): float {
                        $b = (float)$a;
                        return $b;
                    }',
            ],
            'allowUseByRef' => [
                'code' => '<?php
                    function foo(array $data) : array {
                        $output = [];

                        array_map(
                            function (array $row) use (&$output) {
                                $output = $row;
                            },
                            $data
                        );

                        return $output;
                    }',
            ],
            'allowedUseByRefArrayAssignment' => [
                'code' => '<?php
                    $output_rows = [];

                    $a = function() use (&$output_rows) : void {
                        $output_row = 5;
                        $output_rows[] = $output_row;
                    };
                    $a();

                    print_r($output_rows);',
            ],
            'aliasedReturnedReferenceUsesAssignedValue' => [
                'code' => <<<'PHP'
                    <?php
                    function &sharedText(): string {
                        /** @var string $text */
                        static $text = '';
                        return $text;
                    }

                    function updateThroughAliasedReference(string $value): void {
                        $reference = &sharedText();
                        $alias = &$reference;
                        $alias = $value;
                    }
                    PHP,
            ],
            'returnedReferenceArrayAssignmentUsesValue' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, string> */
                    function &storage(): array {
                        /** @var array<string, string> $items */
                        static $items = [];
                        return $items;
                    }

                    function store(string $value): void {
                        $items = &storage();
                        $items['key'] = $value;
                    }
                    PHP,
            ],
            'returnedReferenceToArrayElementUsesValueAndInput' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, mixed> $data */
                    function &findNode(array &$data, string $path): mixed {
                        $node = &$data[$path];
                        return $node;
                    }

                    /**
                     * @param array<string, string> $fields
                     * @param array<string, string> $input
                     * @return array<string, mixed>
                     * @psalm-suppress MixedArrayAssignment
                     */
                    function apply(array $fields, array $input): array {
                        $data = [];
                        foreach ($fields as $group => $name) {
                            $node = &findNode($data, $group);
                            $value = $input[$name];
                            $node[$name] = $value;
                        }
                        return $data;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'usedInAssignOpToByRef' => [
                'code' => '<?php
                    function foo(int &$d): void  {
                        $l = 4;
                        $d += $l;
                    }',
            ],
            'arrayAccessObjectWrittenThroughAnOffset' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, string> */
                    final class Bag implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return false; }
                        public function offsetGet(mixed $offset): string { return ""; }
                        public function offsetSet(mixed $offset, mixed $value): void { echo "set"; }
                        public function offsetUnset(mixed $offset): void { echo "unset"; }
                    }

                    function push(Bag $bag): void { $bag[] = "a"; }
                    function set(Bag $bag): void { $bag[1] = "a"; }
                    function setArrayObject(ArrayObject $object): void { $object["k"] = "a"; }
                    function setLocal(): void { $bag = new Bag(); $bag[] = "a"; }
                    function unsetOffset(Bag $bag): void { unset($bag[1]); }
                    function coalesce(Bag $bag): void { $bag[1] ??= "a"; }
                    function concat(Bag $bag): void { $bag[1] .= "a"; }
                    function byReference(Bag &$bag): void { $bag[] = "a"; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayAccessItemOfAnArrayWrittenThroughAnOffset' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, string> */
                    final class Bag implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return false; }
                        public function offsetGet(mixed $offset): string { return ""; }
                        public function offsetSet(mixed $offset, mixed $value): void { echo "set"; }
                        public function offsetUnset(mixed $offset): void { echo "unset"; }
                    }

                    /** @param array<string, Bag> $bags */
                    function pushToItem(array $bags): void { $bags["k"][] = "a"; }
                    /** @param array{k: Bag} $bags */
                    function pushToShapeItem(array $bags): void { $bags["k"][] = "a"; }
                    /** @param list<Bag> $bags */
                    function pushToListItem(array $bags): void { $bags[0][] = "a"; }
                    /** @param array<string, Bag|list<string>> $items */
                    function pushToItemMaybeAnObject(array $items): void { $items["k"][] = "a"; }
                    function pushToLocalItem(): void { $bags = ["k" => new Bag()]; $bags["k"][] = "a"; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixedArrayAccessMightBeObject' => [
                'code' => '<?php
                    function takesResults(array $arr) : void {
                        /**
                         * @psalm-suppress MixedAssignment
                         */
                        foreach ($arr as $item) {
                            /**
                             * @psalm-suppress MixedArrayAccess
                             * @psalm-suppress MixedArrayAssignment
                             */
                            $item[0] = $item[1];
                        }
                    }',
            ],
            'usedThrow' => [
                'code' => '<?php
                    function f(Exception $e): void {
                        throw $e;
                    }
                ',
            ],
            'usedThrowInReturnedCallable' => [
                'code' => '<?php
                    function createFailingFunction(RuntimeException $exception): Closure
                    {
                        return static function () use ($exception): void {
                            throw $exception;
                        };
                    }
                ',
            ],
            'usedInIntCastInAssignment' => [
                'code' => '<?php
                    /** @return mixed */
                    function f() {
                        $a = random_int(0, 10) >= 5 ? true : false;

                        $b = (int) $a;

                        return $b;
                    }
                ',
            ],
            'promotedPropertiesAreNeverMarkedAsUnusedParams' => [
                'code' => '<?php
                    class Container {
                        private function __construct(
                            public float $value
                        ) {}

                        public static function fromValue(float $value): self {
                            return new self($value);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'noUnusedVariableDefinedInBranchOfIf' => [
                'code' => '<?php
                    abstract class Foo {
                        abstract function validate(): bool|string;
                        abstract function save(): bool|string;

                        function bar(): int {
                            if (($result = $this->validate()) && ($result = $this->save())) {
                                return 0;
                            } elseif (is_string($result)) {
                                return 1;
                            } else {
                                return 2;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'variableStartingALongConcatenation' => [
                'code' => '<?php
                    $a = rand();
                    echo $a' . str_repeat(' . rand()', 110) . ';',
            ],
            'concatWithUnknownProperty' => [
                'code' => '<?php
                    /** @param array<string> $key */
                    function foo(object $a, string $k) : string {
                        $sortA = "";

                        /** @psalm-suppress MixedOperand */
                        $sortA .= $a->$k;

                        return $sortA;
                    }',
            ],
            'varDocblockVariableIsUsedByRef' => [
                'code' => '<?php
                    /** @param array<string|int> $arr */
                    function foo(array $arr) : string {
                        /** @var string $val */
                        foreach ($arr as &$val) {
                            $val = urlencode($val);
                        }
                        return implode("/", $arr);
                    }',
            ],
            'initVariableInOffset'  => [
                'code' => '<?php
                    $a = [
                        $b = "b" => $b,
                    ];

                    foreach ($a as $key => $value) {
                        echo $key . " " . $value;
                    }',
            ],
            'intAndBitwiseNotOperator' => [
                'code' => '<?php
                    function foo() : int
                    {
                        $bitmask = 0x1;
                        $bytes = 2;
                        $ret = $bytes | ~$bitmask;
                        return $ret;
                    }',
            ],
            'stringAndBitwiseAndOperator' => [
                'code' => '<?php
                    function randomBits() : string
                    {
                        $bitmask = \chr(0xFF >> 1);

                        $randomBytes    = random_bytes(1);
                        $randomBytes[0] = $randomBytes[0] & $bitmask;

                        return $randomBytes;
                    }',
            ],
            'globalChangeValue' => [
                'code' => '<?php
                    function setProxySettingsFromEnv(): void {
                        global $a;

                        $a = false;
                    }',
            ],
            'usedInCatchIsAlwaysUsedInTry' => [
                'code' => '<?php
                    $step = 0;
                    try {
                        $step = 1;
                        $step = 2;
                    } catch (Throwable $_) {
                        echo $step;
                    }
                ',
            ],
            'usedInFinallyIsAlwaysUsedInTry' => [
                'code' => '<?php
                    $step = 0;
                    try {
                        $step = 1;
                        $step = 2;
                    } finally {
                        echo $step;
                    }
                ',
            ],
            'usedInFinallyIsAlwaysUsedInTryWithNestedTry' => [
                'code' => '<?php
                    $step = 0;
                    try {
                        try {
                            $step = 1;
                        } finally {
                        }
                        $step = 2;
                        $step = 3;
                    } finally {
                        echo $step;
                    }
                ',
            ],
            'referenceUseUsesReferencedVariable' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    echo $b;
                ',
            ],
            'referencedVariableBoundToItselfIsUsedThroughItsReference' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    $a = &$a;
                    $b = 2;
                    echo $a;
                ',
            ],
            'referenceAssignmentToNonReferenceCountsAsUse' => [
                'code' => '<?php
                    $b = &$a;
                    $b = 2;
                    echo $a;
                ',
            ],
            'referenceUsedAfterVariableReassignment' => [
                'code' => '<?php
                    $b = &$a;
                    $a = 2;
                    echo $a;
                    $b = 3;
                    echo $a;
                ',
            ],
            'referenceBoundInACaseIsUsedByAnotherCaseOfTheSwitchInALoop' => [ // #17046
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function f(array $tokens, string $value): void {
                        $state = "start";
                        foreach ($tokens as $token) {
                            switch ($state) {
                                case "start":
                                    $current = &$value;
                                    $state = "next";
                                    break;
                                case "next":
                                    echo $current, $token;
                                    break;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable', 'MixedArgument'],
            ],
            'referenceToAByRefParamReboundInAnIfIsUsedAfterIt' => [
                'code' => '<?php
                    /** @param array<string, mixed> $data */
                    function set(array &$data, string $key, bool $nested): void {
                        $cursor = &$data;

                        if ($nested) {
                            $cursor = &$cursor[$key];
                        }

                        $cursor = [];
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['ReferenceReusedFromConfusingScope'],
            ],
            'referenceUsedInForeach' => [
                'code' => '<?php
                    foreach ([1, 2, 3] as &$var) {
                        $var += 1;
                    }
                ',
            ],
            'SKIPPED-referenceUsedInDestructuredForeach' => [ // #13914
                'code' => '<?php
                    foreach ([[1, 2], [3, 4]] as [&$a, $_]) {
                        $a += 1;
                    }
                ',
            ],
            'arrayWithReferenceIsUsed' => [
                'code' => '<?php
                    /** @var non-empty-list<int> */
                    $arr = [1];
                    $arr[1] = &$arr[0];

                    takesArray($arr);

                    function takesArray(array $_arr): void {}
                ',
            ],
            'arrayWithVariableOffsetAssignedToReferenceUsesVariableOffset' => [
                'code' => '<?php
                    /** @var non-empty-list<int> */
                    $arr = [1];
                    $int = 1;
                    $arr[$int] = &$arr[0];

                    takesArray($arr);

                    function takesArray(array $_arr): void {}
                ',
            ],
            'arrayHoldingReferenceToOffsetIsUsed' => [ // #14112
                'code' => '<?php
                    /** @param array<string, int|null> $arr */
                    function f(array $arr, string $k): array {
                        $out = [];
                        $out["a"] = &$arr[$k];
                        $out["a"] = 5;
                        return $arr;
                    }
                ',
            ],
            'writeToVariableAnArrayItemIsBoundToIsUsedByTheArray' => [
                'code' => '<?php
                    function f(): array {
                        $x = 1;
                        $out = [];
                        $out["a"] = &$x;
                        $x = 2;
                        return $out;
                    }
                ',
            ],
            'assignmentAfterAnArrayLiteralTookAReferenceToTheVariableIsUsed' => [
                'code' => '<?php
                    function add(array $post): string
                    {
                        $success = false;
                        $error = "";
                        $response = ["result" => &$success, "error" => &$error];

                        if (isset($post["id"])) {
                            $success = true;
                        } else {
                            $error = "Required fields are not set";
                        }

                        return (string) json_encode($response);
                    }',
            ],
            'assignmentAfterANestedArrayLiteralTookAReferenceToTheVariableIsUsed' => [
                'code' => '<?php
                    function f(): array {
                        $x = 1;
                        $out = ["a" => ["b" => &$x]];
                        $x = 2;
                        return $out;
                    }',
            ],
            'assignmentAfterAnArrayLiteralInABranchTookAReferenceToTheVariableIsUsed' => [
                'code' => '<?php
                    function f(bool $b): array {
                        $x = 1;
                        $out = [];
                        if ($b) {
                            $out = [&$x];
                        }
                        $x = 2;
                        return $out;
                    }',
            ],
            'destructuringAndForeachAfterAnArrayLiteralTookAReferenceToTheVariableAreUsed' => [
                'code' => '<?php
                    function destructured(): array {
                        $x = 1;
                        $out = [&$x];
                        [$x] = [2];
                        return $out;
                    }

                    function iterated(): array {
                        $x = 1;
                        $out = [&$x];
                        foreach ([1, 2] as $x) {
                            echo "a";
                        }
                        return $out;
                    }',
            ],
            'assignmentAfterAnArrayLiteralGivenToACallTookAReferenceToTheVariableIsUsed' => [
                'code' => '<?php
                    /** @return ArrayObject<int, mixed> */
                    function f(): ArrayObject {
                        $x = 1;
                        $out = new ArrayObject([&$x]);
                        $x = 2;
                        return $out;
                    }',
            ],
            'assignmentToAVariableBoundToOneAnArrayLiteralTookAReferenceToIsUsed' => [
                'code' => '<?php
                    function boundBefore(): array {
                        $x = 1;
                        $y = &$x;
                        $out = [&$y];
                        $x = 2;
                        return $out;
                    }

                    function boundAfter(): array {
                        $x = 1;
                        $out = [&$x];
                        $y = &$x;
                        $y = 2;
                        return $out;
                    }',
            ],
            'assignmentAfterAnItemOfUnknownKeyWasBoundToTheVariableIsUsed' => [
                'code' => '<?php
                    function appended(): array {
                        $x = 1;
                        $out = [];
                        $out[] = &$x;
                        $x = 2;
                        return $out;
                    }

                    function dynamicKey(): array {
                        $x = 1;
                        $out = [];
                        $out[rand()] = &$x;
                        $x = 2;
                        return $out;
                    }

                    function dynamicProperty(stdClass $object, string $name): void {
                        $x = 1;
                        $object->$name = &$x;
                        $x = 2;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedReferenceUsage'],
            ],
            'assignmentAfterAPropertyWasBoundToTheVariableIsUsed' => [
                'code' => '<?php
                    final class Holder {
                        public int $value = 0;
                        /** @var array<string, int> */
                        public array $items = [];
                        public static int $shared = 0;

                        public function ofThis(): void {
                            $x = 1;
                            $this->value = &$x;
                            $x = 2;
                        }
                    }

                    function ofAnObject(Holder $holder): Holder {
                        $x = 1;
                        $holder->value = &$x;
                        $x = 2;
                        return $holder;
                    }

                    function itemOfAProperty(Holder $holder): Holder {
                        $x = 1;
                        $holder->items["k"] = &$x;
                        $x = 2;
                        return $holder;
                    }

                    function ofAClass(): void {
                        $x = 1;
                        Holder::$shared = &$x;
                        $x = 2;
                    }',
            ],
            'usedPlusInAddition' => [
                'code' => '<?php
                    function takesAnInt(): void {
                        $i = 0;

                        while (rand(0, 1)) {
                            if (($i = $i + 1) > 10) {
                                break;
                            } else {}
                        }
                    }',
            ],
            'usedPlusInUnaryAddition' => [
                'code' => '<?php
                    function takesAnInt(): void {
                        $i = 0;

                        while (rand(0, 1)) {
                            if (++$i > 10) {
                                break;
                            } else {}
                        }
                    }',
            ],
            'referenceInPropertyIsNotUnused' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var int|null */
                        public $bar = null;

                        public function setBarRef(int $ref): void
                        {
                            $this->bar = &$ref;
                        }
                    }
                ',
            ],
            'requiredClosureArgumentMustNotGetReported' => [
                'code' => '<?php

                /** @param callable(string,int): void $callable */
                function takesCallable(callable $callable): void
                {
                    $callable("foo", 0);
                }

                takesCallable(
                    static function (string $foo, int $bar) {
                        if ($bar === 0) {
                            throw new RuntimeException();
                        }
                    }
                );',
            ],
            'paramUsedAsDynamicClassConstantNameOfAnExpression' => [
                'code' => '<?php
                    final class A {
                        public const FOO = 1;
                        public const BAR = 2;
                    }

                    /** @param \'FOO\'|\'BAR\' $const */
                    function get(A $a, string $const): int {
                        return $a::{$const};
                    }

                    echo get(new A(), "FOO");',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
                'php_version' => '8.3',
            ],
            'variableUsedAsDynamicConstantNameOfAMissingClass' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass, MixedArgument */
                    function f(): void {
                        $name = "NAME";
                        echo Missing::{$name};
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'variableGivenToTheSetHookOfTheParent' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a";
                    }
                    final class Bar extends Foo {
                        public string $name {
                            set {
                                $trimmed = trim($value);
                                parent::$name::set($trimmed);
                            }
                            get => parent::$name::get();
                        }
                    }

                    $bar = new Bar();
                    $bar->name = "b";
                    echo $bar->name;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'pipeUsesItsLeftHandSide' => [
                'code' => '<?php
                    function f(string $s, string $u): int {
                        $t = trim($s);
                        $v = trim($u);

                        return ($t |> strlen(...)) + (($v . "!") |> strlen(...));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'pipeIntoPartialApplicationUsesItsOperands' => [
                'code' => '<?php
                    final class A {
                        public function two(int $a, string $b): string { return $b . $a; }
                    }

                    function f(A $o): string {
                        $method = "two";

                        return "z" |> $o->$method(a: 3, ...);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'pureCallReturningNewObjectCanBeWritten' => [
                'code' => '<?php
                    class Counter {
                        public int $n = 0;
                    }

                    /**
                     * @psalm-pure
                     * @psalm-return-fresh
                     */
                    function make(int $n): Counter {
                        $c = new Counter();
                        $c->n = $n;

                        return $c;
                    }

                    /**
                     * @psalm-pure
                     */
                    function viaMake(): int {
                        return make(1)->n = 3;
                    }',
            ],
            'partialApplicationUsesTheArrayOfAnItemBoundByReference' => [
                'code' => '<?php
                    function readRef(string &$v, int $n): string { return $v . $n; }

                    function f(): string {
                        $items = ["before"];
                        $p = readRef($items[0], ?);

                        return $p(2);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'partialApplicationUsesAVariableBoundByReference' => [
                'code' => '<?php
                    /** @param-out list<int> $out */
                    function fill(int $x, ?array &$out, int $y): void { $out = [$x, $y]; }

                    function f(): Closure {
                        $v = ["a"];
                        $f = fill(1, $v, ?);

                        return $f;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'throwAfterExhaustiveTypeChecksIsEvaluated' => [
                'code' => '<?php
                    function f(int|string $x): int {
                        if (is_int($x)) {
                            return 1;
                        }
                        if (is_string($x)) {
                            return 2;
                        }
                        throw new LogicException("unreachable");
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.0',
            ],
            'writeAfterLoopToVariableBoundToItemsOfArrayUnitedSinceIsUsed' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): array {
                        $x = 1;
                        $out = [];
                        foreach ($keys as $k) {
                            $out[$k] = &$x;
                        }
                        $out = $out + ["q" => 3];
                        $x = "z";
                        return $out;
                    }
                ',
            ],
            'writeAfterLoopToVariableBoundToItemsOfArrayUnitedSinceOnTheRightIsUsed' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): array {
                        $x = 1;
                        $out = [];
                        foreach ($keys as $k) {
                            $out[$k] = &$x;
                        }
                        $out = ["q" => 3] + $out;
                        $x = "z";
                        return $out;
                    }
                ',
            ],
            'writeAfterSwitchToVariableBoundToArrayItemInACaseIsUsed' => [
                'code' => '<?php
                    function f(string $k, int $c): array {
                        $x = 1;
                        $out = [];
                        switch ($c) {
                            case 1:
                                $out[$k] = &$x;
                                break;
                            default:
                                echo "d";
                        }
                        $x = "z";
                        return $out;
                    }
                ',
            ],
            'writeAfterLoopToVariableBoundToArrayItemsIsUsed' => [ // #14206
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): array {
                        $x = 1;
                        $out = [];
                        foreach ($keys as $k) {
                            $out[$k] = &$x;
                        }
                        $x = "z";
                        return $out;
                    }
                ',
            ],
            'valueOfAChainedAssignmentToANonVariableTargetIsUsed' => [
                'code' => '<?php
                    final class O {
                        public int $p = 0;
                        public int $q = 0;
                        public static int $s = 0;
                        public static int $t = 0;
                    }

                    function a(O $o, O $o2): void {
                        $x = 1;
                        $o->p = $o2->q = $x;
                    }

                    function b(): void {
                        $x = 1;
                        O::$s = O::$t = $x;
                    }

                    function c(O $o): void {
                        $x = 1;
                        $o->p = $o->q = $x + 1;
                    }

                    function d(): void {
                        $x = 1;
                        $_SESSION["a"] = $_SESSION["b"] = $x;
                    }

                    function e(O $o): void {
                        $x = 1;
                        $arr = [];
                        $o->p = $arr["a"] = $x;
                    }',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): array
    {
        return [
            'variableAssignedAfterGetDefinedVarsIsUnused' => [
                'code' => '<?php
                    function context(int $page): array {
                        $vars = get_defined_vars();
                        $late = 1;
                        return $vars;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'variableAssignedTheResultOfAVoidFunctionAndNeverReadIsUnused' => [
                'code' => '<?php
                    /** @return void */
                    function bookmark() {}

                    function run(): void {
                        $type = bookmark();
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25',
                'error_levels' => ['AssignmentToVoid'],
            ],
            'variableThatCompactDoesNotNameInItsArrayIsUnused' => [
                'code' => '<?php
                    function f(): array {
                        $a = 1;
                        $b = 2;
                        return compact(["a"]);
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'variableAssignedAfterCompactOfAnyNameIsUnused' => [
                'code' => '<?php
                    function f(string $name): array {
                        $a = 1;
                        $vars = compact($name);
                        $late = $a;
                        return $vars;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25',
            ],
            'assignmentOverwrittenBeforeAClosureCapturesTheVariableByReferenceIsUnused' => [
                'code' => '<?php
                    function f(): int {
                        $n = 0;
                        $n = 1;
                        $c = function () use (&$n): int {
                            return $n;
                        };

                        return $c();
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'assignmentToAnotherVariableAfterAClosureCapturesOneByReferenceIsUnused' => [
                'code' => '<?php
                    function f(): int {
                        $m = 0;
                        $c = function () use (&$m): int {
                            return $m;
                        };
                        $n = 5;

                        return $c();
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'assignmentOverwrittenBeforeAnArrayLiteralTakesAReferenceToTheVariableIsUnused' => [
                'code' => '<?php
                    function f(): array {
                        $x = 0;
                        $x = 1;

                        return [&$x];
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'assignmentToAnotherVariableAfterAnArrayLiteralTookAReferenceToOneIsUnused' => [
                'code' => '<?php
                    function f(): array {
                        $x = 1;
                        $out = [&$x];
                        $y = 2;

                        return $out;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25',
            ],
            'assignmentAfterAnArrayOnlyReadForItsReferenceIsUnused' => [
                'code' => '<?php
                    function f(): ?ReflectionReference {
                        $x = 1;
                        $reference = ReflectionReference::fromArrayElement([&$x], 0);
                        $x = 2;

                        return $reference;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25',
            ],
            'assignmentAfterAClosureOnlyWritingTheVariableByReferenceIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = 0;
                        $c = function () use (&$n): void {
                            $n = 1;
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25',
            ],
            'assignmentAfterAClosureWhoseNestedClosureOnlyWritesTheVariableByReferenceIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = 0;
                        $c = function () use (&$n): void {
                            $nested = function () use (&$n): void {
                                $n = 1;
                            };
                            $nested();
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25',
            ],
            'assignmentAfterAClosureOnlyDestructuringIntoTheVariableByReferenceIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = 0;
                        $c = function () use (&$n): void {
                            [$n] = [1];
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25',
            ],
            'assignmentAfterAClosureOnlyIteratingWithTheVariableByReferenceIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = 0;
                        $c = function () use (&$n): void {
                            foreach ([1, 2] as $n) {
                            }
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25',
            ],
            'assignmentAfterAClosureOnlyCatchingIntoTheVariableByReferenceIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = null;
                        $c = function () use (&$n): void {
                            try {
                                echo random_int(0, 1);
                            } catch (Exception $n) {
                            }
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25',
            ],
            'assignmentAfterAClosureOnlyIncrementingTheVariableByReferenceIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = 0;
                        $c = function () use (&$n): void {
                            $n++;
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25',
            ],
            'assignmentAfterAClosureWhoseNestedClosureReadsEveryVariableButThisOneIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = 0;
                        $c = function () use (&$n): void {
                            $n = 1;
                            $m = 2;
                            $nested = function () use ($m): array {
                                return get_defined_vars();
                            };
                            print_r($nested());
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25',
            ],
            'assignmentAfterAClosureWhoseNestedFunctionReadsItsOwnVariableIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = 0;
                        $c = function () use (&$n): void {
                            $n = 1;
                            $g = function (): int {
                                $n = 2;
                                return $n;
                            };
                            echo $g();
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25',
            ],
            'assignmentAfterAClosureReadingAnotherVariableByItsNameIsUnused' => [
                'code' => '<?php
                    function f(): array {
                        $n = 0;
                        $m = 2;
                        $c = function () use (&$n, $m): array {
                            $n = 1;
                            return compact("m");
                        };
                        $n = 5;
                        return $c();
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25',
            ],
            'assignmentAfterAClosureReadingAnotherVariableByItsNameInAnArrayIsUnused' => [
                'code' => '<?php
                    function f(): array {
                        $n = 0;
                        $m = 2;
                        $c = function () use (&$n, $m): array {
                            $n = 1;
                            return compact(["m"]);
                        };
                        $n = 5;
                        return $c();
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25',
            ],
            'assignmentAfterAClosureOnlyMakingAClosureOfCompactIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        $n = 0;
                        $c = function () use (&$n): void {
                            $n = 1;
                            echo get_class(compact(...));
                        };
                        $c();
                        $n = 3;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'assignmentBeforeABreakInTheElseNeverReadIsUnused' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list, string $needle, bool $b): string {
                        if ($b) {
                            $found = "a";
                            echo $found;
                        } else {
                            foreach ($list as $item) {
                                if ($item === $needle) {
                                    $found = $item;
                                    break;
                                }
                            }
                        }

                        return "";
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:37',
            ],
            'overwrittenAssignmentInTheIfIsUnusedWhenTheElseAssignsBeforeABreak' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list, bool $b): string {
                        if ($b) {
                            $found = "dead";
                            $found = "a";
                        } else {
                            foreach ($list as $item) {
                                $found = $item;
                                break;
                            }
                        }

                        return is_string($found ?? null) ? "found" : "";
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'overwrittenAssignmentInTheIfIsUnusedWhenTheElseAssignsInANestedIf' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list, bool $b): string {
                        if ($b) {
                            $found = "dead";
                            $found = "a";
                        } else {
                            if ($list) {
                                $found = $list[0];
                            }
                        }

                        return is_string($found ?? null) ? "found" : "";
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'valueOverwrittenInTheCatchOfANestedTryAndNeverReadIsUnused' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            try {
                                throw new LogicException();
                            } catch (RuntimeException $e) {
                                $y = 2;
                                $y = 3;
                                echo $y;
                            }
                        } catch (Exception $e) {
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33',
            ],
            'deadStoreInATryInALoopWhoseVariableIsReassignedInTheNextIteration' => [
                'code' => '<?php
                    /** @param list<string> $lines */
                    function import(array $lines): void {
                        foreach ($lines as $line) {
                            try {
                                $ok = true;
                                if ($line === "") {
                                    $ok = false;
                                } else {
                                    if ($line === "bad") {
                                        $ok = false;
                                    }
                                    if ($ok) {
                                        echo $line;
                                    }
                                }
                            } catch (Exception $e) {
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:37',
            ],
            'valueBeforeATryIsUnusedWhenTheTryOverwritesItBeforeAnyRead' => [
                'code' => '<?php
                    function f(): void {
                        $x = 1;

                        try {
                            $x = 2;
                            echo $x;
                        } catch (Exception $e) {
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'objectForeachValueReassignedFromACallOfItself' => [
                'code' => '<?php
                    class D { public int $n = 0; }

                    function impure(D $o): D { return $o; }

                    function f(): void {
                        foreach ([new D()] as $x) {
                            $x = impure($x);
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'keyOfAnArrayItemPassedByReferenceIsIncrementedOnce' => [
                'code' => '<?php
                    /** @param list<list<int>> $a */
                    function f(array $a): array {
                        $i = 0;
                        sort($a[$i++]);
                        return $a;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'keyOfAnIncrementedArrayItemIsIncrementedOnce' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): array {
                        $i = 0;
                        $a[$i++]++;
                        return $a;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:28',
            ],
            'counterChangedInTheSecondPassOfALoopButNeverReadIsStillUnused' => [
                'code' => '<?php
                    /** @param list<bool> $flags */
                    function go(array $flags): void {
                        $depth = 0;

                        foreach ($flags as $flag) {
                            if ($flag) {
                                if (rand(0, 1)) {
                                    $depth--;
                                }
                            } else {
                                $depth++;
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'simpleUnusedVariable' => [
                'code' => '<?php
                    $a = 5;
                    $b = [];
                    echo $a;',
                'error_message' => 'UnusedVariable',
            ],
            'unusedVarWithAdditionOp' => [
                'code' => '<?php
                    $a = 5;
                    $a += 1;',
                'error_message' => 'UnusedVariable',
            ],
            'unusedVarWithConditionalAdditionOp' => [
                'code' => '<?php
                    $a = 5;
                    if (rand(0, 1)) {
                        $a += 1;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'unusedVarWithConditionalAddition' => [
                'code' => '<?php
                    $a = 5;
                    if (rand(0, 1)) {
                        $a = $a + 1;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'unusedVarWithIncrement' => [
                'code' => '<?php
                    $a = 5;
                    $a++;',
                'error_message' => 'UnusedVariable',
            ],
            'unusedVarWithConditionalIncrement' => [
                'code' => '<?php
                    $a = 5;
                    if (rand(0, 1)) {
                        $a++;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'prefixIncrementOfAStringOnlyReturnedIsUnusedAsOfAnInt' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $s
                     * @return int|float
                     */
                    function next2(string $s) {
                        return ++$s;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'incrementOfAStringNeverReadIsUnused' => [
                'code' => '<?php
                    /** @param numeric-string $next */
                    function previous(string $next): string {
                        $previous = $next;
                        $next++;
                        return $previous;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25',
            ],
            'ifInBothBranchesWithoutReference' => [
                'code' => '<?php
                    $a = 5;
                    if (rand(0, 1)) {
                        $b = "hello";
                    } else {
                        $b = "goodbye";
                    }
                    echo $a;',
                'error_message' => 'UnusedVariable',
            ],
            'varInNestedAssignmentWithoutReference' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $a = "foo";
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'varInSecondNestedAssignmentWithoutReference' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $a = "foo";
                        echo $a;
                    }

                    if (rand(0, 1)) {
                        $a = "foo";
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'varReassignedInBothBranchesOfIf' => [
                'code' => '<?php
                    $a = "foo";

                    if (rand(0, 1)) {
                        $a = "bar";
                    } else {
                        $a = "bat";
                    }

                    echo $a;',
                'error_message' => 'UnusedVariable',
            ],
            'varReassignedInNestedBranchesOfIf' => [
                'code' => '<?php
                    $a = "foo";

                    if (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = "bar";
                        } else {
                            $a = "bat";
                        }
                    } else {
                        $a = "bang";
                    }

                    echo $a;',
                'error_message' => 'UnusedVariable',
            ],
            'ifVarReassignedInBranchWithNoUse' => [
                'code' => '<?php
                    $a = true;

                    if (rand(0, 1)) {
                        $a = false;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'elseVarReassignedInBranchAndNoReference' => [
                'code' => '<?php
                    $a = true;

                    if (rand(0, 1)) {
                        // do nothing
                    } else {
                        $a = false;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'switchVarReassignedInBranch' => [
                'code' => '<?php
                    $a = false;

                    switch (rand(0, 2)) {
                        case 0:
                            $a = true;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'switchVarReassignedInBranchWithDefault' => [
                'code' => '<?php
                    $a = false;

                    switch (rand(0, 2)) {
                        case 0:
                            $a = true;
                            break;

                        default:
                            $a = false;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'switchVarReassignedInAllBranches' => [
                'code' => '<?php
                    $a = false;

                    switch (rand(0, 2)) {
                        case 0:
                            $a = true;
                            break;

                        default:
                            $a = false;
                    }

                    if ($a) {
                        echo "cool";
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'unusedListVar' => [
                'code' => '<?php
                    list($a, $b) = explode(" ", "hello world");
                    echo $a;',
                'error_message' => 'UnusedVariable',
            ],
            'unusedPreForVar' => [
                'code' => '<?php
                    $i = 0;

                    for ($i = 0; $i < 10; $i++) {
                        echo $i;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'unusedIfInReturnBlock' => [
                'code' => '<?php
                    $i = rand(0, 1);

                    foreach ([1, 2, 3] as $a) {
                        if ($a % 2) {
                            $i = 7;
                            return;
                        }
                    }

                    if ($i) {}',
                'error_message' => 'UnusedVariable',
            ],
            'unusedIfVarInBranch' => [
                'code' => '<?php
                    if (rand(0, 1)) {

                    } elseif (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = "foo";
                        } else {
                            $a = "bar";
                            echo $a;
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'throwWithMessageCallAndAssignmentAndNoReference' => [
                'code' => '<?php
                    function dangerous(): string {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }

                        return "hello";
                    }

                    function callDangerous(): void {
                        $s = null;

                        try {
                            $s = dangerous();
                        } catch (Exception $e) {
                            echo $e->getMessage();
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'throwWithMessageCallAndAssignmentInCatchAndNoReference' => [
                'code' => '<?php
                    function dangerous(): string {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }

                        return "hello";
                    }

                    function callDangerous(): void {
                        $s = null;

                        try {
                            dangerous();
                        } catch (Exception $e) {
                            echo $e->getMessage();
                            $s = "hello";
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'throwWithMessageCallAndNestedAssignmentInTryAndCatchAndNoReference' => [
                'code' => '<?php
                    function dangerous(): string {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }

                        return "hello";
                    }

                    function callDangerous(): void {
                        $s = null;

                        if (rand(0, 1)) {
                            $s = "hello";
                        } else {
                            try {
                                $t = dangerous();
                            } catch (Exception $e) {
                                echo $e->getMessage();
                                $t = "hello";
                            }

                            if ($t) {
                                $s = $t;
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'throwWithReturnInOneCatchAndNoReference' => [
                'code' => '<?php
                    class E1 extends Exception {}

                    function dangerous(): void {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }
                    }

                    function callDangerous(): void {
                        try {
                            dangerous();
                            $s = true;
                        } catch (E1 $e) {
                            echo $e->getMessage();
                            $s = false;
                        } catch (Exception $e) {
                            return;
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'impureDestructorImplicit' => [
                'code' => '<?php
                    class ImpureDestructor {
                        public function __destruct() {
                            echo "destructed";
                        }
                    }

                    $object = new ImpureDestructor();',
                'error_message' => 'UnusedVariable',
            ],
            'loopTypeChangedInIfWithoutReference' => [
                'code' => '<?php
                    $a = false;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = true;
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'loopTypeChangedInIfAndContinueWithoutReference' => [
                'code' => '<?php
                    $a = false;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = true;
                            continue;
                        }

                        $a = false;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'loopReassignedInIfAndContinueWithoutReferenceAfter' => [
                'code' => '<?php
                    $a = 5;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = 7;
                            continue;
                        }

                        $a = 3;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'loopReassignedInIfAndContinueWithoutReference' => [
                'code' => '<?php
                    $a = 3;

                    echo $a;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = 5;
                            continue;
                        }

                        $a = 3;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'unusedConditionalCode' => [
                'code' => '<?php
                    $a = 5;
                    if (rand(0, 1)) {
                      $a = $a + 5;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'varDefinedInIfWithoutReference' => [
                'code' => '<?php
                    $a = 5;
                    if (rand(0, 1)) {
                        $b = "hello";
                    } else {
                        $b = "goodbye";
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'SKIPPED-byrefInForeachLoopWithoutReference' => [ // #13915
                'code' => '<?php
                    $a = [1, 2, 3];
                    foreach ($a as &$b) {
                        $b = $b + 1;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'loopSetIfNullWithBreakWithoutReference' => [
                'code' => '<?php
                    $a = null;

                    while (rand(0, 1)) {
                        if ($a !== null) {
                            $a = 4;
                            break;
                        }

                        $a = 5;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'loopSetIfNullWithBreakWithoutReference2' => [
                'code' => '<?php
                    $a = null;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = 4;
                            break;
                        }

                        $a = 5;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'loopSetIfNullWithContinueWithoutReference' => [
                'code' => '<?php
                    $a = null;

                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $a = 4;
                            continue;
                        }

                        $a = 5;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'mixedVariableOverwrittenInADoWhileWithoutReference' => [
                'code' => '<?php
                    /** @psalm-suppress MixedAssignment, MixedArgument */
                    function f(array $a): void {
                        $x = $a[0];
                        do {
                            $x = $a[1];
                        } while (rand(0, 1));
                        echo $x;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'doWhileOverwrittenBeforeContinueWithoutReference' => [
                'code' => '<?php
                    $a = 5;
                    do {
                        $a = rand(0, 1);
                        if ($a) {
                            continue;
                        }
                        echo "";
                    } while (rand(0, 1));
                    echo $a;',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:21',
            ],
            'doWhileOverwrittenBeforeABreakAndABodyThatThrows' => [
                'code' => '<?php
                    $a = 5;
                    do {
                        if (rand(0, 1)) {
                            $a = 6;
                            break;
                        }
                        throw new Exception();
                    } while (rand(0, 1));
                    echo $a;',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:21',
            ],
            'loopAssignmentAfterReferenceWithBreak' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        echo $a;
                        $a = 1;
                        break;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'loopAssignmentAfterReferenceWithBreakInIf' => [
                'code' => '<?php
                    $a = 0;
                    while (rand(0, 1)) {
                        echo $a;

                        if (rand(0, 1)) {
                            $a = 1;
                            break;
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'switchVarConditionalAssignmentWithoutReference' => [
                'code' => '<?php
                    switch (rand(0, 4)) {
                        case 0:
                            if (rand(0, 1)) {
                                $a = 0;
                                break;
                            }

                        default:
                            $a = 1;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'switchInIf' => [
                'code' => '<?php
                    $a = 0;

                    if (rand(0, 1)) {
                        switch (rand(0, 4)) {
                            case 0:
                                $a = 3;
                                break;

                            default:
                                $a = 3;
                        }
                    } else {
                        $a = 6;
                    }

                    echo $a;',
                'error_message' => 'UnusedVariable',
            ],
            'reusedKeyVar' => [
                'code' => '<?php
                    $key = "a";
                    echo $key;

                    $arr = ["foo" => "foo.foo"];

                    foreach ($arr as $key => $v) {
                        list($key) = explode(".", $v);
                        echo $key;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedVarBeforeTryInsideForeach' => [
                'code' => '<?php
                    function foo() : void {
                        $unused = 1;

                        while (rand(0, 1)) {
                            try {} catch (\Exception $e) {}
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedVariableInsideIfLoop' => [
                'code' => '<?php
                    function foo() : void {
                        $a = 1;

                        if (rand(0, 1)) {
                            while (rand(0, 1)) {
                                $a = 2;
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedVariableInsideIfElseLoop' => [
                'code' => '<?php
                    function foo() : void {
                        $a = 1;

                        if (rand(0, 1)) {
                        } else {
                            while (rand(0, 1)) {
                                $a = 2;
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedVariableInsideIfElseifLoop' => [
                'code' => '<?php
                    function foo() : void {
                        $a = 1;

                        if (rand(0, 1)) {
                        } elseif (rand(0, 1)) {
                            while (rand(0, 1)) {
                                $a = 2;
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedVariableInsideIfLoopWithEchoInside' => [
                'code' => '<?php
                    function foo() : void {
                        $a = 1;

                        if (rand(0, 1)) {
                            while (rand(0, 1)) {
                                $a = 2;
                                echo $a;
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedVariableInsideLoopAfterAssignment' => [
                'code' => '<?php
                    function foo() : void {
                        foreach ([1, 2, 3] as $i) {
                            $i = $i;
                        }
                    }',
                'error_message' => 'UnusedForeachValue',
            ],
            'detectUnusedVariableInsideLoopAfterAssignmentWithAddition' => [
                'code' => '<?php
                    function foo() : void {
                        foreach ([1, 2, 3] as $i) {
                            $i = $i + 1;
                        }
                    }',
                'error_message' => 'UnusedForeachValue',
            ],
            'valueNotReadBeforeTheEndOfAForAssignsIt' => [
                'code' => '<?php
                    function f(): void {
                        $a = 1;
                        $b = 2;
                        for (; rand(0, 1); $a = $b) {
                            echo $a;
                            $b = rand(0, 5);
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'valueNotReadBeforeAForeachOverItemsAssignsIt' => [
                'code' => '<?php
                    function f(): void {
                        $a = 1;
                        $b = 2;
                        for (; rand(0, 1); $a = $b) {
                            echo $a;
                            foreach ([1, 2] as $x) {
                                $b = $x;
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'valueNotReadBeforeTheBodyAssignsAndCopiesIt' => [
                'code' => '<?php
                    function f(): void {
                        $a = 1;
                        $b = 2;
                        while (rand(0, 1)) {
                            echo $a;
                            $b = rand(0, 5);
                            $a = $b;
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'valueOverwrittenLaterInTheSameIteration' => [
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function wrap(array $tokens, int $width): string {
                        $line = "";
                        foreach ($tokens as $token) {
                            if (strlen($token) > $width) {
                                if ("" !== $line) {
                                    echo $line;
                                    $line = "";
                                }
                                $line = substr($token, 1);
                                continue;
                            }
                            $line .= $token;
                        }
                        return $line;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:37 - $line is never',
            ],
            'decrementOverwrittenLaterInTheSameIteration' => [
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function f(array $tokens): int {
                        $stack = [];
                        $size = 0;
                        foreach ($tokens as $token) {
                            if ($size > 0 && $stack[$size - 1] === $token) {
                                array_pop($stack);
                                --$size;
                            }
                            $size = array_push($stack, $token);
                        }
                        return $size;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:35 - $size is never',
            ],
            'valueOverwrittenOnEveryPathOfTheSameIteration' => [
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function f(array $tokens): void {
                        $last = "";
                        foreach ($tokens as $token) {
                            echo $last;
                            $last = "a";
                            if ($token === "b") {
                                $last = "c";
                            } else {
                                $last = $token;
                            }
                        }
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - $last is never',
            ],
            'detectUnusedVariableInsideLoopCalledInFunction' => [
                'code' => '<?php
                    function foo(int $s) : int {
                        return $s;
                    }

                    function bar() : void {
                        foreach ([1, 2, 3] as $i) {
                            $i = foo($i);
                        }
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedVariableReassignedInIfFollowedByTryInsideForLoop' => [
                'code' => '<?php
                    $user_id = 0;
                    $user = null;

                    if (rand(0, 1)) {
                        $user_id = rand(0, 1);
                        $user = $user_id;
                    }

                    if ($user !== null && $user !== 0) {
                        $a = 0;
                        for ($i = 1; $i <= 10; $i++) {
                            $a += $i;
                            try {} catch (\Exception $e) {}
                        }
                        echo $i;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedVariableReassignedInIfFollowedByTryInsideForeachLoop' => [
                'code' => '<?php
                    $user_id = 0;
                    $user = null;

                    if (rand(0, 1)) {
                        $user_id = rand(0, 1);
                        $user = $user_id;
                    }

                    if ($user !== null && $user !== 0) {
                        $a = 0;
                        foreach ([1, 2, 3] as $i) {
                            $a += $i;
                            try {} catch (\Exception $e) {}
                        }
                        echo $i;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUselessArrayAssignment' => [
                'code' => '<?php
                    function foo() : void {
                        $a = [];
                        $a[0] = 1;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectUnusedSecondAssignmentBeforeTry' => [
                'code' => '<?php
                    $a = [1, 2, 3];
                    echo($a[0]);
                    $a = [4, 5, 6];

                    try {
                      // something
                    } catch (\Throwable $t) {
                      // something else
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'detectRedundancyAfterLoopWithContinue' => [
                'code' => '<?php
                    $gap = null;

                    foreach ([1, 2, 3] as $_) {
                        if (rand(0, 1)) {
                            continue;
                        }

                        $gap = "asa";
                        throw new \Exception($gap);
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'setInLoopThatsAlwaysEnteredButNotReferenced' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<int> $a
                     */
                    function getLastNum(array $a): int {
                        foreach ($a as $num) {
                            $last = $num;
                        }
                        return 4;
                    }',
                'error_message' => 'UnusedForeachValue',
            ],
            'conditionalForeachWithUnusedValue' => [
                'code' => '<?php
                    if (rand(0, 1) > 0) {
                        foreach ([1, 2, 3] as $val) {}
                    }
                ',
                'error_message' => 'UnusedForeachValue',
            ],
            'doubleForeachWithInnerUnusedValue' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<list<int>> $arr
                     * @return list<int>
                     */
                    function f(array $arr): array {
                        foreach ($arr as $elt) {
                            foreach ($elt as $subelt) {}
                        }
                        return $elt;
                    }
                ',
                'error_message' => 'UnusedForeachValue',
            ],
            'defineInBothBranchesOfConditional' => [
                'code' => '<?php
                    $i = null;

                    if (($i = rand(0, 5)) || ($i = rand(0, 3))) {
                        echo $i;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'knownVarType' => [
                'code' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @var string */
                    $a = foo();

                    echo $a;',
                'error_message' => 'UnnecessaryVarAnnotation',
            ],
            'knownVarTypeWithName' => [
                'code' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @var string $a */
                    $a = foo();

                    echo $a;',
                'error_message' => 'UnnecessaryVarAnnotation',
            ],
            'knownForeachVarType' => [
                'code' => '<?php
                    /** @return string[] */
                    function foo() : array {
                        return ["hello"];
                    }

                    /** @var string $s */
                    foreach (foo() as $s) {
                        echo $s;
                    }',
                'error_message' => 'UnnecessaryVarAnnotation',
            ],
            'unnecessaryVarOnOtherVariableOfDestructuringForeach' => [
                'code' => '<?php
                    /** @param list<array{a: int}> $rows */
                    function r2(array $rows, string $b): void {
                        /** @var string $b */
                        foreach ($rows as ["a" => $a]) {
                            echo $a . $b;
                        }
                    }',
                'error_message' => 'UnnecessaryVarAnnotation',
            ],
            'unnecessaryVarOnAVariableDestructuredByKey' => [
                'code' => '<?php
                    /** @param array{a: string} $row */
                    function f(array $row): void {
                        /** @var string $a */
                        ["a" => $a] = $row;
                        echo $a;
                    }',
                'error_message' => 'UnnecessaryVarAnnotation',
            ],
            'unnecessaryVarOnAVariableAForeachDestructuresByKey' => [
                'code' => '<?php
                    /** @param list<array{a: string}> $rows */
                    function f(array $rows): void {
                        /** @var string $a */
                        foreach ($rows as ["a" => $a]) {
                            echo $a;
                        }
                    }',
                'error_message' => 'UnnecessaryVarAnnotation',
            ],
            'unnecessaryVarOnOtherVariableOfDestructuringAssignment' => [
                'code' => '<?php
                    /** @param array{a: int} $arr */
                    function f(array $arr, string $b): void {
                        /** @var string $b */
                        [\'a\' => $a] = $arr;
                        echo $a . $b;
                    }',
                'error_message' => 'UnnecessaryVarAnnotation',
            ],
            'arrowFunctionUnusedParamAfterExtract' => [
                'code' => '<?php
                    function f(array $values): Closure {
                        extract($values);

                        return fn(int $unused): int => 1;
                    }',
                'error_message' => 'UnusedClosureParam',
            ],
            'variableHiddenByAParamOfAnArrowFunction' => [
                'code' => '<?php
                    function f(): int {
                        $x = 1;
                        $f = fn(int $x): int => $x;

                        return $f(2);
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'variableHiddenByAParamOfAClosureInAnArrowFunction' => [
                'code' => '<?php
                    function f(): Closure {
                        $x = 1;

                        return fn(): Closure => function (int $x): int {
                            return $x;
                        };
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'variableHiddenByAParamOfAnArrowFunctionInAnArrowFunction' => [
                'code' => '<?php
                    function f(): Closure {
                        $x = 1;

                        return fn(): Closure => fn(int $x): int => $x;
                    }',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'arrowFunctionUnusedVariable' => [
                'code' => '<?php
                    function f(callable $c): void {
                        $c(22);
                    }

                    f(
                        fn(int $p)
                            =>
                            ++$p
                    );',
                'error_message' => 'UnusedVariable',
            ],
            'arrowFunctionUnusedParam' => [
                'code' => '<?php
                    function f(callable $c): void {
                        $c(22);
                    }

                    f(
                        fn(int $p)
                            =>
                            0
                    );',
                'error_message' => 'UnusedClosureParam',
            ],
            'unusedFunctionParamWithDefault' => [
                'code' => '<?php
                    function foo(bool $b = false) : void {}',
                'error_message' => 'UnusedParam',
            ],
            'arrayMapClosureWithParamTypeNoUse' => [
                'code' => '<?php
                    $a = [1, 2, 3];

                    $b = array_map(
                        function(int $i) {
                            return rand(0, 5);
                        },
                        $a
                    );

                    foreach ($b as $c) {
                        echo $c;
                    }',
                'error_message' => 'UnusedClosureParam',
            ],
            'noUseOfInstantArrayAssignment' => [
                'code' => '<?php
                    function foo() : void {
                        $arr["foo"] = 1;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'expectsNonNullAndPassedPossiblyNull' => [
                'code' => '<?php
                    /**
                     * @param mixed|null $mixed_or_null
                     */
                    function foo($mixed_or_null): Exception {
                        /**
                         * @psalm-suppress MixedArgument
                         */
                        return new Exception($mixed_or_null);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'useArrayAssignmentNeverUsed' => [
                'code' => '<?php
                    $data = [];

                    return function () use ($data) {
                        $data[] = 1;
                    };',
                'error_message' => 'UnusedVariable',
            ],
            'warnAboutOriginalBadArray' => [
                'code' => '<?php
                    function takesArray(array $arr) : void {
                        foreach ($arr as $a) {}
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:42 - Unable to determine the type that $a is being assigned to. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:2:47',
            ],
            'warnAboutOriginalBadArrayReachedThroughTwoVariables' => [
                'code' => '<?php
                    function takesArray(array $arr) : void {
                        $b = $arr;
                        $c = $arr;
                        $d = rand(0, 1) ? $b : $c;
                        foreach ($d as $a) {}
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:40 - Unable to determine the type that $a is being assigned to. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:2:47',
            ],
            'warnAboutOriginalBadFunctionCall' => [
                'code' => '<?php
                    function makeArray() : array {
                        return ["hello"];
                    }

                    $arr = makeArray();

                    foreach ($arr as $a) {
                        echo $a;
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:38 - Unable to determine the type that $a is being assigned to. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:2:44',
            ],
            'warnAboutOriginalBadStaticCall' => [
                'code' => '<?php
                    class A {
                        public static function makeArray() : array {
                            return ["hello"];
                        }
                    }

                    $arr = A::makeArray();

                    foreach ($arr as $a) {
                        echo $a;
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:38 - Unable to determine the type that $a is being assigned to. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:3:62',
            ],
            'warnAboutOriginalBadInstanceCall' => [
                'code' => '<?php
                    class A {
                        public function makeArray() : array {
                            return ["hello"];
                        }
                    }

                    $arr = (new A)->makeArray();

                    foreach ($arr as $a) {
                        echo $a;
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:38 - Unable to determine the type that $a is being assigned to. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:3:55',
            ],
            'warnAboutDocblockReturnType' => [
                'code' => '<?php
                    /** @return array[] */
                    function makeArray() : array {
                        return [["hello"]];
                    }

                    $arr = makeArray();

                    foreach ($arr as $some_arr) {
                        foreach ($some_arr as $a) {
                            echo $a;
                        }
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:47 - Unable to determine the type that $a is being assigned to. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
            ],
            'warnAboutMixedArgument' => [
                'code' => '<?php
                    function makeArray() : array {
                        return ["hello"];
                    }

                    $arr = makeArray();

                    /** @psalm-suppress MixedAssignment */
                    foreach ($arr as $a) {
                        echo $a;
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30 - Argument 1 of echo cannot be mixed, expecting string. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:2:44',
            ],
            'warnAboutMixedMethodCall' => [
                'code' => '<?php
                    function makeArray() : array {
                        return ["hello"];
                    }

                    $arr = makeArray();

                    /** @psalm-suppress MixedAssignment */
                    foreach ($arr as $a) {
                        $a->foo();
                    }',
                'error_message' => 'MixedMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29 - Cannot determine the type of $a when calling method foo. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:2:44',
            ],
            'warnAboutMixedReturnStatement' => [
                'code' => '<?php
                    function makeArray() : array {
                        return ["hello"];
                    }

                    function foo() : string {
                        $arr = makeArray();

                        /** @psalm-suppress MixedAssignment */
                        foreach ($arr as $a) {
                            return $a;
                        }

                        return "";
                    }',
                'error_message' => 'MixedReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36 - Could not infer a return type. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:2:44',
            ],
            'warnAboutIterableKeySource' => [
                'code' => '<?php
                    function foo(iterable $arr) : void {
                        foreach ($arr as $key => $_) {}
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:42 - Unable to determine the type that $key is being assigned to. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:2:43',
            ],
            'warnAboutMixedKeySource' => [
                'code' => '<?php
                    /** @param mixed $arr */
                    function foo($arr) : void {
                        foreach ($arr as $key => $_) {}
                    }',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:42 - Unable to determine the type that $key is being assigned to. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:3:34',
            ],
            'warnAboutMixedArgumentTypeCoercionSource' => [
                'code' => '<?php
                    /** @param array<string> $arr */
                    function takesArrayOfString(array $arr) : void {
                        foreach ($arr as $a) {
                            echo $a;
                        }
                    }

                    /** @param mixed $a */
                    function takesArray($a) : void {
                        $arr = [$a];
                        takesArrayOfString($arr);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:44 - Argument 1 of takesArrayOfString expects array<array-key, string>, but parent type list{mixed} provided. Consider improving the type at src' . DIRECTORY_SEPARATOR . 'somefile.php:10:41',
            ],
            'warnAboutUnusedVariableInTryReassignedInCatch' => [
                'code' => '<?php
                    $step = 0;
                    try {
                        $step = 1;
                        $step = 2;
                    } catch (Throwable $_) {
                        $step = 3;
                        echo $step;
                    }
                ',
                'error_message' => 'UnusedVariable',
            ],
            'warnAboutUnusedVariableInTryReassignedInFinally' => [
                'code' => '<?php
                    $step = 0;
                    try {
                        $step = 1;
                        $step = 2;
                    } finally {
                        $step = 3;
                        echo $step;
                    }
                ',
                'error_message' => 'UnusedVariable',
            ],
            'warnAboutVariableUsedInNestedTryNotUsedInOuterTry' => [
                'code' => '<?php
                    try {
                        $step = 1; // Unused
                        $step = 2;
                        try {
                            $step = 3;
                            $step = 4;
                        } finally {
                            echo $step;
                        }
                    } finally {
                    }
                ',
                'error_message' => 'UnusedVariable',
            ],
            'referenceReassignmentUnusedVariable' => [
                'code' => '<?php
                    $a = $b = 1;
                    $c = &$a;
                    $c = &$b;
                    $c = 2;

                    echo $a + $b + $c;
                ',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - $c',
            ],
            'referenceAssignmentIsNotUsed' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                ',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:21 - $a',
            ],
            'unusedReferenceToPreviouslyUsedVariable' => [
                'code' => '<?php
                    $a = 1;
                    echo $a;
                    $b = &$a;
                ',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:21 - $b',
            ],
            'SKIPPED-unusedReferenceToSubsequentlyUsedVariable' => [ // #13916
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    echo $a;
                ',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - $b',
            ],
            'unusedReferenceInForeach' => [
                'code' => '<?php
                    foreach ([1, 2, 3] as &$var) {
                    }
                ',
                'error_message' => 'UnusedForeachValue',
            ],
            'SKIPPED-unusedReferenceInDestructuredForeach' => [ // #13914
                'code' => '<?php
                    foreach ([[1, 2], [3, 4]] as [&$var, $_]) {
                    }
                ',
                'error_message' => 'UnusedForeachValue',
            ],
            'unusedReturnByReference' => [
                'code' => '<?php
                    function &foo(): int
                    {
                        /** @var ?int */
                        static $i;
                        if ($i === null) {
                            $i = 0;
                        }
                        return $i;
                    }

                    $bar = foo();
                ',
                'error_message' => 'UnusedVariable',
            ],
            'unusedPassByReference' => [
                'code' => '<?php
                    function foo(int &$arg): int
                    {
                        return 0;
                    }
                ',
                'error_message' => 'UnusedParam',
            ],
            'SKIPPED-unusedGlobalVariable' => [ // #13917
                'code' => '<?php
                    $a = 0;
                    function foo(): void
                    {
                        global $a;
                    }
                ',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:21 - $a',
            ],
            'unusedUndeclaredGlobalVariable' => [
                'code' => '<?php
                    function foo(): void
                    {
                        global $a;
                    }
                ',
                'error_message' => 'UnusedVariable',
            ],
            'undefinedVariableNamingAGlobal' => [
                'code' => '<?php
                    function bind(): void {
                        global $$missing;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:33 - Cannot find referenced variable $missing',
            ],
            'unusedLocalVariableNamedLikeAGlobal' => [
                'code' => '<?php
                    $a = "hello";
                    function example(): void {
                        global $a;
                        echo $a;
                    }
                    function other(): void {
                        $a = "hello";
                    }
                    example();
                    other();
                ',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25',
            ],
            'reportWillReportFloatAsItIsAfterRequiredParameterAndUnused' => [
                'code' => '<?php

                /** @param callable(string,int,bool,mixed,float): void $callable */
                function takesCallable(callable $callable): void
                {
                    /** @var mixed $mixed */
                    $mixed = null;
                    $callable("foo", 0, true, $mixed, 0.0);
                }

                takesCallable(
                    static function (string $foo, int $bar, $float) {
                        if ($bar === 0) {
                            throw new RuntimeException();
                        }
                    }
                );',
                'error_message' => 'Param float is never referenced in this method',
            ],
            'pipeIntoPureFunctionIsUnused' => [
                'code' => '<?php
                    function f(string $s): void {
                        $s |> strlen(...);
                    }',
                'error_message' => 'UnusedFunctionCall',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'pureCallResultPropertyAssignment' => [
                'code' => '<?php
                    class Counter {
                        public int $n = 0;
                    }

                    /**
                     * @psalm-pure
                     */
                    function same(Counter $c): Counter {
                        return $c;
                    }

                    /**
                     * @psalm-pure
                     */
                    function viaCall(Counter $c): int {
                        return same($c)->n = 3;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'pureCallResultPropertyIncrement' => [
                'code' => '<?php
                    class Counter {
                        public int $n = 0;
                    }

                    /**
                     * @psalm-pure
                     */
                    function same(Counter $c): Counter {
                        return $c;
                    }

                    /**
                     * @psalm-capabilities read-props
                     */
                    function viaCall(Counter $c): int {
                        same($c)->n++;

                        return $c->n;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'pureCallResultArrayPush' => [
                'code' => '<?php
                    class Counter {
                        /** @var list<int> */
                        public array $l = [];
                    }

                    /**
                     * @psalm-pure
                     */
                    function same(Counter $c): Counter {
                        return $c;
                    }

                    /**
                     * @psalm-capabilities read-props
                     */
                    function viaCall(Counter $c): int {
                        same($c)->l[] = 3;

                        return 0;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'pureCallResultExternalMutationFreeMethod' => [
                'code' => '<?php
                    class Counter {
                        public int $n = 0;

                        /**
                         * @psalm-external-mutation-free
                         */
                        public function inc(): void {
                            $this->n++;
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function same(Counter $c): Counter {
                        return $c;
                    }

                    /**
                     * @psalm-pure
                     */
                    function viaCall(Counter $c): int {
                        same($c)->inc();

                        return 0;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'pureCallResultByRefArgument' => [
                'code' => '<?php
                    final class Counter {
                        /** @var list<int> */
                        public array $l = [];
                    }
                    /** @psalm-pure */
                    function same(Counter $c): Counter { return $c; }
                    /** @psalm-capabilities read-props */
                    function viaCall(Counter $c): bool { return sort(same($c)->l); }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'mutationFreeMethodResultExternalMutationFreeMethod' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;
                        /** @psalm-capabilities read-props|write-this-props */
                        public function inc(): void { $this->n++; }
                    }
                    final class Helper {
                        /** @psalm-capabilities read-props */
                        public function sm(Counter $c): Counter { return $c; }
                    }
                    /** @psalm-capabilities read-props */
                    function viaCall(Helper $f, Counter $c): int { $f->sm($c)->inc(); return 0; }',
                'error_message' => 'ImpureMethodCall',
            ],
            'unusedVariableInPropertyHook' => [
                'code' => '<?php
                    final class Foo {
                        public string $name {
                            set {
                                $unused = 5;
                                $this->name = $value;
                            }
                        }
                        public function __construct() { $this->name = "a"; }
                    }',
                'error_message' => 'UnusedVariable',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writeAfterLoopToVariableBoundToItemsOfArrayAssignedSinceIsUnused' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): array {
                        $x = 1;
                        $out = [];
                        foreach ($keys as $k) {
                            $out[$k] = &$x;
                        }
                        $out = ["a" => 5];
                        $x = "z";
                        return $out;
                    }
                ',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25',
            ],
            'variablesAChainedAssignmentAssignsAreUnusedWhenNeverRead' => [
                'code' => '<?php
                    function f(): void {
                        $x = 1;
                        $a = $b = $x;
                        echo $b;
                    }',
                'error_message' => 'UnusedVariable',
            ],
        ];
    }
}
