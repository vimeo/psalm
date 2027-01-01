<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class ScopeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testPsalmScopeThisWithoutAClassInAFileThatIsOnlyScanned(): void
    {
        $this->addFile('scanned.php', '<?php
            /** @psalm-scope-this */
            echo 1;');
        $this->addFile('somefile.php', '<?php
            echo 1;');

        $this->analyzeFile('somefile.php', new Context());

        $this->addToAssertionCount(1);
    }

    public function testPsalmScopeThisWithAnEmptyClassNameInAFileThatIsOnlyScanned(): void
    {
        $this->addFile('scanned.php', '<?php
            /** @psalm-scope-this \ */
            echo 1;');
        $this->addFile('somefile.php', '<?php
            echo 1;');

        $this->analyzeFile('somefile.php', new Context());

        $this->addToAssertionCount(1);
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerVarThisOfAClassThatDoesNotExist')]
    public function testVarThisOfAClassThatDoesNotExist(string $type, string $statement, array $expected_issues): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface Known {
                    public function known(): void;
                }

                final class Page {
                    public function render(): void {
                        /** @var ' . $type . ' $this */
                        ' . $statement . '
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            $expected_issues,
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerVarThisOfAClassThatDoesNotExist(): iterable
    {
        $reported = ['UndefinedDocblockClass:8', 'UndefinedDocblockClass:9'];

        yield 'methodCall' => ['UnknownTemplate', '$this->header();', $reported];
        yield 'callOfAMethodNamedByAVariable' => ['UnknownTemplate', '$name = "header"; $this->$name();', $reported];
        yield 'arrayAccess' => ['UnknownTemplate', '$this["header"] = 1;', $reported];
        yield 'methodCallOnAUnion' => ['Known|UnknownTemplate', '$this->known();', $reported];
        yield 'methodCallOnAnIntersection' => ['UnknownTemplate&Known', '$this->known();', $reported];
        yield 'methodCallOnAKnownClass' => ['Known', '$this->known();', []];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'variableAssignedInEveryBranchOfAnElseifChainMatchingEveryValueIsDefined' => [
                'code' => '<?php
                    foreach ([\'key1\' => \'v1\', \'key2\' => \'v2\'] as $k => $_) {
                        if ($k === \'key1\') {
                            $result = \'a\';
                        } else if ($k === \'key2\') {
                            $result = \'b\';
                        }
                        echo $result;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'variableAfterAnElseifChainMatchingEveryValueHasOnlyTheTypesOfItsBranches' => [
                'code' => '<?php
                    $i = rand(-5, 5);
                    $x = 0;
                    if ($i > 0) {
                        $x = 1;
                    } elseif ($i <= 0) {
                        $x = 2;
                    }',
                'assertions' => [
                    '$x===' => '1|2',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'variableAssignedInTheBranchesOfAnElseifChainMatchingEveryValueThatDoNotLeaveIsDefined' => [
                'code' => '<?php
                    function f(bool $b): int {
                        if ($b === true) {
                            $v = 1;
                        } elseif ($b === false) {
                            return 0;
                        }

                        return $v;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'variableUnsetInABranchThatDoesNotReachTheCodeAfterIsDefined' => [
                'code' => '<?php
                    function reassigned(bool $c): int {
                        $x = 1;

                        if ($c) {
                            unset($x);
                            $x = 2;
                        }

                        return $x;
                    }

                    function returns(bool $c): int {
                        $x = 1;

                        if ($c) {
                            unset($x);

                            return 0;
                        }

                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'variableUnsetInABranchCanBeTestedWithIssetAndCoalesceAfterIt' => [
                'code' => '<?php
                    function viaIsset(bool $c): int {
                        $x = 1;

                        if ($c) {
                            unset($x);
                        }

                        return isset($x) ? $x : 0;
                    }

                    function viaCoalesce(bool $c): int {
                        $x = 1;

                        if ($c) {
                            unset($x);
                        }

                        return $x ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newVarInIf' => [
                'code' => '<?php
                    if (rand(0,100) === 10) {
                        $badge = "hello";
                    }
                    else {
                        $badge = "goodbye";
                    }

                    echo $badge;',
            ],
            'newVarInIfWithElseReturn' => [
                'code' => '<?php
                    if (rand(0,100) === 10) {
                        $badge = "hello";
                    }
                    else {
                        throw new \Exception();
                    }

                    echo $badge;',
            ],
            'passByRefInVarWithBoolean' => [
                'code' => '<?php
                    $a = preg_match("/bad/", "badger", $matches) > 0;
                    if ($a) {
                        echo $matches[1];
                    }',
            ],
            'functionExists' => [
                'code' => '<?php
                    if (rand(0,1) && function_exists("flabble")) {
                        flabble();
                    }',
            ],
            'nestedPropertyFetchInElseif' => [
                'code' => '<?php
                    class A {
                        /** @var A|null */
                        public $foo;

                        public function __toString(): string {
                            return "boop";
                        }
                    }

                    $a = rand(0, 10) === 5 ? new A() : null;

                    if (rand(0, 1)) {

                    } elseif ($a && $a->foo) {
                        echo $a;
                    }',
            ],
            'globalReturn' => [
                'code' => '<?php
                    $foo = "foo";

                    function a(): string {
                        global $foo;

                        return $foo;
                    }',
            ],
            'globalReturnWithAnnotation' => [
                'code' => '<?php
                    /**
                     * @global string $foo
                     */
                    function a(): string {
                        global $foo;

                        return $foo;
                    }',
            ],
            'globalNonEmptyMixedKeepsUnboundPathTypeAfterCall' => [
                'code' => '<?php
                    function bind_x(): void { global $x; }
                    /** @global non-empty-mixed $x */
                    function run(bool $c): int {
                        global $x;
                        if ($c) {
                            unset($x);
                            $x = 0;
                        }
                        bind_x();
                        if (!$x) {
                            return 1;
                        }
                        return 2;
                    }',
            ],
            'globalDeclaredTypeAfterMethodCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    class Q {
                        /** @global Db $db */
                        public function run(): string {
                            global $db;
                            $this->parse();
                            return $db->prepare("x");
                        }
                        /** @global Db $db */
                        private function parse(): void {
                            global $db;
                            $db->prepare("y");
                        }
                    }',
            ],
            'globalDeclaredTypeAfterFunctionCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function bind_db(): void { global $db; }
                    /** @global Db $db */
                    function run(): string {
                        global $db;
                        bind_db();
                        return $db->prepare("x");
                    }',
            ],
            'globalDeclaredTypeAfterStaticMethodCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    class Binder { public static function bind(): void { global $db; } }
                    /** @global Db $db */
                    function run(): string {
                        global $db;
                        Binder::bind();
                        return $db->prepare("x");
                    }',
            ],
            'globalWrittenByAStaticMethodCalledThroughAClassAlias' => [
                'code' => '<?php
                    class A {
                        public static function f(): void {
                            $GLOBALS["g"] = "x";
                        }
                    }
                    class_alias(A::class, "B");

                    function viaName(): void {
                        A::f();
                    }

                    function viaAlias(): void {
                        B::f();
                    }

                    $g = 1;
                    viaName();
                    $after_name = $g;

                    $g = 1;
                    viaAlias();
                    $after_alias = $g;',
                'assertions' => [
                    '$after_name===' => 'mixed',
                    '$after_alias===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'globalDeclaredTypeAfterTransitiveCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function bind_db(): void { global $db; }
                    function outer(): void { bind_db(); }
                    /** @global Db $db */
                    function run(): string {
                        global $db;
                        outer();
                        return $db->prepare("x");
                    }',
            ],
            'globalInlineVarTypeAfterCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function bind_db(): void { global $db; }
                    function run(): string {
                        /** @var Db $db */
                        global $db;
                        bind_db();
                        return $db->prepare("x");
                    }',
            ],
            'globalTypeOfTheFileScopeMayBeWrittenByACall' => [
                'code' => '<?php
                    final class Db { public function prepare(string $q): string { return $q; } }
                    $connection = null;
                    $cache = [];
                    $debug = false;
                    $handle = false;
                    $config = ["level" => 0];
                    $db = new Db();
                    function init(): void {
                        global $connection, $cache, $debug, $config, $db;
                        $connection = "open";
                        $cache = ["a" => 1];
                        $debug = true;
                        $config["level"] = 1;
                        $db->prepare("x");
                    }
                    function connect(): void { global $handle; $handle = new Db(); }
                    /** @return Db|false */
                    function getHandle() {
                        global $handle;
                        connect();
                        return $handle instanceof Db ? $handle : false;
                    }
                    function run(): string {
                        global $connection, $cache, $debug, $config, $db;
                        init();
                        if ($connection !== null) { echo "open"; }
                        if ($cache !== []) { echo "cached"; }
                        if ($debug) { echo "debug"; }
                        if ($config["level"] === 1) { echo "level"; }
                        return $db->prepare("y");
                    }
                    run();',
            ],
            'globalForgetsWhatWasKnownOfTheVariableItReplaces' => [
                'code' => '<?php
                    final class A { public int $b = 0; }
                    /** @global A $a */
                    function property(A $a): void {
                        $a->b = 1;
                        global $a;
                        if ($a->b === 2) { echo "2"; }
                    }
                    /** @global array{x: int} $c */
                    function item(): void {
                        $c = ["x" => 1];
                        if ($c["x"] === rand(0, 1)) {
                            global $c;
                            if ($c["x"] === 2) { echo "2"; }
                        }
                    }
                    /** @global string $s */
                    function condition(string $s, int $o): void {
                        if ($s === "a" || $o === 1) {
                            global $s;
                            if ($s !== "a") {
                                if ($o !== 1) { echo "neither"; }
                            }
                        }
                    }',
            ],
            'staticForgetsWhatWasKnownOfTheVariableItReplaces' => [
                'code' => '<?php
                    final class A { public int $b = 0; }
                    function property(A $a): void {
                        $a->b = 1;
                        /** @var A $a */
                        static $a;
                        if ($a->b === 2) { echo "2"; }
                    }
                    function condition(string $s, int $o): void {
                        if ($s === "a" || $o === 1) {
                            /** @var string $s */
                            static $s = "";
                            if ($s !== "a") {
                                if ($o !== 1) { echo "neither"; }
                            }
                        }
                    }',
            ],
            'globalBoundTwiceKeepsWhatIsKnown' => [
                'code' => '<?php
                    final class A { public ?string $p = null; }
                    /** @global A $a */
                    function again(): int {
                        global $a;
                        if ($a->p === null) { return 0; }
                        global $a;
                        return strlen($a->p);
                    }
                    /** @global A $a */
                    function inALoop(int $i): int {
                        global $a;
                        if ($a->p === null) { return 0; }
                        $length = 0;
                        while ($i--) {
                            global $a;
                            $length += strlen($a->p);
                        }
                        return $length;
                    }
                    /** @global A $a */
                    function inABranch(bool $b): int {
                        global $a;
                        if ($a->p === null) { return 0; }
                        if ($b) {
                            global $a;
                        }
                        return strlen($a->p);
                    }',
            ],
            'globalInAClosureIsNotTheVariableOfTheFunctionAroundIt' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function f(): int {
                        $x = "local";
                        $g = function (): bool {
                            global $x;
                            return $x === 1;
                        };
                        $x = "other";
                        return $g() ? 1 : strlen($x);
                    }',
            ],
            'globalInAClosureHasTheTypeTheFunctionAroundItBindsItWith' => [
                'code' => '<?php
                    final class Db { public function prepare(string $q): string { return $q; } }
                    $file_db = new Db();
                    /** @global Db $db */
                    function f(): string {
                        global $db, $file_db;
                        /** @var Db $var_db */
                        global $var_db;
                        $g = function (): string {
                            global $db, $file_db, $var_db;
                            $h = function (): string {
                                global $db;
                                return $db->prepare("h");
                            };
                            return $h() . $db->prepare("a") . $file_db->prepare("b") . $var_db->prepare("c");
                        };
                        return $g();
                    }',
            ],
            'globalInAClosureKeepsTheLiteralsTheFunctionAroundItDeclares' => [
                'code' => '<?php
                    /** @global false $flag */
                    function f(): void {
                        global $flag;
                        /** @var "asc"|"desc" $order */
                        global $order;
                        $g = function (): void {
                            global $flag, $order;
                            /** @psalm-check-type-exact $flag = false */;
                            /** @psalm-check-type-exact $order = "asc"|"desc" */;
                        };
                        $g();
                    }',
            ],
            'globalMayHoldAnotherValueThanTheOneTheFileNarrowedItTo' => [
                'code' => '<?php
                    /** @return "a"|"b" */
                    function letter(): string { return rand(0, 1) ? "a" : "b"; }

                    $letter = letter();
                    if ($letter === "b") {
                        exit(1);
                    }

                    function write(): void {
                        global $letter;
                        $letter = "b";
                    }

                    function atStart(): void {
                        global $letter;
                        if ($letter === "b") { echo "b"; }
                    }

                    function afterCall(): void {
                        global $letter;
                        write();
                        if ($letter === "b") { echo "b"; }
                    }

                    write();
                    atStart();
                    afterCall();',
            ],
            'globalInAClosureCapturingItByReference' => [
                'code' => '<?php
                    function f(): void {
                        global $value;
                        $g = function () use (&$value): void {
                            global $value;
                            $value = 1;
                        };
                        $g();
                    }',
            ],
            'globalBoundAgainOnceReplaced' => [
                'code' => '<?php
                    /** @global string $s */
                    function f(bool $b): string {
                        global $s;
                        if ($b) {
                            unset($s);
                            $s = 1;
                        }
                        global $s;
                        return $s;
                    }
                    /** @global int $x */
                    function inALoop(string $x, int $i): int {
                        $sum = strlen($x);
                        while ($i--) {
                            global $x;
                            $sum += $x;
                        }
                        return $sum;
                    }
                    /** @global int $x */
                    function throughGlobals(): int {
                        $x = &$GLOBALS["x"];
                        global $x;
                        return $x;
                    }',
            ],
            'staticAfterExtract' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function f(array $a, string $s): int {
                        extract($a);
                        /** @var int $s */
                        static $s = 0;
                        $s++;
                        $f = function () use ($s): int { return $s; };
                        return $f();
                    }',
            ],
            'globalKeepsWhatIsKnownOfOtherVariables' => [
                'code' => '<?php
                    /** @global string $s */
                    function f(?string $s, ?string $o, ?string $p): string {
                        if ($s !== null && ($o !== null || $p !== null)) {
                            global $s;
                            return $o === null ? $p . $s : $o . $s;
                        }
                        return "";
                    }',
            ],
            'globalAtFileScopeIsTheVariableItself' => [
                'code' => '<?php
                    $a = 1;
                    $b = &$a;
                    global $a;
                    $before = $a;
                    $b = "z";
                    $after = $a;',
                'assertions' => [
                    '$before===' => '1',
                    '$after===' => "'z'",
                ],
                'ignored_issues' => ['InvalidGlobal'],
            ],
            'globalTagOfArgv' => [
                'code' => '<?php
                    /** @global non-empty-list<numeric-string> $argv */
                    function f(): void {
                        global $argv;
                        /** @psalm-check-type-exact $argv = non-empty-list<numeric-string> */;
                    }',
            ],
            'localVariableKeepsTypeAfterCallBindingSameNameGlobal' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function bind_db(): void { global $db; }
                    function run(): string {
                        $db = new Db();
                        bind_db();
                        return $db->prepare("x");
                    }',
            ],
            'byRefParamKeepsTypeAfterCallBindingSameNameGlobal' => [
                'code' => '<?php
                    function bind_state(): void { global $install_state; }
                    /** @param array{a: int} $install_state */
                    function run(array &$install_state): int {
                        bind_state();
                        return $install_state["a"];
                    }',
            ],
            'globalDeclaredTypeWinsOverWriteInCallee' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function write_db(): void { global $db; $db = 5; }
                    /** @global Db $db */
                    function run(): string {
                        global $db;
                        write_db();
                        return $db->prepare("x");
                    }',
            ],
            'globalWrittenThroughGlobalsByACallIsForgotten' => [
                'code' => '<?php
                    function increment(): void { $GLOBALS["increment"]++; }
                    function destructure(): void { [[$GLOBALS["destructured"]]] = [[5]]; }
                    function iterate(): void { foreach (["k" => 1] as $GLOBALS["key"] => $GLOBALS["value"]) {} }
                    function remove(): void { unset($GLOBALS["removed"]["k"]); }
                    function reference(): void { $r = &$GLOBALS["referenced"]; $r = 2; }
                    function match_a(): void { preg_match("/a/", "a", $GLOBALS["matches"]); }
                    $increment = 0;
                    $destructured = 0;
                    $key = 0;
                    $value = 0;
                    $removed = ["k" => 1];
                    $referenced = 1;
                    $matches = null;
                    increment();
                    destructure();
                    iterate();
                    remove();
                    reference();
                    match_a();',
                'assertions' => [
                    '$increment===' => 'mixed',
                    '$destructured===' => 'mixed',
                    '$key===' => 'mixed',
                    '$value===' => 'mixed',
                    '$removed===' => 'mixed',
                    '$referenced===' => 'mixed',
                    '$matches===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedOperand', 'MixedArrayAccess'],
            ],
            'globalReadThroughGlobalsByACallIsKept' => [
                'code' => '<?php
                    function read(): void { $local = [$GLOBALS["g"]]; $local[0] = 2; echo isset($GLOBALS["g"]); }
                    $g = 1;
                    read();',
                'assertions' => [
                    '$g===' => '1',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'globalWrittenByAClosureACalledFunctionRunsIsForgotten' => [
                'code' => '<?php
                    function write_global(): void { global $by_function; $by_function = 2; }
                    final class Writer {
                        public static function write(): void { global $by_method; $by_method = 2; }
                    }
                    function run(): void {
                        array_map(function (int $_i): void { global $by_closure; $by_closure = 2; }, [1]);
                        array_map(function (int $_i): void { write_global(); }, [1]);
                        array_map(function (int $_i): void { Writer::write(); }, [1]);
                        $assigned = function (): void { $GLOBALS["by_assigned_closure"] = 2; };
                        $assigned();
                    }
                    $by_closure = 1;
                    $by_function = 1;
                    $by_method = 1;
                    $by_assigned_closure = 1;
                    run();',
                'assertions' => [
                    '$by_closure===' => 'mixed',
                    '$by_function===' => 'mixed',
                    '$by_method===' => 'mixed',
                    '$by_assigned_closure===' => 'mixed',
                ],
            ],
            'globalWrittenByAClosureACalledFunctionOnlyReturnsIsKept' => [
                'code' => '<?php
                    function make(): Closure {
                        return function (): void { global $g; $g = 2; };
                    }
                    $g = 1;
                    make();',
                'assertions' => [
                    '$g===' => '1',
                ],
            ],
            'globalUnsetThenReassignedKeepsTypeAfterCall' => [
                'code' => '<?php
                    class Db {}
                    class Other { public function name(): string { return "o"; } }
                    function bind_db(): void { global $db; }
                    /** @global Db $db */
                    function run(): string {
                        global $db;
                        unset($db);
                        $db = new Other();
                        bind_db();
                        return $db->name();
                    }',
            ],
            'globalRebindToStaticKeepsTypeAfterCall' => [
                'code' => '<?php
                    class Db {}
                    class Other { public function name(): string { return "o"; } }
                    function bind_db(): void { global $db; }
                    /** @global Db $db */
                    function run(): string {
                        global $db;
                        static $db;
                        $db = new Other();
                        bind_db();
                        return $db->name();
                    }',
            ],
            'globalRebindByReferenceKeepsTypeAfterCall' => [
                'code' => '<?php
                    class Db {}
                    class Other { public function name(): string { return "o"; } }
                    function bind_db(): void { global $db; }
                    /** @global Db $db */
                    function run(Other $other): string {
                        global $db;
                        $db = &$other;
                        bind_db();
                        return $db->name();
                    }',
            ],
            'negateAssertionAndOther' => [
                'code' => '<?php
                    $a = rand(0, 10) ? "hello" : null;

                    if (rand(0, 10) > 1 && is_string($a)) {
                        throw new \Exception("bad");
                    }',
                'assertions' => [
                    '$a' => 'null|string',
                ],
            ],
            'repeatAssertionWithOther' => [
                'code' => '<?php
                    function getString() : string {
                        return "hello";
                    }
                    $a = rand(0, 10) ? getString() : null;

                    if (rand(0, 10) > 1 || is_string($a)) {
                        if (is_string($a)) {
                            echo strpos($a, "e");
                        }
                    }',
                'assertions' => [
                    '$a' => 'null|string',
                ],
                'ignored_issues' => ['PossiblyFalseArgument'],
            ],
            'refineOredType' => [
                'code' => '<?php
                    class A {
                        public function doThing(): void
                        {
                            if ($this instanceof B || $this instanceof C) {
                                if ($this instanceof B) {

                                }
                            }
                        }
                    }
                    class B extends A {}
                    class C extends A {}',
            ],
            'instanceOfSubtraction' => [
                'code' => '<?php
                    class Foo {}
                    class FooBar extends Foo{}
                    class FooBarBat extends FooBar{}
                    class FooMoo extends Foo{}

                    $a = new Foo();

                    if ($a instanceof FooBar && !$a instanceof FooBarBat) {

                    } elseif ($a instanceof FooMoo) {

                    }',
            ],
            'staticNullRef' => [
                'code' => '<?php
                    /** @return void */
                    function foo() {
                        static $bar = null;

                        if ($bar !== null) {
                            // do something
                        }

                        $bar = 5;
                    }',
            ],
            'suppressInvalidThis' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidScope */
                    if (!isset($this->value)) {
                        $this->value = ["x", "y"];
                        echo count($this->value) - 2;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedPropertyAssignment', 'MixedArgument', 'MixedPropertyFetch'],
            ],
            'typedStatic' => [
                'code' => '<?php
                    function a(): ?int {
                        /** @var ?int */
                        static $foo = 5;

                        if (rand(0, 1)) {
                            return $foo;
                        }

                        $foo = null;

                        return $foo;
                    }',
            ],
            'psalmScopeThisInTemplate' => [
                'code' => '<?php
                    $e = new Exception(); // necessary to trick Psalm’s scanner for test
                    /** @psalm-scope-this Exception */
                ?>
                <h1><?= $this->getMessage() ?></h1>',
            ],
            'psalmScopeThisInTemplateIsTheOnlyReferenceToTheClass' => [
                'code' => '<?php
                    /** @psalm-scope-this Psalm\Tests\LanguageServer\MockProtocolStream */
                ?>
                <h1><?php $this->write(new Psalm\Internal\LanguageServer\Message(new AdvancedJsonRpc\Notification("a"))); ?></h1>',
            ],
            'varOfAnAssignedClosureIsTheOnlyReferenceToTheClass' => [
                'code' => '<?php
                    /** @var Psalm\Tests\LanguageServer\MockProtocolStream|Closure $f */
                    $f = function (): void {};

                    function h(): void {
                        /** @var Psalm\Tests\LanguageServer\MockProtocolStream|Closure $g */
                        $g = static fn(): int => 1;
                    }',
            ],
            'psalmScopeThisOfAnAssignedClosureIsTheOnlyReferenceToTheClass' => [
                'code' => '<?php
                    /** @psalm-scope-this Psalm\Tests\LanguageServer\MockProtocolStream */
                    $f = function (): string {
                        return get_class($this);
                    };',
            ],
            'psalmScopeThisInTemplateFQCN' => [
                'code' => '<?php
                    $e = new Exception(); // necessary to trick Psalm’s scanner for test
                    /** @psalm-scope-this \Exception */
                ?>
                <h1><?= $this->getMessage() ?></h1>',
            ],
            'psalmVarThisInTemplate' => [
                'code' => '<?php
                    $e = new Exception(); // necessary to trick Psalm’s scanner for test
                    /** @var Exception $this */
                ?>
                <h1><?= $this->getMessage() ?></h1>',
            ],
            'psalmVarThisAbsoluteClassInTemplate' => [
                'code' => '<?php
                    $e = new Exception(); // necessary to trick Psalm’s scanner for test
                    /** @var \Exception $this */
                ?>
                <h1><?= $this->getMessage() ?></h1>',
            ],
            'psalmScopeWithNamespace' => [
                'code' => <<<'PHP'
                    <?php
                    namespace A {
                        class C { public function f(): void {} }
                    }
                    namespace B {
                        use A\C;
                        /** @psalm-scope-this C */
                        ?>
                        <h1><?php $this->f(); ?></h1>
                        <?php
                    }
                    PHP,
            ],
            'psalmScopeThisReachesClosure' => [
                'code' => <<<'PHP'
                    <?php
                    namespace A {
                        final class View { public function f(): void {} }
                    }
                    namespace B {
                        /** @psalm-scope-this \A\View */
                        $f = function (): void {
                            $this->f();
                        };
                    }
                    PHP,
            ],
            'psalmScopeThisReachesNestedClosures' => [
                'code' => <<<'PHP'
                    <?php
                    namespace A {
                        final class View { public function f(): int { return 1; } }
                    }
                    namespace B {
                        /** @psalm-scope-this \A\View */
                        $f = function (): \Closure {
                            return function (): void {
                                $this->f();
                            };
                        };
                        $g = fn(): int => $this->f();
                    }
                    PHP,
            ],
            'psalmVarThisInsideClosure' => [
                'code' => <<<'PHP'
                    <?php
                    namespace A {
                        final class View { public function f(): void {} }
                    }
                    namespace B {
                        $f = function (): void {
                            /** @var \A\View $this */
                            $this->f();
                        };
                    }
                    PHP,
            ],
            'psalmVarThisAccessesProtectedAndPrivateMembers' => [
                'code' => '<?php
                    class Foo {
                        protected int $bar = 1;
                        private int $secret = 2;

                        protected function baz(): int {
                            return 3;
                        }
                    }

                    /** @var Foo $this */
                    echo $this->bar + $this->secret + $this->baz();',
            ],
            'psalmVarThisOnAnAssignmentScopesTheCodeAfterIt' => [
                'code' => '<?php
                    class Foo {
                        public string $bar = "bar";

                        protected function getBar(): string {
                            return $this->bar;
                        }
                    }

                    /** @var Foo $this */
                    $this->bar = "baz";
                    echo $this->getBar();',
            ],
            'laterPsalmVarThisOutsideAClassReplacesTheScope' => [
                'code' => '<?php
                    final class Foo {
                        protected int $a = 1;
                    }

                    final class Bar {
                        protected int $b = 2;
                    }

                    /** @var Foo $this */
                    echo $this->a;

                    $f = function (): int {
                        /** @var Bar $this */
                        return $this->b;
                    };

                    /** @var Bar $this */
                    echo $this->b;',
            ],
            'psalmVarThisInAClassKeepsTheScopeOfTheClass' => [
                'code' => '<?php
                    class Foo {
                        protected int $a = 1;

                        public function f(): int {
                            /** @var static $this */
                            return $this->a;
                        }
                    }',
            ],
            'psalmVarThisOnAReturnOfAClosure' => [
                'code' => '<?php
                    class Foo {
                        protected int $bar = 1;
                    }

                    $returns = function (): int {
                        /** @var Foo $this */
                        return $this->bar;
                    };',
            ],
            'psalmVarThisOnAForeachOfAClosure' => [
                'code' => '<?php
                    class Foo {
                        protected int $bar = 1;

                        /** @return list<int> */
                        protected function items(): array {
                            return [1];
                        }
                    }

                    $loops = function (): void {
                        /** @var Foo $this */
                        foreach ($this->items() as $i) {
                            echo $i + $this->bar;
                        }
                    };',
            ],
            'globalStatementInOtherFunctionKeepsLocalType' => [
                'code' => '<?php
                    function function1(): void {
                        global $a;
                    }

                    /** @param "a" $s */
                    function takesA(string $s): void {}

                    function method1(): void {
                        $a = "a";
                        function1();
                        takesA($a);
                    }',
            ],
            'variableUnsetInABranchOfAConditionNarrowingItMayBeUnset' => [
                'code' => '<?php
                    function f(?string $a): string {
                        if ($a === null) {
                            unset($a);
                        }

                        return isset($a) ? $a : "";
                    }

                    function g(?string $a): string {
                        if ($a === null) {
                            unset($a);
                        } else {
                            echo $a;
                        }

                        $a ??= "";

                        return $a;
                    }

                    function h(?string $a): string {
                        if ($a === null) {
                            unset($a);
                            $a = "";
                        }

                        return $a;
                    }

                    function i(?string $a): string {
                        if ($a === null) {
                            unset($a);
                            return "";
                        }

                        return $a;
                    }',
            ],
            'elseAssigningTheTypeFromBeforeTheIfKeepsAllOfIt' => [
                'code' => '<?php
                    /** @return ?string */
                    function maybe() {
                        return rand(0, 1) ? "a" : null;
                    }

                    $a = maybe();
                    if ($a === null) {
                        $a = 1;
                    } else {
                        $a = maybe();
                    }

                    $b = maybe();
                    if ($b === null) {
                        $b = 1;
                    } elseif (rand(0, 1)) {
                        echo 1;
                    } else {
                        $b = maybe();
                    }

                    $c = maybe();
                    if ($c === null) {
                        $c = 1;
                    } else {
                        if (rand(0, 1)) {
                            $c = maybe();
                        }
                    }

                    $d = maybe();
                    if ($d === null) {
                        $d = 1;
                    } else {
                        $d = $d . "b";
                    }',
                'assertions' => [
                    '$a===' => '1|null|string',
                    '$b===' => '1|null|string',
                    '$c===' => '1|null|string',
                    '$d===' => '1|non-falsy-string',
                ],
            ],
            'elseifConditionAssignmentIsKeptAfterTheIf' => [
                'code' => '<?php
                    function maybe(): ?int {
                        return rand(0, 1) ? 1 : null;
                    }

                    function withElse(?int $a): void {
                        if ($a === null) {
                            return;
                        } elseif (($a = maybe()) !== null) {
                            echo 1;
                        } else {
                            echo 2;
                        }
                        /** @psalm-check-type-exact $a = int|null */
                        echo 3;
                    }

                    function withoutElse(?int $a): void {
                        if ($a === null) {
                            return;
                        } elseif (($a = maybe()) !== null) {
                            echo 1;
                        }
                        /** @psalm-check-type-exact $a = int|null */
                        echo 3;
                    }

                    function afterAnotherElseif(?int $a, bool $b): void {
                        if ($a === null) {
                            return;
                        } elseif ($b) {
                            echo 1;
                        } elseif (($a = maybe()) === 4) {
                            echo 2;
                        }
                        /** @psalm-check-type-exact $a = int|null */
                        echo 3;
                    }

                    function beforeAnotherElseif(?int $a, bool $b): void {
                        if ($a === null) {
                            return;
                        } elseif (($a = maybe()) !== null) {
                            echo 1;
                        } elseif ($b) {
                            echo 2;
                        } else {
                            return;
                        }
                        /** @psalm-check-type-exact $a = int|null */
                        echo 3;
                    }

                    function inTheElseOfAnotherIf(?int $a, bool $b): void {
                        if ($a === null) {
                            $a = 1;
                        } else {
                            if ($b) {
                                echo 1;
                            } elseif (($a = maybe()) !== null) {
                                echo 2;
                            }
                        }
                        /** @psalm-check-type-exact $a = int|null */
                        echo 3;
                    }

                    /** @param-out ?int $a */
                    function out(?int &$a): bool {
                        $a = maybe();
                        return $a === 1;
                    }

                    function leavingElseif(?int $a, bool $b): void {
                        if ($a === null) {
                            return;
                        } elseif ($b) {
                            echo 1;
                        } elseif (out($a)) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = int|null */
                        echo 3;
                    }

                    function byReference(?int $a): void {
                        if ($a === null) {
                            return;
                        } elseif (out($a) && $a !== null) {
                            echo 1;
                        } else {
                            echo 2;
                        }
                        /** @psalm-check-type-exact $a = int|null */
                        echo 3;
                    }

                    final class P {
                        public ?int $p = null;

                        public function property(): void {
                            if ($this->p === null) {
                                return;
                            } elseif (($this->p = maybe()) !== null) {
                                echo 1;
                            }
                            /** @psalm-check-type-exact $this->p = int|null */
                            echo 3;
                        }
                    }

                    function branchesLeavingTheNull(?int $a): void {
                        if ($a === null) {
                            return;
                        } elseif (($a = maybe()) === null) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = int */
                        echo 3;
                    }

                    function elseAssigningAgain(?int $a): void {
                        if ($a === null) {
                            return;
                        } elseif (($a = maybe()) !== null) {
                            echo 1;
                        } else {
                            $a = 4;
                        }
                        /** @psalm-check-type-exact $a = int */
                        echo 3;
                    }',
            ],
            'elseNarrowingAVariableKeepsItsTypeAfterTheIf' => [
                'code' => '<?php
                    class Foo {
                        public ?string $p = null;
                    }
                    final class Baz extends Foo {}
                    interface Bar {}

                    function ifElse(Foo $a): void {
                        if (!$a instanceof Bar) {
                            echo 1;
                        } else {
                            echo 2;
                        }
                        /** @psalm-check-type-exact $a = Foo */
                        echo 3;
                    }

                    function elseifElse(Foo $a, bool $b): void {
                        if ($b) {
                            echo 1;
                        } elseif (!$a instanceof Bar) {
                            echo 2;
                        } else {
                            echo 3;
                        }
                        /** @psalm-check-type-exact $a = Foo */
                        echo 4;
                    }

                    function implicitElse(Foo $a, bool $b): void {
                        if ($b) {
                            echo 1;
                        } elseif (!$a instanceof Bar) {
                            echo 2;
                        }
                        /** @psalm-check-type-exact $a = Foo */
                        echo 4;
                    }

                    /**
                     * @template T of Foo
                     * @param T $a
                     */
                    function keepsProperties(Foo $a): int {
                        if ($a->p === null) {
                            return 0;
                        }
                        if (!$a instanceof Bar) {
                            echo 1;
                        } else {
                            echo 2;
                        }
                        return strlen($a->p);
                    }

                    function ifAssigning(Foo $a, bool $b): void {
                        if (!$a instanceof Bar) {
                            $a = new Baz();
                        } elseif ($b) {
                            $a = new Baz();
                        } else {
                            echo 1;
                        }
                        /** @psalm-check-type-exact $a = Baz|Foo&Bar */
                        echo 2;
                    }

                    function onlyTheElseReachesTheEnd(Foo $a): void {
                        if (!$a instanceof Bar) {
                            return;
                        } else {
                            echo 1;
                        }
                        /** @psalm-check-type-exact $a = Foo&Bar */
                        echo 2;
                    }',
            ],
            'propertyUnsetInABranchKeepsItsDeclaredType' => [
                'code' => '<?php
                    final class A {
                        public int $q = 1;

                        /** @var array<string, int> */
                        public array $arr = ["a" => 1];

                        public function t2(bool $c): int {
                            $this->q = 1;
                            if ($c) {
                                unset($this->q);
                            }

                            return $this->q;
                        }

                        public function t4(bool $c): int {
                            $this->arr = ["a" => 1];
                            if ($c) {
                                unset($this->arr);
                            }

                            return count($this->arr);
                        }
                    }',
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
            'psalmVarThisInAnotherClassDoesNotAccessItsProtectedMembers' => [
                'code' => '<?php
                    class Foo {
                        protected function baz(): int {
                            return 3;
                        }
                    }

                    class Other {
                        public function m(): void {
                            /** @var Foo $this */
                            echo $this->baz();
                        }
                    }',
                'error_message' => 'InaccessibleMethod',
            ],
            'variableAssignedInEveryBranchOfAnElseifChainMatchingEveryValueOfADocblockTypeIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param \'a\'|\'b\' $s */
                    function f(string $s): int {
                        if ($s === \'a\') {
                            $y = 1;
                        } elseif ($s === \'b\') {
                            $y = 2;
                        }

                        return $y;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'variableAssignedInEveryBranchOfAnElseifChainNotMatchingEveryValueIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(int $i): int {
                        if ($i > 0) {
                            $y = 1;
                        } elseif ($i < 0) {
                            $y = 2;
                        }

                        return $y;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varOfAnAssignedClosureNamesAClassThatDoesNotExist' => [
                'code' => '<?php
                    /** @var No\Such\Thing|Closure $f */
                    $f = function (): void {};',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'unknownAnnotationOnAStatementIsReported' => [
                'code' => '<?php
                    /** @psalm-not-an-annotation */
                    $a = 1;',
                'error_message' => 'InvalidDocblock',
            ],
            'unknownAnnotationNextToPsalmScopeThisIsReported' => [
                'code' => '<?php
                    /**
                     * @psalm-scope-this Exception
                     * @psalm-not-an-annotation
                     */
                ?>
                <h1><?= $this->getMessage() ?></h1>',
                'error_message' => 'InvalidDocblock',
            ],
            'psalmScopeThisDoesNotReachEarlierClosure' => [
                'code' => <<<'PHP'
                    <?php
                    namespace A {
                        final class View { public function f(): void {} }
                    }
                    namespace B {
                        $f = function (): void {
                            $this->f();
                        };
                        /** @psalm-scope-this \A\View */
                        $this->f();
                    }
                    PHP,
                'error_message' => 'InvalidScope - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:9',
            ],
            'variableUnsetInACaseThatFallsThroughIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(int $i): int {
                        $x = 1;

                        switch ($i) {
                            case 1:
                                unset($x);
                            case 2:
                                echo 1;
                                break;
                        }

                        return $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableUnsetInTheIfIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function foo(): void {
                        $x = 1;
                        if (random_int(0, 1)) {
                            unset($x);
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableUnsetInTheElseIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function foo(): void {
                        $x = 1;
                        if (random_int(0, 1)) {
                            echo 1;
                        } else {
                            unset($x);
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableUnsetInTheElseifIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function foo(): void {
                        $x = 1;
                        if (random_int(0, 1)) {
                            echo 1;
                        } elseif (random_int(0, 1)) {
                            unset($x);
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableTheConditionNarrowsUnsetInTheIfIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function foo(?string $x): void {
                        if ($x === null) {
                            unset($x);
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableTheConditionNarrowsUnsetInTheIfIsPossiblyUndefinedAfterTheElse' => [
                'code' => '<?php
                    function foo(?string $x): void {
                        if ($x === null) {
                            unset($x);
                        } else {
                            echo $x;
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableTheIfAssignsUnsetInTheElseifIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function foo(?string $x): void {
                        if ($x === null) {
                            $x = "a";
                        } elseif (random_int(0, 1)) {
                            unset($x);
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableWithANonAsciiNameUnsetInTheIfIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function foo(string $été): void {
                        if (random_int(0, 1)) {
                            unset($été);
                        }
                        echo $été;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableWithANonAsciiNameUnsetInASwitchCaseIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function foo(string $été): void {
                        switch (random_int(0, 1)) {
                            case 1:
                                unset($été);
                                break;
                        }
                        echo $été;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableUnsetInASwitchCaseIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function foo(): void {
                        $x = 1;
                        switch (random_int(0, 1)) {
                            case 1:
                                unset($x);
                                break;
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'possiblyUndefinedVarInIf' => [
                'code' => '<?php
                    if (rand(0,100) === 10) {
                        $b = "s";
                    }

                    echo $b;',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - Possibly undefined global '
                    . 'variable $b, first seen on line 3',
            ],
            'possiblyUndefinedArrayInIf' => [
                'code' => '<?php
                    if (rand(0,100) === 10) {
                        $array[] = "hello";
                    }

                    echo $array;',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - Possibly undefined global '
                    . 'variable $array, first seen on line 3',
            ],
            'invalidGlobal' => [
                'code' => '<?php
                    $a = "heli";

                    global $a;',
                'error_message' => 'InvalidGlobal',
            ],
            'globalArgvBoundInABranch' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            global $argv;
                        }
                        print_r($argv);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'globalUndeclaredNarrowedStaysMixedAfterCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function bind_db(): void { global $db; }
                    function run(): string {
                        global $db;
                        if (!$db instanceof Db) { return ""; }
                        bind_db();
                        return $db->prepare("x");
                    }',
                'error_message' => 'MixedMethodCall',
            ],
            'globalForeachByRefUnbindsAfterCall' => [
                'code' => '<?php
                    class Db {}
                    class Other { public function name(): string { return "o"; } }
                    function bind_db(): void { global $db; }
                    /**
                     * @global Db $db
                     * @param list<Other> $others
                     */
                    function run(array $others): string {
                        global $db;
                        foreach ($others as &$db) {}
                        bind_db();
                        return $db->name();
                    }',
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'globalUnsetInBranchKeepsOtherPathTypeAfterCall' => [
                'code' => '<?php
                    class Db {}
                    class Other { public function name(): string { return "o"; } }
                    function bind_db(): void { global $db; }
                    /** @global Db $db */
                    function run(bool $c): string {
                        global $db;
                        if ($c) {
                            unset($db);
                            $db = new Other();
                        }
                        bind_db();
                        return $db->name();
                    }',
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'globalNarrowedStaysNullableAfterCallThatMayWriteNull' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function write_db_null(): void { global $db; $db = null; }
                    /** @global Db|null $db */
                    function run(): string {
                        global $db;
                        if (!$db) { return ""; }
                        write_db_null();
                        return $db->prepare("x");
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'globalNullableForeachByRefMayNotRunKeepsBothTypesAfterCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function bind_db(): void { global $db; }
                    /**
                     * @global Db|null $db
                     * @param list<Db> $others
                     */
                    function run(array $others): string {
                        global $db;
                        if (!$db) { return ""; }
                        foreach ($others as &$db) {}
                        bind_db();
                        return $db->prepare("x");
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'globalBoundThroughClosureUseByRefKeepsDeclaredTypeAfterCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function write_db_null(): void { global $db; $db = null; }
                    /** @global Db|null $db */
                    function run(): Closure {
                        global $db;
                        return function () use (&$db): string {
                            if (!$db) { return ""; }
                            write_db_null();
                            return $db->prepare("x");
                        };
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'globalBoundByReferenceToGlobalsElementIsReadAfterCall' => [
                'code' => '<?php
                    class Db { public function prepare(string $q): string { return $q; } }
                    function write_db_null(): void { global $db; $db = null; }
                    function run(): string {
                        $db = &$GLOBALS["db"];
                        if (!$db instanceof Db) { return ""; }
                        write_db_null();
                        return $db->prepare("x");
                    }',
                'error_message' => 'MixedMethodCall',
            ],
            'thisInStatic' => [
                'code' => '<?php
                    class A {
                        public static function fooFoo() {
                            echo $this;
                        }
                    }',
                'error_message' => 'InvalidScope',
            ],
            'static' => [
                'code' => '<?php
                    function a(): string {
                        static $foo = "foo";

                        if (rand(0, 1)) {
                            return $foo;
                        }

                        $foo = 1;

                        return "bar";
                    }',
                'error_message' => 'MixedReturnStatement',
            ],
            'staticNullRef' => [
                'code' => '<?php
                    /** @return void */
                    function foo() {
                        /** @var int */
                        static $bar = 5;

                        if ($bar === null) {
                            // do something
                        }

                        $bar = 4;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'typedStaticCannotHaveNullDefault' => [
                'code' => '<?php
                    function a(): void {
                        /** @var string */
                        static $foo = null;
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'typedStaticCannotBeAssignedInt' => [
                'code' => '<?php
                    function a(): void {
                        /** @var string */
                        static $foo = "foo";

                        $foo = 5;
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
            'typedStaticCannotBeAssignedNull' => [
                'code' => '<?php
                    function a(): void {
                        /** @var string */
                        static $foo = "foo";

                        $foo = null;
                    }',
                'error_message' => 'ReferenceConstraintViolation',
            ],
        ];
    }
}
