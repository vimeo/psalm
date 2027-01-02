<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class TryCatchTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testAPureCallOnAnArgumentReassignedInAReturningBranchIsNotRememberedInTheCatch(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function mt(): void {}

                function f(string $s, string $other): void {
                    if (trim($s) !== "a") {
                        return;
                    }
                    try {
                        if (rand(0, 1)) {
                            $s = $other;
                            mt();
                            return;
                        }
                    } catch (RuntimeException $_) {
                        $t = trim($s);
                        /** @psalm-trace $t */
                        echo $t;
                    }
                }

                function g(string $s, string $other): void {
                    if (trim($s) !== "a") {
                        return;
                    }
                    try {
                        if (rand(0, 1)) {
                            $s = $other;
                            mt();
                            throw new RuntimeException();
                        }
                    } catch (RuntimeException $_) {
                        $t = trim($s);
                        /** @psalm-trace $t */
                        echo $t;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Trace 17:25 $t: string',
                'Trace 34:25 $t: string',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAPureCallCheckedOnlyInALaterCatchIsNotRememberedAfterTheTry(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function mt(): void {}

                function f(string $s): void {
                    try {
                        mt();
                        return;
                    } catch (RuntimeException $_) {
                    } catch (LogicException $_) {
                        if (trim($s) !== "a") {
                            return;
                        }
                    }
                    $t = trim($s);
                    /** @psalm-trace $t */
                    echo $t;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Trace 16:21 $t: string',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAConditionOnAPureCallInTheTryBodyDoesNotNarrowTheCallInTheCatch(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function mt(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function f(string $s): void {
                    try {
                        mt();
                        if (trim($s) !== "a") {
                            return;
                        }
                        echo 1;
                    } catch (Exception $_) {
                        $t = trim($s);
                        /** @psalm-trace $t */
                        echo $t;
                    }
                }

                function g(string $s): void {
                    try {
                        mt();
                        if (trim($s) !== "a") {
                            return;
                        }
                        echo 1;
                    } catch (Exception $_) {
                    }
                    $t = trim($s);
                    /** @psalm-trace $t */
                    echo $t;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Trace 18:25 $t: string',
                'Trace 33:21 $t: string',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAConditionOnAPureCallInTheTryBodyStillNarrowsTheCallAfterATryThatCatchesReturn(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function mt(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function g(string $s): void {
                    try {
                        mt();
                        if (trim($s) !== "a") {
                            return;
                        }
                    } catch (Exception $_) {
                        return;
                    }
                    $t = trim($s);
                    /** @psalm-trace $t */
                    echo $t;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Trace 19:21 $t: \'a\'',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAConditionOnAPureCallInTheTryBodyStillNarrowsTheCallAfterATryFinally(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function mt(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                /** @psalm-pure */
                function lookup(string $key): ?string {
                    return $key === "k" ? "v" : null;
                }

                function takesString(string $s): void {}

                function m(): void {
                    try {
                        mt();
                        if (lookup("k") === null) {
                            return;
                        }
                    } finally {
                        echo 1;
                    }
                    takesString(lookup("k"));
                    $t = lookup("k");
                    /** @psalm-trace $t */
                    echo $t;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Trace 27:21 $t: string',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAPropertyACallInAFinallyMayWriteIsForgottenAfterTheTry(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->remember_property_assignments_after_call = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Box {
                    public ?string $p = "s";

                    public function clear(): void {
                        $this->p = null;
                    }
                }

                function mayThrow(): void {
                    if (random_int(0, 1)) {
                        throw new Exception();
                    }
                }

                function takesString(string $s): void {
                    echo $s;
                }

                function inFinally(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        $o->clear();
                    }
                    takesString($o->p);
                }

                function inLoop(Box $o): void {
                    while (random_int(0, 1)) {
                        if ($o->p === null) {
                            return;
                        }
                        try {
                            echo "x";
                        } finally {
                            $o->clear();
                        }
                        takesString($o->p);
                    }
                }

                function aroundLoop(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    foreach ([1, 2] as $_) {
                        try {
                            echo "x";
                        } finally {
                            $o->clear();
                        }
                    }
                    takesString($o->p);
                }

                function inBranch(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    if (random_int(0, 1)) {
                        try {
                            echo "x";
                        } finally {
                            $o->clear();
                        }
                    }
                    takesString($o->p);
                }

                function beforeBreakOutOfSwitch(Box $o, int $i): void {
                    if ($o->p === null) {
                        return;
                    }
                    switch ($i) {
                        case 1:
                            try {
                                echo "x";
                            } finally {
                                $o->clear();
                            }
                            break;
                    }
                    takesString($o->p);
                }

                function onBreakOutOfSwitch(Box $o, int $i): void {
                    if ($o->p === null) {
                        return;
                    }
                    switch ($i) {
                        case 1:
                            try {
                                echo "x";
                                break;
                            } finally {
                                $o->clear();
                            }
                    }
                    takesString($o->p);
                }

                function afterCatch(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        mayThrow();
                    } catch (Exception) {
                        echo "c";
                    } finally {
                        $o->clear();
                    }
                    takesString($o->p);
                }

                function inNestedFinally(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        mayThrow();
                    } finally {
                        try {
                            mayThrow();
                        } finally {
                            $o->clear();
                        }
                    }
                    takesString($o->p);
                }

                function inBranchOfFinally(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        if (random_int(0, 1)) {
                            $o->clear();
                        }
                    }
                    takesString($o->p);
                }

                function narrowedInTry(Box $o): void {
                    try {
                        if ($o->p === null) {
                            return;
                        }
                    } finally {
                        $o->clear();
                    }
                    takesString($o->p);
                }

                function finallyAssignsToo(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        $o->clear();
                        $z = 1;
                    }
                    takesString($o->p);
                    echo $z;
                }

                function reportedOnceInFinally(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        $o->clear();
                        takesString($o->p);
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'PossiblyNullArgument 29:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 42:37 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 57:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 71:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 87:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 103:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 117:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 133:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 147:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 158:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 171:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 183:37 Argument 1 of takesString cannot be null, possibly null value provided',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAStaticPropertyACallInAFinallyWritesIsForgottenAfterTheTry(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->remember_property_assignments_after_call = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Box {
                    public static ?string $p = "s";
                }

                function clearBox(): void {
                    Box::$p = null;
                }

                function takesString(string $s): void {
                    echo $s;
                }

                function known(): void {
                    if (Box::$p === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        clearBox();
                    }
                    takesString(Box::$p);
                }

                function narrowedInTry(): void {
                    try {
                        if (Box::$p === null) {
                            return;
                        }
                    } finally {
                        clearBox();
                    }
                    takesString(Box::$p);
                }

                /** @psalm-capabilities read-globals|write-globals */
                function clearSession(): void {
                    $_SESSION["k"] = null;
                }

                function knownSuperglobal(): void {
                    if (!isset($_SESSION["k"]) || !is_string($_SESSION["k"])) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        clearSession();
                    }
                    takesString($_SESSION["k"]);
                }

                function superglobalNarrowedInTry(): void {
                    try {
                        if (!is_string($_SESSION["k"])) {
                            return;
                        }
                    } finally {
                        clearSession();
                    }
                    takesString($_SESSION["k"]);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'PossiblyNullArgument 23:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'PossiblyNullArgument 34:33 Argument 1 of takesString cannot be null, possibly null value provided',
                'MixedArgument 51:33 Argument 1 of takesString cannot be mixed, expecting string',
                'MixedArgument 62:33 Argument 1 of takesString cannot be mixed, expecting string',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAPropertyACallInAFinallyCannotWriteStaysNarrowedAfterTheTry(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->remember_property_assignments_after_call = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Box {
                    public ?string $p = "s";

                    public function clear(): void {
                        $this->p = null;
                    }

                    /** @psalm-mutation-free */
                    public function get(): int {
                        return 1;
                    }
                }

                function takesString(string $s): void {
                    echo $s;
                }

                function mutationFreeCall(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        echo $o->get();
                    }
                    takesString($o->p);
                }

                function variable(Box $o, ?string $s): void {
                    if ($s === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        $o->clear();
                    }
                    takesString($s);
                }

                function assignedAfterTheCall(Box $o): void {
                    try {
                        echo "x";
                    } finally {
                        $o->clear();
                        $o->p = "x";
                    }
                    takesString($o->p);
                }

                function checkedAfterTheCall(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        $o->clear();
                        if ($o->p === null) {
                            throw new Exception();
                        }
                    }
                    takesString($o->p);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAPropertyCheckedInAFinallyAfterACallHoldsThatTypeAfterTheTry(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->remember_property_assignments_after_call = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Box {
                    public ?string $p = "s";

                    public function clear(): void {
                        $this->p = null;
                    }
                }

                function f(Box $o): void {
                    if ($o->p === null) {
                        return;
                    }
                    try {
                        echo "x";
                    } finally {
                        $o->clear();
                        if ($o->p !== null) {
                            throw new Exception();
                        }
                    }
                    $p = $o->p;
                    /** @psalm-trace $p */
                    echo gettype($p);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Trace 24:21 $p: null',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAConditionOnAPureCallInTheTryBodyDoesNotNarrowACallWhoseArgumentIsReassignedInTheBody(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function mt(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function k(string $s, string $other): void {
                    if (trim($s) !== "a") {
                        return;
                    }
                    try {
                        $s = $other;
                        mt();
                        if (trim($s) !== "a") {
                            return;
                        }
                    } catch (Exception $_) {
                        $t = trim($s);
                        /** @psalm-trace $t */
                        echo $t;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Trace 21:25 $t: string',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testThrowOfAClassThatDoesNotExistIsOnlyReportedAsUndefined(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function rethrow(): void {
                    try {
                        echo 1;
                    } catch (Vendor\MissingException $e) {
                        throw $e;
                    }
                }

                function rethrowOneOfSeveral(): void {
                    try {
                        echo 1;
                    } catch (Vendor\MissingException | Exception $e) {
                        throw $e;
                    }
                }

                function throwNew(): void {
                    throw new Vendor\MissingException();
                }

                final class NotThrowable {}

                function notThrowable(NotThrowable $e): void {
                    throw $e;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'UndefinedClass 5:30',
                'UndefinedClass 13:30',
                'UndefinedClass 19:31',
                'InvalidThrow 25:21',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testANullCheckKeepsAVariableOfATryPossiblyUndefinedFromTheTry(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function s(): string {
                    return "s";
                }

                function afterTry(): void {
                    try {
                        $x = s();
                    } catch (Exception $e) {
                    }
                    if ($x === null) {
                        echo "unset";
                    }
                    echo $x;
                }

                /** @param list<int> $xs */
                function inALoop(array $xs): void {
                    foreach ($xs as $_) {
                        if ($y !== null) {
                            echo gettype($y);
                        }
                        try {
                            $y = s();
                        } catch (Exception $e) {
                        }
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'PossiblyUndefinedVariable 11:25 Possibly undefined variable $x defined in try block',
                'TypeDoesNotContainNull 11:25 string does not contain null',
                'PossiblyUndefinedVariable 14:26 Possibly undefined variable $x defined in try block',
                'PossiblyUndefinedVariable 20:29 Possibly undefined variable $y, first seen on line 24',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message,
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
            'issetInFinallyOfAVariableTheTryUnsets' => [
                'code' => '<?php
                    final class C {
                        public function consume(): array {
                            $retries = 1;

                            while (true) {
                                try {
                                    $fp = fopen("/path/to/file", "rb");

                                    unset($fp);

                                    return [];
                                } catch (Throwable $e) {
                                    if ($retries++ >= 10) {
                                        throw $e;
                                    }

                                    sleep(1);
                                } finally {
                                    if (isset($fp) && is_resource($fp)) {
                                        fclose($fp);
                                        unset($fp);
                                    }
                                }
                            }
                        }
                    }',
            ],
            'issetInCatchOfAVariableTheTryUnsets' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            $fp = 1;
                            unset($fp);
                        } catch (Throwable $e) {
                            if (isset($fp)) {}
                        }
                    }',
            ],
            'unsetOfAVariableDefinedInATry' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            $x = random_int(0, 1);
                            echo $x;
                        } catch (Exception $e) {
                        }
                        unset($x);
                    }',
            ],
            'flagKeepsItsNarrowingAfterAnAssignmentRightBeforeAReturnInATry' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $x, bool $c): void {
                        $has = $x !== null;
                        try {
                            if ($c) {
                                $x = null;
                                return;
                            }
                        } catch (Exception $e) {
                        }
                        if ($has) {
                            echo $x->get();
                        }
                    }',
            ],
            'conditionOfTheTryBodyIsReachableThroughACatchThatContinues' => [
                'code' => '<?php
                    function f(string $o): void {
                        try {
                            if ($o === "a") {
                                throw new Exception();
                            }
                        } catch (Exception $e) {
                        }

                        if ($o === "a") {
                            echo 1;
                        }
                    }

                    function g(string $o, bool $z): void {
                        try {
                            if ($o === "a" || $z) {
                                throw new Exception();
                            }
                        } catch (Exception $e) {
                        }

                        if ($o === "a") {
                            echo 1;
                        }
                    }',
            ],
            'conditionOfTheTryBodyHoldsAfterTheTryWhenEveryCatchLeaves' => [
                'code' => '<?php
                    function f(?string $o): int {
                        try {
                            if ($o === null) {
                                throw new Exception();
                            }
                        } catch (Exception $e) {
                            return 0;
                        }

                        return strlen($o);
                    }',
            ],
            'conditionOfTheTryBodyHoldsAfterTheTryWhenEveryCatchCallsANeverFunction' => [
                'code' => '<?php
                    /** @return never */
                    function fail(): void {
                        exit(1);
                    }

                    function f(?string $o): int {
                        try {
                            $ok = $o !== null;
                            echo random_int(0, 1);
                        } catch (Exception $e) {
                            fail();
                        }

                        return $ok ? strlen($o) : 0;
                    }',
            ],
            'conditionOfTheTryBodyHoldsAfterTheTryWhenEveryCatchLeavesTheLoopIteration' => [
                'code' => '<?php
                    /** @param list<?string> $list */
                    function f(array $list): void {
                        foreach ($list as $o) {
                            try {
                                $ok = $o !== null;
                                echo random_int(0, 1);
                            } catch (RuntimeException $e) {
                                continue;
                            } catch (Exception $e) {
                                break;
                            }

                            if ($ok) {
                                echo strlen($o);
                            }
                        }
                    }',
            ],
            'conditionOfTheTryBodyIsReachableThroughTheOnlyCatchThatGoesOn' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list): void {
                        foreach ($list as $o) {
                            try {
                                if ($o === "a") {
                                    throw new Exception();
                                }
                            } catch (RuntimeException $e) {
                                continue;
                            } catch (Exception $e) {
                            }

                            if ($o === "a") {
                                echo 1;
                            }
                        }
                    }',
            ],
            'conditionBeforeTheTryHoldsAfterACatchThatContinues' => [
                'code' => '<?php
                    function f(?string $o): int {
                        if ($o === null) {
                            return 0;
                        }

                        try {
                            echo 1;
                        } catch (Exception $e) {
                        }

                        return strlen($o);
                    }',
            ],
            'variableAssignedBeforeEveryBreakOfAWhileTrueInATryIsDefinedAfterIt' => [
                'code' => '<?php
                    function withFinally(): int {
                        try {
                            while (true) {
                                $h = rand(0, 1);
                                if ($h) {
                                    break;
                                }
                            }
                        } finally {
                            echo 1;
                        }

                        return $h;
                    }

                    function withALeavingCatch(): int {
                        try {
                            for (;;) {
                                $h = rand(0, 1);
                                if ($h) {
                                    break;
                                }
                            }
                        } catch (Exception $e) {
                            return 0;
                        }

                        return $h;
                    }',
            ],
            'variableAssignedInAForeachAlwaysEnteredInATryIsDefinedAfterIt' => [
                'code' => '<?php
                    function withALeavingCatch(): int {
                        try {
                            foreach ([1, 2] as $i) {
                                $h = $i;
                            }
                        } catch (Exception $e) {
                            return 0;
                        }

                        return $h + $i;
                    }

                    /** @param non-empty-list<int> $a */
                    function withFinally(array $a): int {
                        try {
                            foreach ($a as $i) {
                                $h = $i;
                            }
                        } finally {
                            echo 1;
                        }

                        return $h + $i;
                    }',
            ],
            'finallySeesAVariableSetBeforeAReturnInTheTry' => [
                'code' => '<?php
                    function foo(int $a): bool
                    {
                        $isError = false;

                        try {
                            if ($a > 0) {
                                $isError = true;

                                return false;
                            }

                            return true;
                        } finally {
                            if ($isError) {
                                echo \'error\';
                            } else {
                                echo \'good\';
                            }
                        }
                    }',
            ],
            'propertyFetchedInTryKeepsItsTypeAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Entity {
                        public function __construct(public string $id) {}
                    }

                    function foo(Entity $entity): string {
                        try {
                            echo $entity->id;
                        } catch (Exception) {
                        }

                        /** @psalm-check-type-exact $entity->id = string */

                        return "x" . $entity->id;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'memoizedCallNarrowedInTryIsNotKnownInCatch' => [
                'code' => <<<'PHP'
                    <?php
                    function mt(): void { if (rand(0, 1)) { throw new Exception(); } }

                    /** @psalm-immutable */
                    final class O {
                        public function __construct(private string $v) {}
                        public function get(): string { return $this->v; }
                    }

                    function m(O $o): void {
                        try {
                            mt();
                            if ($o->get() !== "a") { return; }
                            echo 1;
                        } catch (Exception $_) {
                            $t = $o->get();
                            /** @psalm-check-type-exact $t = string */
                            echo $t;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyNarrowedInTryIsNotKnownInCatch' => [
                'code' => <<<'PHP'
                    <?php
                    function mt(): void { if (rand(0, 1)) { throw new Exception(); } }

                    final class Q {
                        public function __construct(public readonly string $v) {}
                    }

                    function m(Q $o): void {
                        try {
                            mt();
                            if ($o->v !== "a") { return; }
                            echo 1;
                        } catch (Exception $_) {
                            $t = $o->v;
                            /** @psalm-check-type-exact $t = string */
                            echo $t;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyAssignedInTryKeepsItsTypeInCatch' => [
                'code' => <<<'PHP'
                    <?php
                    function mt(): void { if (rand(0, 1)) { throw new Exception(); } }

                    final class P {
                        public string $v = "";
                    }

                    function m(P $o): void {
                        try {
                            $o->v = "a";
                            mt();
                        } catch (Exception $_) {
                            $t = $o->v;
                            /** @psalm-check-type-exact $t = "a" */
                            echo $t;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyFetchedInTryIsNotPossiblyUndefinedInArrayShape' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    final class Entity {
                        public function __construct(public string $id) {}
                    }

                    /**
                     * @return array{ID: string}
                     */
                    function foo(Entity $entity): array {
                        try {
                            echo $entity->id;
                        } catch (Exception $e) {
                        }

                        return ["ID" => $entity->id];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyFetchedInTryIsNotPossiblyUndefinedInArrayShape' => [
                'code' => '<?php
                    final class Holder {
                        public static string $id = "x";
                    }

                    /**
                     * @return array{ID: string}
                     */
                    function foo(): array {
                        try {
                            echo Holder::$id;
                        } catch (Exception $e) {
                        }

                        return ["ID" => Holder::$id];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedAfterABreakOfANestedLoopInADoWhileInATryIsDefinedAfterIt' => [
                'code' => '<?php
                    function f(): string {
                        try {
                            do {
                                foreach ([1, 2] as $_) {
                                    if (rand(0, 1)) {
                                        break;
                                    }
                                }

                                $foo = "bar";
                            } while (false);
                        } finally {
                            echo "finally";
                        }

                        return $foo;
                    }',
            ],
            'variableAssignedBeforeEveryBreakOfADoWhileInATryIsDefinedAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): int {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }

                        return 1;
                    }

                    function g(): void {
                        try {
                            do {
                                $a = f();
                                if (rand(0, 1)) {
                                    break;
                                }
                            } while (rand(0, 1));
                        } catch (Exception $e) {
                            return;
                        }

                        echo $a;
                    }
                    PHP,
            ],
            'variableAssignedInADoWhileInATryWithAFinallyIsDefinedAfterIt' => [
                'code' => '<?php
                    function f(): string {
                        try {
                            do {
                                $foo = "bar";
                            } while (false);
                        } finally {
                            echo "finally";
                        }

                        return $foo;
                    }',
            ],
            'variableAssignedInSeveralCatchesOfATryThatAlwaysThrows' => [
                'code' => '<?php
                    try {
                        if (rand(0, 1)) {
                            throw new InvalidArgumentException();
                        } else {
                            throw new RuntimeException();
                        }
                    } catch (InvalidArgumentException) {
                        $foo = false;
                    } catch (RuntimeException) {
                        $foo = true;
                    }',
                'assertions' => [
                    '$foo' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInSeveralCatchesOfATryThatAlwaysThrowsIsUsedInACondition' => [
                'code' => '<?php
                    function test(): string {
                        try {
                            if (rand(0, 1)) {
                                throw new InvalidArgumentException();
                            } else {
                                throw new Exception();
                            }
                        } catch (InvalidArgumentException) {
                            $foo = false;
                        } catch (Exception) {
                            $foo = true;
                        }

                        return $foo ? "foo" : "bar";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedByEveryCaseOfASwitchInTry' => [
                'code' => '<?php
                    function inTryAndCatch(string $s): int {
                        try {
                            switch ($s) {
                                case "S":
                                    $x = 1;
                                    break;
                                default:
                                    $x = 3;
                                    break;
                            }
                        } catch (Throwable $e) {
                            $x = 0;
                        }

                        return $x;
                    }

                    function catchLeaves(string $s): int {
                        try {
                            switch ($s) {
                                case "S":
                                    $x = 1;
                                    break;
                                default:
                                    $x = 3;
                                    break;
                            }
                        } catch (Throwable $e) {
                            return 0;
                        }

                        return $x;
                    }',
            ],
            'variableATryInACatchAssignsInEveryPathIsDefinedAfterTheOuterTry' => [
                'code' => '<?php
                    function mayThrow(): int {
                        if (random_int(0, 1)) {
                            throw new Exception();
                        }
                        return 1;
                    }

                    function catchOfTheInnerTryAssigns(): void {
                        try {
                            $x = mayThrow();
                        } catch (Exception $_) {
                            try {
                                $x = mayThrow();
                            } catch (Exception $_) {
                                $x = 0;
                            }
                        }
                        echo $x;
                    }

                    function catchOfTheInnerTryLeaves(): void {
                        try {
                            $x = mayThrow();
                        } catch (Exception $_) {
                            try {
                                $x = mayThrow();
                            } catch (Exception $_) {
                                return;
                            }
                        }
                        echo $x;
                    }

                    function assignedBeforeTheTry(): void {
                        $x = 5;
                        try {
                            $x = mayThrow();
                        } catch (Exception $_) {
                            try {
                                $x = mayThrow();
                            } catch (Exception $_) {
                            }
                        }
                        echo $x;
                    }

                    function issetGuard(): void {
                        try {
                            try {
                                $x = mayThrow();
                            } catch (RuntimeException $_) {
                                if (!isset($x)) {
                                    $x = 3;
                                }
                            }
                        } catch (Exception $_) {
                            $x = 4;
                        }
                        echo $x;
                    }

                    function issetGuardWithAFinally(): void {
                        try {
                            try {
                                $x = mayThrow();
                            } catch (RuntimeException $_) {
                                if (!isset($x)) {
                                    $x = 3;
                                }
                            } finally {
                                echo "f";
                            }
                        } catch (Exception $_) {
                            $x = 4;
                        }
                        echo $x;
                    }

                    function issetGuardThatReturns(): void {
                        try {
                            try {
                                $x = mayThrow();
                            } catch (RuntimeException $_) {
                                if (!isset($x)) {
                                    return;
                                }
                            }
                        } catch (Exception $_) {
                            $x = 4;
                        }
                        echo $x;
                    }

                    function issetGuardInBothCatches(): void {
                        try {
                            try {
                                $x = mayThrow();
                            } catch (RuntimeException $_) {
                                if (!isset($x)) {
                                    $x = 3;
                                }
                            }
                        } catch (Exception $_) {
                            if (!isset($x)) {
                                $x = 4;
                            }
                        }
                        echo $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInFinallyReplacesTheTypesOfTheTryAndTheCatch' => [
                'code' => '<?php
                    function test(int $a, int $b): int {
                        try {
                            $c = intdiv($a, $b);
                        } catch (Throwable) {
                            $c = null;
                        } finally {
                            $c = 1;
                        }

                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfNewObjectFetchedInTryIsNotPossiblyUndefinedInArrayShape' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    final class Entity {
                        public function __construct(public string $id) {}
                    }

                    /**
                     * @return array{ID: string, NAME: string}
                     */
                    function foo(): array {
                        $entity = new Entity("1a2b3c");

                        try {
                            $entity->id;
                        } catch (Exception $e) {
                        }

                        return ["ID" => $entity->id, "NAME" => $entity->id];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInFinallyHasThatType' => [
                'code' => '<?php
                    try {
                        $value = 1;
                    } catch (Throwable) {
                        $value = "a";
                    } finally {
                        $value = 2.5;
                    }',
                'assertions' => [
                    '$value' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableNarrowedInFinallyIsNarrowedAfterTheTry' => [
                'code' => '<?php
                    function takesString(string $s): void {
                        echo $s;
                    }

                    function narrowedByFinally(?string $v): void {
                        try {
                            echo "x";
                        } finally {
                            if ($v === null) {
                                throw new Exception();
                            }
                        }
                        takesString($v);
                    }

                    function provedSetByFinally(): void {
                        if (rand(0, 1)) {
                            $v = "a";
                        }
                        try {
                            echo "x";
                        } finally {
                            if (!isset($v)) {
                                throw new Exception();
                            }
                        }
                        takesString($v);
                    }

                    function narrowedAfterACatch(?string $v): void {
                        try {
                            $v = rand(0, 1) ? "a" : $v;
                        } catch (RuntimeException) {
                            $v = null;
                        } finally {
                            assert($v !== null);
                        }
                        takesString($v);
                    }

                    function narrowedByTheFinallyOfAnInnerTry(?string $v, ?int $i): void {
                        try {
                            try {
                                echo "x";
                            } finally {
                                if ($v === null) {
                                    throw new Exception();
                                }
                            }
                            takesString($v);
                        } finally {
                            if ($i === null) {
                                throw new Exception();
                            }
                        }
                        takesString($v);
                        echo $i + 1;
                    }

                    final class A {
                        public ?string $p = null;

                        public function propertyNarrowedByFinally(): void {
                            try {
                                echo "x";
                            } finally {
                                if ($this->p === null) {
                                    throw new Exception();
                                }
                            }
                            takesString($this->p);
                        }
                    }

                    final class B {
                        public ?string $p = null;
                        public static ?string $s = null;
                    }

                    final class HoldsB {
                        public function __construct(public B $o) {}

                        public function propertyOfAPropertyNarrowedByFinally(): void {
                            try {
                                echo "x";
                            } finally {
                                if ($this->o->p === null) {
                                    throw new Exception();
                                }
                            }
                            takesString($this->o->p);
                        }
                    }

                    function propertyOfAParamNarrowedByFinally(B $o): void {
                        try {
                            echo "x";
                        } finally {
                            if ($o->p === null) {
                                throw new Exception();
                            }
                        }
                        takesString($o->p);
                    }

                    function propertyOfAParamAssertedByFinally(B $o): void {
                        try {
                            echo "x";
                        } finally {
                            assert($o->p !== null);
                        }
                        takesString($o->p);
                    }

                    function staticPropertyNarrowedByFinally(): void {
                        try {
                            echo "x";
                        } finally {
                            if (B::$s === null) {
                                throw new Exception();
                            }
                        }
                        takesString(B::$s);
                    }

                    function propertyAssignedInTheTryNarrowedByFinally(B $o): void {
                        try {
                            $o->p = rand(0, 1) ? "a" : null;
                        } finally {
                            if ($o->p === null) {
                                throw new Exception();
                            }
                        }
                        takesString($o->p);
                    }

                    function propertyReadInTheTryNarrowedByFinally(B $o): void {
                        try {
                            echo $o->p ?? "";
                        } finally {
                            if ($o->p === null) {
                                throw new Exception();
                            }
                        }
                        takesString($o->p);
                    }

                    function staticPropertyReadInTheTryNarrowedByFinally(): void {
                        try {
                            echo B::$s ?? "";
                        } finally {
                            if (B::$s === null) {
                                throw new Exception();
                            }
                        }
                        takesString(B::$s);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableNarrowedOnlyInsideAnIfOfTheFinallyKeepsItsTypeAfterTheTry' => [
                'code' => '<?php
                    function f(?string $v): void {
                        try {
                            echo "x";
                        } finally {
                            if ($v !== null) {
                                echo $v;
                            }
                        }
                        /** @psalm-check-type-exact $v = null|string */;
                    }

                    function g(?string $v): void {
                        try {
                            echo "x";
                        } finally {
                            assert($v !== null);
                            $v = rand(0, 1) ? $v : null;
                        }
                        /** @psalm-check-type-exact $v = null|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'loopVariableStaysDefinedInCatchOfTryNestedInTheBodyOfATryWithFinally' => [
                'code' => '<?php
                    /** @param list<string> $stores */
                    function returning(array $stores): string {
                        try {
                            foreach ($stores as $store) {
                                try {
                                    return strtoupper($store);
                                } catch (Throwable $e) {
                                    echo $store;
                                }
                            }
                        } finally {
                            echo "done";
                        }

                        throw new RuntimeException("failed");
                    }

                    /** @param list<string> $stores */
                    function throwing(array $stores): void {
                        try {
                            foreach ($stores as $key => $store) {
                                try {
                                    throw new RuntimeException($store);
                                } catch (Throwable $e) {
                                    echo $store, $key;
                                }
                            }
                        } finally {
                            echo "done";
                        }
                    }

                    /** @param list<string> $stores */
                    function leaving(array $stores): void {
                        try {
                            foreach ($stores as $key => $store) {
                                try {
                                    if ($key === 0) {
                                        continue;
                                    }

                                    break;
                                } catch (Throwable $e) {
                                    echo $store, $key;
                                }
                            }
                        } finally {
                            echo "done";
                        }
                    }',
            ],
            'finallySeesVariableSetInCatchOfNestedTryThatRethrows' => [
                'code' => '<?php
                    function g2(): void {}

                    function h(): void {
                        $retry = false;
                        try {
                            try {
                                g2();
                            } catch (Throwable $e) {
                                $retry = true;
                                throw $e;
                            }
                        } finally {
                            if (!$retry) {
                                echo 1;
                            }
                        }
                    }',
            ],
            'finallySeesVariableSetBeforeReturnInTryBody' => [
                'code' => '<?php
                    function a(): int {
                        $x = null;
                        try {
                            $x = 1;
                            if (rand(0, 1)) {
                                return 5;
                            }
                            $x = "a";
                        } finally {
                            if ($x === 1) {
                                echo 1;
                            }
                        }

                        return 0;
                    }',
            ],
            'catchSeesWhatABranchThatThrowsAssigned' => [
                'code' => '<?php
                    function import(bool $missing): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesWhatABranchAssignedBeforeANestedOneThrows' => [
                'code' => '<?php
                    function import(bool $missing, bool $fatal): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";

                                if ($fatal) {
                                    throw new RuntimeException();
                                }

                                return;
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesWhatABranchThatCallsANeverFunctionAssigned' => [
                'code' => '<?php
                    /** @return never */
                    function fail(): void
                    {
                        throw new RuntimeException();
                    }

                    function import(bool $missing): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                fail();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesWhatABranchThatThrowsAnInterfaceAssigned' => [
                'code' => '<?php
                    interface ParentError extends Throwable {}
                    interface ChildError extends ParentError {}

                    function caughtByTheParent(bool $missing, ChildError $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (ParentError $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }

                    function alwaysCaughtByTheParent(ChildError $error): void
                    {
                        $reason = null;

                        try {
                            if (random_int(0, 1)) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (ParentError $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        } catch (Throwable $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }

                    function maybeCaughtByTheChild(bool $missing, ParentError $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (ChildError $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchOfAClassSeesWhatABranchThatThrowsAnInterfaceAChildMayImplementAssigned' => [
                'code' => '<?php
                    interface HttpError extends Throwable {}

                    function import(bool $missing, HttpError $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchOfAnInterfaceSeesWhatABranchThatThrowsAClassAChildMayImplementItAssigned' => [
                'code' => '<?php
                    interface HttpError extends Throwable {}

                    function import(bool $missing, RuntimeException $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (HttpError $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchOfAnInterfaceSeesWhatABranchThatThrowsAnUnrelatedInterfaceAssigned' => [
                'code' => '<?php
                    interface HttpError extends Throwable {}
                    interface StorageError extends Throwable {}

                    function import(bool $missing, StorageError $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (HttpError $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchOfAnInterfaceSeesWhatABranchThatThrowsNewStaticAssigned' => [
                'code' => '<?php
                    interface HttpError extends Throwable {}

                    /** @psalm-consistent-constructor */
                    class ImportError extends RuntimeException
                    {
                        public function import(bool $missing): void
                        {
                            $reason = null;

                            try {
                                if ($missing) {
                                    $reason = "missing file";
                                    throw new static();
                                }
                            } catch (HttpError $e) {
                                /** @psalm-check-type-exact $reason = "missing file"|null */
                                echo $e->getMessage();
                            }
                        }
                    }',
            ],
            'catchDoesNotSeeWhatABranchThatThrowsWhatItCannotTakeAssigned' => [
                'code' => '<?php
                    interface HttpError extends Throwable {}
                    final class ImportError extends RuntimeException {}

                    function unrelatedClasses(bool $missing, RuntimeException $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (LogicException $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }

                    function finalClassThrown(bool $missing, ImportError $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (HttpError $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }

                    function finalClassCaught(bool $missing, HttpError $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (ImportError $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }

                    function newObject(bool $missing): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (HttpError $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }

                    function newObjectOfAnAnonymousClass(bool $missing): void
                    {
                        $reason = null;
                        $error = new class extends RuntimeException {};

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (HttpError $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }

                    /** @param Countable&RuntimeException $error */
                    function intersectionAnEarlierCatchTakes(bool $missing, object $error): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw $error;
                            }
                        } catch (RuntimeException $e) {
                            echo $e->getMessage();
                        } catch (Exception $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesWhatABranchThatCallsANeverClosureAssigned' => [
                'code' => '<?php
                    /** @param Closure(): never $fail */
                    function import(bool $missing, Closure $fail): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                $fail();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesWhatABranchThatCallsANeverMethodAssigned' => [
                'code' => '<?php
                    final class Failure
                    {
                        /** @return never */
                        public function raise(): void
                        {
                            throw new RuntimeException();
                        }
                    }

                    function import(bool $missing, Failure $failure): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                $failure->raise();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesWhatABranchThatCallsANeverStaticMethodAssigned' => [
                'code' => '<?php
                    final class Failure
                    {
                        /** @return never */
                        public static function raise(): void
                        {
                            throw new RuntimeException();
                        }
                    }

                    function import(bool $missing): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                Failure::raise();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesWhatABranchThatThrowsAssignedToAProperty' => [
                'code' => '<?php
                    final class Importer
                    {
                        public ?string $reason = null;

                        public function import(bool $missing): void
                        {
                            $this->reason = null;

                            try {
                                if ($missing) {
                                    $this->reason = "missing file";
                                    throw new RuntimeException();
                                }
                            } catch (RuntimeException $e) {
                                /** @psalm-check-type-exact $this->reason = "missing file"|null */
                                echo $e->getMessage();
                            }
                        }
                    }',
            ],
            'outerCatchSeesWhatABranchAssignedWhenTheInnerCatchMayNotTakeTheException' => [
                'code' => '<?php
                    function import(bool $missing, Exception $exception): void
                    {
                        $reason = null;

                        try {
                            try {
                                if ($missing) {
                                    $reason = "missing file";
                                    throw $exception;
                                }
                            } catch (LogicException $e) {
                                return;
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'outerCatchSeesWhatABranchAssignedWhenTheInnerCatchThrows' => [
                'code' => '<?php
                    function import(bool $missing): string
                    {
                        $reason = null;

                        try {
                            try {
                                if ($missing) {
                                    $reason = "missing file";
                                    throw new RuntimeException();
                                }
                            } catch (RuntimeException $e) {
                                throw new LogicException("failed", 0, $e);
                            }
                        } catch (LogicException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }

                        return $reason === null ? "imported" : $reason;
                    }',
            ],
            'outerCatchSeesWhatTheInnerFinallyAssignedInsteadOfTheBranch' => [
                'code' => '<?php
                    function import(bool $missing): ?int
                    {
                        $status = null;

                        try {
                            if ($missing) {
                                try {
                                    $status = "missing file";
                                    throw new RuntimeException();
                                } finally {
                                    $status = 1;
                                }
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $status = 1|null */
                            return $status;
                        }

                        return null;
                    }',
            ],
            'outerCatchSeesWhatTheInnerFinallyAssignedInsteadOfTheInnerCatch' => [
                'code' => '<?php
                    function import(bool $missing): ?int
                    {
                        $status = null;

                        try {
                            try {
                                if ($missing) {
                                    throw new RuntimeException();
                                }
                            } catch (RuntimeException $e) {
                                $status = "missing file";
                                throw new LogicException($status, 0, $e);
                            } finally {
                                $status = 1;
                            }
                        } catch (LogicException $e) {
                            return $status;
                        }

                        return null;
                    }',
            ],
            'outerCatchSeesWhatTheInnerFinallyAssignedInsteadOfTheBranchWhoseExceptionIsWrapped' => [
                'code' => '<?php
                    function import(bool $missing): ?int
                    {
                        $status = null;

                        try {
                            try {
                                if ($missing) {
                                    $status = "missing file";
                                    echo $status;
                                    throw new RuntimeException();
                                }
                            } catch (RuntimeException $e) {
                                throw new LogicException("failed", 0, $e);
                            } finally {
                                $status = 1;
                            }
                        } catch (LogicException $e) {
                            return $status;
                        }

                        return null;
                    }',
            ],
            'outerCatchDoesNotSeeWhatABranchAssignedWhenTheInnerFinallyReturns' => [
                'code' => '<?php
                    function import(bool $missing): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                try {
                                    $reason = "missing file";
                                    throw new RuntimeException();
                                } finally {
                                    return;
                                }
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'outerCatchDoesNotSeeWhatTheInnerCatchAssignedWhenTheInnerFinallyReturns' => [
                'code' => '<?php
                    function import(bool $missing): ?int
                    {
                        $status = null;

                        try {
                            try {
                                if ($missing) {
                                    throw new RuntimeException();
                                }
                            } catch (RuntimeException $e) {
                                $status = "missing file";
                                throw new LogicException($status, 0, $e);
                            } finally {
                                return 3;
                            }
                        } catch (LogicException $e) {
                            return $status;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'outerCatchDoesNotSeeWhatABranchAssignedBeforeANeverCallTheInnerCatchAlwaysTakes' => [
                'code' => '<?php
                    /** @return never */
                    function fail(): void
                    {
                        throw new RuntimeException();
                    }

                    function import(bool $missing): ?int
                    {
                        $status = null;

                        try {
                            try {
                                if ($missing) {
                                    $status = "missing file";
                                    echo $status;
                                    fail();
                                }
                            } catch (Throwable $e) {
                                return 0;
                            }

                            echo random_int(0, 5);
                        } catch (Exception $e) {
                            return $status;
                        }

                        return 1;
                    }',
            ],
            'outerCatchDoesNotSeeWhatABranchAssignedBeforeANeverCallAnInnerCatchOfExceptionAndErrorTakes' => [
                'code' => '<?php
                    /** @return never */
                    function fail(): void
                    {
                        throw new RuntimeException();
                    }

                    function import(bool $missing): ?int
                    {
                        $status = null;

                        try {
                            try {
                                if ($missing) {
                                    $status = "missing file";
                                    echo $status;
                                    fail();
                                }
                            } catch (Exception | Error $e) {
                                return 0;
                            }

                            echo random_int(0, 5);
                        } catch (Exception $e) {
                            return $status;
                        }

                        return 1;
                    }',
            ],
            'catchesThatNoEarlierCatchOfTheirTryTakesAreReachable' => [
                'code' => '<?php
                    function run(callable $work): void {
                        try {
                            $work();
                        } catch (InvalidArgumentException $e) {
                        } catch (LogicException | RuntimeException $e) {
                        } catch (Exception | Error $e) {
                        }

                        try {
                            try {
                                $work();
                            } catch (LogicException $e) {
                            }
                        } catch (InvalidArgumentException $e) {
                        }

                        try {
                            $work();
                        } catch (Exception | RuntimeException $e) {
                        }
                    }',
            ],
            'catchOfExceptionAfterThrowableIsReachableBeforePhp7' => [
                'code' => '<?php
                    /** @param callable $work */
                    function run($work) {
                        try {
                            $work();
                        } catch (Throwable $e) {
                        } catch (Exception $e) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '5.6',
            ],
            'catchOfParseErrorAfterCompileErrorIsReachableBeforePhp73' => [
                'code' => '<?php
                    function run(callable $work): void {
                        try {
                            $work();
                        } catch (CompileError $e) {
                        } catch (ParseError $e) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.2',
            ],
            'conditionHoldsAfterATryWhoseCatchBreaksEvenIfABranchThatThrowsChangedIt' => [
                'code' => '<?php
                    final class File
                    {
                        public int $size = 0;
                    }

                    function import(?File $file, ?File $fallback, int $mode, bool $missing): int
                    {
                        if ($file === null && $fallback === null) {
                            return 0;
                        }

                        switch ($mode) {
                            case 1:
                                try {
                                    if ($missing) {
                                        $file = null;
                                        throw new RuntimeException();
                                    }
                                } catch (RuntimeException $e) {
                                    break;
                                }

                                return $file === null ? $fallback->size : $file->size;
                        }

                        return 1;
                    }',
            ],
            'catchDoesNotSeeWhatABranchAssignedBeforeAnExceptionAnEarlierCatchTakes' => [
                'code' => '<?php
                    function import(bool $missing): ?int
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            return 0;
                        } catch (Exception $e) {
                            /** @psalm-check-type-exact $reason = null */
                            return $reason;
                        }

                        return 1;
                    }',
            ],
            'catchKeepsAVariableWhoseReferenceTheBranchThatThrowsReleased' => [
                'code' => '<?php
                    function import(bool $missing): ?int
                    {
                        $status = null;
                        $reason = &$status;

                        try {
                            if ($missing) {
                                unset($reason);
                                $reason = "missing file";
                                echo $reason;
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $status = null */
                            return $status;
                        }

                        return $reason;
                    }',
            ],
            'catchSeesWhatABranchThatThrowsAssignedThroughAReference' => [
                'code' => '<?php
                    function import(bool $missing): void
                    {
                        $reason = null;
                        $reference = &$reason;

                        try {
                            if ($missing) {
                                $reference = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = "missing file"|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesTheItemABranchThatThrowsAddedToAnArray' => [
                'code' => '<?php
                    function import(bool $missing): void
                    {
                        $errors = [];

                        try {
                            if ($missing) {
                                $errors[] = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $errors = list{0?: "missing file"} */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'catchSeesWhatALoopInABranchThatThrowsAssigned' => [
                'code' => '<?php
                    /** @param list<int> $lines */
                    function import(bool $missing, array $lines): void
                    {
                        $last = null;

                        try {
                            if ($missing) {
                                foreach ($lines as $line) {
                                    $last = $line;
                                }

                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $last = int|null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'variableABranchThatThrowsAssignedIsSeenAfterTheTry' => [
                'code' => '<?php
                    function import(bool $missing): string
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                        }

                        return $reason === null ? "imported" : $reason;
                    }',
            ],
            'catchDoesNotSeeWhatABranchAssignedBeforeAnExceptionItCannotTake' => [
                'code' => '<?php
                    function import(bool $missing): void
                    {
                        $reason = null;

                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw new LogicException();
                            }
                        } catch (RuntimeException $e) {
                            /** @psalm-check-type-exact $reason = null */
                            echo $e->getMessage();
                        }
                    }',
            ],
            'finallySeesAValueTheTryOverwritesLater' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}
                    function install(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            $step = "download";
                            download();
                            $step = "install";
                            install();
                            $step = "done";
                        } finally {
                            /** @psalm-check-type-exact $step = "done"|"download"|"install"|"start" */
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
            ],
            'catchSeesAValueTheTryOverwritesLater' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}
                    function install(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            $step = "download";
                            download();
                            $step = "install";
                            install();
                            $step = "done";
                        } catch (RuntimeException) {
                            /** @psalm-check-type-exact $step = "done"|"download"|"install"|"start" */
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }

                        if ($step === "download") {
                            echo "The download failed";
                        }
                    }
                    PHP,
            ],
            'catchSeesAValueOverwrittenInANestedTryThatDoesNotCatchIt' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            try {
                                $step = "download";
                                download();
                                $step = "done";
                            } catch (LogicException) {
                            }
                        } catch (RuntimeException) {
                            /** @psalm-check-type-exact $step = "done"|"download"|"start" */
                            echo $step;
                        }
                    }
                    PHP,
            ],
            'catchDoesNotSeeAValueOverwrittenBeforeAnythingThrows' => [
                'code' => <<<'PHP'
                    <?php
                    function install(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            $step = "download";
                            $step = "install";
                            install();
                        } catch (RuntimeException) {
                            /** @psalm-check-type-exact $step = "install"|"start" */
                            echo $step;
                        }
                    }
                    PHP,
            ],
            'catchSeesEveryValueAVariableHoldsInTheTry' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            $step = "download";
                            download();
                            $step = "done";
                        } catch (RuntimeException) {
                            /** @psalm-check-type-exact $step = "done"|"download"|"start" */
                            echo $step;
                        }
                    }
                    PHP,
            ],
            'catchChecksWhetherAVariableOfTheTryWithADocblockTypeIsSet' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return positive-int */
                    function parse() { return 1; }

                    function convert(): ?int {
                        try {
                            $input = parse();
                            return $input + parse();
                        } catch (Exception) {
                            return $input ?? null;
                        }
                    }

                    function convertWithTernary(): ?int {
                        try {
                            $input = parse();
                            return $input + parse();
                        } catch (Exception) {
                            return isset($input) ? $input : null;
                        }
                    }

                    function convertWithClosure(): ?int {
                        try {
                            $input = parse();
                            return $input + parse();
                        } catch (Exception) {
                            $get = static fn(): ?int => $input ?? null;
                            return $get();
                        }
                    }

                    function convertTwice(): ?int {
                        try {
                            $input = parse();
                            return $input + parse();
                        } catch (LogicException) {
                            return $input ?? null;
                        } catch (Exception) {
                            try {
                                $output = parse();
                                return $output + parse();
                            } catch (Exception) {
                                return $input ?? $output ?? null;
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'catchChecksThatAVariableOfTheTryWithADocblockTypeIsNotSetOrAnotherCondition' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return positive-int */
                    function parse() { return 1; }

                    function convert(): void {
                        try {
                            $input = parse();
                            parse();
                        } catch (Exception $_) {
                            if (!isset($input) || $input > 3) {
                                echo 'not parsed or too big';
                            }
                        }
                    }
                    PHP,
            ],
            'catchChecksWhetherAPropertyOfAnObjectOfTheTryIsSet' => [
                'code' => <<<'PHP'
                    <?php
                    final class Input {
                        /** @var positive-int */
                        public $size = 1;
                    }

                    function parse(): Input { return new Input(); }

                    function convert(): void {
                        try {
                            $input = parse();
                            parse();
                        } catch (Exception $_) {
                            echo $input->size ?? 'not parsed';
                        }
                    }
                    PHP,
            ],
            'catchChecksWhetherABooleanOfTheTryIsEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    function parse(): bool { return true; }

                    function convert(): void {
                        try {
                            $done = parse();
                            parse();
                        } catch (Exception $_) {
                            echo empty($done) ? 'not done' : 'done';
                        }
                    }
                    PHP,
            ],
            'catchChecksWhetherABooleanOffsetOfAnArrayOfTheTryIsEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    function parse(): bool { return true; }

                    function convert(): void {
                        try {
                            $row = ['done' => parse()];
                            parse();
                        } catch (Exception $_) {
                            echo empty($row['done']) ? 'not done' : 'done';
                        }
                    }
                    PHP,
            ],
            'catchChecksWhetherAnOffsetOfAnArrayOfTheTryWithADocblockTypeIsEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array{size: positive-int} */
                    function parse() { return ['size' => 1]; }

                    function convert(): void {
                        try {
                            $row = parse();
                            parse();
                        } catch (Exception $_) {
                            echo empty($row['size']) ? 'not parsed' : 'parsed';
                        }
                    }
                    PHP,
            ],
            'catchPassesAVariableOfTheTryByReference' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param-out string $error */
                    function parse(mixed &$error): int { $error = 'none'; return 1; }

                    function convert(): void {
                        try {
                            $input = parse($_);
                            parse($_);
                        } catch (Exception $_) {
                            parse($input);
                            echo $input;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'catchExtractsAVariableOfTheTryThatMayNotBeSet' => [
                'code' => <<<'PHP'
                    <?php
                    function parse(): int { return 1; }

                    function convert(): void {
                        try {
                            $input = parse();
                            parse();
                        } catch (Exception $_) {
                            extract(['input' => 'none'], EXTR_SKIP);
                            /** @psalm-check-type-exact $input = 'none'|int */
                            echo $input;
                        }
                    }
                    PHP,
            ],
            'catchReadsAVariableOfTheTryThatIsNotSetAsNull' => [
                'code' => <<<'PHP'
                    <?php
                    function parse(): int { return 1; }

                    function convert(): void {
                        try {
                            $input = parse();
                            parse();
                        } catch (Exception $_) {
                            if (!isset($input)) {
                                /** @psalm-check-type-exact $input? = null */
                                echo 'not parsed';
                            } else {
                                /** @psalm-check-type-exact $input = int */
                                echo $input;
                            }
                        }
                    }
                    PHP,
            ],
            'finallyChecksWhetherAVariableOfTheTryWithADocblockTypeIsSet' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return positive-int */
                    function parse() { return 1; }

                    function convert(): void {
                        try {
                            $input = parse();
                            parse();
                        } finally {
                            echo $input ?? 'not parsed';
                        }
                    }
                    PHP,
            ],
            'catchKeepsThePreTryTypeOfAVariableTheTryNeverAssigns' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    function upgrade(): void {
                        $step = "start";
                        $other = "keep";
                        try {
                            $step = "download";
                            download();
                            $step = "done";
                        } catch (RuntimeException) {
                            /** @psalm-check-type-exact $other = "keep" */
                            echo $other;
                        }
                    }
                    PHP,
            ],
            'catchSeesTheTypeOfAVariableAssignedInABranchThatCallsAndReturns' => [
                'code' => <<<'PHP'
                    <?php
                    function upload(string $path): void {
                        if (!is_readable($path)) {
                            throw new RuntimeException();
                        }
                    }

                    function import(string $path): string {
                        $reason = 'none';
                        try {
                            if ($path !== '') {
                                $reason = 'upload of ' . $path;
                                upload($path);
                                return 'done';
                            }
                        } catch (RuntimeException) {
                            /** @psalm-check-type-exact $reason = non-falsy-string */
                            return $reason;
                        }

                        return 'nothing';
                    }
                    PHP,
            ],
            'catchSeesTheTypesBeforeAndAfterAnUntypedByReferenceCall' => [
                'code' => <<<'PHP'
                    <?php
                    function begin(?string $loader, &$state): void {
                        $state = [];
                    }

                    function tasks(array $state): string {
                        return 'x';
                    }

                    function run(array $settings): void {
                        $state = $settings + ['interactive' => true];
                        try {
                            begin(null, $state);
                            $out = tasks($state);
                        } catch (RuntimeException) {
                            $out = 'e';
                        }

                        /** @psalm-check-type-exact $state = array<array-key, mixed>|mixed */
                        echo json_encode([$state, $out]);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MissingParamType', 'MixedArgument'],
            ],
            'finallySeesAValueTheCatchOverwritesLater' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}
                    function install(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            download();
                        } catch (RuntimeException) {
                            $step = "rollback";
                            install();
                            $step = "rolled back";
                        } finally {
                            if ($step === "rollback") {
                                echo "The rollback failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesAValueANestedTryWithAFinallyOverwritesLater' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}
                    function install(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            try {
                                $step = "download";
                                download();
                                $step = "install";
                                install();
                                $step = "done";
                            } finally {
                                echo "cleanup";
                            }
                        } finally {
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesAnArrayBeforeAnItemIsAdded' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}
                    function install(): void {}

                    function upgrade(): void {
                        $done = ["start"];
                        try {
                            $done = [];
                            download();
                            $done[] = "download";
                            install();
                        } finally {
                            if ($done === []) {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesAnArrayItemUnknownBeforeTheTryThatTheTryOverwritesLater' => [
                'code' => <<<'PHP'
                    <?php
                    function g(): void {}

                    function f(): void {
                        $a = [];
                        try {
                            $a["s"] = "download";
                            g();
                            $a["s"] = "done";
                        } finally {
                            if (isset($a["s"]) && $a["s"] === "download") {
                                echo "failed";
                            }
                        }
                    }

                    /** @param array<string, int> $b */
                    function known(array $b): void {
                        try {
                            $b["s"] = 1;
                            g();
                            $b["s"] = 2;
                        } finally {
                            if (isset($b["s"]) && $b["s"] === 1) {
                                echo "failed";
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'finallySeesAnArrayItemUnknownBeforeTheTryThatTheTryOverwritesLaterWithACatch' => [
                'code' => <<<'PHP'
                    <?php
                    function g(): void {}

                    function f(): void {
                        $a = [];
                        try {
                            $a["s"] = "download";
                            g();
                            $a["s"] = "done";
                        } catch (\Exception $e) {
                        } finally {
                            if (isset($a["s"]) && $a["s"] === "download") {
                                echo "failed";
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'finallySeesAnArrayItemUnknownBeforeTheTryThatTheTryOverwritesLaterWithAReturn' => [
                'code' => <<<'PHP'
                    <?php
                    function g(): void {}

                    function f(): int {
                        $a = [];
                        try {
                            $a["s"] = "download";
                            g();
                            $a["s"] = "done";
                            return 1;
                        } finally {
                            if (isset($a["s"]) && $a["s"] === "download") {
                                echo "failed";
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'finallySeesAnArrayItemUnknownBeforeTheTryThatTheTryOverwritesLaterWithAThrow' => [
                'code' => <<<'PHP'
                    <?php
                    function g(): void {}

                    function f(): void {
                        $a = [];
                        try {
                            $a["s"] = "download";
                            g();
                            $a["s"] = "done";
                            throw new \Exception();
                        } finally {
                            if (isset($a["s"]) && $a["s"] === "download") {
                                echo "failed";
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'finallySeesAnArrayItemUnknownBeforeTheTryThatTheTryOverwritesLaterWithABreakAndAContinue' => [
                'code' => <<<'PHP'
                    <?php
                    function g(): void {}

                    function f(bool $c): void {
                        foreach ([1, 2] as $_) {
                            $a = [];
                            try {
                                $a["s"] = "download";
                                g();
                                $a["s"] = "done";
                                if ($c) {
                                    continue;
                                }
                                break;
                            } finally {
                                if (isset($a["s"]) && $a["s"] === "download") {
                                    echo "failed";
                                }
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'finallySeesWhatABreakOrAContinueOutOfASwitchOutsideALoopLeaves' => [
                'code' => '<?php
                    function f(int $n, bool $c): void {
                        switch ($n) {
                            case 1:
                                $x = null;
                                try {
                                    if ($c) {
                                        $x = "a";
                                        break;
                                    }
                                    $x = 5;
                                } finally {
                                    if (is_string($x)) {
                                        echo $x;
                                    }
                                }
                                break;
                            case 2:
                                $y = null;
                                try {
                                    if ($c) {
                                        $y = "a";
                                        continue;
                                    }
                                    $y = 5;
                                } finally {
                                    if (is_string($y)) {
                                        echo $y;
                                    }
                                }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ContinueTargetingSwitch'],
            ],
            'finallyAssignmentRunsOnABreakOutOfASwitch' => [
                'code' => '<?php
                    function f(string $s, bool $f): int {
                        switch ($s) {
                            case "A":
                                try {
                                    if ($f) {
                                        throw new RuntimeException("x");
                                    }
                                    break;
                                } finally {
                                    $fin = 1;
                                }
                            default:
                                $fin = 2;
                        }

                        return $fin;
                    }',
            ],
            'finallyAssignmentRunsOnABreakTwoOutOfANestedSwitch' => [
                'code' => '<?php
                    function f(string $s): string {
                        $x = 0;
                        switch ($s) {
                            case "A":
                                switch ($s) {
                                    default:
                                        try {
                                            break 2;
                                        } finally {
                                            $x = "a";
                                        }
                                }
                            default:
                                $x = "b";
                        }

                        return $x;
                    }',
            ],
            'finallyDoesNotSeeWhatABreakThatStaysInTheTryLeaves' => [
                'code' => '<?php
                    function takesInt(int $i): void {
                        echo $i;
                    }

                    function f(): void {
                        $x = 1;
                        try {
                            foreach ([1, 2] as $_) {
                                $x = "a";
                                break;
                            }
                            $x = 5;
                        } finally {
                            takesInt($x);
                        }
                    }',
            ],
            'finallyDoesNotSeeWhatAContinueThatStaysInTheTryLeaves' => [
                'code' => '<?php
                    function takesInt(int $i): void {
                        echo $i;
                    }

                    function f(bool $c): void {
                        $x = 1;
                        try {
                            foreach ([1, 2] as $_) {
                                if ($c) {
                                    $x = "a";
                                    continue;
                                }
                                $x = 2;
                            }
                            $x = 5;
                        } finally {
                            takesInt($x);
                        }
                    }',
            ],
            'finallyDoesNotSeeWhatABreakOfASwitchThatStaysInTheTryLeaves' => [
                'code' => '<?php
                    function takesInt(int $i): void {
                        echo $i;
                    }

                    function f(int $n): void {
                        foreach ([1, 2] as $_) {
                            $x = 1;
                            try {
                                switch ($n) {
                                    case 1:
                                        $x = "a";
                                        break;
                                }
                                $x = 5;
                            } finally {
                                takesInt($x);
                            }
                        }
                    }',
            ],
            'finallySeesWhatABreakThatStaysInTheTryLeavesWhenTheCodeAfterItsLoopThrows' => [
                'code' => '<?php
                    function mayThrow(): void {}

                    function f(bool $c): void {
                        $x = 1;
                        try {
                            foreach ([1, 2] as $_) {
                                if ($c) {
                                    $x = "a";
                                    break;
                                }
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if ($x === "a") {
                                echo $x;
                            }
                        }
                    }',
            ],
            'finallySeesAVariableOnlyTheLoopDefinesWhenTheCodeAfterTheLoopThrows' => [
                'code' => '<?php
                    function mayThrow(): void {}

                    function leftByABreak(): void {
                        try {
                            foreach ([1, 2] as $_) {
                                if (rand(0, 1)) {
                                    $x = "a";
                                    break;
                                }
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }

                    function continued(): void {
                        try {
                            foreach ([1, 2] as $_) {
                                if (rand(0, 1)) {
                                    $x = "a";
                                    continue;
                                }
                                $x = "b";
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }

                    function neitherBrokenNorContinued(): void {
                        try {
                            foreach ([1, 2] as $_) {
                                $x = "a";
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }

                    function infiniteLoop(): void {
                        try {
                            while (true) {
                                if (rand(0, 1)) {
                                    $x = "a";
                                    break;
                                }
                                if (rand(0, 1)) {
                                    break;
                                }
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }

                    function loopInACase(int $n): void {
                        try {
                            switch ($n) {
                                case 1:
                                    foreach ([1, 2] as $_) {
                                        if (rand(0, 1)) {
                                            $x = "a";
                                            break;
                                        }
                                    }
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }

                    function switchInALoop(int $n): void {
                        try {
                            foreach ([1, 2] as $_) {
                                switch ($n) {
                                    case 1:
                                        $x = "a";
                                        break;
                                }
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }

                    function continueTwo(): void {
                        try {
                            foreach ([1, 2] as $_) {
                                foreach ([1, 2] as $_) {
                                    if (rand(0, 1)) {
                                        $x = "a";
                                        continue 2;
                                    }
                                }
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }

                    function openedThenReleased(): void {
                        try {
                            foreach (["a", "b"] as $path) {
                                if (is_file($path)) {
                                    $handle = fopen($path, "r");
                                    break;
                                }
                            }
                            mayThrow();
                            $handle = null;
                        } finally {
                            if (isset($handle) && is_resource($handle)) {
                                fclose($handle);
                            }
                        }
                    }',
            ],
            'finallySeesWhatAConditionalBreakOfASwitchOutsideALoopLeavesWhenTheCodeAfterItThrows' => [
                'code' => '<?php
                    function mayThrow(): void {}

                    function f(int $n): void {
                        try {
                            switch ($n) {
                                case 1:
                                    if (rand(0, 1)) {
                                        $x = "a";
                                        break;
                                    }
                                    echo 1;
                            }
                            mayThrow();
                            $x = 5;
                        } finally {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }',
            ],
            'catchSeesAVariableOnlyALoopOfTheTryDefinesWhenTheCodeAfterTheLoopThrows' => [
                'code' => '<?php
                    function mayThrow(): void {}

                    function f(): void {
                        try {
                            foreach ([1, 2] as $_) {
                                if (rand(0, 1)) {
                                    $x = "a";
                                    break;
                                }
                            }
                            mayThrow();
                            $x = 5;
                        } catch (Exception $_) {
                            if (isset($x) && is_string($x)) {
                                echo $x;
                            }
                        }
                    }',
            ],
            'finallySeesWhatABreakTwoOutOfTheTryLeaves' => [
                'code' => '<?php
                    function f(bool $c): void {
                        foreach ([1, 2] as $_) {
                            $x = 1;
                            try {
                                foreach ([1, 2] as $_) {
                                    if ($c) {
                                        $x = "a";
                                        break 2;
                                    }
                                }
                                $x = 5;
                            } finally {
                                if ($x === "a") {
                                    echo $x;
                                }
                            }
                        }
                    }',
            ],
            'finallySeesAPropertyUnknownBeforeTheTryThatTheTryOverwritesLaterWithAReturn' => [
                'code' => <<<'PHP'
                    <?php
                    function g(): void {}

                    final class P {
                        public string $s = "";
                    }

                    function f(P $p): int {
                        try {
                            $p->s = "download";
                            g();
                            $p->s = "done";
                            return 1;
                        } finally {
                            if ($p->s === "download") {
                                echo "failed";
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'finallySeesAValueAReferenceArgumentOverwritesLater' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    function read(?string &$out): void {
                        $out = "read";
                    }

                    function upgrade(): void {
                        $step = "start";
                        try {
                            $step = null;
                            download();
                            read($step);
                            $step = "done";
                        } finally {
                            if ($step === null) {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesAPropertyValueTheTryOverwritesLater' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    final class Upgrade {
                        private string $step = "";

                        public function run(): void {
                            $this->step = "start";
                            try {
                                $this->step = "download";
                                download();
                                $this->step = "done";
                            } finally {
                                if ($this->step === "download") {
                                    echo "The download failed";
                                }
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesAValueAssignedInABranchThatNeverEnds' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    function fail(): never {
                        throw new Exception();
                    }

                    function upgrade(bool $offline): void {
                        $step = "start";
                        try {
                            if ($offline) {
                                $step = "offline";
                                fail();
                            }
                            $step = "done";
                        } finally {
                            if ($step === "offline") {
                                echo "No network";
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'finallySeesAValueTheTryOverwritesWhenTheCatchOfEveryExceptionKeepsIt' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            $step = "download";
                            download();
                            $step = "done";
                        } catch (Throwable $e) {
                            echo $e->getMessage();
                            throw $e;
                        } finally {
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesTheValueOfALoopWhoseConditionThrows' => [
                'code' => <<<'PHP'
                    <?php
                    function more(): bool {
                        return false;
                    }

                    function upgrade(): void {
                        $step = "start";
                        try {
                            do {
                                $step = "download";
                            } while (more());
                            $step = "done";
                        } finally {
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesTheValueOfALoopWhoseIteratorThrows' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return Generator<int, int> */
                    function steps(): Generator {
                        yield 1;
                    }

                    function upgrade(): void {
                        $step = "start";
                        try {
                            foreach (steps() as $_) {
                                $step = "download";
                            }
                            $step = "done";
                        } finally {
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesTheValueOfALoopOverAVariableWhoseIteratorThrows' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param Generator<int, int> $steps */
                    function inTheLoop(Generator $steps): void {
                        $step = "start";
                        try {
                            foreach ($steps as $_) {
                                $step = "download";
                            }
                            $step = "done";
                        } finally {
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }
                    }

                    /** @param Generator<int, int> $steps */
                    function beforeTheLoop(Generator $steps): void {
                        $step = "start";
                        $n = 0;
                        try {
                            $step = "download";
                            foreach ($steps as $_) {
                                $n++;
                            }
                            $step = "done";
                        } finally {
                            if ($step === "download") {
                                echo "The download $n failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesTheValueOfANestedTryWhoseFinallyThrows' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            try {
                                $step = "download";
                            } finally {
                                download();
                            }
                            $step = "done";
                        } finally {
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
            ],
            'finallySeesAValueOverwrittenByAStringThatCallsAMethod' => [
                'code' => <<<'PHP'
                    <?php
                    final class Version {
                        public function get(): string {
                            return "1";
                        }
                    }

                    function upgrade(Version $version): void {
                        $step = "start";
                        try {
                            $step = null;
                            $step = "done {$version->get()}";
                        } finally {
                            if ($step === null) {
                                echo "The version is unknown";
                            }
                        }
                    }
                    PHP,
            ],
            'valueCopiedInFinallyIsNotTheOneOfAnException' => [
                'code' => <<<'PHP'
                    <?php
                    function read(): string {
                        return "read";
                    }

                    function copied(): string {
                        $x = "start";
                        try {
                            $x = null;
                            $x = read();
                        } finally {
                            $copy = $x;
                        }

                        return $copy;
                    }

                    function assignedAgain(): string {
                        $x = "start";
                        try {
                            $x = null;
                            $x = read();
                        } finally {
                            $x = $x ?? null;
                        }

                        return $x;
                    }
                    PHP,
            ],
            'finallyDoesNotSeeAValueTheCatchOfEveryExceptionOverwrites' => [
                'code' => <<<'PHP'
                    <?php
                    function read(): string {
                        return "read";
                    }

                    function throwable(): void {
                        $x = "start";
                        try {
                            $x = null;
                            $x = read();
                        } catch (Throwable) {
                            $x = "caught";
                        } finally {
                            echo strlen($x);
                        }
                    }

                    function exceptionOrError(): void {
                        $x = "start";
                        try {
                            $x = null;
                            $x = read();
                        } catch (Exception | Error) {
                            $x = "caught";
                        } finally {
                            echo strlen($x);
                        }
                    }

                    function nested(): void {
                        $x = "start";
                        try {
                            $x = null;
                            try {
                                $x = read();
                            } catch (Throwable) {
                                $x = "caught";
                            }
                            echo $x;
                        } finally {
                            echo strlen($x);
                        }
                    }
                    PHP,
            ],
            'finallyDoesNotSeeAValueANestedFinallyOverwrites' => [
                'code' => <<<'PHP'
                    <?php
                    function read(): string {
                        return "read";
                    }

                    function f(): void {
                        $x = "start";
                        try {
                            try {
                                $x = null;
                                $x = read();
                            } finally {
                                $x = "closed";
                            }
                            echo $x;
                        } finally {
                            echo strlen($x);
                        }
                    }
                    PHP,
            ],
            'finallyDoesNotSeeAValueOverwrittenInEveryBranchBeforeAnythingThrows' => [
                'code' => <<<'PHP'
                    <?php
                    function read(): string {
                        return "read";
                    }

                    function f(bool $c, int $i): void {
                        $x = "start";
                        try {
                            $x = null;
                            $i++;
                            $n = -1;
                            if ($c && $i !== $n) {
                                $x = "a";
                                $x .= read();
                            } else {
                                $x = "b";
                            }
                            echo $x;
                        } finally {
                            echo strlen($x);
                        }
                    }
                    PHP,
            ],
            'finallyDoesNotSeeAValueOverwrittenByATernaryOrACoalesce' => [
                'code' => <<<'PHP'
                    <?php
                    function mightThrow(): void {}

                    /** @param array<string> $list */
                    function f(?string $p, bool $c, array $list): void {
                        $x = $y = $z = $last = "start";
                        try {
                            $x = $y = $last = null;
                            $z = $p;
                            $x = $p ?? "default";
                            $y = $c ? "a" : "b";
                            $z ??= "default";
                            foreach ($list as $item) {
                                $last = $item;
                            }
                            $last = isset($last) && !empty($list) ? $last : "none";
                            mightThrow();
                        } finally {
                            echo strlen($x), strlen($y), strlen($z), strlen($last);
                        }
                    }
                    PHP,
            ],
            'finallySeesMixedWithoutWhatABranchNarrowsItTo' => [
                'code' => <<<'PHP'
                    <?php
                    function mightThrow(): void {}

                    function f(string $json): void {
                        $k = null;
                        try {
                            /** @var mixed */
                            $k = json_decode($json);
                            if (is_string($k)) {
                                mightThrow();
                            }
                            mightThrow();
                        } finally {
                            if ($k !== null) {
                                $k->go();
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedMethodCall'],
            ],
            'catchSeesMixedWithoutWhatTheConditionOfABranchNarrowsItTo' => [
                'code' => <<<'PHP'
                    <?php
                    /** @throws Exception */
                    function mightThrow(): void {}

                    function inTheIf(mixed $v): void {
                        $k = null;
                        try {
                            $k = $v;
                            if (is_string($k)) {
                                mightThrow();
                            }
                            mightThrow();
                        } catch (Exception $_) {
                            if ($k !== null) {
                                $k->go();
                            }
                        }
                    }

                    function inTheElseif(mixed $v, bool $b): void {
                        $k = null;
                        try {
                            $k = $v;
                            if ($b) {
                            } elseif (is_string($k)) {
                                mightThrow();
                            }
                            mightThrow();
                        } catch (Exception $_) {
                            if ($k !== null) {
                                $k->go();
                            }
                        }
                    }

                    function inTheElse(mixed $v): void {
                        $k = null;
                        try {
                            $k = $v;
                            if (!is_string($k)) {
                            } else {
                                mightThrow();
                            }
                            mightThrow();
                        } catch (Exception $_) {
                            if ($k !== null) {
                                $k->go();
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'finallySeesMixedWithoutWhatABranchNarrowsItToAfterABranchThatAssignsIt' => [
                'code' => <<<'PHP'
                    <?php
                    function mightThrow(): void {}

                    final class Foo {
                        public function go(): void {}
                    }

                    function f(mixed $value, bool $c): void {
                        $k = null;
                        try {
                            $k = $value;
                            if ($c) {
                                $k = new Foo();
                                mightThrow();
                            } elseif ($k === "x") {
                                mightThrow();
                            }
                            mightThrow();
                        } finally {
                            if ($k !== null) {
                                $k->go();
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'finallyDoesNotSeeInABranchTheMixedAnotherOneOverwrites' => [
                'code' => <<<'PHP'
                    <?php
                    function mightThrow(): void {}

                    function f(mixed $value, bool $c): void {
                        $k = "start";
                        try {
                            if ($c) {
                                $k = $value;
                                $k = "done";
                            } else {
                                mightThrow();
                            }
                        } finally {
                            echo strlen($k);
                        }
                    }

                    function twoTries(mixed $value): void {
                        try {
                            $k = $value;
                            mightThrow();
                        } finally {
                            mightThrow();
                        }
                        $k = "start";
                        try {
                            mightThrow();
                            $k = "done";
                            mightThrow();
                        } finally {
                            echo strlen($k);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'variableAssignedInTryIsDefinedWhenTheCatchContinuesOrRethrows' => [
                'code' => '<?php
                    function getData(int $test): int {
                        if (rand(0, $test) > 5) {
                            throw new RuntimeException("Help", rand(0, 10));
                        }

                        return $test;
                    }

                    function f(): int {
                        foreach ([0, 1, 2] as $test) {
                            try {
                                $data = getData($test);
                            } catch (RuntimeException $exception) {
                                if ($exception->getCode() > 5) {
                                    continue;
                                }

                                throw $exception;
                            }

                            return $data;
                        }

                        return 0;
                    }',
            ],
            'variableAssignedInTryIsDefinedWhenTheCatchJumpsBackBeforeItOrRethrows' => [
                'code' => '<?php
                    /** @param Closure(): int $insert */
                    function retry(Closure $insert): int
                    {
                        insert:
                        try {
                            $result = $insert();
                        } catch (LogicException $e) {
                            if (rand(0, 1)) {
                                goto insert;
                            }

                            throw $e;
                        }

                        return $result;
                    }',
            ],
            'variableAssignedInTryIsDefinedWhenTheCatchAlwaysJumpsBackBeforeIt' => [
                'code' => '<?php
                    /** @param Closure(): int $insert */
                    function retry(Closure $insert): int
                    {
                        $result = null;
                        insert:
                        try {
                            $result = $insert();
                        } catch (LogicException $e) {
                            goto insert;
                        } finally {
                            echo "done";
                        }

                        return $result;
                    }',
            ],
            'catchThatJumpsBackBeforeTheTryKeepsWhatItAssigned' => [
                'code' => '<?php
                    /** @param Closure(): int $insert */
                    function retry(Closure $insert): int
                    {
                        $retries = 0;
                        insert:
                        try {
                            $result = $insert();
                        } catch (LogicException $e) {
                            $retries++;
                            $last = $e;
                            if (rand(0, 1)) {
                                goto insert;
                            }

                            throw $e;
                        }

                        if ($retries > 0) {
                            echo "retried";
                        }

                        if (isset($last)) {
                            echo $last->getMessage();
                        }

                        return $result;
                    }',
            ],
            'catchThatJumpsBackKeepsWhatItAssignedWhenAnotherCatchGoesOn' => [
                'code' => '<?php
                    /** @param Closure(): int $insert */
                    function retry(Closure $insert): void
                    {
                        $result = null;
                        insert:
                        try {
                            $result = $insert();
                        } catch (LogicException $e) {
                            $result = "failed";
                            goto insert;
                        } catch (RuntimeException $e) {
                            echo "runtime";
                        }

                        /** @psalm-check-type-exact $result = "failed"|int|null */
                        echo "done";
                    }',
            ],
            'finallyReassignsWhatACatchAssignedBeforeJumpingBack' => [
                'code' => '<?php
                    /** @param Closure(): void $c */
                    function retry(Closure $c): int
                    {
                        start:
                        try {
                            $c();
                        } catch (LogicException $e) {
                            $s = "failed";
                            goto start;
                        } finally {
                            $s = 1;
                        }

                        return $s;
                    }',
            ],
            'variableAssignedInTryIsDefinedWhenTheCatchBreaksOrReturns' => [
                'code' => '<?php
                    function getData(int $test): int {
                        return $test;
                    }

                    function f(): int {
                        foreach ([0, 1, 2] as $test) {
                            try {
                                $data = getData($test);
                            } catch (RuntimeException $exception) {
                                if ($exception->getCode() > 5) {
                                    break;
                                }

                                return 0;
                            }

                            return $data;
                        }

                        return 0;
                    }',
            ],
            'typesOfAllCatchesWhenTryAlwaysReturns' => [
                'code' => '<?php
                    function f(): string {
                        try {
                            return "a";
                        } catch (\RuntimeException $e) {
                            $m = "x";
                        } catch (Throwable $e) {
                            $m = "y";
                        }

                        if ($m === "x") {
                            return "first";
                        }

                        return "second";
                    }',
            ],
            'addThrowableInterfaceType' => [
                'code' => '<?php
                    interface CustomThrowable {}
                    class CustomException extends Exception implements CustomThrowable {}

                    /** @psalm-suppress InvalidCatch */
                    try {
                        throw new CustomException("Bad");
                    } catch (CustomThrowable $e) {
                        echo $e->getMessage();
                    }',
            ],
            'variableAssignedAtEveryWayOutOfALoopWhoseTryBodyNeverCompletes' => [
                'code' => <<<'PHP'
                    <?php
                    function send(): string {
                        return 'ok';
                    }

                    function retry(): string {
                        for ($i = 0; $i < 3; $i++) {
                            try {
                                if (rand(0, 1)) {
                                    $e = 'n';
                                    continue;
                                }

                                return send();
                            } catch (RuntimeException $_) {
                                $e = 'caught';
                            }
                        }

                        return $e;
                    }

                    function retryWithAnotherCatch(): string {
                        foreach ([1, 2] as $_) {
                            try {
                                if (rand(0, 1)) {
                                    $e = 'n';
                                    continue;
                                }

                                return send();
                            } catch (RuntimeException $_) {
                                $e = 'runtime';
                            } catch (LogicException $_) {
                                $e = 'logic';
                            }
                        }

                        return $e;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'throwOfAPossiblyUndefinedVariableIsOnlyPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array<string> $hosts */
                    function connect(array $hosts): PDO {
                        foreach ($hosts as $host) {
                            try {
                                return new PDO($host);
                            } catch (PDOException $e) {
                            }
                        }

                        throw $e;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable'],
            ],
            'rethrowInterfaceExceptionWithoutInvalidThrow' => [
                'code' => '<?php
                    interface CustomThrowable {}
                    class CustomException extends Exception implements CustomThrowable {}

                    /** @psalm-suppress InvalidCatch */
                    try {
                        throw new CustomException("Bad");
                    } catch (CustomThrowable $e) {
                        throw $e;
                    }',
            ],
            'exceptionWithAnUnknownParentIsThrownAndCaught' => [
                'code' => '<?php
                    class EngineException extends Vendor\BuildException {}
                    final class ParserException extends EngineException {}
                    interface Failure extends Vendor\Failure {}

                    function f(bool $b): void {
                        try {
                            if ($b) {
                                throw new ParserException();
                            }

                            throw new EngineException();
                        } catch (ParserException $e) {
                            throw $e;
                        } catch (Failure $e) {
                            throw $e;
                        } catch (EngineException) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'MissingDependency'],
                'php_version' => '8.0',
            ],
            'intersectionOrTemplateOfAnExceptionWithAnUnknownParentIsThrown' => [
                'code' => '<?php
                    class EngineException extends Vendor\BuildException {}
                    interface Marker {}

                    function checked(Marker $marker): void {
                        if ($marker instanceof EngineException) {
                            throw $marker;
                        }
                    }

                    /**
                     * @template T of EngineException
                     * @param T $e
                     */
                    function template(EngineException $e): void {
                        throw $e;
                    }

                    /**
                     * @template T of EngineException
                     * @param T&Marker $e
                     */
                    function markedTemplate(object $e): void {
                        throw $e;
                    }

                    function unknown(Marker $marker): void {
                        if ($marker instanceof Vendor\BuildException) {
                            throw $marker;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'MissingDependency'],
            ],
            'exceptionWhoseUnknownParentIsNamedByALaterAliasIsThrownAndCaught' => [
                'code' => '<?php
                    class EngineException extends BuildAlias {}
                    class ParserException extends EngineException {}

                    function f(): void {
                        try {
                            throw new ParserException();
                        } catch (EngineException $e) {
                            throw $e;
                        }
                    }

                    class_alias("Vendor\BuildException", "BuildAlias");',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'MissingDependency'],
            ],
            'catchThatMayTakeAnExceptionWithAnUnknownParentSeesWhatWasAssignedBeforeTheThrow' => [
                'code' => '<?php
                    class EngineException extends Vendor\BuildException {}

                    $thrown = 0;
                    $thrown_step = 0;
                    try {
                        if (rand(0, 1)) {
                            $thrown_step = 1;
                            throw new EngineException();
                        }
                    } catch (RuntimeException $e) {
                        $thrown = $thrown_step;
                    }

                    $caught = 0;
                    $caught_step = 0;
                    try {
                        if (rand(0, 1)) {
                            $caught_step = 1;
                            throw new RuntimeException();
                        }
                    } catch (EngineException $e) {
                        $caught = $caught_step;
                    }

                    final class ParserException extends EngineException {}
                    final class RendererException extends EngineException {}

                    $sibling = 0;
                    $sibling_step = 0;
                    try {
                        if (rand(0, 1)) {
                            $sibling_step = 1;
                            throw new ParserException();
                        }
                    } catch (RendererException $e) {
                        $sibling = $sibling_step;
                    } catch (ParserException $e) {
                    }

                    interface Failure extends Vendor\Failure {}

                    $interface = 0;
                    $interface_step = 0;
                    try {
                        if (rand(0, 1)) {
                            $interface_step = 1;
                            throw new RuntimeException();
                        }
                    } catch (Failure $e) {
                        $interface = $interface_step;
                    } catch (RuntimeException $e) {
                    }',
                'assertions' => [
                    '$thrown===' => '0|1',
                    '$caught===' => '0|1',
                    '$sibling===' => '0',
                    '$interface===' => '0',
                ],
                'ignored_issues' => ['UndefinedClass', 'MissingDependency'],
            ],
            'tryCatchVar' => [
                'code' => '<?php
                    try {
                        $worked = true;
                    }
                    catch (\Exception $e) {
                        $worked = false;
                    }',
                'assertions' => [
                    '$worked' => 'bool',
                ],
            ],
            'alwaysReturnsBecauseCatchDoesNothing' => [
                'code' => '<?php
                    function throws(): void {
                        throw new Exception("bad");
                    }
                    function foo(): string {
                        try {
                            throws();
                        } catch (Exception $e) {
                            // do nothing
                        }

                        return "hello";
                    }',
            ],
            'wheresTheCatch' => [
                'code' => '<?php
                    function foo() : bool {
                        try {
                            return true;
                        } finally {
                        }
                    }

                    function bar() : bool {
                        try {
                            // do nothing
                        } finally {
                            return true;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'catchWithNoReturnButFinallyReturns' => [
                'code' => '<?php
                    function foo() : bool {
                        try {
                            if (rand(0, 1)) throw new Exception("bad");
                        } catch (Exception $e) {
                            echo $e->getMessage();
                            // do nothing here either
                        } finally {
                            return true;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'stopAnalysisAfterBadTryIssue' => [
                'code' => '<?php
                    $foo = true;

                    try {
                      $a->bar();
                    } catch (\TypeError $e) {
                      $foo = false;
                    }

                    if (!$foo) {}',
                'assertions' => [],
                'ignored_issues' => [
                    'UndefinedGlobalVariable',
                    'MixedMethodCall',
                ],
            ],
            'issetAfterTryCatchWithoutAssignmentInCatch' => [
                'code' => '<?php
                    function test(): string {
                        throw new Exception("bad");
                    }

                    $a = "foo";

                    try {
                        $var = test();
                    } catch (Exception $e) {
                        echo "bad";
                    }

                    if (isset($var)) {}

                    echo $a;',
            ],
            'issetAfterTryCatchWithoutAssignmentInCatchButReturn' => [
                'code' => '<?php
                    function test(): string {
                        throw new Exception("bad");
                    }

                    $a = "foo";

                    try {
                        $var = test();
                    } catch (Exception $e) {
                        return;
                    }

                    echo $var;

                    echo $a;',
            ],
            'issetAfterTryCatchWithAssignmentInCatch' => [
                'code' => '<?php
                    function test(): string {
                        throw new Exception("bad");
                    }

                    $a = "foo";

                    try {
                        $var = test();
                    } catch (Exception $e) {
                        $var = "bad";
                    }

                    echo $var;
                    echo $a;',
            ],
            'catchThatAssignsAVariableOfTheTryIfItIsNotSetDefinesIt' => [
                'code' => '<?php
                    function mayThrow(): int {
                        return random_int(0, 5);
                    }

                    function assigned(): int {
                        try {
                            $x = mayThrow();
                            mayThrow();
                        } catch (Exception) {
                            if (!isset($x)) {
                                $x = 3;
                            }
                        }

                        return $x;
                    }

                    function assignedBeforeAFinally(): int {
                        try {
                            $x = mayThrow();
                            mayThrow();
                        } catch (Exception) {
                            if (!isset($x)) {
                                $x = 3;
                            }
                        } finally {
                            echo "done";
                        }

                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'catchThatThrowsIfAVariableOfTheTryIsNotSetDefinesIt' => [
                'code' => '<?php
                    function mayThrow(): int {
                        return random_int(0, 5);
                    }

                    function thrown(): int {
                        try {
                            $x = mayThrow();
                            mayThrow();
                        } catch (Exception) {
                            if (!isset($x)) {
                                throw new LogicException();
                            }
                        }

                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetAfterTryCatchWithIfInCatch' => [
                'code' => '<?php
                    function test(): string {
                        throw new Exception("bad");
                    }

                    function foo() : void {
                        $a = null;

                        $params = null;

                        try {
                            $a = test();

                            $params = $a;
                        } catch (\Exception $exception) {
                            $params = "hello";
                        }

                        echo $params;
                    }',
            ],
            'noRedundantConditionsInFinally' => [
                'code' => '<?php
                    function doThings(): void {}
                    function message(): string { return "message"; }

                    $errors = [];

                    try {
                        doThings();
                    } catch (RuntimeException $e) {
                        $errors["field"] = message();
                    } catch (LengthException $e) {
                        $errors[rand(0,1) ? "field" : "field2"] = message();
                    } finally {
                        if (!empty($errors)) {
                            return $errors;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'typeDoesNotContainTypeInCatch' => [
                'code' => '<?php
                    function foo(bool $test, callable $bar): string {
                        try {
                            $bar();

                            if ($test) {
                                return "moo";
                            }
                            return "miau";
                        } catch (\Exception $exception) {
                            if ($test) {
                                return "moo";
                            }
                            return "miau";
                        }
                    }',
            ],
            'notAlwaysUndefinedVarInFinally' => [
                'code' => '<?php
                    function maybeThrows() : void {
                        if (rand(0, 1)) {
                            throw new UnexpectedValueException();
                        }
                    }

                    function doTry() : void {
                        try {
                            maybeThrows();
                            return;
                        } catch (Exception $exception) {
                            throw $exception;
                        } finally {
                            if (isset($exception)) {
                                echo "here";
                            }
                        }
                    }',
            ],
            'noReturnInsideCatch' => [
                'code' => '<?php
                    /**
                     * @return never-returns
                     */
                    function example() : void {
                        throw new Exception();
                    }

                    try {
                        $str = "a";
                    } catch (Exception $e) {
                        example();
                    }
                    ord($str);',
            ],
            'varSetInOnlyCatch' => [
                'code' => '<?php
                    try {
                        if (rand(0, 1)) {
                            throw new \Exception("Gotcha!");
                        }

                        exit;
                    } catch (\Exception $e) {
                        $lastException = $e;
                    }

                    echo $lastException->getMessage();',
            ],
            'varSetInOnlyCatchWithNull' => [
                'code' => '<?php
                    $lastException = null;

                    try {
                        if (rand(0, 1)) {
                            throw new \Exception("Gotcha!");
                        }

                        exit;
                    } catch (\Exception $e) {
                        $lastException = $e;
                    }

                    echo $lastException->getMessage();',
            ],
            'allowDoubleNestedLoop' => [
                'code' => '<?php
                    function foo() : void {
                        do {
                            try {
                                do {
                                    $count = rand(0, 10);
                                } while ($count === 5);
                            } catch (Exception $e) {}
                        } while (rand(0, 1));
                    }',
            ],
            'aliasException' => [
                'code' => '<?php
                    namespace UserException;

                    class UserException extends \Exception {

                    }

                    namespace Alias\UserException;

                    use function class_alias;

                    class_alias(
                        \UserException\UserException::class,
                        \Alias\UserException\UserExceptionAlias::class
                    );

                    namespace Client;

                    try {
                        throw new \Alias\UserException\UserExceptionAlias();
                    } catch (\Alias\UserException\UserExceptionAlias $e) {
                        // do nothing
                    }',
            ],
            'aliasAnotherException' => [
                'code' => '<?php
                    namespace UserException;

                    class UserException extends \Exception {

                    }

                    namespace Alias\UserException;

                    use function class_alias;

                    class_alias(
                        \UserException\UserException::class,
                        \'\Alias\UserException\UserExceptionAlias\'
                    );

                    namespace Client;

                    try {
                        throw new \Alias\UserException\UserExceptionAlias();
                    } catch (\Alias\UserException\UserExceptionAlias $e) {
                        // do nothing
                    }',
            ],
            'notRedundantVarCheckInFinally' => [
                'code' => '<?php
                    $var = "a";
                    try {
                        if (rand(0, 1)) {
                            throw new \Exception();
                        }
                        $var = "b";
                    } finally {
                        if ($var === "a") {
                            echo $var;
                        }
                    }',
            ],
            'suppressUndefinedVarInFinally' => [
                'code' => '<?php
                    try {} finally {
                        /** @psalm-suppress UndefinedGlobalVariable, MixedPropertyAssignment */
                        $event->end = null;
                    }',
            ],
            'returnsInTry' => [
                'code' => '<?php
                    final class A
                    {
                        private ?string $property = null;

                        public function handle(string $arg): string
                        {
                            if (null !== $this->property) {
                                return $arg;
                            }

                            try {
                                return $arg;
                            } finally {
                            }
                        }
                    }',
            ],
            'finallyArgMaybeUndefined' => [
                'code' => '<?php
                    class TestMe {
                        private function startTransaction(): void {
                        }

                        private function endTransaction(bool $commit): void {
                            echo $commit ? "Committing" : "Rolling back";
                        }

                        public function doWork(): void {
                            $this->startTransaction();
                            try {
                                $this->workThatMayOrMayNotThrow();
                                $success = true;
                            } finally {
                                $this->endTransaction($success ?? false);
                            }
                        }

                        private function workThatMayOrMayNotThrow(): void {}
                    }',
            ],
            'finallySeesAVariableTheCatchOfEveryExceptionDefinesInABlock' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(): void {
                        try {
                            mightThrow();
                            $x = 10;
                        } catch (Throwable $e) {
                            {
                                $x = 20;
                            }
                        } finally {
                            echo $x;
                        }
                    }',
            ],
            'finallySeesAVariableEveryBranchOfAnIfInTheCatchOfEveryExceptionDefines' => [
                'code' => '<?php
                    function mightThrow(): bool { return true; }

                    function f(bool $b, bool $c): void {
                        try {
                            mightThrow();
                            $x = 10;
                            $y = 10;
                        } catch (Throwable $e) {
                            if ($b) {
                                $x = 20;
                            } elseif ($c) {
                                $x = 30;
                            } else {
                                $x = 40;
                            }
                            $y = 20;
                            mightThrow();
                        } finally {
                            echo $x . $y;
                        }
                    }',
            ],
            'finallySeesAVariableAfterABreakOrReturnThatOnlyLeavesALoopOrAClosureInTheTry' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function loop(): void {
                        try {
                            foreach ([1, 2] as $i) {
                                if ($i === 1) {
                                    continue;
                                }
                                break;
                            }
                            $x = 10;
                        } catch (Throwable $e) {
                            $x = 20;
                        } finally {
                            echo $x;
                        }
                    }

                    function nestedLoops(): void {
                        try {
                            foreach ([1, 2] as $i) {
                                while (mt_rand(0, 1)) {
                                    break 2;
                                }
                            }
                            $x = 10;
                        } catch (Throwable $e) {
                            $x = 20;
                        } finally {
                            echo $x;
                        }
                    }

                    function inSwitch(int $i): void {
                        try {
                            switch ($i) {
                                case 1:
                                    break;
                                default:
                                    mightThrow();
                            }
                            $x = 10;
                        } catch (Throwable $e) {
                            $x = 20;
                        } finally {
                            echo $x;
                        }
                    }

                    function inClosure(): void {
                        try {
                            $f = static function (): int {
                                return 1;
                            };
                            $x = $f();
                        } catch (Throwable $e) {
                            $x = 20;
                        } finally {
                            echo $x;
                        }
                    }',
            ],
            'finallySeesAVariableTheTryAndTheCatchOfEveryExceptionDefine' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function throwable(): void {
                        try {
                            mightThrow();
                            $x = 10;
                        } catch (Throwable $e) {
                            $x = 20;
                        } finally {
                            echo $x;
                        }
                    }

                    function exceptionOrError(): void {
                        try {
                            mightThrow();
                            $x = 10;
                        } catch (Exception | Error $e) {
                            $x = 20;
                        } finally {
                            echo $x;
                        }
                    }

                    function exceptionThenError(): void {
                        try {
                            mightThrow();
                            $x = 10;
                        } catch (RuntimeException $e) {
                            $x = 20;
                        } catch (Exception $e) {
                            $x = 30;
                        } catch (Error $e) {
                            $x = 40;
                        } finally {
                            echo $x;
                        }
                    }',
            ],
            'finallyArgIsNotUndefinedIfSet' => [
                'code' => '<?php
                    function fooFunction (): string {
                        try{
                            $foo = "foo";
                        } finally {
                            /** @psalm-suppress PossiblyUndefinedVariable */
                            echo $foo;
                            $foo = "bar";
                        }

                        return $foo;
                    }',
            ],
            'variableAFinallyAssignsInABranchMayBeSetAfterTheBranch' => [
                'code' => '<?php
                    function f(): void {
                        if (rand(0, 1)) {
                            try {
                                echo ".";
                            } finally {
                                $z = 4;
                            }
                        }
                        if (isset($z)) {
                            echo $z;
                        }
                    }',
            ],
            'allowReturningPossiblyUndefinedFromTry' => [
                'code' => '<?php
                    function fooFunction (): string {
                        try{
                            $foo = "foo";
                        } finally {
                            /** @psalm-suppress PossiblyUndefinedVariable */
                            echo $foo;
                        }

                        return $foo;
                    }',
            ],
            'mixedNotUndefinedAfterTry' => [
                'code' => '<?php
                    /**
                     * @return array<int, mixed>
                     * @psalm-suppress MixedAssignment
                     */
                    function fetchFromCache(mixed $m)
                    {
                        $data = [];

                        try {
                            $value = $m;
                        } catch (Throwable $e) {
                            $value = $m;
                        }

                        $data[] = $value;

                        return $data;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetInCatch' => [
                'code' => '<?php
                    function foo() : void {
                        try {
                            $a = 0;
                        } catch (Exception $e) {
                            echo isset($a) ? $a : 1;
                        }
                    }',
            ],
            'issetExceptionInFinally' => [
                'code' => '<?php
                    try {
                        if (rand(0, 1)) {
                            throw new \Exception("bad");
                        }
                    } catch (Throwable $exception) {
                        //throw $exception;
                    } finally {
                        if (isset($exception)) {}
                    }',
            ],
            'variableAssignedInAConditionOfAFinallyBlockDoesNotKeepTheTypeBeforeTheTry' => [
                'code' => '<?php
                    function g(): void {}

                    function f(): int {
                        $t = null;

                        try {
                            $t = 1;
                            g();
                        } finally {
                            if (rand(0, 1)) {
                                $t = 2;
                            }
                        }

                        /** @psalm-check-type-exact $t = 1|2 */;

                        return $t;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInAConditionOfAFinallyBlockAfterACatchHasTheTypesOfTheTryAndTheCatch' => [
                'code' => '<?php
                    function g(): void {}

                    function f(): string {
                        $s = null;

                        try {
                            $s = "a";
                            g();
                        } catch (Exception $e) {
                            $s = "b";
                        } finally {
                            if (rand(0, 1)) {
                                $s = "c";
                            }
                        }

                        /** @psalm-check-type-exact $s = \'a\'|\'b\'|\'c\' */;

                        return $s;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInAConditionOfAFinallyBlockWithAReturnInTheTryHasNoNull' => [
                'code' => '<?php
                    function g(): void {}

                    function f(): int {
                        $t = 0;

                        try {
                            if (rand(0, 1)) {
                                return 5;
                            }

                            $t = 1;
                            g();
                        } finally {
                            if (rand(0, 1)) {
                                $t = 2;
                            }
                        }

                        /** @psalm-check-type-exact $t = 1|2 */;

                        return $t + 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInAConditionOfAFinallyBlockKeepsTheAssignedTypeAfterTheTry' => [
                'code' => '<?php
                    function g(): void {}

                    function inAnIf(): void {
                        $t = null;
                        try {
                            g();
                        } finally {
                            if (rand(0, 1)) {
                                $t = new Exception();
                            }
                        }
                        /** @psalm-check-type-exact $t = Exception|null */;
                    }

                    function inACatchOfANestedTry(): void {
                        $t = null;
                        try {
                            g();
                        } finally {
                            try {
                                g();
                            } catch (Throwable $e) {
                                $t = $e;
                            }
                        }
                        /** @psalm-check-type-exact $t = Throwable|null */;
                    }

                    function inALoop(): void {
                        $t = null;
                        try {
                            g();
                        } finally {
                            foreach ([1, 2] as $i) {
                                if ($i > rand(0, 3)) {
                                    $t = $i;
                                }
                            }
                        }
                        /** @psalm-check-type-exact $t = 1|2|null */;
                    }

                    function inAClosure(): void {
                        $t = null;
                        $f = function () use (&$t): void {
                            try {
                                g();
                            } finally {
                                if (rand(0, 1)) {
                                    $t = new Exception();
                                }
                            }
                        };
                        $f();
                        /** @psalm-check-type-exact $t = Exception|null */;
                    }',
            ],
            'staticCallInAConditionOfAFinallyBlockHasTheTypeOfTheStateAfterTheTry' => [
                'code' => '<?php
                    final class A {
                        /** @return ($arg is int ? 1 : 2) */
                        public static function digit(int|string $arg): int {
                            return is_int($arg) ? 1 : 2;
                        }
                    }

                    final class B {
                        /** @return 3 */
                        public static function digit(int|string $_arg): int {
                            return 3;
                        }
                    }

                    function staticCall(bool $fail): void {
                        $arg = 1;
                        $result = 0;
                        try {
                            if ($fail) {
                                throw new RuntimeException();
                            }
                            $arg = "hi";
                        } finally {
                            if (rand(0, 1)) {
                                $result = A::digit($arg);
                            }
                        }
                        /** @psalm-check-type-exact $result = 0|2 */;
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function staticCallOnSeveralClasses(bool $fail, string $class): void {
                        $arg = 1;
                        $result = 0;
                        try {
                            if ($fail) {
                                throw new RuntimeException();
                            }
                            $arg = "hi";
                        } finally {
                            if (rand(0, 1)) {
                                $result = $class::digit($arg);
                            }
                        }
                        /** @psalm-check-type-exact $result = 0|2|3 */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableWrittenByReferenceInACatchOfAFinallyOfAClosureIsNotNull' => [
                'code' => '<?php
                    interface App {
                        public function send(): void;
                    }

                    interface Term {
                        public function terminate(): void;
                    }

                    final class R {
                        public function __construct(private App $app) {}

                        public function run(): void {
                            $termination_exception = null;
                            $handler = function () use (&$termination_exception): void {
                                try {
                                    $this->app->send();
                                } finally {
                                    if ($this->app instanceof Term) {
                                        try {
                                            $this->app->terminate();
                                        } catch (Throwable $e) {
                                            $termination_exception = $e;
                                        }
                                    }
                                }
                            };

                            do {
                                $ret = handle_request($handler);
                                if (null !== $termination_exception) {
                                    throw $termination_exception;
                                }
                            } while ($ret);
                        }
                    }

                    function handle_request(callable $c): bool {
                        $c();
                        return true;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedUnconditionallyInAFinallyBlockHasTheAssignedTypeAfterTheTry' => [
                'code' => '<?php
                    function g(): void {}

                    function f(): void {
                        $t = null;
                        try {
                            g();
                        } finally {
                            $t = 1;
                        }
                        /** @psalm-check-type-exact $t = 1 */;
                    }',
            ],
            'propertyStaysNarrowedAfterAFinallyCallingAMethodOfAnotherObject' => [
                'code' => '<?php
                    final class Box {
                        public ?string $p = "s";

                        public function clear(): void {
                            $this->p = null;
                        }
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    function f(Box $o, Box $other): void {
                        if ($o->p === null) {
                            return;
                        }
                        try {
                            echo "x";
                        } finally {
                            $other->clear();
                        }
                        takesString($o->p);
                    }',
            ],
            'breakThroughFinallyKeepsOnlyWhatTheBreakHolds' => [
                'code' => '<?php
                    function f(int $i): void {
                        $w = "";

                        switch ($i) {
                            default:
                                $v = 1;

                                try {
                                    $v = "a";
                                    break;
                                } finally {
                                    $w = $v;
                                }
                        }

                        /** @psalm-check-type-exact $w = "a" */;
                    }',
            ],
            'finallyWriteThroughReferenceOnBreakOutOfASwitch' => [
                'code' => '<?php
                    function takesString(string $s): void { echo $s; }

                    function f(int $i): void {
                        $a = null;
                        $r = &$a;
                        switch ($i) {
                            default:
                                try {
                                    break;
                                } finally {
                                    $r = "x";
                                }
                        }
                        takesString($a);
                        echo $r;
                    }',
            ],
            'referenceBoundInTryOnBreakOutOfASwitch' => [
                'code' => '<?php
                    function f(int $i): void {
                        $a = "s";
                        switch ($i) {
                            default:
                                try {
                                    $r = &$a;
                                    $r = "x";
                                    break;
                                } finally {
                                    echo "f";
                                }
                        }

                        /** @psalm-check-type-exact $a = "x" */;
                        echo $a;
                    }',
            ],
            'referenceBoundInTryAndUnsetInFinallyOnBreakOutOfASwitch' => [
                'code' => '<?php
                    function f(int $i): void {
                        $a = "s";
                        switch ($i) {
                            default:
                                try {
                                    $r = &$a;
                                    $r = "x";
                                    break;
                                } finally {
                                    unset($r);
                                }
                        }

                        /** @psalm-check-type-exact $a = "x" */;
                        echo $a;
                    }',
            ],
            'referenceBoundBeforeOnlyTheBreakAndUnsetInFinally' => [
                'code' => '<?php
                    function f(int $i, bool $c): void {
                        $a = "s";
                        switch ($i) {
                            default:
                                try {
                                    if ($c) {
                                        $r = &$a;
                                        $r = "x";
                                        break;
                                    }
                                    echo "no";
                                } finally {
                                    unset($r);
                                }
                        }

                        /** @psalm-check-type-exact $a = "s"|"x" */;
                        echo $a;
                    }',
            ],
            'referenceBoundBeforeOnlyTheBreakAndReboundInFinally' => [
                'code' => '<?php
                    function f(int $i, bool $c): void {
                        $a = "s";
                        $b = "b";
                        switch ($i) {
                            default:
                                try {
                                    if ($c) {
                                        $r = &$a;
                                        $r = "x";
                                        break;
                                    }
                                    echo "no";
                                } finally {
                                    $r = &$b;
                                }
                        }

                        /** @psalm-check-type-exact $a = "s"|"x" */;
                        echo $a . $r;
                    }',
            ],
            'referenceUnsetWhereTheTryDoesNotBreakAndAgainInFinally' => [
                'code' => '<?php
                    function f(int $i, bool $c): void {
                        $a = "s";
                        $r = &$a;
                        switch ($i) {
                            default:
                                try {
                                    if ($c) {
                                        $r = "x";
                                        break;
                                    }
                                    unset($r);
                                } finally {
                                    unset($r);
                                }
                        }

                        /** @psalm-check-type-exact $a = "s"|"x" */;
                        echo $a;
                    }',
            ],
            'referenceUnsetInFinallyOnBreakOutOfASwitch' => [
                'code' => '<?php
                    function f(int $i): void {
                        $a = "s";
                        $r = &$a;
                        switch ($i) {
                            default:
                                try {
                                    break;
                                } finally {
                                    unset($r);
                                }
                        }

                        /** @psalm-check-type-exact $a = "s" */;
                        echo $a;
                    }',
            ],
            'catchSeesWhatALoopEndingTheFinallyLeaves' => [
                'code' => '<?php
                    function thrower(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }
                    $b = 0;
                    $c = null;
                    try {
                        try {
                            $b = "s";
                            thrower();
                            $b = true;
                        } finally {
                            foreach ([1, 2] as $_) {
                                $b = $b;
                            }
                        }
                    } catch (Exception $e) {
                        $c = $b;
                    }',
                'assertions' => [
                    '$c===' => "'s'|0|null|true",
                ],
            ],
            'referenceUnsetInFinallyOnBreakTwoOutOfANestedSwitch' => [
                'code' => '<?php
                    function f(int $i, int $j): void {
                        $a = "s";
                        $r = &$a;
                        switch ($i) {
                            default:
                                switch ($j) {
                                    default:
                                        try {
                                            break 2;
                                        } finally {
                                            unset($r);
                                        }
                                }
                        }

                        /** @psalm-check-type-exact $a = "s" */;
                        echo $a;
                    }',
            ],
            'assignmentWhereTheTryDoesNotBreakIsNotSeenAfterTheSwitch' => [
                'code' => '<?php
                    function takesString(string $s): void { echo $s; }

                    function f(int $i, ?string $a, ?string $b, bool $c): void {
                        if ($a === null && $b === null) {
                            return;
                        }

                        switch ($i) {
                            default:
                                try {
                                    if ($c) {
                                        break;
                                    }
                                    $a = rand(0, 1) ? "x" : null;
                                    echo (string) $a;
                                } finally {
                                    echo "f";
                                }
                                return;
                        }

                        if ($a === null) {
                            takesString($b);
                        }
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
            'readInFinallyOfAVariableTheTryUnsetsIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            $fp = 1;
                            unset($fp);
                        } finally {
                            echo $fp;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'issetAfterATryOfAVariableItUnsetsIsUndefinedWhenTheCatchLeaves' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            $fp = 1;
                            unset($fp);
                        } catch (Exception $e) {
                            return;
                        } finally {
                            if (isset($fp)) {}
                        }

                        if (isset($fp)) {}
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:35',
            ],
            'issetAfterATryOfAVariableACatchThatLeavesAssignsIsUndefined' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            echo "a";
                        } catch (Exception $e) {
                            $x = 1;
                            return;
                        } finally {
                            if (isset($x)) {}
                        }

                        if (isset($x)) {}
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:35',
            ],
            'issetInFinallyOfAVariableTheTryNeverAssignsIsUndefined' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            $other = 1;
                            unset($other);
                        } finally {
                            if (isset($fp)) {}
                        }
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:39',
            ],
            'flagLosesItsNarrowingAfterAnAssignmentBeforeAThrowInATry' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $x, bool $c): ?int {
                        $has = $x !== null;
                        try {
                            if ($c) {
                                $x = null;
                                throw new RuntimeException("x");
                            }
                        } catch (Exception $e) {
                        }
                        if ($has) {
                            echo $x->get();
                        }
                        return null;
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:38',
            ],
            'flagLosesItsNarrowingAfterAnAssignmentBeforeAReturnThatMayThrowInATry' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $x, bool $c): ?int {
                        $has = $x !== null;
                        try {
                            if ($c) {
                                $x = null;
                                return strlen("a") > 1 ? 1 : null;
                            }
                        } catch (Exception $e) {
                        }
                        if ($has) {
                            echo $x->get();
                        }
                        return null;
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:38',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'variableAssignedInAForeachThatMayNotRunInATryIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): int {
                        try {
                            foreach ($a as $_) {
                                $h = 1;
                            }
                        } finally {
                            echo 1;
                        }

                        return $h;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAnAlwaysEnteredForeachInATryMaySkipIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function f(): int {
                        try {
                            foreach ([1, 2] as $i) {
                                if (rand(0, 1)) {
                                    continue;
                                }
                                $h = $i;
                            }
                        } catch (Exception $e) {
                            return 0;
                        }

                        return $h;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:32',
            ],
            'propertyAssignedInTheTryAndOnlyReadByTheFinallyKeepsItsTypeAfterTheTry' => [
                'code' => '<?php
                    final class B {
                        public ?string $p = null;
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    function assignedInTheTry(B $o): void {
                        try {
                            $o->p = rand(0, 1) ? "a" : null;
                        } finally {
                            echo $o->p ?? "";
                        }
                        takesString($o->p);
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:37',
            ],
            'propertyOnlyReadInTheFinallyKeepsItsTypeAfterTheTry' => [
                'code' => '<?php
                    final class B {
                        public ?string $p = null;
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    function readInFinally(B $o): void {
                        try {
                            echo "x";
                        } finally {
                            echo $o->p ?? "";
                        }
                        takesString($o->p);
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:37',
            ],
            'variableATryInACatchAssignsIsPossiblyUndefinedAfterTheOuterTry' => [
                'code' => '<?php
                    function mayThrow(): int {
                        if (random_int(0, 1)) {
                            throw new Exception();
                        }
                        return 1;
                    }

                    function nestedTry(): void {
                        try {
                            $x = mayThrow();
                        } catch (Exception $_) {
                            try {
                                $x = mayThrow();
                            } catch (Exception $_) {
                            }
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:30',
            ],
            'variableATryWithAFinallyInACatchAssignsIsPossiblyUndefinedAfterTheOuterTry' => [
                'code' => '<?php
                    function mayThrow(): int {
                        if (random_int(0, 1)) {
                            throw new Exception();
                        }
                        return 1;
                    }

                    function nestedTry(): void {
                        try {
                            $x = mayThrow();
                        } catch (Exception $_) {
                            try {
                                $x = mayThrow();
                            } catch (Exception $_) {
                            } finally {
                                echo "f";
                            }
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:30',
            ],
            'variableATryInTheBodyOfAnotherOneAssignsIsPossiblyUndefinedAfterTheOuterTry' => [
                'code' => '<?php
                    function mayThrow(): int {
                        if (random_int(0, 1)) {
                            throw new Exception();
                        }
                        return 1;
                    }

                    function nestedTry(): void {
                        try {
                            try {
                                $x = mayThrow();
                            } catch (RuntimeException $_) {
                            }
                        } catch (Exception $_) {
                            $x = 4;
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:30',
            ],
            'variableUnsetInAConditionOfAFinallyBlockIsPossiblyUndefinedAfterTheTry' => [
                'code' => '<?php
                    function g(): void {}

                    function f(): int {
                        $t = 1;

                        try {
                            g();
                        } finally {
                            if (rand(0, 1)) {
                                unset($t);
                            }
                        }

                        return $t;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unsetOfAnItemOfAVariableDefinedInATry' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            $x = ["a" => random_int(0, 1)];
                        } catch (Exception $e) {
                        }
                        unset($x["a"]);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'catchThatReadsAVariableOfTheTryOnlyIfItIsSetLeavesItPossiblyUndefined' => [
                'code' => '<?php
                    function mayThrow(): int {
                        return random_int(0, 5);
                    }

                    function onlyRead(): void {
                        try {
                            $x = mayThrow();
                            mayThrow();
                        } catch (Exception) {
                            if (isset($x)) {
                                echo $x;
                            }
                        }

                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:30',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'catchThatAssignsAVariableOfTheTryInOneBranchLeavesItPossiblyUndefined' => [
                'code' => '<?php
                    function mayThrow(): int {
                        return random_int(0, 5);
                    }

                    function sometimes(): void {
                        try {
                            $x = mayThrow();
                            mayThrow();
                        } catch (Exception) {
                            if (rand(0, 1)) {
                                $x = 3;
                            }
                        }

                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:30',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'anotherCatchThatDoesNotSetAVariableOfTheTryLeavesItPossiblyUndefined' => [
                'code' => '<?php
                    function mayThrow(): int {
                        return random_int(0, 5);
                    }

                    function twoCatches(): void {
                        try {
                            $x = mayThrow();
                            mayThrow();
                        } catch (RuntimeException) {
                            if (!isset($x)) {
                                $x = 3;
                            }
                        } catch (Exception) {
                        }

                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:30',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyUndefinedVariableInArrayItemIsStillReported' => [
                'code' => '<?php
                    function foo(): array {
                        try {
                            $x = 1;
                        } catch (Exception $e) {
                        }

                        return ["a" => $x];
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedAfterABreakTwoLevelsOutOfANestedLoopIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): string {
                        try {
                            do {
                                foreach ([1, 2] as $_) {
                                    if (rand(0, 1)) {
                                        break 2;
                                    }
                                }

                                $foo = "bar";
                            } while (false);
                        } finally {
                            echo "finally";
                        }

                        return $foo;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedAfterAContinueTwoLevelsOutOfANestedSwitchIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(int $i): string {
                        try {
                            do {
                                switch ($i) {
                                    case 1:
                                        foreach ([1, 2] as $_) {
                                            continue 3;
                                        }
                                }

                                $foo = "bar";
                            } while (false);
                        } finally {
                            echo "finally";
                        }

                        return $foo;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedAfterABreakInADoWhileInATryIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): string {
                        try {
                            do {
                                if (rand(0, 1)) {
                                    break;
                                }

                                $foo = "bar";
                            } while (false);
                        } finally {
                            echo "finally";
                        }

                        return $foo;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedInOnlyOneCatchOfATryThatAlwaysThrowsIsPossiblyUndefined' => [
                'code' => '<?php
                    function test(): bool {
                        try {
                            if (rand(0, 1)) {
                                throw new InvalidArgumentException();
                            } else {
                                throw new RuntimeException();
                            }
                        } catch (InvalidArgumentException) {
                            $foo = false;
                        } catch (RuntimeException) {
                            echo "runtime";
                        }

                        return $foo;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInTheLaterCatchOnlyOfATryThatAlwaysThrowsIsPossiblyUndefined' => [
                'code' => '<?php
                    function test(): bool {
                        try {
                            if (rand(0, 1)) {
                                throw new InvalidArgumentException();
                            } else {
                                throw new RuntimeException();
                            }
                        } catch (InvalidArgumentException) {
                            echo "invalid";
                        } catch (RuntimeException) {
                            $foo = true;
                        }

                        return $foo;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableOnlyABranchThatThrowsAssignsIsPossiblyUndefinedInTheCatch' => [
                'code' => '<?php
                    function import(string $path): string
                    {
                        try {
                            if (!is_file($path)) {
                                $reason = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            return $reason;
                        }

                        return "imported";
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
            ],
            'variableWithANonAsciiNameOnlyABranchThatThrowsAssignsIsPossiblyUndefinedInTheCatch' => [
                'code' => '<?php
                    function import(bool $missing): string
                    {
                        try {
                            if ($missing) {
                                $résumé = "missing file";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            return $résumé;
                        }

                        return "imported";
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
            ],
            'variableAssignedInASwitchCaseThatThrowsIsPossiblyUndefinedInTheCatch' => [
                'code' => '<?php
                    function import(string $type): string
                    {
                        try {
                            switch ($type) {
                                case "xml":
                                    $reason = "unsupported";
                                    throw new RuntimeException();
                                case "json":
                                    break;
                            }
                        } catch (RuntimeException $e) {
                            return $reason;
                        }

                        return "imported";
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36',
            ],
            'variableABranchAssignsBeforeAnExceptionTheCatchCannotTakeIsUndefinedThere' => [
                'code' => '<?php
                    function import(bool $missing): string
                    {
                        try {
                            if ($missing) {
                                $reason = "missing file";
                                throw new LogicException();
                            }
                        } catch (RuntimeException $e) {
                            return $reason;
                        }

                        return "imported";
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
            ],
            'variableABranchAssignsBeforeAnExceptionTheInnerCatchTakesIsUndefinedInTheOuterCatch' => [
                'code' => '<?php
                    function import(bool $missing): string
                    {
                        try {
                            try {
                                if ($missing) {
                                    $reason = "missing file";
                                    throw new LogicException();
                                }
                            } catch (LogicException $e) {
                                return "";
                            }
                        } catch (RuntimeException $e) {
                            return $reason;
                        }

                        return "imported";
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36',
            ],
            'variableNotAssignedByEveryCaseOfASwitchInTry' => [
                'code' => '<?php
                    function f(string $s): int {
                        try {
                            switch ($s) {
                                case "S":
                                    $x = 1;
                                    break;
                            }
                        } catch (Throwable $e) {
                            return 0;
                        }

                        return $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallyStillKnowsVariableNotSetByNestedTryThatRethrows' => [
                'code' => '<?php
                    function g2(): void {}

                    function h(): void {
                        $retry = false;
                        try {
                            try {
                                g2();
                            } catch (Throwable $e) {
                                throw $e;
                            }
                        } finally {
                            if (!$retry) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'finallyDoesNotSeeAValueOverwrittenBeforeAnythingThrows' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}
                    function install(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            $step = "download";
                            $step = "install";
                            install();
                        } finally {
                            if ($step === "download") {
                                echo "The download failed";
                            }
                        }
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType',
            ],
            'aCheckOfAMethodCallGivenAnArgumentInTheTryIsNotTrustedAfterACatchThatGoesOn' => [
                'code' => '<?php
                    final class Translations {
                        /** @param array<string, string> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $this->translations[$locale] ?? null;
                        }
                    }

                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    function f(Translations $t): string {
                        try {
                            mayThrow();
                            if ($t->get("en") === null) {
                                return "";
                            }
                        } catch (Exception $e) {
                        }

                        return $t->get("en");
                    }',
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:27:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'aCheckOfAMethodCallGivenAVariableInTheTryIsNotTrustedAfterACatchThatGoesOn' => [
                'code' => '<?php
                    final class Translations {
                        /** @param array<string, string> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $this->translations[$locale] ?? null;
                        }
                    }

                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    function f(Translations $t, string $k): string {
                        try {
                            mayThrow();
                            if ($t->get($k) === null) {
                                return "";
                            }
                        } catch (Exception $e) {
                        }

                        return $t->get($k);
                    }',
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:27:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'aCheckOfAMethodCallGivenAnArgumentReassignedInTheTryIsNotTrustedInTheCatch' => [
                'code' => '<?php
                    final class Translations {
                        /** @param array<string, string> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $this->translations[$locale] ?? null;
                        }
                    }

                    function mayThrow(): void {
                        if (rand(0, 1)) {
                            throw new Exception();
                        }
                    }

                    function g(Translations $t, string $k): string {
                        if ($t->get($k) === null) {
                            return "";
                        }
                        try {
                            $k = "other";
                            mayThrow();
                            if ($t->get($k) === null) {
                                return "";
                            }
                        } catch (Exception $e) {
                            return $t->get($k);
                        }
                        return "";
                    }',
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:29:36',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'catchSeesAVariableAssignedInABranchThatCallsAndReturns' => [
                'code' => <<<'PHP'
                    <?php
                    function upload(string $path): void {
                        if (!is_readable($path)) {
                            throw new RuntimeException();
                        }
                    }

                    function import(string $path): string {
                        try {
                            if ($path !== '') {
                                $reason = 'upload of ' . $path;
                                upload($path);
                                return 'done';
                            }
                        } catch (RuntimeException) {
                            return $reason;
                        }

                        return 'nothing';
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableOfTheTryIsPossiblyUndefinedAfterACheckOfTheCatchThatGoesOn' => [
                'code' => <<<'PHP'
                    <?php
                    function parse(): int { return 1; }

                    function convert(): void {
                        try {
                            $input = parse();
                            parse();
                        } catch (Exception $_) {
                            if (!isset($input)) {
                                echo 'not parsed';
                            }

                            echo $input;
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:14',
            ],
            'catchChecksWhetherABooleanOffsetOfAnArraySetBeforeTheTryIsEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    function parse(): bool { return true; }

                    function convert(): void {
                        $row = ['done' => parse()];
                        try {
                            $row = ['done' => parse()];
                            parse();
                        } catch (Exception $_) {
                            echo empty($row['done']) ? 'not done' : 'done';
                        }
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'catchPassesNullByReferenceForAVariableOfTheTryThatMayNotBeSet' => [
                'code' => <<<'PHP'
                    <?php
                    function parse(): int { return 1; }
                    function increment(int &$value): void { $value++; }

                    function convert(): void {
                        try {
                            $input = parse();
                            parse();
                        } catch (Exception $_) {
                            increment($input);
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:19',
            ],
            'catchChecksWhetherAVariableSetBeforeTheTryIsSet' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return positive-int */
                    function parse() { return 1; }

                    function convert(): void {
                        $input = parse();
                        try {
                            $input = parse();
                            parse();
                        } catch (Exception $_) {
                            echo isset($input) ? $input : 'not parsed';
                        }
                    }
                    PHP,
                'error_message' => 'DocblockTypeContradiction',
            ],
            'finallySeesANullTheTryOverwritesLater' => [
                'code' => <<<'PHP'
                    <?php
                    function download(): void {}

                    function upgrade(): void {
                        $step = "start";
                        try {
                            $step = null;
                            download();
                            $step = "done";
                        } finally {
                            echo strlen($step);
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyNullArgument',
            ],
            'variableAssignedInTryIsPossiblyUndefinedWhenOneCatchPathFallsThrough' => [
                'code' => '<?php
                    function getData(int $test): int {
                        return $test;
                    }

                    function f(): int {
                        foreach ([0, 1, 2] as $test) {
                            try {
                                $data = getData($test);
                            } catch (RuntimeException $exception) {
                                if ($exception->getCode() > 5) {
                                    continue;
                                }
                            }

                            return $data;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'invalidCatchClass' => [
                'code' => '<?php
                    class A {}
                    try {
                        $worked = true;
                    }
                    catch (A $e) {}',
                'error_message' => 'InvalidCatch',
            ],
            'catchOfASubclassAfterTheCatchOfItsParentIsUnreachable' => [
                'code' => '<?php
                    /** @throws RuntimeException */
                    function work(): void {
                        throw new RuntimeException("x");
                    }

                    function run(): string {
                        try {
                            work();
                            return "ok";
                        } catch (Exception $e) {
                            return "exception";
                        } catch (RuntimeException $e) {
                            return "runtime";
                        }
                    }',
                'error_message' => 'UnreachableCatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:34 - RuntimeException is already caught by the earlier catch of Exception',
            ],
            'catchOfExceptionAfterThrowableIsUnreachableFromPhp71' => [
                'code' => '<?php
                    function run(callable $work): void {
                        try {
                            $work();
                        } catch (Throwable $e) {
                        } catch (Exception $e) {
                        }
                    }',
                'error_message' => 'UnreachableCatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34 - Exception is already caught by the earlier catch of Throwable',
                'error_levels' => [],
                'php_version' => '7.1',
            ],
            'catchOfParseErrorAfterCompileErrorIsUnreachableFromPhp73' => [
                'code' => '<?php
                    function run(callable $work): void {
                        try {
                            $work();
                        } catch (CompileError $e) {
                        } catch (ParseError $e) {
                        }
                    }',
                'error_message' => 'UnreachableCatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34 - ParseError is already caught by the earlier catch of CompileError',
                'error_levels' => [],
                'php_version' => '7.3',
            ],
            'eachClassOfAMultiCatchIsCheckedAgainstTheEarlierCatches' => [
                'code' => '<?php
                    interface Marker extends Throwable {}
                    final class MarkedException extends RuntimeException implements Marker {}

                    function run(callable $work): void {
                        try {
                            $work();
                        } catch (Marker $e) {
                        } catch (LogicException | MarkedException $e) {
                        }
                    }',
                'error_message' => 'UnreachableCatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:51 - MarkedException is already caught by the earlier catch of Marker',
            ],
            'catchRepeatingAnEarlierCatchIsUnreachable' => [
                'code' => '<?php
                    function run(callable $work): void {
                        try {
                            $work();
                        } catch (LogicException $e) {
                        } catch (\\LogicException $e) {
                        }
                    }',
                'error_message' => 'UnreachableCatch',
            ],
            'variableAssignedByOnlyOneCatchOfALoopWhoseTryBodyNeverCompletes' => [
                'code' => <<<'PHP'
                    <?php
                    function send(): string {
                        return 'ok';
                    }

                    function retry(): string {
                        foreach ([1, 2] as $_) {
                            try {
                                if (rand(0, 1)) {
                                    $e = 'n';
                                    continue;
                                }

                                return send();
                            } catch (RuntimeException $_) {
                                $e = 'runtime';
                            } catch (LogicException $_) {
                                echo 'logic';
                            }
                        }

                        return $e;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'variableAssignedByTheCatchOfALoopWhoseTryBodyCompletes' => [
                'code' => <<<'PHP'
                    <?php
                    function retry(): string {
                        foreach ([1, 2] as $_) {
                            try {
                                if (rand(0, 1)) {
                                    $e = 'n';
                                    continue;
                                }

                                echo 'completes';
                            } catch (RuntimeException $_) {
                                $e = 'caught';
                            }
                        }

                        return $e;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'throwOfAPossiblyUndefinedVariableThatMayBeNull' => [
                'code' => '<?php
                    /** @param array<string> $hosts */
                    function connect(array $hosts): PDO {
                        foreach ($hosts as $host) {
                            $e = null;

                            try {
                                return new PDO($host);
                            } catch (PDOException $e) {
                            }

                            if ($host === "a") {
                                $e = null;
                            }
                        }

                        throw $e;
                    }',
                'error_message' => 'InvalidThrow',
                'error_levels' => ['PossiblyUndefinedVariable'],
            ],
            'invalidThrowClass' => [
                'code' => '<?php
                    class A {}
                    throw new A();',
                'error_message' => 'InvalidThrow',
            ],
            'classThatExtendsNothingIsNoThrowableEvenIfItImplementsAnUnknownInterface' => [
                'code' => '<?php
                    class A implements Vendor\Failure {}
                    throw new A();',
                'error_message' => 'InvalidThrow',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'intersectionWithAClassWhoseParentsAreKnownIsNoThrowable' => [
                'code' => '<?php
                    class A {}
                    interface Failure extends Vendor\Failure {}

                    /** @param A&Failure $e */
                    function f(A $e): void {
                        throw $e;
                    }',
                'error_message' => 'InvalidThrow',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'intersectionWithATemplateOfAClassWhoseParentsAreKnownIsNoThrowable' => [
                'code' => '<?php
                    class EngineException extends Vendor\BuildException {}
                    class A {}

                    /**
                     * @template T of A
                     * @param EngineException&T $e
                     */
                    function f(object $e): void {
                        throw $e;
                    }',
                'error_message' => 'InvalidThrow',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'templateThatMayBeAClassThatIsNoThrowable' => [
                'code' => '<?php
                    class EngineException extends Vendor\BuildException {}
                    class A {}

                    /**
                     * @template T of EngineException|A
                     * @param T $e
                     */
                    function f(object $e): void {
                        throw $e;
                    }',
                'error_message' => 'InvalidThrow',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'theresNoCatch' => [
                'code' => '<?php
                    function missing_return() : bool {
                        try {
                        } finally {
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'catchDoesNotReturn' => [
                'code' => '<?php
                    function missing_return() : bool {
                        try {
                        } finally {
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'catchWithNoReturnAndFinallyDoesNotReturn' => [
                'code' => '<?php
                    function foo() : bool {
                        try {
                            if (rand(0, 1)) throw new Exception("bad");
                            return true;
                        } catch (Exception $e) {
                            echo $e->getMessage();
                            // do nothing here either
                        } finally {

                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'catchWithNoReturnAndNoFinally' => [
                'code' => '<?php
                    function foo() : bool {
                        try {
                            if (rand(0, 1)) throw new Exception("bad");
                            return true;
                        } catch (Exception $e) {
                            echo $e->getMessage();
                            // do nothing here either
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'preventPossiblyUndefinedVarInTry' => [
                'code' => '<?php
                    class Foo {
                        public static function possiblyThrows(): bool {
                            $result = (bool)rand(0, 1);

                            if (!$result) {
                                throw new \Exception("BOOM");
                            }

                            return true;
                        }
                    }

                    try {
                        $result = Foo::possiblyThrows();
                        $a = "ACME";

                        if ($result) {
                            echo $a;
                        }
                    } catch (\Exception $e) {
                        echo $a;
                    }',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'possiblyNullReturnInTry' => [
                'code' => '<?php
                    function foo() : string {
                        $a = null;

                        try {
                            $a = dangerous();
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
                'error_message' => 'NullableReturnStatement',
            ],
            'isAlwaysDefinedInFinally' => [
                'code' => '<?php
                    function maybeThrows() : void {
                        if (rand(0, 1)) {
                            throw new UnexpectedValueException();
                        }
                    }

                    function doTry() : void {
                        $exception = new \Exception();

                        try {
                            maybeThrows();
                            return;
                        } catch (Exception $exception) {
                            throw $exception;
                        } finally {
                            if ($exception) {
                                echo "here";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'variablePossiblyUndefinedAfterACatchStaysSoWhenTheFinallyAssignsItOnSomePaths' => [
                'code' => '<?php
                    function g(): int {
                        return 1;
                    }

                    function f(): void {
                        try {
                            $x = g();
                        } catch (RuntimeException $e) {
                        } finally {
                            if (rand(0, 1)) {
                                $x = 1;
                            }
                        }

                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'returnInAFinallyBlockReturnsWhatTheTryCanLeave' => [
                'code' => '<?php
                    function f(bool $b) {
                        $x = "a";

                        try {
                            $x = 1;
                        } finally {
                            if ($b) {
                                $x = 2.0;
                            }

                            return $x;
                        }
                    }',
                'error_message' => "MissingReturnType - src" . DIRECTORY_SEPARATOR
                    . "somefile.php:2:30 - Method f does not have a return type, expecting 'a'|1",
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'variableAssignedInAConditionOfAFinallyBlockOnlyIsPossiblyUndefinedAfterTheTry' => [
                'code' => '<?php
                    function g(): void {}

                    function f(): void {
                        try {
                            g();
                        } finally {
                            if (rand(0, 1)) {
                                $u = 1;
                            }
                        }

                        echo $u;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'propertyAFunctionCalledInAFinallyWritesIsForgottenAfterTheTry' => [
                'code' => '<?php
                    final class Box {
                        public ?string $p = "s";
                    }

                    function clearBox(Box $box): void {
                        $box->p = null;
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    function f(Box $o): void {
                        if ($o->p === null) {
                            return;
                        }
                        try {
                            echo "x";
                        } finally {
                            clearBox($o);
                        }
                        takesString($o->p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'staticPropertyNarrowedInATryAndWrittenByACallInItsFinallyIsForgottenAfterTheTry' => [
                'code' => '<?php
                    final class Box {
                        public static ?string $p = "s";

                        public static function clear(): void {
                            self::$p = null;
                        }
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    function f(): void {
                        try {
                            if (Box::$p === null) {
                                return;
                            }
                        } finally {
                            Box::clear();
                        }
                        takesString(Box::$p);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'finallyDoesNotSeeAVariableAfterABreakThatLeavesTheTryLoopsToo' => [
                'code' => '<?php
                    function f(): void {
                        foreach ([1, 2] as $i) {
                            try {
                                if ($i === 1) {
                                    break;
                                }
                                $x = 10;
                            } catch (Throwable $e) {
                                $x = 20;
                            } finally {
                                echo $x;
                            }
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableTheCatchOfEveryExceptionMayThrowBeforeDefining' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(): void {
                        try {
                            mightThrow();
                            $x = 10;
                        } catch (Throwable $e) {
                            mightThrow();
                            $x = 20;
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableACatchOfEveryExceptionDefinesInABlockAfterAThrowingCall' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(): void {
                        try {
                            mightThrow();
                            $x = 10;
                        } catch (Throwable $e) {
                            {
                                mightThrow();
                                $x = 20;
                            }
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableOnlyOneBranchOfAnIfInTheCatchOfEveryExceptionDefines' => [
                'code' => '<?php
                    function mightThrow(): bool { return true; }

                    function f(bool $b, bool $c): void {
                        try {
                            mightThrow();
                            $x = 10;
                            $y = 10;
                        } catch (Throwable $e) {
                            if ($b) {
                                $x = 20;
                            }
                            mightThrow();
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableABranchOfAnIfInTheCatchOfEveryExceptionMayThrowBeforeDefining' => [
                'code' => '<?php
                    function mightThrow(): bool { return true; }

                    function f(bool $b, bool $c): void {
                        try {
                            mightThrow();
                            $x = 10;
                            $y = 10;
                        } catch (Throwable $e) {
                            if ($b) {
                                $x = 20;
                            } else {
                                mightThrow();
                                $x = 30;
                            }
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableAfterAnIfWhoseConditionInTheCatchOfEveryExceptionMayThrow' => [
                'code' => '<?php
                    function mightThrow(): bool { return true; }

                    function f(bool $b, bool $c): void {
                        try {
                            mightThrow();
                            $x = 10;
                            $y = 10;
                        } catch (Throwable $e) {
                            if (mightThrow()) {
                                $x = 20;
                            } else {
                                $x = 30;
                            }
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableTheCatchOfEveryExceptionDefinesAfterAnIfThatMayThrow' => [
                'code' => '<?php
                    function mightThrow(): bool { return true; }

                    function f(bool $b, bool $c): void {
                        try {
                            mightThrow();
                            $x = 10;
                            $y = 10;
                        } catch (Throwable $e) {
                            if ($b) {
                                $x = 20;
                                mightThrow();
                            } else {
                                $x = 30;
                            }
                            $y = 20;
                        } finally {
                            echo $x;
                            echo $y;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:34',
            ],
            'finallySeesAVariableACatchOfEveryExceptionDoesNotDefine' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(): void {
                        try {
                            mightThrow();
                            $x = 10;
                        } catch (Exception $e) {
                            $x = 20;
                        } catch (Error $e) {
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableTheTryDefinesAfterAReturnWithACatchOfEveryException' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(bool $c): void {
                        try {
                            if ($c) {
                                return;
                            }
                            mightThrow();
                            $x = 1;
                        } catch (Throwable $e) {
                            $x = 2;
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableTheTryDefinesAfterAReturnWithCatchesOfExceptionAndError' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(bool $c): void {
                        try {
                            if ($c) {
                                return;
                            }
                            mightThrow();
                            $x = 1;
                        } catch (Exception | Error $e) {
                            $x = 2;
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableTheTryDefinesAfterAReturnOfANestedTryWithACatchOfEveryException' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(bool $c): void {
                        try {
                            try {
                                if ($c) {
                                    return;
                                }
                                mightThrow();
                            } finally {
                                echo "inner";
                            }
                            $x = 1;
                        } catch (Throwable $e) {
                            $x = 2;
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableTheTryDefinesAfterAYieldWithACatchOfEveryException' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    /** @return Generator<int, int, mixed, void> */
                    function gen(): Generator {
                        try {
                            yield 1;
                            mightThrow();
                            $x = 1;
                        } catch (Throwable $e) {
                            $x = 2;
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableTheTryDefinesAfterAYieldFromWithACatchOfEveryException' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    /** @return Generator<int, int, mixed, void> */
                    function gen(): Generator {
                        try {
                            yield from [1];
                            mightThrow();
                            $x = 1;
                        } catch (Throwable $e) {
                            $x = 2;
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableTheTryDefinesAfterAGotoWithACatchOfEveryException' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(bool $c): void {
                        try {
                            if ($c) {
                                goto out;
                            }
                            mightThrow();
                            $x = 1;
                        } catch (Throwable $e) {
                            $x = 2;
                        } finally {
                            echo $x;
                        }
                        out:
                        echo "out";
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallySeesAVariableOnlyTheCatchOfEveryExceptionDefines' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(): void {
                        try {
                            mightThrow();
                        } catch (Throwable $e) {
                            $failure = $e;
                        } finally {
                            echo get_class($failure);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:44 - Possibly undefined variable $failure',
            ],
            'finallySeesAVariableOnlyTheTryDefinesWithACatchOfEveryException' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(): void {
                        try {
                            mightThrow();
                            $duration = 1.5;
                        } catch (Throwable $e) {
                        } finally {
                            echo $duration;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34 - Possibly undefined variable $duration',
            ],
            'finallySeesAVariableTheCatchOfSomeExceptionsDefines' => [
                'code' => '<?php
                    function mightThrow(): void {}

                    function f(): void {
                        try {
                            mightThrow();
                            $x = 10;
                        } catch (Exception $e) {
                            $x = 20;
                        } finally {
                            echo $x;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'finallyAssignmentOnABreakOutOfASwitchIsUndefinedInOtherCases' => [
                'code' => '<?php
                    function f(string $s, bool $f): void {
                        switch ($s) {
                            case "D":
                                break;
                            case "A":
                                try {
                                    if ($f) {
                                        throw new RuntimeException("x");
                                    }
                                    break;
                                } finally {
                                    $fin = 1;
                                }
                        }

                        echo $fin;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'arrayEmptiedInFinallyIsKnownAfterABreakOutOfASwitch' => [
                'code' => '<?php
                    function f(int $i): void {
                        $a = [];
                        $a[0] = 1;

                        switch ($i) {
                            default:
                                try {
                                    break;
                                } finally {
                                    $a = [];
                                }
                        }

                        echo $a[0];
                    }',
                'error_message' => 'EmptyArrayAccess',
            ],
        ];
    }
}
