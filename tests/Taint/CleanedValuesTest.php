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
        yield 'checks with errors suppressed' => ['<?php
            function aroundTheCheck(): void {
                $a = (string) $_GET["a"];
                if (@preg_match("/^[0-9]+$/D", $a)) {
                    echo $a;
                }
            }
            function aroundTheComparedCheck(): void {
                $a = (string) $_GET["a"];
                if (@preg_match("/^[0-9]+$/D", $a) === 1) { echo $a; }
                if (1 === @preg_match("/^[0-9]+$/D", $a)) { echo $a; }
                if (@preg_match("/^[0-9]+$/D", $a) == 1) { echo $a; }
                if (@preg_match("/^[0-9]+$/D", $a) !== 1) {} else { echo $a; }
                if (@preg_match("/\W/", $a) === 0) { echo $a; }
                if (@preg_match("/\W/", $a) !== 1) { echo $a; }
                if (@preg_match("/\W/", $a) !== 0) {} else { echo $a; }
                if (@preg_match("/^[0-9]+$/D", $a) !== 1) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                if (@preg_match("/^[0-9]+$/D", $a) === 0) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                if (@preg_match("/\W/", $a) === 1) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                if (@preg_match("/\W/", $a) !== 0) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                if (@preg_match("/^[0-9]+$/D", $_GET["a"]) === 1) {
                    echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            function aroundTheComparedPrefix(): void {
                $a = (string) realpath((string) $_GET["a"]);
                if (@strpos($a, "/var/app/") === 0) { unlink($a); }
                if (@strpos($a, "/var/app/") !== 0) { unlink($a); } // TaintedFile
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
                echo $_GET["a"]; // TaintedHtml, TaintedTextWithQuotes
            }
            /** @param array{user: A, name: string} $a */
            function ofAMissingItem(array $a): void {
                if (!@$a["user"]) {
                    echo $a["name"]; // TaintedHtml, TaintedTextWithQuotes
                }
                if (!is_object(@$a["user"])) {
                    echo $a["name"]; // TaintedHtml, TaintedTextWithQuotes
                }
                if (!@is_object($a["user"])) {
                    echo $a["name"]; // TaintedHtml, TaintedTextWithQuotes
                }
            }
            class A {}
            ofAMissingItem((array) $_GET["a"]);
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

        yield 'urlencode() in the query of an unknown URL' => ['<?php
            function get(string $url, string $b): void {
                $a = (string) $_GET["a"];
                get_headers($url . "?a=" . urlencode($a));
                file_get_contents($url . "?a=" . urlencode($a)); // TaintedFile
                file_get_contents($url . "?a=" . rawurlencode($a) . "&b=" . \urlencode($a) . "#c"); // TaintedFile
                file_get_contents($url . "?b=" . $b . "&a=" . urlencode($a)); // TaintedFile
                file_get_contents("$url?b=$b&a=" . urlencode($a)); // TaintedFile
                file_get_contents($url . ("?a=" . urlencode($a) . "&b=" . urlencode($a))); // TaintedFile
                file_get_contents($url . "?a=" . $b . ("&a=" . urlencode($a))); // TaintedFile
                file_get_contents($url . "#a-" . urlencode($a)); // TaintedFile
                file_get_contents(sprintf("%2\$s?a=%1\$s", urlencode($a), $url)); // TaintedFile
                file_get_contents(sprintf("%s?a=%s&b=%s", $url, urlencode($a), rawurlencode($a))); // TaintedFile
                $appended = $url;
                $appended .= "?a=" . urlencode($a);
                $appended .= "&b=" . $b;
                file_get_contents($appended); // TaintedFile
                header("Location: " . $url . "?a=" . urlencode($a));
            }
        '];

        yield 'urlencode() in the query of an unknown URL may choose a local file' => ['<?php
            function get(string $url, DOMDocument $document): void {
                $a = (string) $_GET["a"];
                // libxml decodes `%2F..%2F`
                $document->save($url . "?a=" . urlencode($a)); // TaintedFile
                file_put_contents($url . "?a=" . urlencode($a), ""); // TaintedFile
                $curl = curl_init();
                curl_setopt($curl, CURLOPT_URL, $url . "?a=" . urlencode($a)); // TaintedFile
            }
        '];

        yield 'urlencode() out of the query of an unknown URL' => ['<?php
            function get(string $url, string $b): void {
                $a = (string) $_GET["a"];
                file_get_contents(urlencode($a)); // TaintedFile, TaintedSSRF
                file_get_contents(urlencode($a) . "?a="); // TaintedFile, TaintedSSRF
                file_get_contents("http://" . urlencode($a) . "?a="); // TaintedFile, TaintedSSRF
                file_get_contents($url . urlencode($a)); // TaintedFile, TaintedSSRF
                file_get_contents($url . "/" . urlencode($a)); // TaintedFile, TaintedSSRF
                file_get_contents($url . "&a=" . urlencode($a)); // TaintedFile, TaintedSSRF
                file_get_contents($a . "?a=" . urlencode($b)); // TaintedFile, TaintedSSRF
                file_get_contents($url . "?a=" . $a); // TaintedFile, TaintedSSRF
                file_get_contents($url . "?a=" . $a . "&b=" . urlencode($a)); // TaintedFile, TaintedSSRF
                file_get_contents($url . ("?a=" . urlencode($a) . $a)); // TaintedFile, TaintedSSRF
                file_get_contents($url . ($a . "?a=" . urlencode($a))); // TaintedFile, TaintedSSRF
                file_get_contents($url . (urlencode($a) . "?a=" . urlencode($a))); // TaintedFile, TaintedSSRF
                file_get_contents(sprintf("%s?a=%s", $url, $a)); // TaintedFile, TaintedSSRF
                file_get_contents(sprintf("%s?a=%s", $a, urlencode($b))); // TaintedFile, TaintedSSRF
                file_get_contents(sprintf("%s%s?a=", $url, urlencode($a))); // TaintedFile, TaintedSSRF
                file_get_contents(sprintf("%1\$s?a=%1\$s", urlencode($a))); // TaintedFile, TaintedSSRF
                file_get_contents(vsprintf("%s?a=%s", [$url, $a])); // TaintedFile, TaintedSSRF
                $separator = $b === "" ? "?" : "&";
                file_get_contents($url . $separator . "a=" . urlencode($a)); // TaintedFile, TaintedSSRF
            }
        '];

        yield 'urlencode() as a server after an unknown URL and a query' => ['<?php
            function get(string $url, string $b): void {
                $a = (string) $_GET["a"];
                get_headers("php://filter/read=string.toupper?a=b/resource=http://" . urlencode($a)); // TaintedSSRF
                get_headers($url . "?a=b/resource=http://" . urlencode($a) . "/x"); // TaintedSSRF
                get_headers($url . "?a=b/resource=" . "http" . ":/" . "/" . urlencode($a)); // TaintedSSRF
                get_headers($url . ("?a=b/resource=http://" . urlencode($a))); // TaintedSSRF
                get_headers($url . "?a=/" . urlencode($a)); // TaintedSSRF
                get_headers($url . "?a=http://b." . urlencode($a)); // TaintedSSRF
                get_headers($url . "?a=http://b@" . urlencode($a)); // TaintedSSRF
                get_headers($url . "?a=" . $b . urlencode($a)); // TaintedSSRF
                get_headers("$url?a=$b" . urlencode($a)); // TaintedSSRF
                get_headers(sprintf("%s?a=b/resource=http://%s", $url, urlencode($a))); // TaintedSSRF
                get_headers(sprintf("%s?a=%s%s", $url, $b, urlencode($a))); // TaintedSSRF
                get_headers(sprintf("%s?a=b/resource=http:%\'/20s", $url, urlencode($a))); // TaintedSSRF
                get_headers(sprintf("%s%%3F%s", $url, urlencode($a))); // TaintedSSRF
                get_headers(sprintf($b === "" ? "%s?a=%s" : "%s/%s", $url, urlencode($a))); // TaintedSSRF
                ldap_connect($url . "??sub ldap://" . urlencode($a)); // TaintedSSRF
                ldap_connect($url . "??sub " . urlencode($a)); // TaintedSSRF
            }
        '];

        yield 'urlencode() in a query cut or decoded afterwards' => ['<?php
            function get(string $url, int $length): void {
                $query = $url . "?a=" . urlencode((string) $_GET["a"]);
                file_get_contents(urldecode($query)); // TaintedFile, TaintedSSRF
                file_get_contents(substr($query, $length)); // TaintedFile, TaintedSSRF
                file_get_contents(explode("=", $query)[1] ?? ""); // TaintedFile, TaintedSSRF
                file_get_contents(urldecode(sprintf("%s?a=%s", $url, urlencode((string) $_GET["a"])))); // TaintedFile, TaintedSSRF
            }
        '];

        yield 'in_array() without its strict argument' => ['<?php
            $a = (string) $_GET["a"];
            /** @var mixed $decoded */
            $decoded = json_decode((string) $_GET["b"]);
            if (in_array($a, ["asc", "desc"])) { echo $a; }
            final class Sort { const ASC = "asc"; const ALL = [self::ASC, "desc"]; }
            if (in_array($a, [Sort::ASC, "desc"])) { echo $a; }
            if (in_array($a, Sort::ALL)) { echo $a; }
            if (!in_array($a, ["asc", "desc"])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (in_array($a, ["asc", "0"])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (in_array($a, ["asc", 0])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (in_array($a, ["asc", $_GET["d"]])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            $list = ["asc", "desc"];
            // any function may write a global variable
            if (in_array($a, $list)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            /** @param "b"|"c" $b */
            function documented(string $b): void {
                $a = (string) $_GET["a"];
                if (in_array($a, ["a", $b])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                if (in_array($a, ["a", "x$b"])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            }
            function writesIt(): void { $_GET["c"] = $_POST["c"]; }
            if (in_array($_GET["c"], ["asc", "desc"])) {
                writesIt();
                echo $_GET["c"]; // TaintedHtml, TaintedTextWithQuotes
            }
            if (in_array($decoded, ["asc", "desc"])) { echo $decoded; } // TaintedHtml, TaintedTextWithQuotes

            if (!in_array($a, ["asc", "desc"])) { $a = "asc"; }
            echo $a;
        '];

        yield 'isset() on the keys of a constant' => ['<?php
            class A {
                const MAP = ["a" => 1, "b" => ["c" => 1]];
                /** @var array{a: int} */
                public array $items = ["a" => 1];
                public static function check(string $a): void {
                    if (isset(self::MAP["b"][$a])) { echo $a; }
                }
            }
            $a = (string) $_GET["a"];
            $b = (string) $_GET["b"];
            $map = ["a" => 1];
            $object = new A();
            A::check($a);
            if (isset(A::MAP[$a])) { echo $a; }
            if (!empty(A::MAP[$a])) { echo $a; }

            if (!isset(A::MAP[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (empty(A::MAP[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(A::MAP[$a]) || $b) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            // code Psalm does not follow may write a variable or a property
            if (isset($map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset($object->items[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            /** @var array<string, int> $data */
            $data = [];
            $c = (string) $_GET["c"];
            if (isset(A::MAP[$c], $data[$c = $b])) { echo $c; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(A::MAP[$_GET["c"]])) { echo $_GET["c"]; } // TaintedHtml, TaintedTextWithQuotes
            /** @param array{a: int} $map */
            function withDefault(array $map): void {
                if (!$map) { $map = ["a" => 1]; }
                $a = (string) $_GET["a"];
                if (isset($map[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            }
        '];

        yield 'isset() on the keys of a global constant' => ['<?php
            namespace N;

            const MAP = ["asc" => 1, "desc" => 2];
            const NESTED = ["a" => ["x" => 1], "b" => ["y" => 2]];
            define("DEFINED", ["a" => 1]);

            function check(string $a): void {
                if (isset(MAP[$a])) { echo $a; }
            }
            check((string) $_GET["a"]);

            $a = (string) $_GET["a"];
            $b = (string) $_GET["b"];
            $mixed = $_GET["c"];
            if (isset(MAP[$a])) { echo $a; }
            if (isset(\DEFINED[$a])) { echo $a; }
            if (isset(MAP[$mixed])) { echo $mixed; }
            if (isset(NESTED["a"][$a])) { echo $a; }
            if (isset(NESTED[$a]["x"])) { echo $a; }
            if (isset(NESTED[$a][$b])) { echo $a . $b; }
            echo isset(MAP[$a]) ? $a : "asc";

            if (!isset(MAP[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(MAP[$a]) || $b) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(MAP[$a])) { echo $b; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(NESTED["a"][$a]["z"][$b])) { echo $b; } // TaintedHtml, TaintedTextWithQuotes
            // code Psalm does not follow may write an item or a property
            if (isset(MAP[$_GET["d"]])) { echo $_GET["d"]; } // TaintedHtml, TaintedTextWithQuotes
            $order = MAP[$a] ?? 1;
            echo $a . $order; // TaintedHtml, TaintedTextWithQuotes
            if (isset(MAP[$a])) {
                $a = $b;
                echo $a; // TaintedHtml, TaintedTextWithQuotes
            }
            /** @param array<string, int> $data */
            function writtenByALaterOperand(array $data, string $b): void {
                $a = (string) $_GET["a"];
                if (isset(MAP[$a], $data[$a = $b])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                $a = (string) $_GET["a"];
                if (isset($data[$a = $b], MAP[$a])) { echo $a; }
                $a = (string) $_GET["a"];
                if (isset(MAP[$a], $data[$b])) { echo $a; }
            }
            writtenByALaterOperand([], (string) $_GET["b"]);

            if (!isset(MAP[$b])) { return; }
            echo $b;
        '];

        yield 'isset() on the keys of a global constant that Psalm does not know' => ['<?php
            define("FROM_INPUT", [(string) $_GET["k"] => 1]);
            define("SPREAD", ["a" => 1, ...$_GET]);
            /** @var array{a: int} $decoded */
            $decoded = json_decode((string) $_GET["json"], true);
            define("DECODED", $decoded);
            define("NESTED", ["x" => $decoded]);
            if (rand(0, 1)) { define("TWICE", ["a" => 1]); } else { define("TWICE", [(string) $_GET["k"] => 1]); }
            $a = (string) $_GET["a"];
            if (isset(TWICE[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(FROM_INPUT[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(SPREAD[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(DECODED[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(NESTED["x"][$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
        '];

        yield 'isset() on the keys of an array written in the condition' => ['<?php
            const KEY = "c";
            $a = (string) $_GET["a"];
            $b = (string) $_GET["b"];
            if (isset(["asc" => 1, KEY => 2][$a])) { echo $a; }
            if (isset([1 => "a", 5 => "b"][$a])) { echo $a; }
            if (isset(["a", "b"][$a])) { echo $a; }

            if (isset(["asc" => 1, $b => 2][$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (isset(["asc" => 1, ...$_GET][$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            /**
             * @param array{a: int} $array
             * @param "b"|"c" $key
             */
            function documented(array $array, string $key): void {
                $a = (string) $_GET["a"];
                if (isset(["x" => $array]["x"][$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                if (isset(["x" => 1, ...$array][$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
                if (isset(["x" => 1, $key => 1][$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            }
            if (isset("text"[$a])) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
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
            // neither returns true
            if (preg_match("/[^a-z]/", $a) !== true) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (@preg_match("/[^a-z]/", $a) !== true) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (@preg_match("/[^a-z]/", $a) === false) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (true !== strpbrk($a, "<>\"\'`(=&")) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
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
        yield 'patterns PHP refuses' => ['<?php
            $a = (string) $_GET["a"];
            if (!preg_match("/[^a-z\/]/", $a)) { echo $a; }
            if (!preg_match("#[^a-z/]#", $a)) { echo $a; }
            if (!preg_match("/[^a-z/]/", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (!preg_match("{[^a-z}]}", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
        '];

        yield 'characters refused by preg_match() or strpbrk(), before PHP 8' => ['<?php
            /** @param string $a */
            function documented($a): void {
                if (!$a) { return; }
                if (!preg_match("/[^a-z]/", $a)) { echo $a["b"]; } // TaintedHtml, TaintedTextWithQuotes
                if (!strpbrk($a, "<>\"\'")) { echo $a["b"]; } // TaintedHtml, TaintedTextWithQuotes
            }
            documented($_GET["a"]);
            $a = (string) $_GET["a"];
            if (!preg_match("/[^a-z]/", $a)) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (preg_match("/[^a-z]/", $a) === 0) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
            if (strpbrk($a, "<>\"\'`(=&") === false) { echo $a; } // TaintedHtml, TaintedTextWithQuotes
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

        yield 'a scheme whose colon is an entity' => ['<?php
            $a = (string) $_GET["a"];
            echo "<a href=\"" . preg_replace("/[^\w;\/]/", "", $a) . "\">";
            echo "<a href=\"" . preg_replace("/[^\w&;\/]/", "", $a) . "\">"; // TaintedHtml, TaintedUrlScheme
        '];
    }
}
