<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;

use const DIRECTORY_SEPARATOR;

final class SuperGlobalsTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testWritingGlobalsAsAWholeIsACompileError(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(int $i): void {
                    $GLOBALS = [];
                    $GLOBALS += [];
                    $GLOBALS ??= [];
                    $GLOBALS++;
                    unset($GLOBALS);
                    [$GLOBALS] = [[]];
                    ["k" => $GLOBALS] = ["k" => []];
                    foreach ([[]] as $GLOBALS) {}
                    $GLOBALS = &$i;
                    $a = [&$GLOBALS];
                    $r = &$GLOBALS;
                    $GLOBALS[] = 1;
                    array_push($GLOBALS[], 1);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'ParseError',
            )),
        );

        $modified = '$GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax';

        self::assertSame(
            [
                '3:21 ' . $modified,
                '4:21 ' . $modified,
                '5:21 ' . $modified,
                '6:21 ' . $modified,
                '7:27 ' . $modified,
                '8:22 ' . $modified,
                '9:29 ' . $modified,
                '10:38 ' . $modified,
                '11:21 ' . $modified,
                '12:28 ' . $modified,
                '13:27 Cannot acquire reference to $GLOBALS',
                '14:21 Cannot append to $GLOBALS',
                '15:32 Cannot append to $GLOBALS',
            ],
            $issues,
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'aCopyOfASuperGlobalIsDefined' => [
            'code' => '<?php
                function save(): void {
                    $session = $_SESSION;

                    try {
                        session_write_close();
                    } finally {
                        if ($_SESSION) {
                            $_SESSION = $session;
                        }
                    }

                    echo count($session);
                }',
            'assertions' => [],
        ];

        yield 'http_response_headerIsList' => [
            'code' => '<?php
                /** @return non-empty-list<non-falsy-string> */
                function returnsList(): array {
                    if (!isset($http_response_header)) {
                        throw new \RuntimeException();
                    }
                    return $http_response_header;
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['DeprecatedSyntax'],
        ];

        yield 'COOKIE keys can be ints' => [
            'code' => '<?php
                $cookies = $_COOKIE;
            ',
            'assertions' => [
                '$cookies===' => 'array<int|non-empty-string, non-empty-array<int|non-empty-string, array<int|non-empty-string, mixed>|string>|string>',
            ],
        ];

        yield 'ENV has scalar entries only' => [
            'code' => '<?php
                /** @return array<array-key, scalar> */
                function f(): array {
                    return $_ENV;
                }
            ',
        ];

        yield 'session_unset clears SESSION' => [
            'code' => '<?php
                $_SESSION["foo"] = 42;
                session_unset();
                $session = $_SESSION;
            ',
            'assertions' => [
                '$session===' => 'array<never, never>',
            ],
        ];

        yield 'SERVER REQUEST_TIME range does not depend on the current time' => [
            'code' => '<?php
                $time = null;
                if (isset($_SERVER["REQUEST_TIME"])) {
                    $time = $_SERVER["REQUEST_TIME"];
                }
            ',
            'assertions' => [
                '$time===' => 'int<1, max>|null',
            ],
        ];

        yield 'SERVER keys that are empty in CLI are possibly undefined strings' => [
            'code' => '<?php
                $document_root = $_SERVER["DOCUMENT_ROOT"] ?? null;
                $script_filename = $_SERVER["SCRIPT_FILENAME"] ?? null;
                $path_translated = $_SERVER["PATH_TRANSLATED"] ?? null;
                $env_document_root = $_ENV["DOCUMENT_ROOT"] ?? null;
            ',
            'assertions' => [
                '$document_root===' => 'null|string',
                '$script_filename===' => 'null|string',
                '$path_translated===' => 'null|string',
                '$env_document_root===' => 'null|string',
            ],
        ];

        yield 'SERVER keys the client or the environment may leave empty are strings' => [
            'code' => '<?php
                $referer = $_SERVER["HTTP_REFERER"] ?? null;
                $agent = $_SERVER["HTTP_USER_AGENT"] ?? null;
                $auth_user = $_SERVER["PHP_AUTH_USER"] ?? null;
                $home = $_SERVER["HOME"] ?? null;
                $env_home = $_ENV["HOME"] ?? null;
                $path = $_SERVER["PATH"] ?? null;
                $user = $_SERVER["USER"] ?? null;
                $referer === "";
            ',
            'assertions' => [
                '$referer===' => 'null|string',
                '$agent===' => 'null|string',
                '$auth_user===' => 'null|string',
                '$home===' => 'null|string',
                '$env_home===' => 'null|string',
                '$path===' => 'null|string',
                '$user===' => 'null|string',
            ],
        ];

        yield 'ENV entries are the environment, not the server' => [
            'code' => '<?php
                $addr = $_ENV["REMOTE_ADDR"] ?? null;
                $time = $_ENV["REQUEST_TIME"] ?? null;
            ',
            'assertions' => [
                '$addr===' => 'null|string',
                '$time===' => 'null|string',
            ],
        ];

        yield 'globalSuperGlobalKeepsItsType' => [
            'code' => '<?php
                function printers(): string {
                    global $_SESSION;

                    $session = $_SESSION;
                    /** @psalm-check-type-exact $session = array<non-empty-string, mixed> */;

                    return var_export($_SESSION["printers"], true);
                }
            ',
        ];

        yield 'globalSuperGlobalReadInTheFileScopeKeepsItsType' => [
            'code' => '<?php
                echo count($_SESSION);

                function printers(): string {
                    global $_SESSION;

                    return var_export($_SESSION["printers"], true);
                }
            ',
        ];

        yield 'globalSuperGlobalReadInAFileScopeTryIsDefined' => [
            'code' => '<?php
                try {
                    echo count($_SESSION);
                } catch (Exception $e) {
                }

                function snapshot(): void {
                    global $_SESSION;

                    $snapshot = $_SESSION;
                    var_export($snapshot);
                }
            ',
        ];

        yield 'superGlobalPassedByReferenceInAFunction' => [
            'code' => '<?php
                function byRef(array &$a): void {}

                function f(): void {
                    byRef($_SESSION);
                }
            ',
        ];

        yield 'superGlobalPassedByReferenceInTheFileScope' => [
            'code' => '<?php
                function byRef(array &$a): void {}

                byRef($_SESSION);
            ',
        ];

        yield 'superGlobalReadThenPassedByReference' => [
            'code' => '<?php
                function byRef(array &$a): void {}

                echo count($_SESSION);
                byRef($_SESSION);
            ',
        ];

        yield 'superGlobalPassedByReferenceTakesTheOutType' => [
            'code' => '<?php
                /** @param-out list<int> $a */
                function byRef(array &$a): void {
                    $a = [1];
                }

                function f(): void {
                    byRef($_GET);
                    $get = $_GET;
                    /** @psalm-check-type-exact $get = list<int> */;
                }
            ',
        ];

        yield 'superGlobalPassedToAMethodOfAnUnknownClass' => [
            'code' => '<?php
                /** @psalm-suppress MixedMethodCall */
                function f(mixed $o): void {
                    $o->save($_SESSION);
                    $session = $_SESSION;
                    /** @psalm-check-type-exact $session = array<non-empty-string, mixed> */;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'superGlobalPassedToAnArraySortFunction' => [
            'code' => '<?php
                function f(): void {
                    asort($_SESSION);
                    $session = $_SESSION;
                    /** @psalm-check-type-exact $session = array<non-empty-string, mixed> */;
                }
            ',
        ];

        yield 'globalHttpResponseHeaderIsNullWhenUnset' => [
            'code' => '<?php
                function headers(): void {
                    global $http_response_header;
                    /** @psalm-check-type-exact $http_response_header = non-empty-list<non-falsy-string>|null */;
                }
            ',
        ];

        yield 'superGlobalAssignedInAnIfOnlyKeepsItsDefaultType' => [
            'code' => '<?php
                function f(): void {
                    if (rand(0, 1)) {
                        $_SESSION = ["a" => 1];
                    }

                    $session = $_SESSION;
                    /** @psalm-check-type-exact $session = array<non-empty-string, mixed> */;
                }
            ',
        ];

        yield 'superGlobalAssignedInATryOnlyKeepsItsDefaultType' => [
            'code' => '<?php
                function f(): void {
                    try {
                        $_SESSION = ["a" => 1];
                    } catch (Exception) {
                    }

                    $session = $_SESSION;
                    /** @psalm-check-type-exact $session = array<non-empty-string, mixed> */;
                }
            ',
        ];

        yield 'superGlobalAssignedInALoopOnlyKeepsItsDefaultType' => [
            'code' => '<?php
                function f(int $n): void {
                    while ($n-- > 0) {
                        $_SESSION = ["a" => 1];
                    }

                    $session = $_SESSION;
                    /** @psalm-check-type-exact $session = array<non-empty-string, mixed> */;
                }
            ',
        ];

        yield 'superGlobalAssignedOnEveryPathHasTheAssignedType' => [
            'code' => '<?php
                function f(): void {
                    if (rand(0, 1)) {
                        $_SESSION = ["a" => 1];
                    } else {
                        $_SESSION = ["a" => 2];
                    }

                    $session = $_SESSION;
                    /** @psalm-check-type-exact $session = array{a: 1|2} */;
                }
            ',
        ];

        yield 'superGlobalAssignedUnconditionallyHasTheAssignedType' => [
            'code' => '<?php
                function f(): void {
                    $_SESSION = ["a" => 1];

                    $session = $_SESSION;
                    /** @psalm-check-type-exact $session = array{a: 1} */;
                }
            ',
        ];
        yield 'globalsWrittenAsAWholeBeforePhp81' => [
            'code' => '<?php
                function f(): void {
                    unset($GLOBALS);
                    $GLOBALS = [];
                    $r = &$GLOBALS;
                    $GLOBALS[] = 1;
                    sort($GLOBALS);
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'itemsOfGlobalsAreWritable' => [
            'code' => '<?php
                function f(int $i): void {
                    $GLOBALS["a"] = 1;
                    $GLOBALS["b"]["c"] = 1;
                    $GLOBALS["d"][] = 1;
                    unset($GLOBALS["a"]);
                    [$GLOBALS["e"]] = [1];
                    $GLOBALS["f"] = &$i;
                    $copy = $GLOBALS;
                    foreach ($GLOBALS as $name => $_) {
                        echo $name;
                    }
                    extract($GLOBALS);
                }

                function g(): void {
                    Extract($GLOBALS);
                }

                function h(): void {
                    Array_Multisort($GLOBALS);
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['MixedArrayAssignment', 'WrongCaseFunction'],
            'php_version' => '8.1',
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        yield 'undefined http_response_header' => [
            'code' => '<?php
                /** @return non-empty-list<non-falsy-string> */
                function returnsList(): array {
                    return $http_response_header;
                }
            ',
            'error_message' => 'InvalidReturnStatement',
            'error_levels' => ['DeprecatedSyntax'],
        ];

        yield 'aCopyOfHttpResponseHeaderIsPossiblyUndefined' => [
            'code' => '<?php
                function headers(): void {
                    $headers = $http_response_header;
                    echo count($headers);
                }
            ',
            'error_message' => 'PossiblyUndefinedVariable',
            'error_levels' => ['DeprecatedSyntax'],
        ];

        yield 'superGlobalPassedByReferenceKeepsItsType' => [
            'code' => '<?php
                function byRef(string &$a): void {}

                function f(): void {
                    byRef($_SESSION);
                }
            ',
            'error_message' => 'InvalidArgument',
        ];

        yield 'httpResponseHeaderPassedByReferenceMayNotBeSet' => [
            'code' => '<?php
                function byRef(array &$a): void {}

                function f(): void {
                    byRef($http_response_header);
                }
            ',
            'error_message' => 'NullReference',
        ];

        yield 'access SESSION key after session_unset' => [
            'code' => '<?php
                $_SESSION["foo"] = 42;
                session_unset();
                echo $_SESSION["foo"];
            ',
            'error_message' => 'EmptyArrayAccess',
        ];

        yield 'SERVER REQUEST_TIME shape in issue message does not depend on the current time' => [
            'code' => '<?php
                echo $_SERVER["REQUEST_TIME"];
            ',
            'error_message' => 'REQUEST_TIME?: int<1, max',
        ];

        yield 'ENV HOME is possibly undefined' => [
            'code' => '<?php
                function home(): string {
                    return $_ENV["HOME"];
                }
            ',
            'error_message' => 'PossiblyUndefinedArrayOffset',
        ];

        yield 'assigningGlobalsAsAWholeIsACompileError' => [
            'code' => '<?php
                function reset_globals(): void {
                    $GLOBALS = [];
                }
            ',
            'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - $GLOBALS can only be modified using the $GLOBALS[$name] = $value syntax',
            'error_levels' => [],
            'php_version' => '8.1',
        ];

        yield 'bindingGlobalsByReferenceIsACompileError' => [
            'code' => '<?php
                function globals(): array {
                    $globals = &$GLOBALS;
                    return $globals;
                }
            ',
            'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:33 - Cannot acquire reference to $GLOBALS',
            'error_levels' => [],
            'php_version' => '8.1',
        ];

        yield 'passingGlobalsByReferenceThrows' => [
            'code' => '<?php
                function sorted_globals(): void {
                    ksort($GLOBALS);
                }
            ',
            'error_message' => 'InvalidPassByReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27 - Parameter 1 of ksort is passed by reference, which $GLOBALS can\'t be since PHP 8.1',
            'error_levels' => [],
            'php_version' => '8.1',
        ];
    }
}
