<?php

declare(strict_types=1);

namespace Psalm\Tests\Taint;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function explode;
use function preg_match;
use function sort;
use function str_starts_with;

/**
 * What checks, replacements and encoders remove from a value, line by line: a line reports the issues its comment names
 * (`// TaintedHtml, TaintedShell`), and none without one
 */
final class CleanedValuesTest extends TestCase
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->testConfig->throw_exception = false;
        $this->project_analyzer->trackTaintedInputs();
        // the escapes of htmlspecialchars()
        $this->testConfig->initializePlugins($this->project_analyzer);
    }

    #[DataProvider('providerCleanedValues')]
    public function testTaintsOfEachLine(string $code, string $php_version = '8.1'): void
    {
        $this->assertTaintsOfEachLine($code, $php_version);
    }

    #[DataProvider('providerCleanedValues')]
    public function testTaintsOfEachLineTrackingUnusedVariables(string $code, string $php_version = '8.1'): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedVariables();
        $this->assertTaintsOfEachLine($code, $php_version);
    }

    private function assertTaintsOfEachLine(string $code, string $php_version): void
    {
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $expected_issues = [];

        foreach (explode("\n", $code) as $i => $line) {
            if (preg_match('~// (Tainted[\w, ]+)$~', $line, $matches) === 1) {
                foreach (explode(', ', $matches[1]) as $type) {
                    $expected_issues[] = 'line ' . ($i + 1) . ': ' . $type;
                }
            }
        }

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context(), false);

        $issues = array_unique(array_map(
            static fn(IssueData $issue): string => 'line ' . $issue->line_from . ': ' . $issue->type,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => str_starts_with($issue->type, 'Tainted'),
            )),
        ));
        sort($expected_issues);
        sort($issues);

        self::assertSame($expected_issues, $issues);
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     * @psalm-pure
     */
    public static function providerCleanedValues(): iterable
    {
        yield 'preg_match() on an array item' => ['<?php
            function checked(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    echo $_GET["a"];
                    echo $_GET["b"]; // TaintedHtml, TaintedTextWithQuotes
                }
                echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
            }
            function returnsOtherwise(): void {
                if (!preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    return;
                }
                echo $_GET["a"];
            }
            function afterIsset(): void {
                if (isset($_GET["a"]) && preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    echo $_GET["a"];
                }
            }
            function twoItems(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"]) && preg_match("/^[a-z]+$/D", $_GET["b"])) {
                    echo $_GET["a"] . $_GET["b"];
                }
            }
            function eitherOne(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"]) || rand(0, 1)) {
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function inALoop(): void {
                foreach ($_GET as $k => $_) {
                    if (!preg_match("/^[0-9]+$/D", $_GET[$k])) {
                        continue;
                    }
                    echo $_GET[$k];
                }
            }
            function inALoopWithoutLeaving(): void {
                foreach ($_GET as $k => $_) {
                    if (preg_match("/^[0-9]+$/D", $_GET[$k])) {
                    }
                    echo $_GET[$k]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function withADefault(): void {
                $a = ["k" => (string) $_GET["a"]];
                if (!preg_match("/^[0-9]+$/D", $a["k"])) {
                    $a["k"] = "0";
                }
                echo $a["k"];
            }
            function withATaintedDefault(): void {
                $a = ["k" => (string) $_GET["a"]];
                if (!preg_match("/^[0-9]+$/D", $a["k"])) {
                    $a["k"] = (string) $_GET["b"];
                }
                echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
            }
            function wholeValueOnly(): void {
                if (preg_match("/^[a-z.]+$/D", $_GET["a"])) {
                    echo $_GET["a"];
                    file_get_contents("https://" . $_GET["a"]); // TaintedFile, TaintedSSRF
                }
            }
        '];

        yield 'what runs between a check of an item and a read of it' => ['<?php
            final class A {
                public ?A $a = null;
                public function show(string $s): void { echo strlen($s); }
                public function __toString(): string { set(); return ""; }
            }
            final class Magic {
                public function __get(string $name): A { set(); return new A(); }
            }
            function set(): void { $_GET["a"] = $_POST["b"]; }

            function leaves(): void {
                if (!preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    set();
                    throw new Exception();
                }
                echo $_GET["a"];
            }
            function assigns(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    $a = $_GET["a"];
                    $i = 1;
                    $i++;
                    echo trim($_GET["a"]), $i;
                }
            }
            function callsBeforeTheCheck(): void {
                if (!isset($_GET["a"])) {
                    set();
                }
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    echo $_GET["a"];
                }
            }
            function checksAgainInALoop(): void {
                foreach ($_POST as $_) {
                    if (!preg_match("/^[0-9]+$/D", $_GET["a"])) {
                        continue;
                    }
                    echo $_GET["a"];
                    set();
                }
            }
            function givesItToACall(A $object): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    $object->a?->show(print $_GET["a"]);
                }
            }
            function calls(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    set();
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function callsInTheCondition(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"]) && !set()) {
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function callsBeforeTheResultIsTested(): void {
                $ok = preg_match("/^[0-9]+$/D", $_GET["a"]);
                set();
                if ($ok) {
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function callsInTheSameStatement(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    echo set() . $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function callsThroughAString(A $object): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    echo $object;
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function callsThroughAProperty(Magic $object): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    $object->a->show(print $_GET["a"]); // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function callsLaterInTheLoop(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    foreach ($_POST as $_) {
                        echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                        set();
                    }
                }
            }
            function callsInTheStepOfALoop(): void {
                for ($i = preg_match("/^[0-9]+$/D", $_GET["a"]); $i; set()) {
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function callsBeforeACatch(): void {
                if (!preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    return;
                }
                try {
                    if (rand(0, 1)) {
                        set();
                        throw new Exception();
                    }
                } catch (Exception) {
                }
                echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
            }
            function callsBeforeAReadInTheCatch(): void {
                try {
                    if (!preg_match("/^[0-9]+$/D", $_GET["a"])) {
                        return;
                    }
                    if (rand(0, 1)) {
                        set();
                        throw new Exception();
                    }
                } catch (Exception) {
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function callsBeforeTheEndOfALoop(): void {
                foreach ($_POST as $b) {
                    if (!preg_match("/^[0-9]+$/D", $_GET["a"])) {
                        return;
                    }
                    if ($b) {
                        set();
                        if (count($_POST) > 1) {
                            break;
                        }
                        return;
                    }
                }
                echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
            }
            function callsInACaseAfterDefault(): void {
                if (!preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    return;
                }
                switch (1) {
                    default:
                        echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                        break;
                    case set():
                }
                echo match (1) { // TaintedHtml, TaintedTextWithQuotes
                    default => $_GET["a"],
                    set() => 1,
                };
            }
            function callsBeforeAppending(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    echo $_GET["a"] .= set(); // TaintedHtml, TaintedTextWithQuotes
                }
            }
            /** @param list<A> $objects */
            function callsThroughAnArray(array $objects): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    echo implode($objects);
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            /** @param array<string, A> $objects */
            function callsThroughAnItemLaterInTheLoop(array $objects): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    while (count($_POST) > 1) {
                        echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                        echo $objects["b"];
                    }
                }
            }
            function writesAnotherItem(): void {
                $b = ["k" => $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    $b["c"] = 1;
                    echo $_GET["a"];
                    $_GET["c"] = $_POST["b"];
                    echo $_GET["a"], count($b); // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function yields(): Generator {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    yield 1;
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function givesItToAClosure(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    $f = function (): void {
                        echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                        echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                    };
                    $_GET["a"] = $_POST["b"];
                    $f();
                }
            }
            function givesItToAnUnknownFunction(callable $f): void {
                $a = $_GET;
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $f($a);
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }

            if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                echo $_GET["a"];
                $b = $_GET["a"];
                // it may be a reference made in another file
                $b = $_POST["b"];
                echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
            }
        '];

        yield 'an array item written after preg_match()' => ['<?php
            function assign(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    $_GET["a"] = $_GET["b"];
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function append(): void {
                $a = ["k" => (string) $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $a["k"] .= (string) $_GET["b"];
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function assignArray(): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    $_GET = $_POST;
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function assignUnknownKey(string $k): void {
                if (preg_match("/^[0-9]+$/D", $_GET["a"])) {
                    $_GET[$k] = $_POST["b"];
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function assignKey(string $k): void {
                if (preg_match("/^[0-9]+$/D", $_GET[$k])) {
                    $k = "z" . $k;
                    echo $_GET[$k]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function assignInALoop(): void {
                $a = ["k" => (string) $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    while (rand(0, 1)) {
                        echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                        $a["k"] = (string) $_GET["b"];
                    }
                }
            }
            function assignReference(): void {
                $a = ["k" => (string) $_GET["a"]];
                $r = &$a["k"];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $r = (string) $_GET["b"];
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function fill(string &$s): void {
                $s = (string) $_GET["b"];
            }
            function passByReference(): void {
                $a = ["k" => (string) $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    fill($a["k"]);
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function checkBeforeTheWrite(): void {
                $ok = preg_match("/^[0-9]+$/D", $_GET["a"]);
                $_GET["a"] = $_GET["b"];
                if ($ok) {
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function copy_(): void {
                $a = ["k" => (string) $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $b = $a;
                    $b["k"] = (string) $_GET["b"];
                    echo $a["k"];
                    echo $b["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        // any call may write a property, through another name of its object
        yield 'preg_match() on a property' => ['<?php
            final class A {
                public string $p = "";
                /** @var array<string, string> */
                public array $q = [];
                public static string $s = "";

                public function fill(): void {
                    $this->p = (string) $_GET["b"];
                }
                public function writtenThroughAnotherName(A $a): void {
                    $this->p = (string) $_GET["a"];
                    if (preg_match("/^[0-9]+$/D", $this->p)) {
                        $a->fill();
                        echo $this->p; // TaintedHtml, TaintedTextWithQuotes
                    }
                }
                public function item(): void {
                    $this->q["a"] = (string) $_GET["a"];
                    if (preg_match("/^[0-9]+$/D", $this->q["a"])) {
                        echo $this->q["a"]; // TaintedHtml, TaintedTextWithQuotes
                    }
                }
            }
            function fillStatic(): void {
                A::$s = (string) $_GET["b"];
            }
            function writtenByAFunction(): void {
                A::$s = (string) $_GET["a"];
                if (preg_match("/^[0-9]+$/D", A::$s)) {
                    fillStatic();
                    echo A::$s; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        yield 'preg_match() on an item of the session, which a function writes' => ['<?php
            function fill(): void {
                $_SESSION["a"] = (string) $_GET["b"];
            }
            $_SESSION["a"] = (string) $_GET["a"];
            if (preg_match("/^[0-9]+$/D", (string) $_SESSION["a"])) {
                fill();
                echo (string) $_SESSION["a"]; // TaintedHtml, TaintedTextWithQuotes
            }
        '];

        yield 'an item written through $GLOBALS' => ['<?php
            $a = ["k" => (string) $_GET["a"]];
            if (preg_match("/^[0-9]+$/D", $a["k"])) {
                echo $a["k"];
                $GLOBALS["a"]["k"] = (string) $_GET["b"];
                echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
            }
            if (preg_match("/^[0-9]+$/D", $a["k"])) {
                $GLOBALS["a"] = ["k" => (string) $_GET["b"]];
                echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
            }
        '];

        yield 'an item written through a variable variable' => ['<?php
            /** @param array<string, string> $a */
            function fill(array &$a): void {
                $a["k"] = (string) $_GET["b"];
            }
            function assigned(string $name): void {
                $a = ["k" => (string) $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    echo $a["k"];
                    $$name = ["k" => (string) $_GET["b"]];
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function passed(string $name): void {
                $a = ["k" => (string) $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    fill($$name);
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        yield 'an item that code Psalm does not analyse can write' => ['<?php
            function evaluated(string $code): void {
                $a = ["k" => (string) $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    echo $a["k"];
                    eval($code);
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function included(string $file): void {
                $a = ["k" => (string) $_GET["a"]];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    echo $a["k"];
                    include $file;
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        yield 'an item of a static variable, which another call writes' => ['<?php
            function test(): void {
                static $a = ["k" => ""];
                $a["k"] = (string) $_GET["a"];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    test();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        yield 'checks with errors suppressed' => ['<?php
            function aroundTheCheck(): void {
                $a = (string) $_GET["a"];
                if (@preg_match("/^[0-9]+$/D", $a)) {
                    echo $a;
                }
            }
            function aroundTheValue(): void {
                $a = (string) $_GET["a"];
                if (is_numeric(@$a)) {
                    echo $a;
                }
            }
            function aroundAnItem(): void {
                if (!@preg_match("/^[0-9]+$/D", @$_GET["a"])) {
                    return;
                }
                echo $_GET["a"];
            }
            function ofAnotherValue(): void {
                $a = (string) $_GET["a"];
                if (@is_numeric(trim($a))) {
                    echo $a; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function negated(): void {
                $a = (string) $_GET["a"];
                if (!@is_numeric($a)) {
                    echo $a; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        yield 'base64_encode()' => ['<?php
            $a = (string) $_GET["a"];
            $db = new mysqli();
            header("Authorization: Basic " . base64_encode($a));
            shell_exec("run " . base64_encode($a));
            $db->query("select * from t where a = \'" . base64_encode($a) . "\'");
            $db->query("select * from t where a = " . base64_encode($a)); // TaintedSql
            unlink(base64_encode($a)); // TaintedFile

            shell_exec("run " . rtrim(base64_encode($a), "="));
            shell_exec("run " . strtr(base64_encode($a), "+/", "; ")); // TaintedShell
            header("A: " . strtr(base64_encode($a), "+/", "\r\n")); // TaintedHeader
            $db->query("select * from t where a = \'" . strtr(base64_encode($a), "+/", "-_") . "\'");
            $db->query("select * from t where a = \'" . strtr(base64_encode($a), "/", "\'") . "\'"); // TaintedSql

            header("A: " . base64_decode(base64_encode($a))); // TaintedHeader
            shell_exec("run " . base64_decode(base64_encode($a))); // TaintedShell
        '];

        yield 'http_build_query() after an unknown URL' => ['<?php
            function get(string $url): void {
                $a = (string) $_GET["a"];
                file_get_contents($url . "?" . http_build_query(["a" => $a]));
                file_get_contents($url . "?" . http_build_query($_GET));
                file_get_contents($url . "?" . http_build_query(["a"], $a)); // TaintedFile, TaintedSSRF
                file_get_contents($url . "?" . http_build_query(["a"], "", $a)); // TaintedFile, TaintedSSRF
                file_get_contents($url . "?a=" . $a); // TaintedFile, TaintedSSRF
                file_get_contents(urldecode(http_build_query(["a" => $a]))); // TaintedFile, TaintedSSRF
            }
        '];

        yield 'in_array() without its strict argument' => ['<?php
            $a = (string) $_GET["a"];
            /** @var mixed $decoded */
            $decoded = json_decode((string) $_GET["b"]);
            if (in_array($a, ["asc", "desc"])) { echo $a; }
            if (in_array($_GET["c"], ["asc", "desc"])) { echo $_GET["c"]; }
            if (!in_array($a, ["asc", "desc"])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (in_array($a, ["asc", "0"])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (in_array($a, ["asc", 0])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (in_array($a, ["asc", $_GET["d"]])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (in_array($decoded, ["asc", "desc"])) { echo $decoded; } // TaintedHtml, TaintedTextWithQuotes

            if (!in_array($a, ["asc", "desc"])) { $a = "asc"; }
            echo $a;
        '];

        yield 'isset() on an array of known keys' => ['<?php
            class A {
                const MAP = ["a" => 1, "b" => 2];
                /** @var array<string, int> */
                public array $items = [];
            }
            function local(): void {
                $a = (string) $_GET["a"];
                $map = ["a" => 1, "b" => ["c" => 1]];
                if (isset($map[$a])) { echo $a; }
                if (!empty($map[$a])) { echo $a; }
                if (isset($map["b"][$a])) { echo $a; }
                if (isset($map[$_GET["c"]])) { echo $_GET["c"]; }
                echo count($map);
            }
            function written(string $name): void {
                $a = (string) $_GET["a"];
                $map = ["a" => 1];
                $$name = $_POST;
                if (isset($map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                if (in_array($a, $map)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            }
            /** @param array<string, mixed> $a */
            function fill(array &$a): void { $a[(string) $_POST["b"]] = 1; }
            function given(): void {
                $a = (string) $_GET["a"];
                $map = ["a" => 1];
                fill($map);
                if (isset($map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            }
            /** @param array{a: int} $map */
            function documented(array $map): void {
                $a = (string) $_GET["a"];
                if (isset($map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            }
            final class B {
                /** @var array{a: int} */
                private array $map = ["a" => 1];
                public function property(string $a): void {
                    if (isset($this->map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                }
            }
            (new B())->property((string) $_GET["a"]);

            $a = (string) $_GET["a"];
            $b = (string) $_GET["b"];
            // any function may write a global variable
            $map = ["a" => 1, "b" => ["c" => 1]];
            $text = "abc";
            $object = new A();
            if (isset(A::MAP[$a])) { echo $a; }
            if (isset($map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (!isset(A::MAP[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (empty($map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset($map[$a]) || $b) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset($text[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset($object->items[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            $map[$b] = 1;
            if (isset($map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
        '];

        yield 'filter_var() in a condition' => ['<?php
            $a = (string) $_GET["a"];
            if (filter_var($a, FILTER_VALIDATE_IP)) { shell_exec("ping " . $a); }
            if (filter_var($a, FILTER_VALIDATE_IP) !== false) { echo $a; }
            if (filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { echo $a; }
            if (filter_var($a, FILTER_VALIDATE_MAC)) { echo $a; }
            if (filter_var($a, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]])) { echo $a; }
            if (filter_var($a, FILTER_VALIDATE_FLOAT)) { echo $a; }
            if (filter_var($a, FILTER_VALIDATE_BOOLEAN)) { echo $a; }

            if (filter_var($a, FILTER_VALIDATE_IP) === false) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (filter_var($a, FILTER_VALIDATE_IP)) { file_get_contents("http://" . $a); } // TaintedFile, TaintedSSRF
            if (filter_var($a, FILTER_VALIDATE_IP, FILTER_NULL_ON_FAILURE) !== false) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (filter_var($a, FILTER_VALIDATE_INT)) { header("A: " . $a); } // TaintedHeader
            if (filter_var($a, FILTER_VALIDATE_INT, ["options" => ["default" => 1]])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (filter_var($_GET["b"], FILTER_VALIDATE_INT, FILTER_FORCE_ARRAY)) { echo $_GET["b"]; } // TaintedHtml, TaintedTextWithQuotes
            if (filter_var($a, FILTER_VALIDATE_FLOAT, FILTER_FLAG_ALLOW_THOUSAND)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (filter_var($a, FILTER_VALIDATE_URL)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (filter_var($a, FILTER_VALIDATE_EMAIL)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
        '];

        yield 'preg_replace() of a class of characters' => ['<?php
            $a = (string) $_GET["a"];
            $db = new mysqli();
            echo preg_replace("/[^0-9a-z,]+/i", "_", $a);
            echo preg_replace("/\W/", "", $a);
            echo preg_replace("/\D+/", "", $a);
            echo preg_replace("/[<>\"\'`(=&]/", "", $a);
            echo preg_replace("/[^\w.\(\)]/", "", $a);
            unlink((string) preg_replace("/[^a-zA-Z0-9_-]/", "", $a));
            shell_exec("run " . preg_replace("/\D/", "", $a));
            header("A: " . preg_replace("/[^\w ]/", "", $a));
            $db->query("select * from t where a = " . preg_replace("/[^a-z0-9]/", "", $a));

            echo preg_replace("/[<>(=&]/", "", $a); // TaintedTextWithQuotes
            echo preg_replace("/[<>\"\'`]/", "", $a); // TaintedHtml
            echo preg_replace("/[^a-z().]/", "", $a); // TaintedHtml
            echo preg_replace("/[^a-z<>]/", "", $a); // TaintedHtml
            echo preg_replace("/[^a-z]{2,}/", "", $a); // TaintedHtml, TaintedTextWithQuotes
            echo preg_replace("/[^a-z]*x/", "", $a); // TaintedHtml, TaintedTextWithQuotes
            echo preg_replace("/[^a-z]/", "", $a, 1); // TaintedHtml, TaintedTextWithQuotes
            echo preg_replace("/[^a-z]/", "$0", $a); // TaintedHtml, TaintedTextWithQuotes
            echo preg_replace("/[^\D]/", "", $a); // TaintedHtml, TaintedTextWithQuotes
            unlink((string) preg_replace("/[^a-z.]/", "", $a)); // TaintedFile
            unlink((string) preg_replace("/[^a-z]/", "../", $a)); // TaintedFile
            shell_exec(preg_replace("/[^a-z\/]/", "", $a) . " --version"); // TaintedShell
            header((string) preg_replace("/[^\w: \/.]/", "", $a)); // TaintedHeader
            echo "<a href=\"javascript:f(\'" . preg_replace("/[^\w%]/", "", $a) . "\')\">"; // TaintedUrlScheme
            $db->query("select * from t where a = " . preg_replace("/[^a-z ]/", "", $a)); // TaintedSql
            $name = (string) preg_replace("/\W/", "", $a);
            $name(); // TaintedCallable
        '];

        yield 'str_replace() of characters' => ['<?php
            $a = (string) $_GET["a"];
            echo str_replace(["\'", "\"", "<", ">", "`", "(", "=", "&"], ["%27", "%22", "%3C", "%3E", ""], $a);
            echo str_replace(["a", "<", ">", "\"", "\'", "`", "(", "=", "&"], ["<", ""], $a);
            header("A: " . str_replace(["\r", "\n", ":"], "", $a));
            unlink(str_replace(["/", "\\\\", "\0", "."], "", $a));

            echo str_replace("<", "", $a); // TaintedHtml, TaintedTextWithQuotes
            echo "<script>var a = " . str_replace(["<", ">", "\"", "\'", "`"], "", $a) . "</script>"; // TaintedHtml
            echo "<div " . str_replace(["<", ">", "\"", "\'", "`", "("], "", $a) . ">"; // TaintedHtml
            echo "<p onclick=\"" . str_replace(["<", ">", "\"", "\'", "`", "(", "="], "", $a) . "\">"; // TaintedHtml
            echo str_replace(["<", ">", "a"], ["", "", "<"], $a); // TaintedHtml, TaintedTextWithQuotes
            echo str_replace(["<script>", "</"], "", $a); // TaintedHtml, TaintedTextWithQuotes
            echo str_replace(["<", ">", (string) $_GET["b"]], "", $a); // TaintedHtml, TaintedTextWithQuotes
            header("A: " . str_replace("\r\n", "", $a)); // TaintedHeader
            header(str_replace(["\r", "\n"], "", $a)); // TaintedHeader
            header("Location: " . str_replace(["\r", "\n"], "", $a)); // TaintedRedirect
            unlink(str_replace("../", "", $a)); // TaintedFile
            unlink(str_replace(["/", "\\\\", "\0"], "", $a)); // TaintedFile
        '];

        yield 'characters refused by preg_match() or strpbrk()' => ['<?php
            $a = (string) $_GET["a"];
            if (!preg_match("/[<>\"\'`(=&]/", $a)) { echo $a; }
            if (!preg_match("/[^a-z0-9]/i", $a)) { echo $a; }
            if (preg_match("/\W/", $a) === 0) { echo $a; }
            if (preg_match("/\W/", $a) == 0) { echo $a; }
            if (preg_match("/\W/", $a) !== 1) { echo $a; }
            if (preg_match("/[^a-z]/u", $a) === 0) { echo $a; }
            if (!strpbrk($a, "<>\"\'`(=&")) { echo $a; }
            if (strpbrk($a, "<>\"\'`(=&0") === false) { echo $a; }

            if (!preg_match("/[<>\"\'`]/", $a)) { echo $a; } // TaintedHtml
            if (!strpbrk($a, "<>\"\'`")) { echo $a; } // TaintedHtml
            if (preg_match("/[^a-z0-9]/", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/\W/", $a) !== 0) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/\W/", $a) === false) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/\W/", $a) !== false) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            // invalid UTF-8 makes preg_match() return false
            if (!preg_match("/[^a-z]/u", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/[^a-z]/u", $a) !== 1) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/[^a-z]/u", $a) == 0) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (!preg_match("/^[^a-z]/", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (!preg_match("/[^a-z]{2}/", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (!preg_match("/[^a-z]/A", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (!preg_match("/[^a-z]/", $a, $matches, 0, 3)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (!strpbrk($a, "<>\"\'`0")) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (strpbrk($a, "<>\"\'`") !== false) { echo $a; } // TaintedHtml, TaintedTextWithQuotes

            if (preg_match("/[^a-z]/", $a)) { throw new Exception(); }
            echo $a;
        '];

        yield 'what a pattern matches' => ['<?php
            $a = (string) $_GET["a"];
            if (preg_match("/([a-z]+)-(\d+)/", $a, $b)) { echo $b[0], $b[1], $b[2]; }
            if (preg_match("/^(?<name>\w+)|\d+$/m", $a, $b)) { echo $b["name"] ?? ""; }
            if (preg_match("/\w+/", $a, $b, PREG_OFFSET_CAPTURE)) { echo $b[0][0]; }
            preg_match_all("/\w+/", $a, $b);
            echo implode(",", $b[0]);
            preg_match_all("/\w+/", $a, $b, PREG_SET_ORDER);
            foreach ($b as $c) { echo $c[0]; }

            if (preg_match("/<(\w+)>/", $a, $b)) { echo $b[1]; } // TaintedHtml
            if (preg_match("/([a-z().]+)/", $a, $b)) { echo $b[1]; } // TaintedHtml
            if (preg_match("/(.+)/", $a, $b)) { echo $b[1]; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/(\S+)/", $a, $b)) { echo $b[1]; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/(?=(.*))a/", $a, $b)) { echo $b[1]; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match((string) $_GET["b"], $a, $b)) { echo $b[0]; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/(\w+)/", $a, $b)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/\/(\w+)/", $a, $b)) { unlink($b[0]); } // TaintedFile
            if (preg_match("/\w+/", $a, $b)) { $b[0](); } // TaintedCallable
            if (preg_match("/\w+/", $a, $b)) { shell_exec($b[0]); } // TaintedShell
            if (preg_match("/^([^\r\n]+)/", $a, $b)) { header($b[1]); } // TaintedHeader
        '];

        yield 'str_replace() in an array of objects' => ['<?php
            final class Name {
                public function __construct(private string $name) {}
                public function __toString(): string { return $this->name; }
            }
            $search = ["<", ">", "\"", "\'", "`", "(", "=", "&"];
            echo str_replace($search, "", ["a" => (string) $_GET["a"]])["a"];
            // PHP 7 leaves the object as it is
            echo str_replace($search, "", ["a" => new Name((string) $_GET["a"])])["a"]; // TaintedHtml, TaintedTextWithQuotes
        '];

        yield 'a checked URL with a query' => ['<?php
            $a = (string) $_GET["a"];
            if (preg_match("/^[a-z0-9\/?=&_.#-]+$/D", $a)) { echo "<a href=\"" . htmlspecialchars($a) . "\">"; }
        '];

        yield 'an included file whose name can be a data: URL' => ['<?php
            $a = (string) $_GET["a"];
            include str_replace(["/", "\\\\", "\0", "."], "", $a); // TaintedInclude
            if (!strpbrk($a, "/\\\\.\0")) { include $a; } // TaintedInclude
            if (preg_match("/^[\w:, ]+$/D", $a)) { include $a; } // TaintedInclude
            include str_replace(["/", "\\\\", "\0", ".", ":"], "", $a);
            include "lang/" . preg_replace("/[^a-z-]/", "", $a);
        '];

        yield 'request paths in a URL attribute' => ['<?php
            echo "<form action=\"" . htmlspecialchars($_SERVER["PHP_SELF"]) . "\">";
            echo "<form action=\"" . htmlspecialchars((string) $_SERVER["REDIRECT_PHP_SELF"]) . "\">";

            echo "<form action=\"" . $_SERVER["PHP_SELF"] . "\">"; // TaintedHtml, TaintedTextWithQuotes
            header("Location: " . (string) $_SERVER["REQUEST_URI"]); // TaintedRedirect
            file_get_contents((string) $_SERVER["REQUEST_URI"]); // TaintedFile, TaintedSSRF
            // `//evil.example/` chooses the host
            echo "<form action=\"" . htmlspecialchars((string) $_SERVER["REQUEST_URI"]) . "\">"; // TaintedUrlScheme
            echo "<a href=\"" . htmlspecialchars((string) $_SERVER["PATH_INFO"]) . "\">"; // TaintedUrlScheme
            $path = (string) $_SERVER["PHP_SELF"];
            echo "<a href=\"" . htmlspecialchars(substr($path, 1)) . "\">"; // TaintedUrlScheme
            echo "<a href=\"" . htmlspecialchars(ltrim($path, "/")) . "\">"; // TaintedUrlScheme
            echo "<a href=\"" . htmlspecialchars(explode("/", $path)[1] ?? "") . "\">"; // TaintedUrlScheme
            echo "<a href=\"" . htmlspecialchars((string) $_SERVER["HTTP_REFERER"]) . "\">"; // TaintedUrlScheme
        '];

        yield '@return-taint escaped' => ['<?php
            final class Message {
                public string $text = "";
                /** @return-taint escaped */
                public function parse(): string { return $this->text; }
                /** @return-taint tainted */
                public function text(): string { return ""; }
                /** @return-taint none */
                public function plain(): string { return $this->text; }
            }
            $message = new Message();
            $message->text = (string) $_GET["a"];
            echo $message->parse();
            echo $message->text(); // TaintedHtml, TaintedTextWithQuotes
            echo $message->plain(); // TaintedHtml, TaintedTextWithQuotes
            shell_exec($message->parse()); // TaintedShell
            echo html_entity_decode($message->parse()); // TaintedHtml, TaintedTextWithQuotes
        '];
        yield 'what is written in an array or an object through a reference' => ['<?php
            /** @param array<string, string> $c */
            function set(array &$c): void { $c["a"] = (string) $_POST["b"]; }

            function read(): void {
                $a = $_GET;
                if (preg_match("/^[0-9]+$/D", $a["a"])) { echo $a["a"]; }
            }

            function referencedBefore(): void {
                $a = $_GET;
                $b = &$a;
                if (preg_match("/^[0-9]+$/D", $a["a"])) {
                    $b["a"] = (string) $_POST["b"];
                    echo $a["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }

            function referencedAfter(): void {
                $a = $_GET;
                if (preg_match("/^[0-9]+$/D", $a["a"]["b"])) {
                    $b = &$a["a"];
                    $b["b"] = (string) $_POST["b"];
                    echo $a["a"]["b"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }

            function passed(): void {
                $a = $_GET;
                if (preg_match("/^[0-9]+$/D", $a["a"])) {
                    set($a);
                    echo $a["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        yield 'patterns PHP refuses' => ['<?php
            $a = (string) $_GET["a"];
            if (!preg_match("/[^a-z\/]/", $a)) { echo $a; }
            if (!preg_match("#[^a-z/]#", $a)) { echo $a; }
            if (!preg_match("/[^a-z/]/", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (!preg_match("{[^a-z}]}", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
        '];

        yield 'an array given to a function that refuses it, before PHP 8' => ['<?php
            $a = $_GET["a"];
            if (!preg_match("/[^a-z]/", $a)) { echo $a["b"]; } // TaintedHtml, TaintedTextWithQuotes
            if (!strpbrk($a, "<>\"\'")) { echo $a["b"]; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/[^a-z]/", $a) === 0) { echo $a; }
            if (strpbrk($a, "<>\"\'`(=&") === false) { echo $a; }
            $b = (string) $_GET["b"];
            if (!preg_match("/[^a-z]/", $b)) { echo $b; }
        ', '7.4'];

        yield 'the keys of an array whose characters are replaced' => ['<?php
            foreach (explode(",", (string) $_GET["a"]) as $a) { echo preg_replace("/\W/", "", $a); }
            echo implode(preg_replace("/\W/", "", explode(",", (string) $_GET["a"])));
            foreach (preg_replace("/\W/", "", $_GET) as $a => $_) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            foreach (str_replace(["<", "\"", "\'"], "", $_GET) as $a => $_) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
        '];

        yield 'the parts of an array or a string whose characters are replaced' => ['<?php
            /** @param string|array<string, string> $a */
            function keys($a): void {
                $b = str_replace(["<", ">", "\"", "\'"], "", $a);
                if (is_array($b)) {
                    foreach ($b as $key => $_) { echo $key; } // TaintedHtml, TaintedTextWithQuotes
                }
            }
            keys($_GET);

            /** @param mixed $a */
            function nested($a): void {
                $b = str_replace(["<", ">", "\"", "\'"], "", $a);
                echo $b["a"]["b"]; // TaintedHtml, TaintedTextWithQuotes
            }
            nested($_GET);

            echo str_replace(["<", ">", "\"", "\'", "`", "(", "=", "&"], "", (string) $_GET["a"]);
            echo preg_replace("/[^a-z]/", "", $_GET["a"]);
            foreach (preg_replace("/[^a-z]+/", "", $_GET) as $key => $_) { echo $key; } // TaintedHtml, TaintedTextWithQuotes
            echo preg_replace("{[^a-z]}", "", $_GET["a"], -1);
            foreach (preg_replace("/[^a-z]/", ",", $_GET) as $key => $_) { echo $key; } // TaintedHtml, TaintedTextWithQuotes
            foreach (preg_replace("/[^a-z]/i", "", $_GET) as $key => $_) { echo $key; } // TaintedHtml, TaintedTextWithQuotes

            /**
             * @template T of string
             * @param T $a
             */
            function template(string $a): void {
                echo str_replace(["<", ">", "\"", "\'", "`", "(", "=", "&"], "", $a);
            }
            template((string) $_GET["a"]);
        '];

        yield 'an item written through a reference' => ['<?php
            /** @param array<string, array<string, mixed>> $rows */
            function otherArray(array $rows): void {
                if (preg_match("/^[0-9]+$/D", $_GET["k"])) {
                    foreach ($rows as &$row) {
                        $row["id"] = 1;
                        echo $_GET["k"]; // TaintedHtml, TaintedTextWithQuotes
                    }
                    echo $_GET["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function nested(): void {
                $a = $_GET;
                foreach ($a as &$b) {
                    foreach ($b as &$c) {
                        if (preg_match("/^[0-9]+$/D", $a["k"]["l"])) {
                            $c = $_POST["b"];
                            echo $a["k"]["l"]; // TaintedHtml, TaintedTextWithQuotes
                        }
                    }
                }
            }
            function value(): void {
                $a = $_GET;
                foreach ($a as &$value) {
                    if (preg_match("/^[0-9]+$/D", $a["k"])) {
                        echo $a["k"];
                        $value = $_POST["b"];
                        echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                    }
                }
                $value = "";
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $value = $_POST["b"];
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function register(callable $f): void {
                $GLOBALS["f"] = $f;
            }
            function closure(): void {
                $a = $_GET;
                register(function () use (&$a): void { $a["k"] = $_POST["b"]; });
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    ($GLOBALS["f"])();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function fill(): void {
                global $global;
                $global["k"] = (string) $_GET["b"];
            }
            /** @param array<string, string> $a */
            function parameter(array &$a): void {
                $a["k"] = (string) $_GET["a"];
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    fill();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            $global = [];
            parameter($global);
            function unknown(string $name): void {
                $a = $_GET;
                $b = &$$name;
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $b = $_POST;
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function bound(string $name): void {
                $a = $_GET;
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    global $$name;
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        yield 'an item written through a reference something else keeps' => ['<?php
            final class Holder {
                /** @var array<string, mixed> */
                public array $held = [];
                public string $item = "";
                /** @param array<string, mixed> $a */
                public function __construct(array &$a) { $this->held = &$a; }
                public function bind(string &$a): void { $this->item = &$a; }
                public function next(): void {
                    $this->held["k"] = $_POST["b"];
                    $this->item = (string) $_POST["b"];
                }
                /** @param array<string, string> $a */
                public function itemOf(array &$a): void { $this->item = &$a["k"]; }
            }
            interface Binder {
                /** @param array<string, mixed> $a */
                public function bind(array &$a): void;
                public function fetch(): void;
            }
            /** @param array<string, mixed> $a */
            function generate(array &$a): Generator {
                yield 1;
                $a["k"] = $_POST["b"];
                yield 2;
            }
            function object(): void {
                $a = $_GET;
                $holder = new Holder($a);
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $holder->next();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function item(Holder $holder): void {
                $a = ["k" => (string) $_GET["a"]];
                $holder->bind($a["k"]);
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $holder->next();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function generator(): void {
                $a = $_GET;
                $generator = generate($a);
                $generator->current();
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $generator->next();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function generatorOfClosure(): void {
                $a = $_GET;
                $generate = function (array &$b): Generator {
                    yield 1;
                    $b["k"] = $_POST["b"];
                    yield 2;
                };
                $generator = $generate($a);
                $generator->current();
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $generator->next();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function itemOfArray(Holder $holder): void {
                $a = ["k" => (string) $_GET["a"]];
                $holder->itemOf($a);
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $holder->next();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function withoutBody(Binder $binder): void {
                $a = $_GET;
                $binder->bind($a);
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $binder->fetch();
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function notKept(): void {
                $a = $_GET;
                sort($a);
                if (preg_match("/^[0-9]+$/D", $a[0])) {
                    echo $a[0];
                }
            }
        '];

        yield 'an item written through a destructuring by reference' => ['<?php
            function byList(): void {
                $a = [(string) $_GET["a"]];
                [&$b] = $a;
                if (preg_match("/^[0-9]+$/D", $a[0])) {
                    $b = $_POST["b"];
                    echo $a[0]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function byKey(): void {
                $a = $_GET;
                ["k" => &$b] = $a;
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    $b = $_POST["b"];
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function nestedLists(): void {
                $a = [[(string) $_GET["a"]]];
                [[&$b]] = $a;
                if (preg_match("/^[0-9]+$/D", $a[0][0])) {
                    $b = $_POST["b"];
                    echo $a[0][0]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function otherArray(): void {
                $a = [(string) $_GET["a"]];
                [&$b] = $a;
                if (preg_match("/^[0-9]+$/D", $_GET["k"])) {
                    $b = $_POST["b"];
                    echo $_GET["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function &query(): array {
                return $_GET;
            }
            function returned(): void {
                ["k" => &$b] = query();
                if (preg_match("/^[0-9]+$/D", $_GET["k"])) {
                    $b = $_POST["b"];
                    echo $_GET["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function returnedWhole(): void {
                $b = &query();
                if (preg_match("/^[0-9]+$/D", $_GET["k"])) {
                    $b["k"] = $_POST["b"];
                    echo $_GET["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function byForeach(): void {
                $a = [[(string) $_GET["a"]]];
                foreach ($a as [&$b]) {}
                if (preg_match("/^[0-9]+$/D", $a[0][0])) {
                    $b = $_POST["b"];
                    echo $a[0][0]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        '];

        yield 'an item written before a goto back to its read' => ['<?php
            function back(): void {
                $a = $_GET;
                if (!preg_match("/^[0-9]+$/D", $a["k"])) {
                    return;
                }
                echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                read:
                echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                $a["k"] = $_POST["b"];
                if (rand(0, 1)) {
                    goto read;
                }
            }
        '];

        yield 'an item written by a function that writes local variables, before PHP 8' => ['<?php
            function parse(): void {
                $a = $_GET;
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    echo $a["k"];
                    parse_str((string) $_POST["b"]);
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function code(string $code): void {
                $a = $_GET;
                if (preg_match("/^[0-9]+$/D", $a["k"])) {
                    assert();
                    assert(is_string($code));
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                    assert($code);
                    echo $a["k"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
        ', '7.4'];

        yield 'a scheme whose colon is an entity' => ['<?php
            $a = (string) $_GET["a"];
            echo "<a href=\"" . preg_replace("/[^\w;\/]/", "", $a) . "\">";
            echo "<a href=\"" . preg_replace("/[^\w&;\/]/", "", $a) . "\">"; // TaintedHtml, TaintedUrlScheme
        '];
    }
}
