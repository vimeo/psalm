<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;
use function basename;
use function str_contains;
use function str_replace;
use function str_starts_with;

final class AssignmentTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testReassignedVariableKeepsTheMixedAssignmentTheIfDoesNotCheck(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list $items */
                function reassigned(array $items): string {
                    $a = $items[0];
                    echo (string) $a;
                    $a = $items[1];
                    if (!is_string($a)) { $a = ""; }
                    return $a;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $mixed_assignment_lines = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MixedAssignment') {
                $mixed_assignment_lines[] = $issue->line_from;
            }
        }

        // the assignment the if checks is not reported, the one used as mixed before it is
        self::assertSame([4], $mixed_assignment_lines);
    }

    public function testVariableOnlyTheConditionOfATernaryNarrowsStaysUndefined(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function g(): int {
                    $x = is_int($u) ? 1 : 0;
                    return $u + $x;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['UndefinedVariable', 'UndefinedVariable'],
            array_values(array_filter(
                array_map(static fn(IssueData $issue): string => $issue->type, IssueBuffer::getIssuesDataForFile($file_path)),
                static fn(string $type): bool => str_contains($type, 'UndefinedVariable'),
            )),
        );
    }

    public function testMixedAssignmentTypedOnEveryWayThroughTheFollowingIfIsNotReported(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param non-empty-list $items */
                function firstName(array $items): string {
                    $name = $items[0];

                    if (!is_string($name)) {
                        $name = "";
                    }

                    return $name;
                }

                function setOption(string $name): void {}

                /** @param mixed $choice */
                function chosen($choice): void {
                    $option = $choice;

                    if ($option !== "none") {
                        setOption($option);
                    }
                }

                /** @param non-empty-list $items */
                function firstTitle(array $items): string {
                    $title = $items[0];

                    if (rand(0, 1)) {
                        $title = "";
                    }

                    return (string) $title;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $lines = array_map(
            static fn(IssueData $issue): int => $issue->line_from,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'MixedAssignment',
            )),
        );

        // $option is only typed by its use as an argument, and $title stays mixed on one way through its if
        self::assertSame([17, 26], $lines);
    }

    public function testMixedAssignmentTypedByAnIfOnlyOnTheWaysThroughItsBlock(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list $a */
                function nestedIf(array $a, bool $b): string {
                    $type = $a[0];
                    if ($b) {
                        if (!in_array($type, ["text/plain", "text/csv"], true)) {
                            $type = false;
                        }
                    }
                    return (string) $type;
                }

                /** @param list $a */
                function nestedThrow(array $a, bool $b): string {
                    $value = $a[0];
                    if ($b) {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                    }
                    return (string) $value;
                }

                /** @param list $a */
                function checkedInALoop(array $a): string {
                    $value = $a[0];
                    foreach ($a as $_) {
                        if (!is_string($value)) {
                            continue;
                        }
                    }
                    return (string) $value;
                }

                /** @param list $a */
                function assignedAndCheckedInALoop(array $a): string {
                    $s = "";
                    foreach ($a as $k => $_) {
                        $value = $a[$k];
                        if (!is_string($value)) {
                            continue;
                        }
                        $s .= $value;
                    }
                    return $s;
                }

                /** @param list $a */
                function assignedAndCheckedInABranch(array $a, bool $b): string {
                    if ($b) {
                        $value = $a[0];
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                        return $value;
                    }
                    return "";
                }

                /** @psalm-assert string $v */
                function assertString($v): void {}

                /** @param list $a */
                function nestedAssert(array $a, bool $b): string {
                    $value = $a[0];
                    if ($b) {
                        assert(is_string($value));
                    }
                    return (string) $value;
                }

                /** @param list $a */
                function nestedPsalmAssert(array $a, bool $b): string {
                    $value = $a[0];
                    if ($b) {
                        assertString($value);
                    }
                    return (string) $value;
                }

                /** @param list $a */
                function foreachValue(array $a): string {
                    $s = "";
                    foreach ($a as $value) {
                        if (!is_string($value)) {
                            continue;
                        }
                        $s .= $value;
                    }
                    return $s;
                }

                /** @param list $a */
                function doBody(array $a): string {
                    $value = $a[0];
                    do {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                    } while (rand(0, 1));
                    return $value;
                }

                /** @param list $a */
                function tryWithoutCatch(array $a): string {
                    $value = $a[0];
                    try {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                    } finally {
                        echo "done";
                    }
                    return $value;
                }

                /** @param list $a */
                function tryWithCatch(array $a): string {
                    $value = $a[0];
                    try {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                    } catch (RuntimeException $e) {
                    }
                    return (string) $value;
                }

                /** @param list $a */
                function whileCondition(array $a): string {
                    $s = "";
                    while ($value = next($a)) {
                        if (!is_string($value)) {
                            continue;
                        }
                        $s .= $value;
                    }
                    return $s;
                }

                /** @param list $a */
                function ifCondition(array $a): string {
                    if ($value = $a[0]) {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                    }
                    return (string) $value;
                }

                /** @param list $a */
                function checkedOnEachPass(array $a, bool $b): string {
                    $s = "";
                    foreach ($a as $k => $_) {
                        $value = $a[$k];
                        if (!is_string($value)) {
                            continue;
                        }
                        $s .= $value;
                        if ($b) {
                            $value = $a[0];
                        }
                        echo (string) $value;
                    }
                    return $s;
                }

                /** @param list $a */
                function whileTrueBody(array $a): string {
                    $value = $a[0];
                    while (true) {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                        break;
                    }
                    return $value;
                }

                /** @param list $a */
                function checkedUnderANullGuard(array $a): int {
                    $value = $a[0];
                    if ($value !== null) {
                        if (!is_numeric($value)) {
                            throw new RuntimeException();
                        }
                        return (int) $value;
                    }
                    return 0;
                }

                /** @param list $a */
                function doLeftBeforeTheCheck(array $a): string {
                    $value = $a[0];
                    do {
                        if (rand(0, 1)) {
                            break;
                        }
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                    } while (rand(0, 1));
                    return (string) $value;
                }

                /** @param list $a */
                function checkedInABranchThatReturns(array $a, bool $b): string {
                    $value = $a[0];
                    if ($b) {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                        return $value;
                    }
                    return "";
                }

                /** @param list $a */
                function checkedInEveryBranchThatReturns(array $a, bool $b): string {
                    $value = $a[0];
                    if ($b) {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                        return $value;
                    } else {
                        if (!is_string($value)) {
                            return "";
                        }
                        return $value . "!";
                    }
                }

                /** @param list $a */
                function otherBranchReassigns(array $a, bool $b): string {
                    $value = $a[0];
                    if ($b) {
                        if (!is_string($value)) {
                            throw new RuntimeException();
                        }
                    } else {
                        $value = $a[1];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list $a */
                function reassignedOnlyWhenACallInTheConditionRuns(array $a, bool $b): void {
                    $value = $a[0];
                    if ($value !== null) {
                        if ($b || isAnObject($value)) {
                            $value = null;
                        }
                    }
                    echo (string) $value;
                }

                function isAnObject(object $o): bool {
                    return true;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $lines = array_map(
            static fn(IssueData $issue): int => $issue->line_from,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'MixedAssignment',
            )),
        );

        // the variable stays mixed when the code around the if may not run it, or a catch leaves it before the check
        self::assertSame([4, 15, 26, 65, 74, 119, 143, 161, 194, 208, 252], $lines);
    }

    public function testEveryMixedAssignmentReachingTheIfThatTypesTheVariableIsNotReported(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list $a */
                function ifElse(array $a, bool $b): string {
                    if ($b) {
                        $value = $a[0];
                    } else {
                        $value = $a[1];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list $a */
                function ifWithoutElse(array $a, bool $b): string {
                    $value = $a[0];
                    if ($b) {
                        $value = $a[1];
                    }
                    if (!is_string($value)) {
                        $value = "";
                    }
                    return $value;
                }

                /** @param list $a */
                function elseIfs(array $a, int $i): string {
                    if ($i === 0) {
                        $value = $a[0];
                    } elseif ($i === 1) {
                        $value = $a[1];
                    } else {
                        $value = $a[2];
                    }
                    if (!is_string($value)) {
                        return "";
                    }
                    return $value;
                }

                /** @param list $a */
                function nestedIfElse(array $a, bool $b, bool $c): string {
                    if ($b) {
                        if ($c) {
                            $value = $a[0];
                        } else {
                            $value = $a[1];
                        }
                    } else {
                        $value = $a[2];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list $a */
                function reassignedAfterTheIfElse(array $a, bool $b): string {
                    if ($b) {
                        $value = $a[0];
                    } else {
                        $value = $a[1];
                    }
                    echo (string) $value;
                    $value = $a[2];
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list $a */
                function elseIfsWithAnAssert(array $a): string {
                    $value = $a[0];
                    if ($value === 1) {
                        $name = "one";
                    } elseif ($value === 2) {
                        $name = "two";
                    } else {
                        assert($value === 3);
                        $name = "three";
                    }
                    return $name;
                }

                /** @param list $a */
                function checkedTwice(array $a): string {
                    $value = $a[0];
                    if (!is_numeric($value)) {
                        $value = $a[1];
                    }
                    if (!is_numeric($value)) {
                        $value = 100;
                    }
                    return (string) $value;
                }

                /** @psalm-assert string $v */
                function assertString($v): void {}

                /** @param list $a */
                function assertAfterIfElse(array $a, bool $b): string {
                    if ($b) {
                        $value = $a[0];
                    } else {
                        $value = $a[1];
                    }
                    assert(is_string($value));
                    return $value;
                }

                /** @param list $a */
                function psalmAssertAfterIfElse(array $a, bool $b): string {
                    if ($b) {
                        $value = $a[0];
                    } else {
                        $value = $a[1];
                    }
                    assertString($value);
                    return $value;
                }

                /** @param list $a */
                function elseIfsOverwrite(array $a, int $i): string {
                    $value = $a[0];
                    echo (string) $value;
                    if ($i === 0) {
                        $value = $a[1];
                    } elseif ($i === 1) {
                        $value = $a[2];
                    } else {
                        $value = $a[3];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list $a */
                function oneBranchTyped(array $a, bool $b): string {
                    if ($b) {
                        $value = "";
                    } else {
                        $value = $a[0];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $lines = array_map(
            static fn(IssueData $issue): int => $issue->line_from,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'MixedAssignment',
            )),
        );

        // only the assignments used as mixed before an if checks them
        self::assertSame([62, 64, 127], $lines);
    }

    public function testEveryMixedAssignmentReachingACheckThroughASwitchOrATryIsNotReported(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<mixed> $a */
                function switchWithDefault(array $a, int $i): string {
                    switch ($i) {
                        case 0:
                            $value = $a[0];
                            break;
                        default:
                            $value = $a[1];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list<mixed> $a */
                function switchWithoutDefault(array $a, int $i): string {
                    $value = $a[2];
                    switch ($i) {
                        case 0:
                            $value = $a[0];
                            break;
                        case 1:
                            $value = $a[1];
                            break;
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list<mixed> $a */
                function tryCatch(array $a): string {
                    try {
                        $value = $a[0];
                    } catch (Exception $e) {
                        $value = $a[1];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list<mixed> $a */
                function switchNotChecked(array $a, int $i): void {
                    switch ($i) {
                        case 0:
                            $value = $a[0];
                            break;
                        default:
                            $value = $a[1];
                    }
                    echo (string) $value;
                }

                /** @param list<mixed> $a */
                function tryCatchNotChecked(array $a): void {
                    try {
                        $value = $a[0];
                    } catch (Exception $e) {
                        $value = $a[1];
                    }
                    echo (string) $value;
                }

                /** @param list<mixed> $a */
                function tryThatReturns(array $a): string {
                    try {
                        $value = $a[0];
                        return (string) $value;
                    } catch (Exception $e) {
                        $value = $a[1];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list<mixed> $a */
                function catchThatThrows(array $a): string {
                    try {
                        $value = $a[0];
                    } catch (Exception $e) {
                        $value = $a[1];
                        echo (string) $value;
                        throw $e;
                    } catch (Error $e) {
                        $value = $a[2];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }

                /** @param list<mixed> $a */
                function caseOverwritten(array $a, int $i): string {
                    switch ($i) {
                        case 0:
                            $value = $a[0];
                            echo (string) $value;
                            // falls through
                        default:
                            $value = $a[1];
                    }
                    if (!is_string($value)) {
                        throw new RuntimeException();
                    }
                    return $value;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $lines = array_map(
            static fn(IssueData $issue): int => $issue->line_from,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'MixedAssignment',
            )),
        );

        // only the assignments that are not checked, or do not reach the check
        self::assertSame([51, 54, 62, 64, 72, 88, 104], $lines);
    }

    public function testMixedAssignmentOfAVariableAnAlwaysEnteredLoopDefinesIsNotReportedOnceTyped(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return mixed */
                function info(string $file) {
                    return $file;
                }

                /** @param non-empty-list<string> $files */
                function foreachBody(array $files): string {
                    foreach ($files as $file) {
                        $info = info($file);
                    }
                    assert(is_string($info));
                    return $info;
                }

                function whileTrueLeftByABreak(): string {
                    while (true) {
                        $info = info("a");
                        break;
                    }
                    assert(is_string($info));
                    return $info;
                }

                /** @param non-empty-list<string> $files */
                function foreachLeftByABreak(array $files): ?string {
                    foreach ($files as $file) {
                        $info = info($file);
                        if (is_string($info)) {
                            break;
                        }
                    }
                    if (!is_array($info)) {
                        return null;
                    }
                    return isset($info["k"]) && is_string($info["k"]) ? $info["k"] : null;
                }

                /** @param non-empty-list<string> $files */
                function foreachNotChecked(array $files): void {
                    foreach ($files as $file) {
                        $info = info($file);
                    }
                    echo (string) $info;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => str_starts_with($issue->type, 'Mixed'),
            )),
        );

        // only the assignment the code after the loop does not check
        self::assertSame(['MixedAssignment:42'], $issues);
    }

    /**
     * Another analysis of the code, of a trait method for each class using it, of a method for a constructor calling
     * it or, for its taints, for a class inheriting it, does not remove the issue
     *
     * @param array<string, string> $files in the order they are analysed in
     * @param array<string, string> $included_files not analysed by themselves
     */
    #[DataProvider('providerCodeAnalysedAgain')]
    public function testMixedAssignmentOfCodeAnalysedAgainIsReportedOnce(
        array $files,
        string $issue_location,
        bool $track_taints = false,
        array $included_files = [],
    ): void {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->testConfig->throw_exception = false;

        if ($track_taints) {
            $this->project_analyzer->trackTaintedInputs();
        }

        $codebase = $this->project_analyzer->getCodebase();
        $file_paths = [];

        foreach ($included_files as $file_name => $code) {
            $this->addFile(self::$src_dir_path . $file_name, $code);
        }

        foreach ($files as $file_name => $code) {
            $file_path = self::$src_dir_path . $file_name;
            $this->addFile($file_path, $code);
            $file_paths[$file_path] = $file_path;
        }

        $codebase->scanner->addFilesToDeepScan($file_paths);
        $codebase->addFilesToAnalyze($file_paths);
        $codebase->scanFiles();

        foreach ($file_paths as $file_path) {
            (new FileAnalyzer($this->project_analyzer, $file_path, $codebase->config->shortenFileName($file_path)))
                ->analyze();
        }

        $issues = [];

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = $issue->type . ' ' . basename($issue->file_name) . ':' . $issue->line_from;
            }
        }

        self::assertSame(['MixedAssignment ' . $issue_location], $issues);
        self::assertSame(1, IssueBuffer::getErrorCount());
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: string, 2?: bool, 3?: array<string, string>}>
     * @psalm-pure
     */
    public static function providerCodeAnalysedAgain(): iterable
    {
        $get_option = '{
                /** @var array<string, mixed> */
                protected array $options = [];

                /** @param list<string> $path */
                public function get(array $path): mixed {
                    $value = $this->options;

                    foreach ($path as $key) {
                        if (!is_array($value) || !array_key_exists($key, $value)) {
                            return null;
                        }

                        $value = $value[$key];
                    }

                    return $value;
                }
            }';
        $options = ['Options.php' => '<?php
            class Options ' . $get_option];
        $has_options = ['HasOptions.php' => '<?php
            trait HasOptions ' . $get_option];

        $inherits = ['ThemeOptions.php' => '<?php
            final class ThemeOptions extends Options {}
            (new ThemeOptions())->get(["color"]);'];
        yield 'inherited method, parent first' => [$options + $inherits, 'Options.php:15', true];
        yield 'inherited method, child first' => [$inherits + $options, 'Options.php:15', true];

        $constructs = ['ThemeOptions.php' => '<?php
            final class ThemeOptions extends Options {
                public string $name;

                public function __construct() {
                    $this->get(["color"]);
                    $this->name = "theme";
                }
            }'];
        yield 'method called by a constructor, parent first' => [$options + $constructs, 'Options.php:15'];
        yield 'method called by a constructor, child first' => [$constructs + $options, 'Options.php:15'];

        yield 'trait of two classes' => [
            $has_options + [
                'Plugin.php' => '<?php
                    final class Plugin { use HasOptions; }',
                'Theme.php' => '<?php
                    final class Theme { use HasOptions; }',
            ],
            'HasOptions.php:15',
        ];

        $has_title = ['HasTitle.php' => '<?php
            trait HasTitle {
                /** @param array<string, mixed> $options */
                public function title(array $options): mixed {
                    $title = $options["title"];

                    if (!$this->accepts($title)) {
                        return null;
                    }

                    return $title;
                }
            }'];
        $types_it = ['Page.php' => '<?php
            final class Page {
                use HasTitle;

                /** @psalm-assert-if-true string $title */
                private function accepts(mixed $title): bool { return is_string($title); }
            }'];
        $leaves_it_mixed = ['Post.php' => '<?php
            final class Post {
                use HasTitle;

                private function accepts(mixed $title): bool { return $title !== ""; }
            }'];
        yield 'trait of two classes, the first types the variable' => [
            $has_title + $types_it + $leaves_it_mixed,
            'HasTitle.php:5',
        ];
        yield 'trait of two classes, the second types the variable' => [
            $has_title + $leaves_it_mixed + $types_it,
            'HasTitle.php:5',
        ];
        yield 'trait of three classes, the second types the variable' => [
            $has_title + $leaves_it_mixed + $types_it
                + ['Comment.php' => str_replace('Post', 'Comment', $leaves_it_mixed['Post.php'])],
            'HasTitle.php:5',
        ];
        yield 'trait of three classes, the second leaves the variable mixed' => [
            $has_title + $types_it + $leaves_it_mixed
                + ['Comment.php' => str_replace('Page', 'Comment', $types_it['Page.php'])],
            'HasTitle.php:5',
        ];

        $loop = static fn(string $first, string $second): array => ['loop.php' => '<?php
            function register(int $i): void {
                do {
                    $first = new class {
                        use HasTitle;
                        ' . $first . '
                    };
                    $second = new class {
                        use HasTitle;
                        ' . $second . '
                    };
                    $first->title([]);
                    $second->title([]);
                } while ($i++ < 3);
            }'];
        $types = '/** @psalm-assert-if-true string $title */
                        private function accepts(mixed $title): bool { return is_string($title); }';
        $leaves_mixed = 'private function accepts(mixed $title): bool { return $title !== ""; }';
        yield 'trait of two classes in a loop, the first types the variable' => [
            $has_title + $loop($types, $leaves_mixed),
            'HasTitle.php:5',
        ];
        yield 'trait of two classes in a loop, the second types the variable' => [
            $has_title + $loop($leaves_mixed, $types),
            'HasTitle.php:5',
        ];

        yield 'file included twice, the second time typing the variable' => [
            ['page.php' => '<?php
                class Title {
                    public function accepts(mixed $title): bool { return $title !== ""; }
                }
                final class StringTitle extends Title {
                    /** @psalm-assert-if-true string $title */
                    public function accepts(mixed $title): bool { return is_string($title); }
                }
                /** @param array<string, mixed> $options */
                function page(array $options): void {
                    $check = new Title();
                    include __DIR__ . "/title.php";
                    $check = new StringTitle();
                    include __DIR__ . "/title.php";
                }'],
            'title.php:2',
            false,
            ['title.php' => '<?php
                $title = $options["title"];
                if (!$check->accepts($title)) {
                    return;
                }'],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'chainedAssignmentEvaluatesTheValueOnce' => [
                'code' => '<?php
                    final class O {
                        public int $p = 0;
                        public static int $s = 0;
                    }

                    $queue = [1, 2];
                    $first = $current = array_shift($queue);

                    $i = 0;
                    $a = $b = $c = ++$i;

                    $j = 0;
                    $o = new O();
                    $o->p = $d = ++$j;

                    $k = 0;
                    O::$s = $e = ++$k;

                    $l = 0;
                    $arr = [];
                    $arr["x"] = $f = ++$l;

                    $m = 0;
                    [$g] = $h = [++$m];',
                'assertions' => [
                    '$queue===' => 'list{2}',
                    '$first===' => '1',
                    '$i===' => '1',
                    '$a===' => '1',
                    '$c===' => '1',
                    '$j===' => '1',
                    '$k===' => '1',
                    '$l===' => '1',
                    '$arr===' => 'array{x: 1}',
                    '$m===' => '1',
                    '$g===' => '1',
                ],
            ],
            'variableOfAChainedAssignmentOfAPropertyIsNotAProperty' => [
                'code' => '<?php
                    final class A {
                        public int $p;

                        public function __construct() {
                            $this->p = 1;
                        }

                        public function f(): void {
                            try {
                                $a = $b = $this->p;
                                echo $a + $b;
                                throw new Exception();
                            } catch (Exception $e) {
                                if (!isset($a)) {
                                    echo "not set";
                                }
                            }
                        }
                    }',
            ],
            'constantNarrowedByTheConditionOfATernaryIsNotCopiedFromABranch' => [
                'code' => '<?php
                    function f(): array {
                        return [
                            (\PHP_VERSION_ID < 80400 ? 1 : 2) => true,
                            (\PHP_VERSION_ID < 80400 ? 3 : 4) => false,
                        ];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableOnlyABranchOfATernaryOrACoalesceAssignmentDefinesKeepsItsType' => [
                'code' => '<?php
                    function t(bool $c): void {
                        $c ? ($t = 1) : 2;

                        /** @psalm-check-type-exact $t? = 1 */;
                    }

                    function c(?string $q): void {
                        $q ??= ($u = "a");

                        /** @psalm-check-type-exact $u? = \'a\' */;
                    }

                    final class Cfg {}

                    final class L {
                        public function __construct(Cfg $_c) {}
                    }

                    final class P {
                        public function __construct(Cfg $_c) {}
                    }

                    final class A {
                        private ?L $l = null;
                        private ?P $p = null;

                        public function f(): void {
                            $this->l ??= new L($config = new Cfg());

                            /** @psalm-check-type-exact $config? = Cfg */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable', 'UnusedProperty'],
            ],
            'variableTheOtherBranchOfATernaryMayDefineIsNotNarrowedToOneBranch' => [
                'code' => '<?php
                    function orInElse(bool $c): void {
                        $c ? ($t = 1) : (rand(0, 1) || ($t = "s"));
                        if (isset($t) && $t === "s") {}
                    }

                    function condOr(): void {
                        (($x = rand(0, 1)) || ($y = rand(0, 1))) ? 1 : 2;
                        if (isset($y) && $y === 1) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'variablePossiblyDefinedBeforeATernaryKeepsItsType' => [
                'code' => '<?php
                    /** @var array<string, mixed> $controls */
                    $controls = $GLOBALS["c"];

                    if (isset($_GET["base"])) {
                        foreach ($controls as $control) {
                            if ($_GET["base"] === $control["id_base"]) {
                                break;
                            }
                        }
                    }

                    if (isset($controls["x"]) && !isset($control)) {
                        $control = $controls["x"];
                    }

                    echo isset($control["id_base"]) ? (string) $control["id_base"] : "";

                    if (isset($control) && is_string($control)) {}',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedAssignment'],
            ],
            'nestedAssignment' => [
                'code' => '<?php
                    $a = $b = $c = 5;',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'assignmentForgetsTheOffsetsOfTheVariableButNotOfAVariableItsNamePrefixes' => [
                'code' => '<?php
                    /** @return array{k: int|null} */
                    function f(): array { return ["k" => null]; }

                    $ab = f();
                    $a = f();

                    if ($ab["k"] !== null && $a["k"] !== null) {
                        $a = f();
                        $abk = $ab["k"];
                        $ak = $a["k"];
                    }',
                'assertions' => [
                    '$abk' => 'int',
                    '$ak' => 'int|null',
                ],
            ],
            'assignmentForgetsThePropertiesOfTheVariableButNotOfAVariableItsNamePrefixes' => [
                'code' => '<?php
                    final class O {
                        public ?int $p = null;
                    }

                    function o(): O { return new O(); }

                    $ab = o();
                    $a = o();

                    if ($ab->p !== null && $a->p !== null) {
                        $a = o();
                        $abp = $ab->p;
                        $ap = $a->p;
                    }',
                'assertions' => [
                    '$abp' => 'int',
                    '$ap' => 'int|null',
                ],
            ],
            'assignmentForgetsTheClausesOnTheOffsetsOfTheVariableButNotOfAVariableItsNamePrefixes' => [
                'code' => '<?php
                    /** @return array{k: int|null} */
                    function f(): array { return ["k" => null]; }

                    function y(): ?int { return null; }

                    $ab = f();
                    $a = f();
                    $y = y();

                    if (($ab["k"] !== null || $y !== null) && ($a["k"] !== null || $y !== null)) {
                        $a = f();

                        if ($y === null) {
                            $abk = $ab["k"];
                            $ak = $a["k"];
                        }
                    }',
                'assertions' => [
                    '$abk' => 'int',
                    '$ak' => 'int|null',
                ],
            ],
            'assignmentReplacesTheTypesDependingOnTheVariable' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    function ab(): A|B { return new A(); }

                    $ab = ab();
                    $a = ab();
                    $abc = get_class($ab);
                    $ac = get_class($a);
                    $a = new A();',
                'assertions' => [
                    '$abc' => 'class-string<A|B>',
                    '$ac' => 'class-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentInByRefParams' => [
                'code' => '<?php
                    function foo(?string $s, ?string $t): void {}
                    foo($s = null, $t = null);
                    echo $s;
                    echo $t;

                    $read = [fopen(\'php://stdin\', \'rb\')];
                    $return = stream_select($read, $w = null, $e = null, 0);
                    echo $w;
                    echo $e;',
            ],
            'bitwiseAssignment' => [
                'code' => '<?php
                    $x = 0;
                    $x |= (int) (rand(0, 2) !== 2);
                    $x |= 1;
                    /** @psalm-suppress RedundantCondition Psalm now knows this is always truthy */
                    if ($x) {
                        echo $x;
                    }',
            ],
            'ifAssignment' => [
                'code' => '<?php
                    if ($foo = rand(0, 1)) {
                        echo $foo;
                    }',
            ],
            'explicitlyTypedMixedAssignment' => [
                'code' => '<?php
                    /** @var mixed */
                    $a = 5;
                    /** @var mixed */
                    $b = $a;',
            ],
            'referenceAssignmentArray' => [
                'code' => '<?php
                    $matrix = [
                      [1, 0],
                      [0, 1],
                    ];
                    $row =& $matrix[0];
                    echo $row[0];',
            ],
            'referenceAssignmentLhs' => [
                'code' => '<?php
                    $a = 1;
                    $b =& $a;
                    echo $b;',
            ],
            'referenceAssignmentRhs' => [
                'code' => '<?php
                    $a = 1;
                    $b =& $a;
                    echo $a;',
            ],
            'chainedAssignmentUncomplicated' => [
                'code' => '<?php
                    $a = $b = $c = $d = $e = $f = $g = $h = $i = $j = $k = $l = $m
                       = $n = $o = $p = $q = $r = $s = $t = $u = $v = $w = $x = $y
                       = $z = $A = $B = 0;',
                'assertions' => [
                    '$a' => 'int',
                    '$B' => 'int',
                ],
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
            'mixedAssignmentLeftMixedByTheFollowingIf' => [
                'code' => '<?php
                    /** @param non-empty-list $items */
                    function firstName(array $items): string {
                        $name = $items[0];

                        if (rand(0, 1)) {
                            $name = "";
                        }

                        return (string) $name;
                    }',
                'error_message' => 'MixedAssignment',
            ],
            'mixedAssignment' => [
                'code' => '<?php
                    /** @var mixed */
                    $a = 5;
                    $b = $a;',
                'error_message' => 'MixedAssignment',
            ],
        ];
    }
}
