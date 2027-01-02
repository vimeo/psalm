<?php

declare(strict_types=1);

namespace Psalm\Tests\Loop;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

final class ForeachTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testAVariableOfAPreviousIterationReadsAsNullWhenUndefined(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Item {
                    public function name(): string {
                        return "i";
                    }
                }

                function notNull(array $xs): void {
                    foreach ($xs as $_) {
                        if ($item !== null) {
                            echo $item->name();
                        }
                        $item = new Item();
                    }
                }

                function falsy(array $xs): void {
                    foreach ($xs as $_) {
                        if (!$a) {
                            /** @psalm-check-type-exact $a? = null */;
                        }
                        $a = "s";
                    }
                }

                function notIsset(array $xs): void {
                    foreach ($xs as $_) {
                        if (!isset($a)) {
                            /** @psalm-check-type-exact $a? = null */;
                            echo (string) $a;
                        }
                        $a = "s";
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'PossiblyUndefinedVariable 10:29',
                'PossiblyUndefinedVariable 19:30',
                'PossiblyUndefinedVariable 30:43',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAVariableDefinedOnSomeWaysOutOfTheLoopKeepsItsType(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<string> $list */
                function atABreak(array $list, string $needle): string {
                    foreach ($list as $item) {
                        if ($item === $needle) {
                            $found = $item;
                            break;
                        }
                    }
                    return $found ?? "";
                }

                /** @param non-empty-list<string> $list */
                function atABreakOfALoopAlwaysEntered(array $list, string $needle): void {
                    foreach ($list as $item) {
                        if ($item === $needle) {
                            $found = $item;
                            break;
                        }
                    }
                    /** @psalm-check-type-exact $found? = string */;
                }

                /** @param list<int> $list */
                function inALoopPossiblyNotEntered(array $list): void {
                    foreach ($list as $k => $item) {
                        $last = $item;
                    }
                    /** @psalm-check-type-exact $last? = int */;
                    /** @psalm-check-type-exact $k? = int<0, max> */;
                    /** @psalm-check-type-exact $item? = int */;
                }

                /** @param list<int> $list */
                function atABreakAndAtTheEnd(array $list): void {
                    foreach ($list as $item) {
                        if ($item > 2) {
                            $x = 1;
                            break;
                        }
                        $x = "s";
                    }
                    /** @psalm-check-type-exact $x? = "s"|1 */;
                }

                /** @param list<int> $list */
                function atAContinue(array $list): void {
                    foreach ($list as $item) {
                        if ($item > 2) {
                            $x = "c";
                            continue;
                        }
                        $x = 1;
                    }
                    /** @psalm-check-type-exact $x? = "c"|1 */;
                }

                /** @param list<list<int>> $lists */
                function inANestedLoop(array $lists): void {
                    foreach ($lists as $list) {
                        foreach ($list as $item) {
                            $x = $item;
                        }
                    }
                    /** @psalm-check-type-exact $x? = int */;
                }

                /** @param list<list<int>> $lists */
                function atABreakOutOfTheOuterLoop(array $lists): void {
                    foreach ($lists as $list) {
                        foreach ($list as $item) {
                            if ($item) {
                                $x = $item;
                                break 2;
                            }
                        }
                    }
                    /** @psalm-check-type-exact $x? = int */;
                }

                /** @param list<int> $list */
                function byReference(array $list): void {
                    foreach ($list as &$item) {
                        $item++;
                    }
                    /** @psalm-check-type-exact $item? = int */;
                }

                /** @param list<int> $list */
                function unsetAtTheEnd(array $list): void {
                    foreach ($list as $item) {
                        $x = $item;
                        unset($x);
                    }
                    echo $x;
                }

                /** @param list<string> $list */
                function readAfterTheLoop(array $list, string $needle): void {
                    foreach ($list as $item) {
                        if ($item === $needle) {
                            $found = $item;
                            break;
                        }
                    }
                    echo $found;
                }

                /** @param list<int> $list */
                function notFromABodyEndingInAReturn(array $list, bool $c): int {
                    foreach ($list as $_) {
                        if ($c) {
                            $a = 1;
                            break;
                        }
                        $a = "s";
                        return 0;
                    }
                    /** @psalm-check-type-exact $a? = 1 */;
                    return $a ?? 0;
                }

                /** @param list<int> $list */
                function notFromABodyEndingInAThrow(array $list, bool $c): int {
                    foreach ($list as $_) {
                        if ($c) {
                            $a = 1;
                            break;
                        }
                        $a = "s";
                        throw new Exception($a);
                    }
                    /** @psalm-check-type-exact $a? = 1 */;
                    return $a ?? 0;
                }

                /** @param list<int> $list */
                function notAtTheNextIterationFromABodyEndingInAReturn(array $list): void {
                    foreach ($list as $_) {
                        /** @psalm-check-type-exact $x? = 1 */;
                        if (rand(0, 1)) {
                            $x = 1;
                            continue;
                        }
                        $x = "s";
                        return;
                    }
                }

                /** @param list<int> $list */
                function possiblyDefinedBeforeTheLoopWithNoType(array $list, int $n): void {
                    try {
                        echo $n;
                    } catch (Exception $e) {
                        $x = "s";
                    }
                    foreach ($list as $_) {
                        $x = 1;
                    }
                    echo $x;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'UndefinedVariable 95:26',
                'MixedArgument 95:26',
                'PossiblyUndefinedVariable 106:26',
                'PossiblyUndefinedVariable 160:26',
                'MixedArgument 160:26',
            ],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testInvalidIteratorNamesTheScalarTypeWithoutItsValue(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param non-empty-string $s */
                function f(string $s): void {
                    foreach (5 as $_) {}
                    foreach (1.5 as $_) {}
                    foreach ("abc" as $_) {}
                    foreach (true as $_) {}
                    foreach ($s as $_) {}
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Cannot iterate over int',
                'Cannot iterate over float',
                'Cannot iterate over string',
                'Cannot iterate over true',
                'Cannot iterate over string',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAnItemAssignedToAVariableOfAPreviousIterationCreatesTheArray(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<array{int, string}> $xs */
                function f(array $xs): void {
                    foreach ($xs as [$k, $v]) {
                        echo count($by);
                        $by[$k][] = $v;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['PossiblyNullArgument 5:36'],
            array_values(array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => str_starts_with($issue->type, 'PossiblyNull'),
                ),
            )),
        );
    }

    public function testAMixedVariableOfAPreviousIterationIsSetWhereItCannotBeNull(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param mixed $v */
                function notOne(array $xs, $v): void {
                    foreach ($xs as $_) {
                        if ($a !== 1) {
                            echo gettype($a);
                        }
                        $a = $v;
                    }
                }

                /** @param mixed $v */
                function falsy(array $xs, $v): void {
                    foreach ($xs as $_) {
                        if (!$b) {
                            echo gettype($b);
                        }
                        $b = $v;
                    }
                }

                /** @param mixed $v */
                function notNull(array $xs, $v): void {
                    foreach ($xs as $_) {
                        if ($c !== null) {
                            echo gettype($c);
                        }
                        $c = $v;
                    }
                }

                /** @param mixed $v */
                function truthy(array $xs, $v): void {
                    foreach ($xs as $_) {
                        if ($d) {
                            echo gettype($d);
                        }
                        $d = $v;
                    }
                }

                /**
                 * @template T
                 * @param T $v
                 */
                function templateNotNull(array $xs, $v): void {
                    foreach ($xs as $_) {
                        if ($e !== null) {
                            echo gettype($e);
                        }
                        $e = $v;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'PossiblyUndefinedVariable 5:29',
                'PossiblyUndefinedVariable 6:42',
                'PossiblyUndefinedVariable 15:30',
                'PossiblyUndefinedVariable 16:42',
                'PossiblyUndefinedVariable 25:29',
                'PossiblyUndefinedVariable 35:29',
                'PossiblyUndefinedVariable 48:29',
            ],
            array_values(array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => $issue->type === 'PossiblyUndefinedVariable',
                ),
            )),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'clauseOnAVariableTheBodyIteratesInANestedForeachIsKept' => [
                'code' => '<?php
                    final class Block {
                        public string $name = "";

                        /**
                         * @param list<string> $selectors
                         * @param array<string, string> $names
                         */
                        public function replace(array $selectors, array $names): void {
                            if ("core/button" === $this->name) {
                                $attrs = [];
                                foreach ($names as $n => $v) {
                                    $attrs[$n] = $v;
                                }
                            }

                            foreach ($selectors as $_) {
                                if ("core/button" === $this->name) {
                                    foreach ($attrs as $k => $v) {
                                        echo $k, $v;
                                    }
                                    return;
                                }
                            }
                        }
                    }',
            ],
            'clauseOnAVariablePassedToAnUnknownCallableInTheBodyIsKept' => [
                'code' => '<?php
                    interface Stoppable {
                        public function isStopped(): bool;
                    }

                    /** @param iterable<callable> $listeners */
                    function dispatch(iterable $listeners, object $event): void {
                        $stoppable = $event instanceof Stoppable;

                        foreach ($listeners as $listener) {
                            if ($stoppable && $event->isStopped()) {
                                break;
                            }
                            $listener($event);
                        }
                    }',
            ],
            'clauseOnAVariableACallInTheBodyWritesByReferenceIsDropped' => [
                'code' => '<?php
                    /** @param-out int $p */
                    function set(?int &$p): void {
                        $p = 1;
                    }

                    /** @param list<string> $xs */
                    function f(array $xs, ?int $n): void {
                        $unset = $n === null;

                        foreach ($xs as $_) {
                            if ($unset && $n !== null) {
                                echo "set before";
                            }
                            set($n);
                        }
                    }',
            ],
            'arrayAnItemIsWrittenToInAForeachOverANonEmptyArrayIsDefinedAfterIt' => [
                'code' => '<?php
                    foreach ([1, 2, 3, 4] as $_b) {
                        $array[] = "hello";
                    }',
                'assertions' => [
                    '$array===' => "non-empty-list<'hello'>",
                ],
            ],
            'typeAssignedOnAReturningPathDoesNotStartTheNextIteration' => [
                'code' => '<?php
                    /** @param list<string> $metas */
                    function f(array $metas): void {
                        $x = 0;
                        foreach ($metas as $_meta) {
                            /** @psalm-check-type-exact $x = 0|1 */;
                            if (rand(0, 1)) {
                                $x = 1;
                                continue;
                            }
                            $x = "s";
                            return;
                        }
                    }

                    function g(): void {
                        $x = 0;
                        while (rand(0, 1)) {
                            /** @psalm-check-type-exact $x = 0|1 */;
                            if (rand(0, 1)) {
                                $x = 1;
                                continue;
                            }
                            $x = "s";
                            throw new Exception();
                        }
                    }

                    /** @param list<string> $metas */
                    function h(array $metas): void {
                        $x = 0;
                        foreach ($metas as $_meta) {
                            /** @psalm-check-type-exact $x = 0|1 */;
                            if (rand(0, 1)) {
                                $x = 1;
                            } else {
                                $x = "s";
                                return;
                            }
                        }
                    }',
            ],
            'breakTwoDoesNotRedefineAfterTheInnerLoop' => [
                'code' => '<?php
                    /** @return list<int> */
                    function ints(): array {
                        return [1];
                    }

                    $v = 1;
                    $after_inner = 1;

                    foreach (ints() as $_) {
                        foreach (ints() as $_) {
                            $v = "s";
                            break 2;
                        }

                        $after_inner = $v;
                    }

                    $after_outer = $v;',
                'assertions' => [
                    '$after_inner===' => '1',
                    '$after_outer===' => "'s'|1",
                ],
            ],
            'whatIsKnownOfAVariableOnlyGivenToCallsIsKept' => [
                'code' => '<?php
                    /** @param array<string>|string|null $x */
                    function t($x): void {}

                    /**
                     * @param list<string> $l
                     * @param array<string>|string|null $x
                     */
                    function f(array $l, $x): string {
                        $s = "";
                        if ($x) {
                            $x = (array) $x;
                            $y = implode("|", $x);
                        }
                        foreach ($l as $r) {
                            if (strlen($r) > 3) {
                                t($x);
                            } elseif (!$x || $y . $r) {
                                $s .= $r;
                            }
                        }
                        return $s;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'PossiblyInvalidCast'],
            ],
            'mongodbCursorInterfaceWithoutTypeArgumentsYieldsDocuments' => [
                'code' => '<?php
                    function rows(MongoDB\Driver\CursorInterface $cursor): void {
                        foreach ($cursor as $document) {
                            /** @psalm-check-type-exact $document = array<array-key, mixed>|object */;
                        }
                        $current = $cursor->current();
                        /** @psalm-check-type-exact $current = array<array-key, mixed>|object */;
                    }',
            ],
            'mongodbCursorInterfaceWithTypeArgumentsYieldsItsKeysAndDocuments' => [
                'code' => '<?php
                    /** @param MongoDB\Driver\CursorInterface<int, array<array-key, mixed>> $cursor */
                    function rows(MongoDB\Driver\CursorInterface $cursor): void {
                        foreach ($cursor as $key => $document) {
                            /** @psalm-check-type-exact $key = int */;
                            /** @psalm-check-type-exact $document = array<array-key, mixed> */;
                        }
                        $current = $cursor->current();
                        /** @psalm-check-type-exact $current = array<array-key, mixed> */;
                        $currentKey = $cursor->key();
                        /** @psalm-check-type-exact $currentKey = int|null */;
                    }',
            ],
            'variableAssignedBeforeABreakTwoLevelsOutInsideALoopIsDefinedAfterTheLoopItLeaves' => [
                'code' => '<?php
                    /** @param non-empty-list<non-empty-list<string>> $rows */
                    function pick(array $rows): void {
                        foreach ([1, 2] as $_) {
                            foreach ($rows as $row) {
                                foreach ($row as $cell) {
                                    $picked = $cell;
                                    if ($cell === "x") {
                                        break 2;
                                    }
                                }
                            }
                            /** @psalm-check-type-exact $picked = string */;
                        }
                    }',
            ],
            'valueVariableIsDefinedAfterTheLoopsABreakTwoOrThreeLeaves' => [
                'code' => '<?php
                    /** @param non-empty-list<string> $dirs */
                    function inAForeach(array $dirs): void {
                        foreach ([1, 2] as $_) {
                            foreach ($dirs as $dir) {
                                if (is_dir($dir)) {
                                    break 2;
                                }
                            }
                        }
                        echo $dir;
                    }

                    /** @param non-empty-list<string> $dirs */
                    function inADoWhile(array $dirs): void {
                        do {
                            foreach ($dirs as $dir) {
                                if (is_dir($dir)) {
                                    break 2;
                                }
                            }
                        } while (rand(0, 1));
                        echo $dir;
                    }

                    /** @param non-empty-list<string> $dirs */
                    function inACase(int $n, array $dirs): void {
                        switch ($n) {
                            case 1:
                                foreach ($dirs as $dir) {
                                    if (is_dir($dir)) {
                                        break 2;
                                    }
                                }
                                break;
                            default:
                                return;
                        }
                        echo $dir;
                    }

                    /** @param non-empty-list<string> $dirs */
                    function threeLevels(array $dirs): void {
                        foreach ([1, 2] as $_) {
                            foreach ([1, 2] as $_) {
                                foreach ($dirs as $dir) {
                                    if (is_dir($dir)) {
                                        break 3;
                                    }
                                }
                            }
                        }
                        echo $dir;
                    }',
            ],
            'continueTwoFromANestedLoopContinuesTheOuterLoop' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        $x = null;
                        foreach ($a as $_) {
                            if ($x !== null) {
                                echo "seen";
                            }
                            foreach ($a as $v) {
                                if ($v === 1) {
                                    $x = 1;
                                    continue 2;
                                }
                            }
                            $x = null;
                        }
                    }',
            ],
            'continueThreeFromASwitchInTwoLoopsContinuesTheOuterLoop' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        $x = null;
                        foreach ($a as $_) {
                            if ($x !== null) {
                                echo "seen";
                            }
                            foreach ($a as $v) {
                                switch ($v) {
                                    case 1:
                                        $x = 1;
                                        continue 3;
                                }
                            }
                            $x = null;
                        }
                    }',
            ],
            'continueThreeFromThreeLoopsContinuesTheOutermostLoop' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        $x = null;
                        foreach ($a as $_) {
                            if ($x !== null) {
                                echo "seen";
                            }
                            foreach ($a as $_b) {
                                foreach ($a as $v) {
                                    if ($v === 1) {
                                        $x = 1;
                                        continue 3;
                                    }
                                }
                                $x = null;
                            }
                            $x = null;
                        }
                    }',
            ],
            'variableAssignedBeforeEveryBreakAndContinueOfALoopInsideALoopIsDefinedAfterIt' => [
                'code' => '<?php
                    /** @param non-empty-list<string> $candidates */
                    function pick(array $candidates): void {
                        foreach ([1, 2] as $_) {
                            foreach ($candidates as $candidate) {
                                if ($candidate === "y") {
                                    $picked = 1;
                                    continue;
                                }
                                $picked = 2;
                                if (rand(0, 1)) {
                                    break;
                                }
                            }
                            /** @psalm-check-type-exact $picked = 1|2 */;
                        }
                    }',
            ],
            'variableAssignedBeforeEveryBreakOfALoopInsideALoopKeepsEveryBreakType' => [
                'code' => '<?php
                    /** @param non-empty-list<string> $candidates */
                    function pick(array $candidates): void {
                        foreach ([1, 2] as $_) {
                            foreach ($candidates as $candidate) {
                                if ($candidate === "y") {
                                    $picked = 1;
                                    break;
                                }
                                $picked = "s";
                                break;
                            }
                            /** @psalm-check-type-exact $picked = 1|"s" */;
                        }
                    }',
            ],
            'searchLoopInsideALoopKeepsWhatItFinds' => [
                'code' => '<?php
                    /** @param list<non-empty-list<int>> $lists */
                    function search(array $lists): void {
                        foreach ($lists as $list) {
                            $found = null;
                            foreach ($list as $s) {
                                if ($s > 5) {
                                    $found = $s;
                                    break;
                                }
                            }
                            /** @psalm-check-type-exact $found = int<6, max>|null */;
                        }
                    }',
            ],
            'foreachValueByReferenceNarrowedByABreakChangesTheArray' => [
                'code' => '<?php
                    /** @param list<list<int|string>> $lists */
                    function f(array $lists): void {
                        foreach ($lists as $list) {
                            foreach ($list as &$v) {
                                if (is_int($v)) {
                                    break;
                                }
                                $v = null;
                            }
                            unset($v);
                            /** @psalm-check-type-exact $list = list<int|null|string> */;
                        }
                    }',
            ],
            'propertyAssignedBeforeOnlySomeBreaksHasItsDeclaredTypeAfterTheLoop' => [
                'code' => '<?php
                    final class Settings {
                        public ?string $url = null;
                    }

                    /** @param non-empty-list<string> $urls */
                    function readFirstUrl(Settings $settings, array $urls): ?string {
                        foreach ($urls as $url) {
                            if ($url === "") {
                                break;
                            }
                            $settings->url = $url;
                            break;
                        }
                        $url = $settings->url;
                        /** @psalm-check-type-exact $url = null|string */;
                        return $url;
                    }',
            ],
            'propertyNarrowedBeforeTheLoopKeepsTheTypesOfEveryBreakAfterTheLoop' => [
                'code' => '<?php
                    final class Settings {
                        /** @var mixed */
                        public $url;
                    }

                    /** @param non-empty-list<string> $urls */
                    function readFirstUrl(Settings $settings, array $urls): void {
                        $settings->url = null;
                        foreach ($urls as $url) {
                            if ($url === "") {
                                break;
                            }
                            if ($url === "0") {
                                $settings->url = 0;
                                break;
                            }
                            $settings->url = $url;
                            break;
                        }
                        $url = $settings->url;
                        /** @psalm-check-type-exact $url = null|non-falsy-string|0 */;
                    }',
            ],
            'propertyNarrowedBeforeTheLoopIsKeptAfterABreakNotReassigningItsObject' => [
                'code' => '<?php
                    final class D {
                        public function imm(): string {
                            return "";
                        }
                    }

                    final class O {
                        public ?D $p = null;
                    }

                    /** @param list<int> $l */
                    function keep(O $o, array $l): string {
                        if ($o->p === null) {
                            return "";
                        }

                        foreach ($l as $_) {
                            if (rand(0, 1)) {
                                break;
                            }
                        }

                        return $o->p->imm();
                    }',
            ],
            'varUnsetAndRedefinedBeforeAJumpStaysDefined' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function f(array $items): int {
                        $x = 0;
                        foreach ($items as $i) {
                            if ($i > 1) {
                                unset($x);
                                $x = 4;
                                break;
                            }
                            if ($i) {
                                unset($x);
                                $x = 2;
                                continue;
                            }
                        }
                        return $x;
                    }',
            ],
            'varUnsetBeforeAContinueThroughFinallyAssigningItStaysDefined' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function f(array $items): int {
                        $x = 0;
                        foreach ($items as $_) {
                            try {
                                unset($x);
                                continue;
                            } finally {
                                $x = 3;
                            }
                        }
                        return $x;
                    }',
            ],
            'foreachValueKeyIsNotWhatTheLastIterationWrote' => [
                'code' => '<?php
                    final class Id {}
                    final class Photo {}

                    function takesId(Id $_id): void {}

                    /** @param non-empty-list<array{photo: Id}> $links */
                    function f(array $links): void {
                        foreach ($links as $link) {
                            takesId($link["photo"]);
                        }

                        foreach ($links as $link) {
                            takesId($link["photo"]);
                            $link["photo"] = new Photo();
                        }
                    }',
            ],
            'whileConditionValueKeyIsNotWhatTheLastIterationWrote' => [
                'code' => '<?php
                    final class Id {}
                    final class Photo {}

                    function takesId(Id $_id): void {}

                    /** @return array{photo: Id}|null */
                    function nextLink(): ?array {
                        return rand(0, 1) ? ["photo" => new Id()] : null;
                    }

                    function f(): void {
                        $link = nextLink();
                        if ($link === null) {
                            return;
                        }
                        takesId($link["photo"]);

                        while ($link = nextLink()) {
                            takesId($link["photo"]);
                            $link["photo"] = new Photo();
                        }
                    }',
            ],
            'foreachOverAnAssignedList' => [
                'code' => '<?php
                    /** @return list<string> */
                    function words(): array {
                        return ["a", "b"];
                    }
                    foreach ($words = words() as $word) {
                        echo strtoupper($word);
                    }
                    echo count($words);',
            ],
            'foreachOverChainedAssignments' => [
                'code' => '<?php
                    /** @param array<string, int> $scores */
                    function show(array $scores): void {
                        foreach ($first = $second = $scores as $name => $score) {
                            /** @psalm-check-type-exact $name = string */;
                            /** @psalm-check-type-exact $score = int */;
                            echo $name, $score;
                        }
                        echo count($first), count($second);
                    }',
            ],
            'foreachConditionIsCheckedWithWhatAChainBroughtIntoItsVariable' => [
                'code' => '<?php
                    /** @param list<string> $lines */
                    function parse(array $lines): void {
                        $state = "header";
                        $previous = null;
                        foreach ($lines as $line) {
                            if ($previous === "body") {
                                echo $line;
                            }
                            if ($state === "header") {
                                $state = "body";
                            } else {
                                $previous = $state;
                            }
                        }
                    }',
            ],
            'foreachReturnReadsWhatThePreviousIterationLeft' => [
                'code' => <<<'PHP'
                    <?php
                    function r(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): ?string {
                        $x = null;
                        $z = null;
                        foreach ([1, 2, 3] as $_) {
                            if (r()) {
                                /** @psalm-check-type-exact $z = 'a'|null */;
                                return $z;
                            }
                            if (r()) {
                                $x = 'a';
                                continue;
                            }
                            $z = $x;
                        }
                        return null;
                    }
                    PHP,
            ],
            'nestedForeachReturnReadsWhatThePreviousIterationLeft' => [
                'code' => <<<'PHP'
                    <?php
                    function r(): bool {
                        return (bool) rand(0, 1);
                    }

                    /** @param list<list<int>> $lists */
                    function f(array $lists): ?string {
                        foreach ($lists as $list) {
                            $x = null;
                            $z = null;
                            foreach ($list as $_) {
                                if (r()) {
                                    /** @psalm-check-type-exact $z = 'a'|null */;
                                    return $z;
                                }
                                if (r()) {
                                    $x = 'a';
                                    continue;
                                }
                                $z = $x;
                            }
                        }
                        return null;
                    }
                    PHP,
            ],
            'foreachOverAnIteratorAggregateGivenByACoalesceAssignment' => [
                'code' => '<?php
                    /** @implements IteratorAggregate<int, string> */
                    final class Items implements IteratorAggregate {
                        #[Override]
                        public function getIterator(): Iterator {
                            return new ArrayIterator(["a"]);
                        }
                    }

                    final class Holder {
                        private ?Items $items = null;

                        public function names(): void {
                            foreach (($this->items ??= new Items()) as $name) {
                                echo $name;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'yieldFromAnIteratorAggregateGivenByACoalesceAssignment' => [
                'code' => '<?php
                    /** @implements IteratorAggregate<int, string> */
                    final class Items implements IteratorAggregate {
                        #[Override]
                        public function getIterator(): Iterator {
                            return new ArrayIterator(["a"]);
                        }
                    }

                    final class Holder {
                        private ?Items $items = null;

                        /** @return Generator<int, string, mixed, void> */
                        public function names(): Generator {
                            yield from ($this->items ??= new Items());
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'foreachAndYieldFromAnAggregateOfARawIteratorGivenByACoalesceAssignment' => [
                'code' => '<?php
                    final class RawIt implements Iterator {
                        #[Override]
                        public function current(): string { return "a"; }
                        #[Override]
                        public function key(): int { return 0; }
                        #[Override]
                        public function next(): void {}
                        #[Override]
                        public function rewind(): void {}
                        #[Override]
                        public function valid(): bool { return false; }
                    }

                    final class AggRaw implements IteratorAggregate {
                        #[Override]
                        public function getIterator(): RawIt { return new RawIt(); }
                    }

                    final class H {
                        private ?AggRaw $aggRaw = null;

                        public function a(): void {
                            foreach (($this->aggRaw ??= new AggRaw()) as $v) {
                                echo $v;
                            }
                        }

                        public function b(): Generator {
                            yield from ($this->aggRaw ??= new AggRaw());
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.3',
            ],
            'methodCallOnArrayElementSetInLoop' => [
                'code' => '<?php
                    final class Box {
                        public ?Box $next = null;

                        public function merge(Box $other): Box {
                            return $other;
                        }
                    }

                    /** @var array<int, Box> */
                    $values = [];
                    $merged = [];
                    foreach ($values as $key => $value) {
                        $merged[$key] = isset($merged[$key]) ? $merged[$key]->merge($value) : $value;
                    }',
                'assertions' => [
                    '$merged===' => 'array<int, Box>',
                ],
            ],
            'propertyFetchOnArrayElementSetInLoop' => [
                'code' => '<?php
                    final class Box {
                        public ?Box $next = null;

                        public function merge(Box $other): Box {
                            return $other;
                        }
                    }

                    /** @var array<int, Box> */
                    $values = [];
                    $nexts = [];
                    foreach ($values as $key => $value) {
                        $nexts[$key] = isset($nexts[$key]) ? $nexts[$key]->next : $value;
                    }',
                'assertions' => [
                    '$nexts===' => 'array<int, Box|null>',
                ],
            ],
            'offsetFetchOnArrayElementSetInLoop' => [
                'code' => '<?php
                    final class Box {
                        public ?Box $next = null;

                        public function merge(Box $other): Box {
                            return $other;
                        }
                    }

                    /** @var array<int, Box> */
                    $values = [];
                    /** @var array<int, list<Box>> */
                    $lists = [];
                    $firsts = [];
                    foreach ($lists as $key => $list) {
                        $firsts[$key] = isset($firsts[$key]) ? $firsts[$key][0] : $list;
                    }',
                'assertions' => [
                    '$firsts===' => 'array<int, Box|list<Box>>',
                ],
                // the second time a key is set, its item may be a Box already
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'methodCallOnLoopVariableStartingAsNull' => [
                'code' => '<?php
                    final class Box {
                        public ?Box $next = null;

                        public function merge(Box $other): Box {
                            return $other;
                        }
                    }

                    /** @var list<Box> */
                    $values = [];
                    $context = null;
                    foreach ($values as $after) {
                        $context = $context === null ? $after : $context->merge($after);
                    }',
                'assertions' => [
                    '$context===' => 'Box|null',
                ],
            ],
            'methodCallInElseOfLoopVariableStartingAsNull' => [
                'code' => '<?php
                    final class Box {
                        public ?Box $next = null;

                        public function merge(Box $other): Box {
                            return $other;
                        }
                    }

                    /** @var list<Box> */
                    $values = [];
                    $context = null;
                    $merges = 0;
                    foreach ($values as $after) {
                        if ($context === null) {
                            $context = $after;
                        } else {
                            $context = $context->merge($after);
                            $merges++;
                        }
                    }',
                'assertions' => [
                    '$context===' => 'Box|null',
                    '$merges===' => 'int<0, max>',
                ],
            ],
            'propertyFetchOnLoopVariableStartingAsNull' => [
                'code' => '<?php
                    final class Box {
                        public ?Box $next = null;

                        public function merge(Box $other): Box {
                            return $other;
                        }
                    }

                    /** @var list<Box> */
                    $values = [];
                    $context = null;
                    foreach ($values as $after) {
                        $context = $context === null ? $after : $context->next;
                    }',
                'assertions' => [
                    '$context===' => 'Box|null',
                ],
            ],
            'methodCallOnWhileLoopVariableStartingAsNull' => [
                'code' => '<?php
                    final class Box {
                        public ?Box $next = null;

                        public function merge(Box $other): Box {
                            return $other;
                        }
                    }

                    /** @var list<Box> */
                    $values = [];
                    $context = null;
                    $i = 0;
                    while ($i < count($values)) {
                        $after = $values[$i++];
                        $context = $context === null ? $after : $context->merge($after);
                    }',
                'assertions' => [
                    '$context===' => 'Box|null',
                ],
            ],
            'foreachIteratedExpressionIsAnalysedOnce' => [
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
                    }

                    function onlyValue(Entity $entity): void {
                        foreach ([$entity->getIdAssert()] as $_) {
                        }
                    }

                    function keyAndValue(Entity $entity): void {
                        foreach ([$entity->getIdAssert()] as $_key => $_value) {
                        }
                    }

                    function destructured(Entity $entity): void {
                        foreach ([[$entity->getIdAssert()]] as [$_first]) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'foreachIteratedExpressionIncrementsOnce' => [
                'code' => '<?php
                    $i = 0;
                    foreach ([$i++] as $_) {
                    }',
                'assertions' => [
                    '$i===' => '1',
                ],
            ],
            'foreachCounterIncrementedThroughAReferenceIsWidened' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $l): void {
                        $i = 0;
                        $r = &$i;
                        foreach ($l as $_) {
                            $r += rand(1, 3);
                        }
                        /** @psalm-check-type-exact $i = int<0, max> */;
                    }
                    PHP,
            ],
            'foreachTypeGoingIntoAByReferenceArgumentReachesTheVariablesItFeeds' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $l): void {
                        $a = [0];
                        $b = [0];
                        $c = 0;
                        foreach ($l as $_) {
                            $z = 1;
                            $a = $b;
                            array_push($b, $c);
                            $c = "s";
                        }
                        /** @psalm-check-type-exact $a = list{0: 0, 1?: 's'|0, ...<'s'|0>} */;
                    }
                    PHP,
            ],
            'foreachArrayNestedInItselfOnEveryIterationSettles' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<mixed> $e
                     * @param array<mixed> $opts
                     */
                    function g(array $e, array $opts): array {
                        foreach ($opts as $k => $_) {
                            if (rand(0, 1)) {
                                $u1 = $e['k1'] ?? null;
                                $u2 = $e['k2'] ?? null;
                                $u3 = $e['k3'] ?? null;
                                $u4 = $e['k4'] ?? null;
                                $u5 = $e['k5'] ?? null;
                                $u6 = $e['k6'] ?? null;
                            }
                            $e[$k] = [
                                'k1' => $u1 ?? null,
                                'k2' => $u2 ?? null,
                                'k3' => $u3 ?? null,
                                'k4' => $u4 ?? null,
                                'k5' => $u5 ?? null,
                                'k6' => $u6 ?? null,
                            ];
                        }
                        return $e;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'foreachIntRangeSummedByEveryIterationIsWidened' => [
                'code' => '<?php
                    /** @param list<int<1, 3>> $values */
                    function f(array $values): int {
                        $sum = 0;
                        foreach ($values as $value) {
                            $sum += $value;
                        }
                        /** @psalm-check-type-exact $sum = int<0, max> */;
                        return $sum;
                    }',
            ],
            'foreachIntArgumentOfAnObjectRebuiltByATemplateMethodIsWidened' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    function up(): void {
                        $m = new Collection([1]);
                        foreach ([1, 2, 3, 4, 5] as $_) {
                            $m = $m->map(fn(int $i): int => $i + 1);
                        }
                        $item = $m->first();
                        /** @psalm-check-type-exact $item = int<2, max>|null */;
                        if ($item === 4) {}
                    }

                    function down(): void {
                        $m = new Collection([1]);
                        foreach ([1, 2, 3, 4, 5] as $_) {
                            $m = $m->map(fn(int $i): int => $i - 1);
                        }
                        $item = $m->first();
                        if ($item === -4) {}
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachWidenedArgumentOfAnObjectStaysOpenToAWiderType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }
                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /** @param Collection<int|string> $items */
                    function takesIntsOrStrings(Collection $items): void { $items->add("a"); }

                    /** @return Collection<int|string> */
                    function mapped(): Collection {
                        $m = new Collection([1]);
                        foreach ([1, 2, 3, 4, 5] as $_) {
                            if (rand(0, 1)) {
                                $m = $m->map(fn(int $i): int => $i + 1);
                            }
                        }
                        takesIntsOrStrings($m);
                        return $m;
                    }

                    /** @return Collection<int|string> */
                    function rebuilt(): Collection {
                        $m = new Collection([1]);
                        foreach ([1, 2, 3, 4, 5] as $_) {
                            if (rand(0, 1)) {
                                $m = new Collection([($m->first() ?? 0) + 1]);
                            }
                        }
                        if ($m->first() === 4) {}
                        takesIntsOrStrings($m);
                        return $m;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachWidenedArgumentOfAnObjectIsNotCheckedAgainstTheConstraintOfItsTemplate' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T of int<0, 10> */
                    final class Level {
                        /** @param T $value */
                        public function __construct(public int $value) {}
                        /**
                         * @template R of int<0, 10>
                         * @param callable(T): R $callback
                         * @return Level<R>
                         */
                        public function map(callable $callback): Level {
                            return new Level($callback($this->value));
                        }
                    }

                    /** @return Level<int<0, 10>> */
                    function f(): Level {
                        $level = new Level(1);
                        foreach ([1, 2, 3, 4, 5] as $_) {
                            $level = rand(0, 1) ? $level : $level->map(fn(int $i): int => min(10, $i + 1));
                        }
                        return $level;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachIntArgumentOfAnObjectRebuiltToAFewValuesIsNotWidened' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    function f(): void {
                        $m = new Collection([1]);
                        foreach ([1, 2, 3] as $_) {
                            if (rand(0, 1)) {
                                $m = $m->map(fn(int $i): int => 2);
                            }
                        }
                        $item = $m->first();
                        /** @psalm-check-type-exact $item = 1|2|null */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachPuttingObjectsOfOneClassIntoEachOther' => [
                'code' => '<?php
                    /** @template T */
                    final class Node {
                        /** @var list<T> */
                        public array $children = [];

                        /** @param T $child */
                        public function add(mixed $child): void { $this->children[] = $child; }
                    }

                    /** @param array<int, int> $parents */
                    function tree(array $parents): int {
                        $nodes = [];
                        foreach ($parents as $id => $parent) {
                            $nodes[$id] = new Node();
                            $nodes[$parent]->add($nodes[$id]);
                        }

                        return count($nodes);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachIntArgumentOfObjectsPutIntoEachOtherIsWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Node {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /** @return list<int> */
                    function ids(): array { return [1, 2]; }

                    $nodes = [];
                    $count = 0;
                    foreach (ids() as $id) {
                        $nodes[$id] = new Node($count);
                        $nodes[$id]->set($nodes[$id]);
                        $count++;
                    }

                    $value = end($nodes)->value;
                    $last_count = is_int($value) ? $value : 0;',
                'assertions' => [
                    '$last_count' => 'int<0, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachPuttingObjectsIntoOneWithConcreteTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    final class Node {
                        /** @var list<T> */
                        public array $children = [];

                        /** @param T $child */
                        public function add(mixed $child): void { $this->children[] = $child; }
                    }

                    /** @return Node<int> */
                    function intNode(): Node {
                        /** @var Node<int> */
                        return new Node();
                    }

                    /** @param array<int, int> $parents */
                    function tree(array $parents): int {
                        $nodes = [intNode()];
                        foreach ($parents as $id => $parent) {
                            $node = new Node();
                            $nodes[$id] = $node;
                            $node->add($nodes[$parent]);
                        }

                        return count($nodes);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachPuttingSeveralObjectsOfOneClassIntoEachOther' => [
                'code' => '<?php
                    /** @template T */
                    final class Node {
                        /** @var list<T> */
                        public array $children = [];

                        /** @param T $child */
                        public function add(mixed $child): void { $this->children[] = $child; }
                    }

                    /** @param array<int, int> $parents */
                    function tree(array $parents): int {
                        $nodes = [];
                        foreach ($parents as $id => $parent) {
                            $header = new Node();
                            $nodes[$id] = $header;
                            $header->add($nodes[$parent]);
                            $body = new Node();
                            $nodes[$id + 1] = $body;
                            $body->add($nodes[$parent]);
                            $aside = new Node();
                            $nodes[$id + 2] = $aside;
                            $aside->add($nodes[$parent]);
                            $footer = new Node();
                            $nodes[$id + 3] = $footer;
                            $footer->add($nodes[$parent]);
                        }

                        return count($nodes);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachIntArgumentOfAnObjectInAnotherOfItsClassIsWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Node {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @param T $id
                     * @return Node<array{id: T}>
                     */
                    function withId(mixed $id): Node { return new Node(["id" => $id]); }

                    /** @return list<int> */
                    function ids(): array { return [1, 2]; }

                    $node = withId(withId(0));
                    foreach (ids() as $_) {
                        $node = withId(withId($node->value["id"]->value["id"] + rand(1, 2)));
                    }

                    $last_id = $node->value["id"]->value["id"];',
                'assertions' => [
                    '$last_id===' => 'int<0, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachIntArgumentOfAnObjectAtOffsetsStartingWithOtherIntsIsWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Node {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @return list<int> */
                    function ids(): array { return [1, 2]; }

                    $nodes = [new Node(count(ids())), new Node(0)];
                    foreach (ids() as $_) {
                        $node = new Node($nodes[1]->value + rand(1, 2));
                        $nodes = [$node, $node];
                    }

                    $value = $nodes[1]->value;',
                'assertions' => [
                    '$value===' => 'int<0, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachTypeArgumentsOfObjectsNextToAnIncrementedIntAreKept' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @template S
                     */
                    final class Pair {
                        /**
                         * @param T $value
                         * @param S $tag
                         */
                        public function __construct(public mixed $value, public mixed $tag) {}
                    }

                    /**
                     * @template T
                     * @param Box<T> $b
                     * @return Pair<T, "left">
                     */
                    function left(Box $b): Pair { return new Pair($b->value, "left"); }

                    /**
                     * @template T
                     * @param Box<T> $b
                     * @return Pair<T, "right">
                     */
                    function right(Box $b): Pair { return new Pair($b->value, "right"); }

                    /** @return list<int> */
                    function ids(): array { return [1, 2]; }

                    $count = 0;
                    $box = new Box("x");
                    $pairs = ["l" => left($box), "r" => right($box), "n" => 0];
                    foreach (ids() as $_) {
                        $count++;
                        $pairs["n"] = $count;
                    }

                    $r = $pairs["r"]->tag;',
                'assertions' => [
                    '$r===' => "'right'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachIntRangeSummedInArrayValuesIsWidened' => [
                'code' => '<?php
                    /**
                     * @param list<string> $words
                     * @return array<string, int>
                     */
                    function f(array $words): array {
                        $counts = [];
                        foreach ($words as $word) {
                            $counts[$word] = ($counts[$word] ?? 0) + rand(1, 2);
                        }
                        /** @psalm-check-type-exact $counts = array<string, int<1, max>> */;
                        return $counts;
                    }',
            ],
            'foreachListExtendedByArrayMergeIsWidened' => [
                'code' => '<?php
                    /** @param list<float> $xs */
                    function f(array $xs): int {
                        $l = [1, 2];
                        foreach ($xs as $_) {
                            $l = array_merge($l, [3, 4]);
                        }
                        /** @psalm-check-type-exact $l = list{1, 2, ...<3|4>} */;
                        if (count($l) > 8) {
                            return $l[8];
                        }
                        return 0;
                    }',
            ],
            'foreachEmptyListExtendedByArrayMergeIsWidened' => [
                'code' => '<?php
                    /** @param list<float> $xs */
                    function f(array $xs): int {
                        $l = [];
                        foreach ($xs as $_) {
                            $l = array_merge($l, [3, 4]);
                        }
                        /** @psalm-check-type-exact $l = list<3|4> */;
                        return count($l);
                    }',
            ],
            'foreachListPrependedByArrayMergeIsWidened' => [
                'code' => '<?php
                    /** @param list<float> $xs */
                    function f(array $xs): int {
                        $l = [1];
                        foreach ($xs as $_) {
                            $l = array_merge([0], $l);
                        }
                        /** @psalm-check-type-exact $l = list{0: 0|1, 1?: 0|1, ...<0|1>} */;
                        return count($l);
                    }',
            ],
            'foreachListStartingAsNullExtendedByArrayMergeIsWidened' => [
                'code' => '<?php
                    /** @param list<float> $xs */
                    function f(array $xs): int {
                        $l = null;
                        foreach ($xs as $_) {
                            $l = array_merge($l ?? [], [1, 2]);
                        }
                        /** @psalm-check-type-exact $l = non-empty-list<1|2>|null */;
                        return $l === null ? 0 : count($l);
                    }',
            ],
            'foreachListExtendedByAnInnerLoopKeepsItsFirstItem' => [
                'code' => '<?php
                    /** @param list<list<float>> $xss */
                    function f(array $xss): int {
                        $l = [1];
                        foreach ($xss as $xs) {
                            foreach ($xs as $_) {
                                $l = array_merge($l, [2]);
                            }
                            /** @psalm-check-type-exact $l = list{1, ...<2>} */;
                        }
                        return $l[0];
                    }',
            ],
            'foreachListExtendedByNonLiteralItemsIsAListOfThem' => [
                'code' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs, int $x): int {
                        $l = [$x];
                        foreach ($xs as $y) {
                            $l = array_merge($l, [$y]);
                        }
                        /** @psalm-check-type-exact $l = non-empty-list<int> */;
                        return $l[0];
                    }',
            ],
            'foreachListReplacedByALongerOneIsNotWidened' => [
                'code' => '<?php
                    /** @param list<float> $xs */
                    function f(array $xs): int {
                        $l = [1];
                        foreach ($xs as $_) {
                            $l = [1, 2, 3];
                        }
                        /** @psalm-check-type-exact $l = list{1, 2, 3}|list{1} */;
                        return count($l);
                    }',
            ],
            'whatARequestInputHoldsMovesToAnotherVariable' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): void {
                        $x = null;
                        $y = null;
                        $z = 1;
                        foreach ($names as $name) {
                            $x = $y[$name] ?? $x;
                            $y = $z === 2 ? $_POST : $_GET;
                            $z = 2;
                            $x = $x ?: "a";
                        }
                        /** @psalm-check-type $x = array<array-key, mixed>|string|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'whatIsWrittenBeforeAReturnDoesNotStartTheNextIteration' => [
                'code' => '<?php
                    /**
                     * @param array<string, bool|string> $data
                     * @param list<string> $names
                     */
                    function f(string $value, array $data, array $names): string {
                        foreach ($names as $name) {
                            if (!isset($data[$name])) {
                                return $value;
                            }
                            if (rand(0, 1)) {
                                $value = $data[$name];
                                if (is_bool($value)) {
                                    $value = (int) $value;
                                }
                                return (string) $value;
                            }
                        }
                        return $value;
                    }',
            ],
            'emptyItemsWrittenToAnEmptyArrayAreNotItself' => [
                'code' => '<?php
                    final class Cells {
                        /** @var array<int, array<int, string>> */
                        private array $cells = [];

                        public function clear(int $height): void {
                            $this->cells = [];
                            for ($row = 0; $row < $height; ++$row) {
                                $this->cells[$row] = [];
                            }
                        }

                        public function get(int $row): string {
                            return $this->cells[$row][0] ?? "";
                        }
                    }',
            ],
            'itemWrittenToByAnotherIterationKeepsItsOtherKeys' => [
                'code' => '<?php
                    /** @param list<string> $keys */
                    function f(array $keys): void {
                        $items = [];
                        foreach ($keys as $key) {
                            if (rand(0, 1)) {
                                $items[$key] = ["title" => $key, "closed" => false];
                            } elseif (rand(0, 1)) {
                                $items[$key]["closed"] = true;
                            }
                        }
                        foreach ($items as $item) {
                            if ($item["closed"]) {
                                echo $item["title"] ?? "";
                            }
                        }
                    }',
            ],
            'breakLeavesWhatThePreviousIterationsAdded' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): void {
                        $count = 0;
                        $flags = 0;
                        foreach ($names as $name) {
                            $flags ^= rand(0, 1) ? 4 : 5;
                            if ($name === "") {
                                $count += 2;
                                break;
                            }
                            $count--;
                        }
                        if ($count === 1) {}
                        /** @psalm-check-type-exact $flags = 0|1|4|5 */;
                    }',
            ],
            'whatAConditionNarrowedIsAddedNarrowed' => [
                'code' => '<?php
                    /** @return list<non-empty-string> */
                    function f(string $s): array {
                        $groups = [];
                        foreach (explode(",", $s) as $group) {
                            $group = trim($group);
                            if ($group === "") {
                                continue;
                            }
                            $groups[] = $group;
                        }
                        /** @psalm-check-type-exact $groups = list<non-empty-string> */
                        return $groups;
                    }',
            ],
            'arrayStartedOverBeforeAPushIsNotEmpty' => [
                'code' => '<?php
                    /** @param list<string> $l */
                    function f(array $l): void {
                        $a = null;
                        foreach ($l as $v) {
                            switch ($v) {
                                case "a":
                                    if ($a === null) {
                                        $a = [];
                                    }
                                    $a[] = $v;
                                    break;
                                case "b":
                                    break;
                            }
                        }
                        /** @psalm-check-type-exact $a = non-empty-list<"a">|null */
                    }',
            ],
            'unsetWhatAPreviousIterationDefined' => [
                'code' => '<?php
                    /** @param list<string> $l */
                    function f(array $l): void {
                        foreach ($l as $v) {
                            unset($alias);
                            if (rand(0, 1)) {
                                $alias = $v;
                            }
                            echo $alias ?? "x";
                        }
                    }',
            ],
            'breakOutOfAnInnerLoopDoesNotLeaveAtEachIteration' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        $n = 2;
                        foreach ($l as $_) {
                            while ($n-- > 0) {
                                if (rand(0, 1) === 1) {
                                    $n = 3;
                                    break 2;
                                }
                            }
                        }
                        /** @psalm-check-type-exact $n = int<min, 3> */
                    }',
            ],
            'intAssignedByAnotherIterationIsAddedTo' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): void {
                        $count = 0;
                        foreach ($names as $name) {
                            for ($i = 0; $i < 3; $i++) {
                                if ($name === "a") {
                                    $count -= 3;
                                }
                                if ($name === "b") {
                                    $count = 5;
                                }
                            }
                        }
                        if ($count === 2) {}
                    }',
            ],
            'jumpOutOfTheStatementAroundLeavesWhatThePreviousIterationsAdded' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): void {
                        $string = "a";
                        switch (rand(0, 1)) {
                            case 0:
                                foreach ($names as $name) {
                                    $string .= "b";
                                    if ($name === "") {
                                        break 2;
                                    }
                                }
                                $string = "a";
                        }
                        if ($string === "abb") {}
                    }

                    /** @param list<string> $names */
                    function g(array $names): void {
                        $string = "a";
                        try {
                            foreach ($names as $name) {
                                $string .= "b";
                                if ($name === "") {
                                    return;
                                }
                            }
                            $string = "a";
                        } finally {
                            if ($string === "abb") {}
                        }
                    }',
            ],
            'jumpOutOfTheStatementAroundLeavesWhatThePreviousIterationAssigned' => [
                'code' => <<<'PHP'
                    <?php
                    $a = null;
                    while (rand(0, 1)) {
                        foreach ([1, 2] as $_) {
                            if (rand(0, 1)) {
                                break 2;
                            }
                            $a = "x";
                        }
                        $a = null;
                    }
                    $b = null;
                    try {
                        foreach ([1, 2] as $_) {
                            if (rand(0, 1)) {
                                throw new Exception();
                            }
                            $b = "x";
                        }
                        $b = null;
                    } catch (Exception $_) {
                    }
                    PHP,
                'assertions' => [
                    '$a===' => '\'x\'|null',
                    '$b===' => '\'x\'|null',
                ],
            ],
            'valueMovingThroughCallsReachesTheFirstVariable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $t
                     * @return T
                     */
                    function same($t) {
                        return $t;
                    }

                    $a = $b = $c = $d = $e = $f = 0;
                    foreach ([1, 2, 3, 4, 5, 6, 7] as $_) {
                        if (is_string($a)) {
                            echo "reached";
                        }
                        $a = same($b);
                        $b = same($c);
                        $c = same($d);
                        $d = same($e);
                        $e = same($f);
                        $f = "s";
                    }
                    PHP,
            ],
            'nullReplacedBeforeTheNextIterationDoesNotReachIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function foo(): void {}
                    }

                    $x = new A();
                    $y = new A();
                    $z = new A();
                    foreach ([1, 2] as $_) {
                        $x->foo();
                        $y->foo();
                        $z->foo();
                        if (rand(0, 1)) {
                            $x = null;
                            $y = null;
                            $z = null;
                        }
                        if ($x === null) {
                            $x = new A();
                        }
                        $y ??= new A();
                        if (!$z) {
                            throw new Exception();
                        }
                    }
                    PHP,
            ],
            'coalescingAssignmentMayNotEvaluateItsRightSide' => [
                'code' => <<<'PHP'
                    <?php
                    $b = 1;
                    foreach ([1, 2] as $i) {
                        $x = $i === 1 ? null : "a";
                        $x ??= (string) ($b = 5);
                        if ($b === 7) {
                            echo "reached";
                        }
                        $b = 7;
                        echo $x;
                    }
                    PHP,
            ],
            'stringAddedToAVariableThatWasNoneGrows' => [
                'code' => <<<'PHP'
                    <?php
                    $t = 5;
                    foreach ([1, 2, 3] as $_) {
                        $t .= "x";
                    }
                    if ($t === "5xx") {
                        echo "reached";
                    }
                    PHP,
            ],
            'literalHoldingAnotherOneOfTheListIsNotGrown' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<"switch"|"outer_switch"> $types */
                    function takesTypes(array $types): void {
                        echo count($types);
                    }

                    $types = ["switch"];
                    foreach ([1, 2] as $_) {
                        $types = ["outer_switch", ...$types];
                    }
                    takesTypes($types);
                    PHP,
            ],
            'mixedOfAVariableDefinedLaterInTheLoopDoesNotStay' => [
                'code' => <<<'PHP'
                    <?php
                    function takesInt(?int $_i): void {}

                    foreach ([1, 2, 3] as $i) {
                        if ($i > 2) {
                            /** @psalm-suppress PossiblyUndefinedGlobalVariable */
                            takesInt($c);
                        }
                        /** @psalm-suppress PossiblyUndefinedGlobalVariable */
                        $c = $b;
                        $b = 1;
                    }
                    PHP,
            ],
            'counterStaysBelowWhatItIsComparedWith' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param int<0, 10> $i */
                    function takesUpToTen(int $i): void {
                        echo $i;
                    }

                    $a = $b = 0;
                    foreach ([1, 2, 3] as $_) {
                        takesUpToTen($a);
                        takesUpToTen($b);
                        if ($a < 10) {
                            $a++;
                        }
                        $b = min(10, $b + 1);
                    }
                    PHP,
            ],
            'clampOfAnotherVariableDoesNotBoundACounterInANestedLoop' => [
                'code' => <<<'PHP'
                    <?php
                    foreach ([1, 2] as $z) {
                        $i = 0;
                        foreach ([1, 2, 3] as $_) {
                            if ($i === 5000) {
                                echo "reached";
                            }
                            echo min($z, 5), min($z, 100);
                            $i += rand(1, 3);
                        }
                    }
                    PHP,
            ],
            'comparisonThatDoesNotLeaveTheLoopDoesNotBoundACounter' => [
                'code' => <<<'PHP'
                    <?php
                    foreach ([1, 2] as $_) {
                        $i = $j = 0;
                        foreach ([1, 2, 3] as $_) {
                            if ($i === 5000) {
                                echo "reached";
                            }
                            if ($j === -5000) {
                                echo "reached";
                            }
                            if ($i > 10 || -10 >= $j) {
                                echo "far";
                            }
                            $i += rand(1, 3);
                            $j -= rand(1, 3);
                        }
                    }
                    PHP,
            ],
            'counterChangingItsSignMayGoBothWays' => [
                'code' => <<<'PHP'
                    <?php
                    $i = $j = 1;
                    $k = 2;
                    foreach ([1, 2, 3] as $_) {
                        $i *= rand(-3, -2);
                        $j += rand(1, 3);
                        $j *= -1;
                        $k ^= rand(4, 5);
                    }
                    if ($i > 1 || $j > 1) {
                        echo "positive";
                    }
                    if ($k < 3) {
                        echo "back";
                    }
                    PHP,
            ],
            'counterWithBitsSetOrClearedMayGoBothWays' => [
                'code' => <<<'PHP'
                    <?php
                    $masked = 7;
                    foreach ([1, 2, 3] as $_) {
                        $masked &= 7;
                        $masked += rand(1, 3);
                    }
                    $set = 4;
                    foreach ([1, 2, 3] as $_) {
                        $set |= 4;
                        $set -= rand(2, 3);
                    }
                    if ($masked < 8) {
                        echo "back";
                    }
                    if ($set > 2) {
                        echo "back";
                    }
                    PHP,
            ],
            'literalsReachingAVariableAnIterationLaterStayKnown' => [
                'code' => <<<'PHP'
                    <?php
                    final class Level {
                        public const LOW = 1;
                        public const HIGH = 2;
                    }

                    /** @return 'open'|'close' */
                    function kind(string $token): string {
                        return $token === "(" ? "open" : "close";
                    }

                    /** @param 'open'|'close' $kind */
                    function takesKind(string $kind): void { echo $kind; }

                    /** @param 1|2 $level */
                    function takesLevel(int $level): void { echo $level; }

                    /** @param list<string> $tokens */
                    function calls(array $tokens): void {
                        $last = $before = null;
                        foreach ($tokens as $token) {
                            if ($before !== null) {
                                takesKind($before);
                            }
                            if ($last !== null) {
                                $before = $last;
                            }
                            $last = kind($token);
                        }
                    }

                    /** @param list<string> $tokens */
                    function constants(array $tokens): void {
                        $last = $before = null;
                        foreach ($tokens as $token) {
                            if ($before !== null) {
                                takesLevel($before);
                            }
                            if ($last !== null) {
                                $before = $last;
                            }
                            $last = $token === "(" ? Level::LOW : Level::HIGH;
                        }
                    }

                    interface Shape {}
                    final class Circle implements Shape {}
                    final class Square implements Shape {}

                    /** @param class-string<Shape> $shape */
                    function takesShape(string $shape): void { echo $shape; }

                    /** @param list<string> $tokens */
                    function items(array $tokens): void {
                        $kept = ["last" => null, "before" => null];
                        foreach ($tokens as $token) {
                            if ($kept["before"] !== null) {
                                takesShape($kept["before"]);
                            }
                            if ($kept["last"] !== null) {
                                $kept["before"] = $kept["last"];
                            }
                            $kept["last"] = $token === "(" ? Circle::class : Square::class;
                        }
                    }

                    /**
                     * @param list<string> $tokens
                     * @return 'open'|'close'|null
                     */
                    function throughTwoVariables(array $tokens): ?string {
                        $last = $before = $first = null;
                        foreach ($tokens as $token) {
                            if ($before !== null) {
                                $first = $before;
                            }
                            if ($last !== null) {
                                $before = $last;
                            }
                            $last = kind($token);
                        }
                        return $first;
                    }
                    PHP,
            ],
            'literalReachingAVariableAnIterationAfterAnotherOneStaysKnown' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return 'open'|'close' */
                    function kind(string $token): string {
                        return $token === "(" ? "open" : "close";
                    }

                    /** @return 'start' */
                    function start(): string {
                        return "start";
                    }

                    /**
                     * @param list<string> $tokens
                     * @return 'open'|'close'|'start'|null
                     */
                    function f(array $tokens): ?string {
                        $last = $before = null;
                        foreach ($tokens as $token) {
                            /** @psalm-check-type-exact $before = 'open'|'close'|'start'|null */;
                            if ($last !== null) {
                                $before = $last;
                            }
                            if ($token === "") {
                                $before = start();
                            }
                            $last = kind($token);
                        }
                        return $before;
                    }
                    PHP,
            ],
            'counterComingBackToItsFirstValueStaysAnOffset' => [
                'code' => <<<'PHP'
                    <?php
                    $letters = ["a", "b", "c"];
                    $modulo = 0;
                    while (rand(0, 1)) {
                        echo $letters[$modulo];
                        $modulo = ($modulo + 1) % 3;
                    }
                    $reset = 0;
                    while (rand(0, 1)) {
                        echo $letters[$reset];
                        $reset++;
                        if ($reset >= 3) {
                            $reset = 0;
                        }
                    }
                    PHP,
            ],
            'counterIsAnOffsetUntilTheLimitOfAJump' => [
                'code' => <<<'PHP'
                    <?php
                    $letters = ["a", "b", "c"];
                    $after = 0;
                    while (true) {
                        echo $letters[$after];
                        $after++;
                        if ($after >= 3) {
                            break;
                        }
                    }
                    $down = 2;
                    while (true) {
                        echo $letters[$down];
                        $down--;
                        if ($down < 0 || rand(0, 1)) {
                            break;
                        }
                    }
                    $negated = 0;
                    do {
                        echo $letters[$negated];
                        $negated++;
                    } while (!($negated >= 3));
                    $max = count($letters);
                    $compared = 0;
                    do {
                        echo $letters[$compared];
                        $compared++;
                    } while ($compared < $max);
                    PHP,
            ],
            'counterReducedUnderWhatItStartsWithStaysPositive' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param int<0, max> $i */
                    function takesPositive(int $i): void { echo $i; }

                    function mask(): void {
                        $i = 7;
                        while (rand(0, 1)) {
                            takesPositive($i);
                            $i += rand(1, 3);
                            if ($i > 100) {
                                $i &= 3;
                            }
                        }
                        takesPositive($i);
                    }

                    function modulo(): void {
                        $i = 7;
                        while (rand(0, 1)) {
                            takesPositive($i);
                            $i++;
                            if ($i > 100) {
                                $i %= 7;
                            }
                        }
                        takesPositive($i);
                    }
                    PHP,
            ],
            'counterGoingDownPastZeroIsNotBounded' => [
                'code' => <<<'PHP'
                    <?php
                    $i = 7;
                    while (rand(0, 1)) {
                        $i -= rand(1, 3);
                        if ($i === -20) {
                            echo "low";
                        }
                    }
                    if ($i < -50) {
                        echo "lower";
                    }
                    PHP,
            ],
            'closureWithALoopInTheLoopExpressionKeepsThePassesOfTheInnerLoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param Closure(): bool $c */
                    function call(Closure $c): bool { return $c(); }

                    /** @param list<int> $list */
                    function inFor(array $list): void {
                        $k = 0;
                        for (; rand(0, 1); call(function (): bool {
                            $text = "";
                            while (rand(0, 1)) {
                                $text = $text . "a";
                            }
                            return $text !== "";
                        })) {
                            echo $k;
                            $k = 0;
                            $a = "x";
                            $b = "x";
                            foreach ($list as $_) {
                                if ($a === 1) {
                                    echo "third";
                                }
                                $a = $b;
                                $b = 1;
                            }
                        }
                    }

                    /** @param list<int> $list */
                    function inDo(array $list): void {
                        $k = 0;
                        do {
                            echo $k;
                            $k = 0;
                            $a = "x";
                            $b = "x";
                            foreach ($list as $_) {
                                if ($a === 1) {
                                    echo "third";
                                }
                                $a = $b;
                                $b = 1;
                            }
                        } while (call(function (): bool {
                            $text = "";
                            while (rand(0, 1)) {
                                $text = $text . "a";
                            }
                            return $text !== "";
                        }));
                    }
                    PHP,
            ],
            'counterWithBitsSetOnSomeIterationsIsNotBounded' => [
                'code' => <<<'PHP'
                    <?php
                    $i = 7;
                    $a = ["n" => 7, "f" => 0];
                    while (rand(0, 1)) {
                        $i += rand(1, 3);
                        if ($i > 100) {
                            $i |= 1;
                        }
                        $a["n"] += rand(1, 3);
                        if ($a["n"] > 100) {
                            $a["f"] |= 1;
                        }
                    }
                    if ($i > 50) {
                        echo "far";
                    }
                    if ($a["n"] > 50) {
                        echo "far";
                    }
                    if ($a["f"] === 1) {
                        echo "set";
                    }
                    PHP,
            ],
            'firstItemsOfAListPushedToStayKnown' => [
                'code' => <<<'PHP'
                    <?php
                    $operands = [0];
                    $query = ["SELECT", 0];
                    foreach ([1, 2, 3] as $v) {
                        if (rand(0, 1)) {
                            $operands[] = "x";
                        } else {
                            ++$operands[0];
                        }
                        $query[1] = strlen($query[0]);
                        $query[] = $v;
                    }
                    PHP,
                'assertions' => [
                    '$query===' => "list{'SELECT', 6, 1|2|3, ...<1|2|3>}",
                ],
            ],
            'intsOfACallStayInItsRange' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return int<0, 2> */
                    function level(int $x): int {
                        return $x > 5 ? 2 : ($x > 3 ? 1 : 0);
                    }

                    $lowest = 2;
                    $last = $highest = 0;
                    foreach ([1, 2, 3] as $x) {
                        $lowest = min($lowest, level($x));
                        $highest = rand(0, 1) ? level($x) : $highest;
                        $last = level($last + $x);
                    }
                    PHP,
                'assertions' => [
                    '$lowest===' => 'int<0, 2>',
                    '$highest===' => 'int<0, 2>',
                    '$last===' => 'int<0, 2>',
                ],
            ],
            'keysMadeOfLiteralsAreKnownAfterAContinue' => [
                'code' => <<<'PHP'
                    <?php
                    $direct = $through = $called = [];
                    foreach (["a", "b"] as $k) {
                        if (rand(0, 1)) {
                            continue;
                        }
                        $direct["x_$k"] = 1;
                        $key = "x_" . $k;
                        $through[$key] = 1;
                        $called["x_" . strtoupper($k)] = 1;
                    }
                    PHP,
                'assertions' => [
                    '$direct===' => 'array{x_a?: 1, x_b?: 1}',
                    '$through===' => 'array{x_a?: 1, x_b?: 1}',
                    '$called===' => 'array{x_A?: 1, x_B?: 1}',
                ],
            ],
            'flagsAnotherOperationChangesTooAreNotLimitedToTheirBits' => [
                'code' => <<<'PHP'
                    <?php
                    foreach ([1, 2] as $_) {
                        $flags = 0;
                        foreach ([1, 2, 3, 4] as $_) {
                            if ($flags === 48) {
                                echo "reached";
                            }
                            if (rand(0, 1)) {
                                $flags = $flags | 1;
                            } elseif (rand(0, 1)) {
                                $flags += 8;
                            } else {
                                $flags = $flags & ~1;
                            }
                        }
                    }
                    PHP,
            ],
            'valuesGrowingOnSomeIterationsMayStayWhatTheyWere' => [
                'code' => <<<'PHP'
                    <?php
                    $skipped = $left = "";
                    $total = 0;
                    foreach ([1, 2, 3] as $_) {
                        if (rand(0, 1)) {
                            continue;
                        }
                        $skipped .= "a";
                        $total += rand(1, 3);
                    }
                    foreach ([1, 2, 3] as $_) {
                        if (rand(0, 1)) {
                            break;
                        }
                        $left .= "0";
                    }
                    PHP,
                'assertions' => [
                    '$skipped===' => 'literal-string',
                    '$left===' => 'literal-string',
                    '$total===' => 'int<0, max>',
                ],
            ],
            'stringsMadeOfLiteralsInALoopAreLiteralStrings' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param literal-string&non-falsy-string $sql */
                    function query(string $sql): void {
                        echo $sql;
                    }

                    $parts = ["where" => "a = ?"];
                    $sql = "b";
                    $copied = "c";
                    foreach ([1, 2, 3] as $_) {
                        query($sql);
                        query($parts["where"]);
                        $sql = "($sql) or " . $sql;
                        $parts["where"] = "b = ? AND " . $parts["where"];
                        $previous = $copied;
                        $copied = "d" . $previous;
                    }
                    query($sql);
                    query($copied);
                    PHP,
            ],
            'stringsWithAnUnknownPartAreNotLiteralStrings' => [
                'code' => <<<'PHP'
                    <?php
                    $s = $t = "a";
                    foreach ([1, 2, 3] as $_) {
                        $s = "b" . $s . (string) getenv("A");
                        $other = $t;
                        $t = rand(0, 1) ? "b" . $other : (string) getenv("A");
                    }
                    PHP,
                'assertions' => [
                    '$s===' => 'non-falsy-string',
                    '$t===' => 'string',
                ],
            ],
            'literalMovedByUnshiftInANestedLoopReachesTheNextItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $list */
                    function f(array $list): void {
                        foreach ($list as $_1) {
                            $path = ["root"];
                            foreach ($list as $_2) {
                                if (isset($path[2]) && $path[2] === "dir") {
                                    echo "reached";
                                }
                                array_unshift($path, "dir");
                            }
                        }
                    }
                    PHP,
            ],
            'enumCaseMovingThroughVariablesReachesTheFirst' => [
                'code' => <<<'PHP'
                    <?php
                    enum Tok {
                        case None;
                        case Word;
                        case Op;
                        case Str;
                    }

                    /** @param list<string> $list */
                    function f(array $list): void {
                        $before_last = Tok::None;
                        $last = Tok::Word;
                        foreach ($list as $s) {
                            if ($before_last === Tok::Str) {
                                echo "reached";
                            }
                            if ($last !== Tok::Op) {
                                $before_last = $last;
                            }
                            $last = $s === "" ? Tok::Str : Tok::Op;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericObjectMovingThroughVariablesReachesTheFirst' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same(mixed $value): mixed {
                        return $value;
                    }

                    /**
                     * @param Box<int> $a
                     * @param Box<float> $b
                     * @param Box<bool> $c
                     * @param Box<string> $d
                     * @param list<int> $list
                     */
                    function f(Box $a, Box $b, Box $c, Box $d, array $list): void {
                        foreach ($list as $_) {
                            if (is_string($a->value)) {
                                echo "reached";
                            }
                            $a = same($b);
                            $b = same($c);
                            $c = $d;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericObjectsMovingThroughManyVariablesReachTheFirst' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same(mixed $value): mixed {
                        return $value;
                    }

                    /**
                     * @param Box<int> $a
                     * @param Box<float> $b
                     * @param Box<bool> $c
                     * @param Box<null> $d
                     * @param Box<array> $e
                     * @param Box<string> $f
                     * @param list<int> $list
                     */
                    function f(Box $a, Box $b, Box $c, Box $d, Box $e, Box $f, array $list): void {
                        foreach ($list as $_) {
                            if (is_string($a->value)) {
                                echo "reached";
                            }
                            $a = same($b);
                            $b = same($c);
                            $c = same($d);
                            $d = same($e);
                            $e = $f;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'enumCasesMovingThroughManyVariablesReachTheFirst' => [
                'code' => <<<'PHP'
                    <?php
                    enum T {
                        case T1;
                        case T2;
                        case T3;
                        case T4;
                        case T5;
                        case T6;
                        case T7;
                    }

                    /**
                     * @template V
                     * @param V $value
                     * @return V
                     */
                    function same(mixed $value): mixed {
                        return $value;
                    }

                    /** @param list<int> $list */
                    function f(array $list): void {
                        $a = T::T1;
                        $b = T::T2;
                        $c = T::T3;
                        $d = T::T4;
                        $e = T::T5;
                        $f = T::T6;
                        $g = T::T7;
                        foreach ($list as $_) {
                            if ($a === T::T7) {
                                echo "reached";
                            }
                            $a = same($b);
                            $b = same($c);
                            $c = same($d);
                            $d = same($e);
                            $e = same($f);
                            $f = same($g);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureMovingThroughVariablesReachesTheFirst' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same(mixed $value): mixed {
                        return $value;
                    }

                    /**
                     * @param Closure(): int $a
                     * @param Closure(): float $b
                     * @param Closure(): bool $c
                     * @param Closure(): string $d
                     * @param list<int> $list
                     */
                    function f(Closure $a, Closure $b, Closure $c, Closure $d, array $list): void {
                        foreach ($list as $_) {
                            if (is_string($a())) {
                                echo "reached";
                            }
                            $a = same($b);
                            $b = same($c);
                            $c = $d;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyWrittenToOneOfSeveralShapesKeepsThemApart' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array{t: "a", a: int}|array{t: "b", b: string} */
                    function getRow(): array {
                        return ["t" => "a", "a" => 1];
                    }

                    /** @param list<int> $list */
                    function f(array $list): string {
                        $row = getRow();
                        foreach ($list as $_) {
                            $row["u"] = 1;
                        }
                        return $row["t"] === "b" ? $row["b"] : (string) $row["a"];
                    }
                    PHP,
            ],
            'listPushedToInOneOfSeveralShapesKeepsThemApart' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array{t: "a", a: int, n: int, l: list<int>}|array{t: "b", b: string, n: int, l: list<int>} */
                    function getRow(): array {
                        return ["t" => "a", "a" => 1, "n" => 0, "l" => []];
                    }

                    /** @param list<int> $list */
                    function f(array $list): string {
                        $row = getRow();
                        foreach ($list as $i) {
                            $row["l"][] = $i;
                        }
                        return $row["t"] === "b" ? $row["b"] : (string) $row["a"];
                    }
                    PHP,
            ],
            'counterInOneOfSeveralShapesKeepsThemApart' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array{t: "a", a: int, n: int, l: list<int>}|array{t: "b", b: string, n: int, l: list<int>} */
                    function getRow(): array {
                        return ["t" => "a", "a" => 1, "n" => 0, "l" => []];
                    }

                    /** @param list<int> $list */
                    function f(array $list): string {
                        $row = getRow();
                        $row["n"] = 0;
                        foreach ($list as $_) {
                            $row["n"]++;
                            if ($row["n"] > 100) {
                                break;
                            }
                        }
                        return $row["t"] === "b" ? $row["b"] : (string) $row["a"];
                    }
                    PHP,
            ],
            'foreachLinkedListBuiltByNestingIsWidened' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): string {
                        $node = null;
                        foreach ($names as $name) {
                            $node = ["name" => $name, "next" => $node];
                        }
                        if ($node !== null && $node["next"] !== null && $node["next"]["next"] !== null) {
                            return $node["next"]["next"]["name"];
                        }
                        return "";
                    }',
            ],
            'foreachLinkedListWithAPayloadKeepsThePayloadType' => [
                'code' => '<?php
                    /** @param list<int> $ids */
                    function f(array $ids): int {
                        $node = null;
                        foreach ($ids as $id) {
                            $node = ["data" => ["k" => $id], "next" => $node];
                        }
                        if ($node !== null && $node["next"] !== null && $node["next"]["next"] !== null) {
                            $k = $node["next"]["next"]["data"]["k"];
                            /** @psalm-check-type-exact $k = int */;
                            return $k;
                        }
                        return 0;
                    }',
            ],
            'foreachTreeNestedPastTheAnalysedDepthTakesTheTypesOfTheLaterNodes' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function h(array $names): string {
                        $tree = ["children" => [], "name" => ""];
                        foreach ($names as $name) {
                            $tree = ["children" => [$tree], "name" => $name];
                        }
                        $t4 = $tree["children"][0]["children"][0]["children"][0]["children"][0] ?? null;
                        /** @psalm-check-type-exact $t4 = array{children: array<array-key, mixed>, name: string}|null */;
                        if ($t4 !== null && $t4["name"] !== "") {
                            return $t4["name"];
                        }
                        return "";
                    }',
            ],
            'foreachLinkedListNestedPastTheAnalysedDepthTakesTheTypesOfTheLaterNodes' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function h(array $names): string {
                        $node = ["name" => "", "next" => null];
                        foreach ($names as $name) {
                            $node = ["name" => $name, "next" => $node];
                        }
                        $n4 = $node["next"]["next"]["next"]["next"] ?? null;
                        /** @psalm-check-type-exact $n4 = array{name: string, next: array<array-key, mixed>|null}|null */;
                        if ($n4 !== null && $n4["name"] !== "") {
                            return $n4["name"];
                        }
                        return "";
                    }',
            ],
            'foreachListNodesNestedPastTheAnalysedDepthTakeTheTypesOfTheLaterNodes' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function h(array $names): void {
                        $node = ["", null];
                        foreach ($names as $name) {
                            $node = [$name, $node];
                        }
                        $n4 = $node[1][1][1][1] ?? null;
                        /** @psalm-check-type-exact $n4 = list{string, array<array-key, mixed>|null}|null */;
                    }',
            ],
            'foreachNodesOfTwoShapesNestedPastTheAnalysedDepthTakeTheKeysOfBoth' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function h(array $names): void {
                        $node = ["name" => "", "next" => null];
                        foreach ($names as $i => $name) {
                            $node = $i % 2
                                ? ["name" => $name, "next" => $node]
                                : ["name" => $name, "next" => $node, "odd" => true];
                        }
                        $n4 = $node["next"]["next"]["next"]["next"] ?? null;
                        /** @psalm-check-type-exact $n4 = array{name: string, next: array<array-key, mixed>|null, odd?: true}|null */;
                    }',
            ],
            'foreachListNodesOfADifferentSizeThanTheStartNestedPastTheAnalysedDepth' => [
                'code' => '<?php
                    /** @param list<string> $xs */
                    function c(array $xs): string {
                        $node = [null];
                        foreach ($xs as $x) {
                            $node = [$node, $x];
                        }
                        $n4 = $node[0][0][0][0] ?? null;
                        /** @psalm-check-type-exact $n4 = list{0: array<array-key, mixed>|null, 1?: string}|null */;
                        if ($n4 !== null && isset($n4[1])) {
                            return $n4[1];
                        }
                        return "";
                    }',
            ],
            'foreachNodesStartingFromAUnionOfShapesNestedPastTheAnalysedDepth' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function u(array $names, bool $b): string {
                        $node = $b ? ["name" => "", "next" => null] : ["next" => ["id" => 1], "id" => 2];
                        foreach ($names as $name) {
                            $node = ["name" => $name, "next" => $node];
                        }
                        $n4 = $node["next"]["next"]["next"]["next"] ?? null;
                        /** @psalm-check-type-exact $n4 = array{id?: int, name?: string, next?: array<array-key, mixed>|null}|null */;
                        if (is_array($n4) && isset($n4["name"]) && $n4["name"] !== "") {
                            return $n4["name"];
                        }
                        return "";
                    }',
            ],
            'foreachShapeReplacedByOneOfTheSameDepthIsNotWidened' => [
                'code' => '<?php
                    /** @param list<string> $a */
                    function f(array $a): void {
                        $x = null;
                        foreach ($a as $v) {
                            $x = ["k" => $v];
                        }
                        /** @psalm-check-type-exact $x = array{k: string}|null */;
                    }',
            ],
            'foreachListOfListsFilledFromAnEmptyListIsNotWidened' => [
                'code' => '<?php
                    /** @param list<array{0: string, 1: list<int>, 2?: bool}> $tokens */
                    function f(array $tokens): void {
                        $items = [];
                        $item = [];
                        $depth = 0;
                        foreach ($tokens as $token) {
                            if ($token[0] === "(") {
                                $depth++;
                            } elseif ($token[0] === "," && $depth === 0) {
                                $items[] = $item;
                                $item = [];
                                continue;
                            }
                            $item[] = $token;
                        }
                        $items[] = $item;
                        /** @psalm-check-type-exact $items = non-empty-list<list<array{0: string, 1: list<int>, 2?: bool}>> */;
                    }',
            ],
            'foreachInTheScopeOfAValueOfARecursiveTypeAlias' => [
                'code' => '<?php
                    /** @psalm-type Tree = array{value: int, children: list<Tree>} */
                    final class Forest {
                        /** @param Tree $tree */
                        public static function sum(array $tree): int {
                            $sum = $tree["value"];
                            foreach ($tree["children"] as $child) {
                                $sum += self::sum($child);
                            }
                            return $sum;
                        }
                    }',
            ],
            'foreachNestingAValueOfARecursiveTypeAliasKeepsItsType' => [
                'code' => '<?php
                    /** @psalm-type Tree = array{value: int, children: list<Tree>} */
                    final class Forest {
                        /**
                         * @param Tree $tree
                         * @param list<int> $values
                         * @return Tree
                         */
                        public static function wrap(array $tree, array $values): array {
                            foreach ($values as $value) {
                                $tree = ["value" => $value, "children" => [$tree]];
                            }
                            return $tree;
                        }
                    }',
            ],
            'foreachNestingAShapeHoldingAValueOfARecursiveTypeAlias' => [
                'code' => '<?php
                    /** @psalm-type Tree = array{value: int, children: list<Tree>} */
                    final class Forest {
                        /**
                         * @param Tree $tree
                         * @param list<string> $names
                         */
                        public static function name(array $tree, array $names): string {
                            $node = ["tree" => $tree, "name" => "", "next" => null];
                            foreach ($names as $name) {
                                $node = ["tree" => $tree, "name" => $name, "next" => $node];
                            }
                            $value = $node["tree"]["value"];
                            /** @psalm-check-type-exact $value = int */;
                            return $node["name"];
                        }
                    }',
            ],
            'foreachCounterIncrementedFromACoalesceIsNotAUnionOfLiterals' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words): ?int {
                        $c = null;
                        foreach ($words as $_) {
                            $c = ($c ?? 0) + 1;
                        }
                        /** @psalm-check-type-exact $c = int<1, max>|null */;
                        return $c;
                    }',
            ],
            'foreachCounterIncrementedFromACoalesceOnTheRightIsNotAUnionOfLiterals' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words): ?int {
                        $c = null;
                        foreach ($words as $_) {
                            $c = 1 + ($c ?? 0);
                        }
                        /** @psalm-check-type-exact $c = int<1, max>|null */;
                        return $c;
                    }',
            ],
            'foreachCountersInArrayValuesIncrementedFromACoalesceAreNotUnionsOfLiterals' => [
                'code' => '<?php
                    /**
                     * @param list<string> $words
                     * @return array<string, int>
                     */
                    function f(array $words): array {
                        $counts = [];
                        foreach ($words as $word) {
                            $counts[$word] = ($counts[$word] ?? 0) + 1;
                        }
                        /** @psalm-check-type-exact $counts = array<string, int<1, max>> */;
                        return $counts;
                    }',
            ],
            'foreachCounterIncrementedFromATernaryIsNotAUnionOfLiterals' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words): ?int {
                        $c = null;
                        foreach ($words as $_) {
                            $c = ($c === null ? 0 : $c) + 1;
                        }
                        /** @psalm-check-type-exact $c = int<1, max>|null */;
                        return $c;
                    }',
            ],
            'foreachCounterIncrementedFromAMatchIsNotAUnionOfLiterals' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words): ?int {
                        $c = null;
                        foreach ($words as $_) {
                            $c = (match (true) {
                                $c === null => 0,
                                default => $c,
                            }) + 1;
                        }
                        /** @psalm-check-type-exact $c = int<1, max>|null */;
                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'foreachCounterIncrementedFromACallIsNotAUnionOfLiterals' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words): int {
                        $c = 0;
                        foreach ($words as $_) {
                            $c = max($c, 0) + 1;
                        }
                        /** @psalm-check-type-exact $c = int<0, max> */;
                        return $c;
                    }',
            ],
            'foreachCounterInAPropertyIncrementedFromACoalesceIsNotAUnionOfLiterals' => [
                'code' => '<?php
                    final class A {
                        public ?int $c = null;

                        /** @param list<string> $words */
                        public function f(array $words): void {
                            $this->c = null;
                            foreach ($words as $_) {
                                $this->c = ($this->c ?? 0) + 1;
                            }
                            /** @psalm-check-type-exact $this->c = int<1, max>|null */;
                        }
                    }',
            ],
            'foreachLiteralsNotComputedFromWhatTheLoopChangesAreStillAdded' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words): void {
                        $fixed = ["a" => 1];
                        foreach ($words as $word) {
                            $a = (rand(0, 1) ? 2 : 3) + 1;
                            /** @psalm-check-type-exact $a = 3|4 */;
                            $b = ($fixed[$word] ?? 5) + 1;
                            /** @psalm-check-type-exact $b = 2|6 */;
                        }
                    }',
            ],
            'foreachLiteralsSelectedByWhatTheLoopChangesAreStillAdded' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words): void {
                        $flag = false;
                        foreach ($words as $word) {
                            $a = ($flag ? 2 : 3) + 1;
                            /** @psalm-check-type-exact $a = 3|4 */;
                            $b = match (true) {
                                $flag => 1,
                                default => 2,
                            } + 1;
                            /** @psalm-check-type-exact $b = 2|3 */;
                            $flag = $word === "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'foreachLiteralsComputedFromAVariableTheLoopDoesNotAssignAreStillAdded' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words, bool $flag): void {
                        foreach ($words as $_) {
                            $a = (int) $flag + 1;
                            /** @psalm-check-type-exact $a = 1|2 */;
                        }
                    }',
            ],
            'foreachPowerOfAnExponentTheLoopChangesIsAFloatForANegativeLiteral' => [
                'code' => '<?php
                    /** @param list<string> $words */
                    function f(array $words): void {
                        $exponent = null;
                        foreach ($words as $_) {
                            $a = 2 ** ($exponent ?? -1);
                            /** @psalm-check-type-exact $a = float|int<1, max> */;
                            $exponent = 1;
                        }
                    }',
            ],
            'mixedIteratedByForeachIsNonEmptyInTheBodyAndMixedAfterIt' => [
                'code' => '<?php
                    function getMixed(): mixed {
                        return [];
                    }

                    $m = getMixed();
                    $in_body = null;
                    foreach ($m as $_val) {
                        $in_body = $m;
                    }

                    $after = $m;',
                'assertions' => [
                    '$in_body===' => 'non-empty-mixed|null',
                    '$after===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'PossiblyNullIterator', 'PossiblyInvalidIterator', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'narrowedMixedAssignedInALoopKeepsTheTypeBeforeTheLoop' => [
                'code' => '<?php
                    function label(array $items): string {
                        $label = null;
                        foreach ($items as $item) {
                            $label = $item ?: "untitled";
                        }
                        /** @psalm-check-type-exact $label = "untitled"|non-empty-mixed|null */;

                        if (!$label) {
                            return "no items";
                        }

                        return "found";
                    }

                    function forLoop(mixed $value, int $count): void {
                        $label = null;
                        for ($i = 0; $i < $count; ++$i) {
                            $label = $value ?: "untitled";
                        }
                        /** @psalm-check-type-exact $label = "untitled"|non-empty-mixed|null */;
                    }

                    function whileLoop(mixed $value, int $count): void {
                        $label = null;
                        while ($count-- > 0) {
                            $label = $value ?: "untitled";
                        }
                        /** @psalm-check-type-exact $label = "untitled"|non-empty-mixed|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'propertyOfMixedTypeIteratedByForeachIsMixedAfterIt' => [
                'code' => '<?php
                    final class Holder {
                        public mixed $items = null;

                        public function check(): void {
                            foreach ($this->items as $_item) {
                            }

                            if (empty($this->items)) {
                                echo 1;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixedIteratedByForeachMayStillBeEmptyAfterIt' => [
                'code' => '<?php
                    function check(mixed $vals): void {
                        foreach ($vals as $_val) {
                        }

                        if ($vals) {
                            throw new Exception("asdf");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aConditionalWriteOfAMixedValueInAForeachByReferenceKeepsTheKey' => [
                'code' => '<?php
                    /** @param list<string> $labels */
                    function assigned(array $labels, mixed $value): void {
                        $rows = [];

                        foreach ($labels as $l) {
                            $rows[] = ["label" => $l];
                        }

                        foreach ($rows as &$row) {
                            if (rand(0, 1)) {
                                $row["extra"] = $value;
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{extra?: mixed, label: string}> */
                        echo count($rows);
                    }

                    /** @param list<string> $labels */
                    function nested(array $labels, mixed $value): void {
                        $rows = [];

                        foreach ($labels as $l) {
                            $rows[] = ["label" => $l];
                        }

                        foreach ($rows as &$row) {
                            if (rand(0, 1)) {
                                $row["extra"]["x"] = $value;
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{extra?: array{x: mixed}, label: string}> */
                        echo count($rows);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'aTestedKeyTheItemsDoNotHaveIsNotAddedToThemWhateverItsTypeOrTheItems' => [
                'code' => '<?php
                    /** @param list<string> $labels */
                    function stringKey(array $labels): void {
                        $rows = [];

                        foreach ($labels as $l) {
                            $rows[] = ["label" => $l, "value" => ""];
                        }

                        foreach ($rows as &$row) {
                            /** @psalm-suppress InvalidArrayOffset */
                            if (isset($row["name"]) && is_string($row["name"])) {
                                $row["value"] = "y";
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{label: string, value: "y"|""}> */
                        echo count($rows);
                    }

                    /** @param list<array{label: string, value: ""}|null> $rows */
                    function nullableItems(array $rows): void {
                        foreach ($rows as &$row) {
                            /** @psalm-suppress InvalidArrayOffset */
                            if ($row !== null && isset($row["name"])) {
                                $row["value"] = "y";
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{label: string, value: "y"|""}|null> */
                        echo count($rows);
                    }

                    /** @param list<array{label: string, value: ""}> $rows */
                    function byValueCall(array $rows): void {
                        foreach ($rows as &$row) {
                            /** @psalm-suppress InvalidArrayOffset */
                            if (isset($row["name"]) && strlen($row["name"]) > 1) {
                                $row["value"] = "y";
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{label: string, value: "y"|""}> */
                        echo count($rows);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'aKeyPassedByReferenceThroughANamedArgumentCountsAsWrittenInAForeachByReference' => [
                'code' => '<?php
                    function setNamed(int $a = 0, mixed &$out = null): void {
                        echo $a;
                        $out = 1;
                    }

                    /** @param list<array{label: string}> $rows */
                    function namedArg(array $rows): void {
                        foreach ($rows as &$row) {
                            if (rand(0, 1)) {
                                setNamed(out: $row["extra"]);
                            }
                        }

                        unset($row);

                        if ($rows) {
                            echo $rows[0]["extra"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedArrayOffset', 'MixedArgument'],
                'php_version' => '8.1',
            ],
            'aKeyPassedByReferenceOrAReassignedItemCountsAsWrittenInAForeachByReference' => [
                'code' => '<?php
                    /** @param list<array{label: string}> $rows */
                    function passedByReference(array $rows): void {
                        foreach ($rows as &$row) {
                            preg_match("/a/", "a", $row["match"]);
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{label: string, match: array<array-key, string>}> */
                        echo count($rows);
                    }

                    /** @param list<array{label: string}> $rows */
                    function reassigned(array $rows): void {
                        foreach ($rows as &$row) {
                            if (rand(0, 1)) {
                                $row = ["label" => "a", "extra" => 1];
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{extra: 1, label: \'a\'}|array{label: string}> */
                        echo count($rows);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'aKeyTestedInAnItemThatANestedForeachByReferenceIteratesIsNotAddedToIt' => [
                'code' => '<?php
                    /**
                     * @param list<array{label: string}> $rows
                     * @return list<array{label: string}>
                     */
                    function trimAll(array $rows): array {
                        foreach ($rows as &$row) {
                            /** @psalm-suppress InvalidArrayOffset */
                            if (isset($row["extra"])) {
                                continue;
                            }
                            foreach ($row as &$cell) {
                                $cell = trim($cell);
                            }
                            unset($cell);
                        }

                        unset($row);

                        return $rows;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedAssignment'],
            ],
            'aKeyDestructuredIntoCountsAsWrittenInAForeachByReference' => [
                'code' => '<?php
                    /** @param list<array{label: string}> $rows */
                    function f(array $rows): void {
                        foreach ($rows as &$row) {
                            if (rand(0, 1)) {
                                [$row["extra"]] = [1];
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{extra?: 1, label: string}> */
                        echo count($rows);
                    }',
            ],
            'issetOfAKeyTheItemsDoNotHaveInAForeachByReferenceDoesNotAddItToThem' => [
                'code' => '<?php
                    /** @param list<string> $labels */
                    function tested(array $labels): void {
                        $rows = [];

                        foreach ($labels as $l) {
                            $rows[] = ["label" => $l, "value" => ""];
                        }

                        foreach ($rows as &$row) {
                            /** @psalm-suppress InvalidArrayOffset */
                            if (isset($row["name"])) {
                                $row["value"] = "y";
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{label: string, value: "y"|""}> */
                        echo count($rows);
                    }

                    /** @param list<string> $labels */
                    function assigned(array $labels): void {
                        $rows = [];

                        foreach ($labels as $l) {
                            $rows[] = ["label" => $l];
                        }

                        foreach ($rows as &$row) {
                            if (rand(0, 1)) {
                                $row["extra"] = 1;
                            }
                        }

                        unset($row);

                        /** @psalm-check-type-exact $rows = list<array{extra?: 1, label: string}> */
                        echo count($rows);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachOverTraversableInterfaceOfSelf' => [
                'code' => '<?php
                    /** @extends Traversable<self, self> */
                    interface Tr extends Traversable {
                        public function value(): int;
                    }

                    function f(Tr $t): int {
                        foreach ($t as $k => $v) {
                            return $k->value() + $v->value();
                        }
                        return 0;
                    }',
            ],
            'foreachOverTraversableInterfaceOfStatic' => [
                'code' => '<?php
                    /** @extends Traversable<int, static> */
                    interface Tr extends Traversable {}

                    interface SubTr extends Tr {
                        public function value(): int;
                    }

                    function f(SubTr $t): int {
                        foreach ($t as $v) {
                            return $v->value();
                        }
                        return 0;
                    }',
            ],
            'foreachOverListKeepsTheEmptyStringOfAnEmptyOrNumericString' => [
                'code' => '<?php
                    /** @var list<array{foo: ""|numeric-string}> $rows */
                    $rows = [];
                    $row = ["foo" => "1"];
                    foreach ($rows as $row) {
                        if ("" === $row["foo"]) {
                            throw new Exception("empty");
                        }
                    }

                    /** @var non-empty-list<""|numeric-string> $values */
                    $values = ["1"];
                    $value = "1";
                    foreach ($values as $value) {
                    }',
                'assertions' => [
                    '$row===' => "array{foo: numeric-string}",
                    '$value===' => "''|numeric-string",
                ],
            ],
            'postDecrementInTheConditionOfAnIfThatBreaksOverAConcreteArray' => [
                'code' => '<?php
                    $count = 3;
                    $a = [0, 1, 2, 3, 4, 5];

                    foreach ($a as $_) {
                        if ($count-- === 0) {
                            break;
                        }
                    }',
            ],
            'postDecrementInTheConditionOfAnIfThatBreaks' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function f(array $items): void {
                        $count = 3;

                        foreach ($items as $_) {
                            if ($count-- === 0) {
                                break;
                            }
                        }
                    }',
            ],
            'assignmentInTheConditionOfAnIfThatBreaks' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function f(array $items): int {
                        foreach ($items as $_) {
                            if (($found = rand(0, 3)) === 0) {
                                break;
                            }

                            /** @psalm-check-type-exact $found = int<1, 3> */;
                        }

                        return 1;
                    }',
            ],
            'foreachOverNullableOrFalsableMayNotRun' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<int>|null $nullable */
                    $nullable = null;
                    $nullableEmpty = true;
                    foreach ($nullable as $_) {
                        $nullableEmpty = false;
                    }

                    /** @var array<int>|false $falsable */
                    $falsable = false;
                    $falsableEmpty = true;
                    foreach ($falsable as $_) {
                        $falsableEmpty = false;
                    }

                    /** @var non-empty-array<int> $nonEmpty */
                    $nonEmpty = [1];
                    $nonEmptyEmpty = true;
                    foreach ($nonEmpty as $_) {
                        $nonEmptyEmpty = false;
                    }
                    PHP,
                'assertions' => [
                    '$nullableEmpty===' => 'bool',
                    '$falsableEmpty===' => 'bool',
                    '$nonEmptyEmpty===' => 'false',
                    '$nullable===' => 'array<array-key, int>|null',
                    '$falsable===' => 'array<array-key, int>|false',
                ],
                'ignored_issues' => ['PossiblyNullIterator', 'PossiblyFalseIterator'],
            ],
            'foreachOverAClassStringMapReturnedByAMethodWithATemplateOfTheSameName' => [
                'code' => <<<'PHP'
                    <?php
                    interface MappingAttribute {}

                    /** @template T of MappingAttribute */
                    final class RepeatableAttributeCollection {}

                    final class AttributeReader {
                        /**
                         * @return class-string-map<T, T|RepeatableAttributeCollection<T>>
                         *
                         * @template T of MappingAttribute
                         */
                        public function read(): array {
                            return [];
                        }
                    }

                    function iterate(AttributeReader $reader): void {
                        foreach ($reader->read() as $class => $attribute) {
                            /** @psalm-check-type-exact $class = class-string<MappingAttribute> */
                            /** @psalm-check-type-exact $attribute = MappingAttribute|RepeatableAttributeCollection<MappingAttribute> */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachOverAClassStringMapReturnedByAStaticMethodWithATemplateOfTheSameName' => [
                'code' => <<<'PHP'
                    <?php
                    interface MappingAttribute {}

                    /** @template T of MappingAttribute */
                    final class RepeatableAttributeCollection {}

                    final class AttributeReader {
                        /**
                         * @return class-string-map<T, T|RepeatableAttributeCollection<T>>
                         *
                         * @template T of MappingAttribute
                         */
                        public static function read(): array {
                            return [];
                        }
                    }

                    function iterate(): void {
                        foreach (AttributeReader::read() as $class => $attribute) {
                            /** @psalm-check-type-exact $class = class-string<MappingAttribute> */
                            /** @psalm-check-type-exact $attribute = MappingAttribute|RepeatableAttributeCollection<MappingAttribute> */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachSourceIsEvaluatedBeforeTheValueIsAssigned' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, list<int>> $rows */
                    function values(array $rows, string $row): void {
                        foreach ($rows[$row] as $key => $row) {
                            echo $key, $row;
                        }
                    }

                    /** @param array<string, array<string, int>> $data */
                    function keys(array $data, string $name): void {
                        foreach ($data[$name] as $name => $value) {
                            echo $name, $value;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachOverAClassStringMap' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {}

                    /**
                     * @param class-string-map<T of Foo, T> $map
                     * @param class-string-map<U, U> $unbounded
                     * @param class-string-map<V of Foo, list<V>> $lists
                     */
                    function iterate(array $map, array $unbounded, array $lists): void {
                        foreach ($map as $class => $instance) {
                            /** @psalm-check-type-exact $class = class-string<Foo> */
                            /** @psalm-check-type-exact $instance = Foo */
                        }

                        foreach ($unbounded as $class => $instance) {
                            /** @psalm-check-type-exact $class = class-string */
                            /** @psalm-check-type-exact $instance = object */
                        }

                        foreach ($lists as $list) {
                            /** @psalm-check-type-exact $list = list<Foo> */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachKeyOverwritesTheValueOfTheSameName' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, list<int>> $devices */
                    function keys(array $devices): array {
                        $result = [];

                        foreach ($devices as $device => $device) {
                            /** @psalm-check-type-exact $device = string */
                            $result[$device] = 'hello world';
                        }

                        return $result;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'iteratorCurrentNullIsNotPartOfTheForeachValueType' => [
                'code' => '<?php
                    class Foo {
                        public function bar(): void {}
                    }

                    /**
                     * @implements Iterator<int, Foo>
                     */
                    class FooIterator implements Iterator {
                        /** @var list<Foo> */
                        private array $items = [];
                        private int $position = 0;

                        public function current(): ?Foo {
                            return $this->items[$this->position] ?? null;
                        }

                        public function next(): void {
                            $this->position++;
                        }

                        public function key(): ?int {
                            return $this->valid() ? $this->position : null;
                        }

                        public function valid(): bool {
                            return $this->position < count($this->items);
                        }

                        public function rewind(): void {
                            $this->position = 0;
                        }
                    }

                    function f(FooIterator $iterator): void {
                        foreach ($iterator as $key => $foo) {
                            echo $key + 1;
                            $foo->bar();
                        }
                    }',
            ],
            'variableAssignedInBothOperandsOfAnOrConditionIsDefinedInTheLoopBody' => [
                'code' => '<?php
                    interface Container {
                        public function fileExists(string $file): bool;
                    }

                    /** @param list<array{path: string}> $bundles */
                    function collect(Container $container, array $bundles, string $suffix): array {
                        $files = [];

                        foreach ($bundles as $bundle) {
                            if ($container->fileExists($file = $bundle["path"] . "/Resources" . $suffix)
                                || $container->fileExists($file = $bundle["path"] . $suffix)
                            ) {
                                $files[] = $file;
                                echo $file;
                            }
                        }

                        return $files;
                    }',
                'assertions' => [],
            ],
            'variableAssignedInTheLeftOperandOfAnOrConditionIsDefinedInTheLoopBody' => [
                'code' => '<?php
                    /**
                     * @param list<string> $names
                     * @return array<string, string>
                     */
                    function lower(ReflectionClass $class, array $names): array {
                        $properties = [];

                        foreach ($names as $name) {
                            if (!$name) {
                                continue;
                            }

                            if ($class->hasProperty($lowerCased = lcfirst($name))
                                || (!$class->hasProperty($name) && !preg_match("/^[A-Z]{2,}/", $name))
                            ) {
                                $name = $lowerCased;
                            }

                            $properties[$name] = $name;
                        }

                        return $properties;
                    }',
                'assertions' => [],
            ],
            'variableAssignedInTheKeyOfAnArrayItemIsDefinedAsItsValueInALoop' => [
                'code' => '<?php
                    /** @param list<object> $nodes */
                    function roots(array $nodes): array {
                        $roots = [];

                        foreach ($nodes as $node) {
                            $roots[spl_object_id($root = $node)] = $root;
                        }

                        return $roots;
                    }',
                'assertions' => [],
            ],
            'foreachByReferenceWritesIntoTheItemsOfTheArray' => [
                'code' => '<?php
                    $values = ["key" => ""];
                    foreach ($values as &$value) {
                        $value = (string) rand(0, 1);
                    }
                    unset($value);

                    $rows = [["name" => ""]];
                    foreach ($rows as &$row) {
                        $row["name"] = (string) rand(0, 1);
                    }
                    unset($row);

                    /** @var array<string, int> */
                    $counts = [];
                    foreach ($counts as &$count) {
                        $count = "many";
                        break;
                    }
                    unset($count);',
                'assertions' => [
                    '$values===' => "array{key: '0'|'1'}",
                    '$rows===' => "list{array{name: '0'|'1'}}",
                    '$counts===' => "array<string, 'many'|int>",
                ],
            ],
            'foreachByReferenceWritesWhatTheValueVariableHoldsWhereTheLoopIsBrokenOutOf' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $counts = [];
                    foreach ($counts as &$count) {
                        if (rand(0, 1)) {
                            $count = "many";
                            break;
                        }
                    }
                    unset($count);',
                'assertions' => [
                    '$counts===' => "array<string, 'many'|int>",
                ],
            ],
            'foreachByReferenceWritesWhatTheValueVariableHoldsWhereAJumpToAnEnclosingLoopLeavesIt' => [
                'code' => '<?php
                    /** @param list<int> $twoLoops */
                    function twoLoops(array $twoLoops): void {
                        foreach ([1, 2] as $_) {
                            foreach ($twoLoops as &$item) {
                                if (rand(0, 1)) {
                                    $item = "x";
                                    break 2;
                                }
                            }
                            unset($item);
                        }
                        /** @psalm-check-type-exact $twoLoops = list<"x"|int> */;
                    }

                    /** @param list<int> $loopInACase */
                    function loopInACase(int $n, array $loopInACase): void {
                        switch ($n) {
                            case 1:
                                foreach ($loopInACase as &$item) {
                                    if (rand(0, 1)) {
                                        $item = "x";
                                        break 2;
                                    }
                                }
                                unset($item);
                        }
                        /** @psalm-check-type-exact $loopInACase = list<"x"|int> */;
                    }

                    /** @param list<int> $loopAroundTheOneWithTheBreak */
                    function loopAroundTheOneWithTheBreak(array $loopAroundTheOneWithTheBreak): void {
                        foreach ([1, 2] as $_) {
                            foreach ($loopAroundTheOneWithTheBreak as &$item) {
                                foreach ([1, 2] as $_) {
                                    if (rand(0, 1)) {
                                        $item = "x";
                                        break 3;
                                    }
                                }
                            }
                            unset($item);
                        }
                        /** @psalm-check-type-exact $loopAroundTheOneWithTheBreak = list<"x"|int> */;
                    }

                    /** @param list<int> $continueTwo */
                    function continueTwo(array $continueTwo): void {
                        foreach ([1, 2] as $_) {
                            foreach ($continueTwo as &$item) {
                                if (rand(0, 1)) {
                                    $item = "x";
                                    continue 2;
                                }
                            }
                            unset($item);
                        }
                        /** @psalm-check-type-exact $continueTwo = list<"x"|int> */;
                    }',
            ],
            'foreachByReferenceOverAnItemWritesIntoTheArrayHoldingIt' => [
                'code' => '<?php
                    /** @return array{items: list<array{price: int, total: int}>} */
                    function addTotals(int $price): array {
                        $order = ["items" => [["price" => $price]]];
                        foreach ($order["items"] as &$item) {
                            $item["total"] = $item["price"] * 2;
                        }
                        unset($item);
                        return $order;
                    }',
            ],
            'foreachByReferenceOverAnItemWritesIntoEveryArrayHoldingIt' => [
                'code' => '<?php
                    /** @param array{a: array{b: list<string>, c: string}, d: string} $rows */
                    function threeLevels(array $rows): void {
                        foreach ($rows["a"]["b"] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: array{b: list<1>, c: string}, d: string} */;
                    }

                    /** @param array{a: list<list<string>>} $rows */
                    function nestedForeach(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            foreach ($row as &$value) {
                                $value = 1;
                            }
                            unset($value);
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<list<1>>} */;
                    }

                    /** @param list<array{items: list<string>}> $rows */
                    function nestedForeachOverAnItem(array $rows): void {
                        foreach ($rows as &$row) {
                            foreach ($row["items"] as &$value) {
                                $value = 1;
                            }
                            unset($value);
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = list<array{items: list<1>}> */;
                    }',
            ],
            'foreachByReferenceOverAnItemKeepsTheOldTypeOfWhatItMayNotWrite' => [
                'code' => '<?php
                    /** @param array{a: list<string>} $rows */
                    function leftEarly(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            $row = 1;
                            break;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<string|1>} */;
                    }

                    /** @param array{a: list<string>} $rows */
                    function writtenInABranch(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            if (rand(0, 1)) {
                                $row = 1;
                            }
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<string|1>} */;
                    }

                    /** @param array{a: list<string>, b: string} $rows */
                    function onlyRead(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            echo $row;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<string>, b: string} */;
                    }

                    function emptyItem(): void {
                        $rows = ["a" => [], "b" => ""];
                        foreach ($rows["a"] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: array<never, never>, b: ""} */;
                    }

                    /** @param array{a: list<string>, b: list<string>} $rows */
                    function arrayMayBeReplaced(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            $row = 1;
                            if (rand(0, 1)) {
                                $rows = [];
                            }
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array<never, never>|array{a: list<string|1>, b: list<string>} */;
                    }',
            ],
            'foreachByReferenceOverAnItemOfAnUnknownKeyWritesIntoTheArrayHoldingIt' => [
                'code' => '<?php
                    /** @param array<string, list<string>> $rows */
                    function variableKey(array $rows, string $key): void {
                        foreach ($rows[$key] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        $item = $rows[$key];
                        /** @psalm-check-type-exact $rows = array<string, list<string|1>> */;
                        /** @psalm-check-type-exact $item = list<1> */;
                    }

                    /** @param array<string, list<string>> $rows */
                    function literalKeyOfAMap(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array<string, list<string|1>> */;
                    }

                    /** @param array{meta: string, ...<string, list<string>>} $rows */
                    function literalKeyOfTheRestOfAShape(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{meta: string, ...<string, list<string|1>>} */;
                    }

                    /** @param list<list<string>> $rows */
                    function computedKey(array $rows): void {
                        foreach ($rows[rand(0, 5)] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = list<list<string|1>> */;
                    }

                    /** @param array{0: list<string>, 1: list<string>, meta: string, ...<string, int>} $rows */
                    function computedKeyOfAShape(array $rows): void {
                        foreach ($rows[rand(0, 1)] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{0: list<string|1>, 1: list<string|1>, meta: string, ...<string, int>} */;
                    }

                    /** @param array{0: list<string>, meta: string, ...<int, list<string>>} $rows */
                    function computedKeyOfTheRestOfAShape(array $rows): void {
                        foreach ($rows[rand(0, 5)] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{0: list<string|1>, meta: string, ...<int, list<string|1>>} */;
                    }

                    /** @param array{5: list<string>, a: list<string>} $rows */
                    function stringKeyOfAShape(array $rows, string $key): void {
                        foreach ($rows[$key] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        $item = $rows["a"];
                        $integerItem = $rows[5];
                        /** @psalm-check-type-exact $item = list<string|1> */;
                        /** @psalm-check-type-exact $integerItem = list<string|1> */;
                    }

                    /** @param list<list<array{items: list<string>}>> $rows */
                    function computedKeyBetweenOthers(array $rows, int $i): void {
                        foreach ($rows[$i][rand(0, 5)]["items"] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = list<list<array{items: list<string|1>}>> */;
                    }

                    /**
                     * @param array{a: list<string>, b: list<string>, c: int} $rows
                     * @param "a"|"b" $key
                     */
                    function severalKeys(array $rows, string $key): void {
                        foreach ($rows[$key] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<string|1>, b: list<string|1>, c: int} */;
                    }

                    /**
                     * @param array{a: list<string>, b: list<string>} $rows
                     * @param "a" $key
                     */
                    function keyChangedByTheLoop(array $rows, string $key): string {
                        foreach ($rows[$key] as &$row) {
                            $row = 1;
                            $key = "b";
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<string|1>, b: list<string>} */;
                        return $key;
                    }

                    /** @param array<string, array<string, string>> $rows */
                    function itemKnownUnderAnotherKey(array $rows, string $key): void {
                        $rows["a"] = ["b" => ""];
                        foreach ($rows[$key] as &$row) {
                            $row = "written";
                        }
                        unset($row);
                        $value = $rows["a"]["b"];
                        /** @psalm-check-type-exact $value = ""|"written" */;
                    }',
            ],
            'foreachByReferenceOverAnItemKeepsTheShapesHoldingItApart' => [
                'code' => '<?php
                    /**
                     * @param array{kind: "a", value: int, items: list<string>}
                     *     |array{kind: "b", value: string, items: list<string>} $rows
                     */
                    function literalKey(array $rows): int {
                        foreach ($rows["items"] as &$item) {
                            $item = 1;
                        }
                        unset($item);
                        if ($rows["kind"] === "a") {
                            /** @psalm-check-type-exact $rows = array{kind: "a", value: int, items: list<1>} */;
                            return $rows["value"];
                        }
                        return 0;
                    }

                    /**
                     * @param array{kind: "a", value: int, 0: list<string>, 1: list<string>}
                     *     |array{kind: "b", value: string, 0: list<string>, 1: list<string>} $rows
                     */
                    function computedKey(array $rows): int {
                        foreach ($rows[rand(0, 1)] as &$item) {
                            $item = 1;
                        }
                        unset($item);
                        return $rows["kind"] === "a" ? $rows["value"] : 0;
                    }

                    /**
                     * @param array{
                     *     row: array{kind: "a", value: int, items: list<string>}
                     *         |array{kind: "b", value: string, items: list<string>},
                     * } $rows
                     */
                    function heldInAnotherArray(array $rows): int {
                        foreach ($rows["row"]["items"] as &$item) {
                            $item = 1;
                        }
                        unset($item);
                        $row = $rows["row"];
                        return $row["kind"] === "a" ? $row["value"] : 0;
                    }

                    /** @param array{}|array{value: int, items: list<string>} $rows */
                    function besideTheEmptyArray(array $rows): int {
                        if (isset($rows["items"])) {
                            foreach ($rows["items"] as &$item) {
                                $item = 1;
                            }
                            unset($item);
                        }
                        return $rows === [] ? 0 : $rows["value"];
                    }

                    /**
                     * @param array{kind: "a", value: int, items: list<string>}
                     *     |array{kind: "b", value: string, items: list<string>} $rows
                     */
                    function possibleReference(array $rows): int {
                        $items = ["x"];
                        if (rand(0, 1)) {
                            $items = &$rows["items"];
                        }
                        $items[] = "written";
                        return $rows["kind"] === "a" ? $rows["value"] : 0;
                    }',
            ],
            'foreachByReferenceOverAnItemThatOnlyReadsKeepsTheArraysHoldingIt' => [
                'code' => '<?php
                    /**
                     * @param array{ids: list<int>, names: list<string>} $data
                     * @return array{ids: list<int>, names: list<string>}
                     */
                    function severalKeys(array $data): array {
                        foreach (["ids", "names"] as $key) {
                            foreach ($data[$key] as &$value) {
                                echo $value;
                            }
                            unset($value);
                        }
                        return $data;
                    }

                    /**
                     * @param array{kind: "a", items: list<int>}|array{kind: "b", items: list<string>} $rows
                     * @return array{kind: "a", items: list<int>}|array{kind: "b", items: list<string>}
                     */
                    function disjointShapes(array $rows): array {
                        foreach ($rows["items"] as &$item) {
                            echo $item;
                        }
                        unset($item);
                        return $rows;
                    }

                    final class A {
                        public int $count = 0;
                    }

                    final class B {
                        public int $count = 0;
                    }

                    /**
                     * @param array{a: list<A>, b: list<B>} $objects
                     * @param "a"|"b" $key
                     * @return array{a: list<A>, b: list<B>}
                     */
                    function propertyOfTheItem(array $objects, string $key): array {
                        foreach ($objects[$key] as &$object) {
                            $object->count = 1;
                        }
                        unset($object);
                        return $objects;
                    }',
            ],
            'foreachByReferenceOverAnItemWrittenIndirectlyWritesIntoTheArrayHoldingIt' => [
                'code' => '<?php
                    /** @param array{a: list<list<string>>} $rows */
                    function nestedForeach(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            foreach ($row as &$value) {
                                $value = 1;
                            }
                            unset($value);
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<list<1>>} */;
                    }

                    /** @param-out int $value */
                    function setToAnInt(mixed &$value): void {
                        $value = 1;
                    }

                    /** @param array{a: list<string>} $rows */
                    function argument(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            setToAnInt($row);
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<int>} */;
                    }

                    /** @param array{a: list<string>} $rows */
                    function reference(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            $reference = &$row;
                            $reference = 1;
                            unset($reference);
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<string|1>} */;
                    }

                    /** @param array{a: list<string>} $rows */
                    function destructuring(array $rows): void {
                        foreach ($rows["a"] as &$row) {
                            [$row] = [1];
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<1>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'foreachByReferenceOverAnItemKeepsTheListHoldingIt' => [
                'code' => '<?php
                    /**
                     * @param list<list<string>> $rows
                     * @return list<list<string>>
                     */
                    function trimSecond(array $rows): array {
                        foreach ($rows[1] as &$row) {
                            $row = trim($row);
                        }
                        unset($row);
                        return $rows;
                    }',
            ],
            'foreachByReferenceOverAnItemOfAPropertyWritesIntoTheProperty' => [
                'code' => '<?php
                    trait HasRows {
                        /** @var array{a: list<string|int>, b: int} */
                        private static array $traitRows = ["a" => [], "b" => 1];

                        public function ofATrait(): void {
                            self::$traitRows = ["a" => ["x"], "b" => 2];
                            foreach (self::$traitRows["a"] as &$row) {
                                $row = 1;
                            }
                            unset($row);
                            $rows = self::$traitRows;
                            /** @psalm-check-type-exact $rows = array{a: list{1}, b: 2} */;
                        }
                    }

                    final class A {
                        use HasRows;

                        /** @var array{a: list<string|int>, b: int} */
                        private array $rows = ["a" => [], "b" => 1];

                        /** @var array{a: list<string|int>, b: int} */
                        private static array $staticRows = ["a" => [], "b" => 1];

                        public function ofAnInstance(): void {
                            $this->rows = ["a" => ["x"], "b" => 2];
                            foreach ($this->rows["a"] as &$row) {
                                $row = 1;
                            }
                            unset($row);
                            $rows = $this->rows;
                            /** @psalm-check-type-exact $rows = array{a: list{1}, b: 2} */;
                        }

                        public function ofAClass(): void {
                            self::$staticRows = ["a" => ["x"], "b" => 2];
                            foreach (self::$staticRows["a"] as &$row) {
                                $row = 1;
                            }
                            unset($row);
                            $rows = self::$staticRows;
                            /** @psalm-check-type-exact $rows = array{a: list{1}, b: 2} */;
                        }
                    }',
            ],
            'foreachByReferenceOverAReferenceToAnItemWritesIntoTheArrayHoldingIt' => [
                'code' => '<?php
                    /** @param array{a: array{b: list<string>}} $rows */
                    function itemOfTheReference(array $rows): void {
                        $reference = &$rows["a"];
                        foreach ($reference["b"] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: array{b: list<1>}} */;
                    }

                    /** @param array{a: list<string>, b: string} $rows */
                    function possibleReferences(array $rows): void {
                        $toTheItem = ["x"];
                        $toTheArray = ["a" => ["x"], "b" => ""];
                        if (rand(0, 1)) {
                            $toTheItem = &$rows["a"];
                        }
                        if (rand(0, 1)) {
                            $toTheArray = &$rows;
                        }
                        foreach ($rows["a"] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: list<1>, b: string} */;
                        /** @psalm-check-type-exact $toTheItem = list<string|1> */;
                        /** @psalm-check-type-exact $toTheArray = array{a: list<string|1>, b: string} */;
                    }

                    /** @param array{a: array{b: list<string>}} $rows */
                    function reference(array $rows): void {
                        $reference = &$rows["a"]["b"];
                        foreach ($reference as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: array{b: list<1>}} */;
                    }',
            ],
            'foreachByReferenceOverAnItemOfAnObjectDoesNotChangeTheArrayHoldingTheObject' => [
                'code' => '<?php
                    /** @param array{a: ArrayObject<string, list<string>>} $rows */
                    function f(array $rows): void {
                        foreach ($rows["a"]["b"] as &$row) {
                            $row = 1;
                        }
                        unset($row);
                        /** @psalm-check-type-exact $rows = array{a: ArrayObject<string, list<string>>} */;
                    }',
            ],
            'foreachByReferenceDoesNotWriteWhatTheValueVariableHeldBefore' => [
                'code' => '<?php
                    /**
                     * @param list<int> $value
                     * @param array<string, array<string, string>> $groups
                     * @return array<string, array<string, string>>
                     */
                    function sortGroups(array $value, array $groups): array {
                        foreach ($groups as &$value) {
                            ksort($value);
                        }
                        unset($value);

                        return $groups;
                    }',
            ],
            'variableAssignedLaterInTheBodyHoldsWhatThePreviousIterationLeft' => [
                'code' => '<?php
                    /** @param list<int> $values */
                    function f(array $values): void {
                        $previousValues = [];
                        $continued = [];
                        foreach ($values as $value) {
                            $previousValues[] = $previous ?? null;
                            $continued[] = $skipped ?? null;
                            if ($value > 5) {
                                $skipped = "skipped";
                                continue;
                            }
                            $previous = $value;
                        }
                        /** @psalm-check-type-exact $previousValues = list<int<min, 5>|null> */;
                        /** @psalm-check-type-exact $continued = list<\'skipped\'|null> */;
                    }',
            ],
            'variableAssignedBeforeEveryBreakOfANonEmptyLoopInsideALoopIsDefinedAfterIt' => [
                'code' => '<?php
                    /** @param non-empty-list<string> $candidates */
                    function pick(array $candidates): void {
                        foreach ([1, 2] as $_) {
                            foreach ($candidates as $candidate) {
                                $picked = $candidate;
                                if ($picked !== "x") {
                                    break;
                                }
                            }
                            /** @psalm-check-type-exact $picked = string */;
                        }
                    }',
            ],
            'variablePossiblyUndefinedFromATryAssignedBeforeEveryBreakIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function mayThrow(): int {
                        return 1;
                    }

                    /** @param non-empty-list<string> $candidates */
                    function pick(array $candidates): void {
                        try {
                            $picked = mayThrow();
                        } catch (Exception $_) {
                        }
                        foreach ($candidates as $candidate) {
                            $picked = $candidate;
                            if ($candidate !== "x") {
                                break;
                            }
                        }
                        /** @psalm-check-type-exact $picked = string */;
                    }',
            ],
            'foreachDefinesAnItemFirstWrittenInATry' => [
                'code' => '<?php
                    /** @param list<array{k: string}> $rows */
                    function f(array $rows): void {
                        $items = [];
                        foreach ($rows as $row) {
                            try {
                                $items[$row["k"]]["t"] = random_int(0, 9);
                            } catch (Exception $_) {
                                echo "failed";
                            }
                            $items[$row["k"]]["y"] = 2;
                        }
                        $first = reset($items);
                        if ($first !== false) {
                            echo $first["y"];
                        }
                        foreach ($items as $item) {
                            echo $item["y"];
                        }
                    }',
            ],
            'superglobalReadInALoopIsDefinedAfterIt' => [
                'code' => '<?php
                    function f(): array {
                        foreach (["_GET", "_POST"] as $name) {
                            if (isset($GLOBALS[$name]) && is_array($GLOBALS[$name])) {
                                echo count($GLOBALS[$name]);
                            }
                        }

                        return array_keys($GLOBALS);
                    }',
            ],
            'offsetAssertedByEveryIterationOverALiteralListIsSetAfterIt' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            if (!isset($payload[$key]) || !is_string($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        $a = $payload["A"];
                        $b = $payload["B"];
                        /** @psalm-check-type-exact $a = string */;
                        /** @psalm-check-type-exact $b = string */;
                    }',
            ],
            'offsetAssertedBeforeAContinueOfEveryIterationOverALiteralListIsSetAfterIt' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            if (!isset($payload[$key]) || !is_string($payload[$key])) {
                                throw new Exception();
                            }
                            if (rand(0, 1)) {
                                continue;
                            }
                            echo "next";
                        }
                        $a = $payload["A"];
                        /** @psalm-check-type-exact $a = string */;
                    }',
            ],
            'offsetAssertedByEveryIterationOverTheKeysOfALiteralArrayIsSetAfterIt' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $payload */
                    function f(array $payload): void {
                        foreach (["A" => 1, 5 => 2] as $key => $_) {
                            if (!is_int($payload[$key] ?? null)) {
                                throw new Exception();
                            }
                        }
                        $a = $payload["A"];
                        $b = $payload[5];
                        /** @psalm-check-type-exact $a = int */;
                        /** @psalm-check-type-exact $b = int */;
                    }',
            ],
            'offsetAssertedWithAKeyPassedToCallsInEveryIterationOverALiteralListIsSetAfterIt' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            if (!array_key_exists($key, $payload) || !is_string($payload[$key])) {
                                throw new Exception(sprintf("bad %s", $key));
                            }
                        }
                        $a = $payload["A"];
                        /** @psalm-check-type-exact $a = string */;
                    }',
            ],
            'offsetKnownBeforeALoopOverALiteralListKeepsItsTypeAfterIt' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $payload */
                    function f(array $payload): void {
                        $payload["A"] = "x";
                        foreach (["A", "B"] as $key) {
                            if (!is_string($payload[$key] ?? null)) {
                                throw new Exception();
                            }
                        }
                        $a = $payload["A"];
                        /** @psalm-check-type-exact $a = "x" */;
                    }',
            ],
            'offsetAssertedByEveryIterationOverNumericStringsIsSetAtTheIntKeys' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $payload */
                    function f(array $payload): void {
                        foreach (["1", "2"] as $key) {
                            if (!isset($payload[$key]) || !is_string($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        $a = $payload[1];
                        /** @psalm-check-type-exact $a = string */;
                    }',
            ],
            'unknownVariableAfterExtractNarrowedByACallInALoop' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    /**
                     * @param list<string> $rows
                     * @param array<string, mixed> $vars
                     */
                    function render(array $rows, array $vars): void {
                        extract($vars);
                        foreach ($rows as $_row) {
                            takesInt($campaignid);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'variableDefinedByAByRefClosureUseInALoop' => [
                'code' => '<?php
                    /** @param list<int> $c */
                    function f(array $c): void {
                        foreach ($c as $_) {
                            $f = function () use (&$cu): void {
                                $cu = 1;
                            };
                            $f();
                        }
                    }',
            ],
            'switchVariableWithContinue' => [
                'code' => '<?php
                    foreach (["a", "b", "c"] as $letter) {
                        switch ($letter) {
                            case "b":
                                $foo = 1;
                                break;
                            case "c":
                                $foo = 2;
                                break;
                            default:
                                continue 2;
                        }

                        $moo = $foo;
                    }',
            ],
            'switchVariableWithContinueAndIfs' => [
                'code' => '<?php
                    foreach (["a", "b", "c"] as $letter) {
                        switch ($letter) {
                            case "a":
                                if (rand(0, 10) === 1) {
                                    continue 2;
                                }
                                $foo = 1;
                                break;
                            case "b":
                                if (rand(0, 10) === 1) {
                                    continue 2;
                                }
                                $foo = 2;
                                break;
                            default:
                                continue 2;
                        }

                        $moo = $foo;
                    }',
            ],
            'switchVariableWithFallthrough' => [
                'code' => '<?php
                    foreach (["a", "b", "c"] as $letter) {
                        switch ($letter) {
                            case "a":
                            case "b":
                                $foo = 2;
                                break;

                            default:
                                $foo = 3;
                                break;
                        }

                        $moo = $foo;
                    }',
                'assertions' => [
                    '$moo' => 'int',
                ],
            ],
            'switchVariableWithFallthroughStatement' => [
                'code' => '<?php
                    foreach (["a", "b", "c"] as $letter) {
                        switch ($letter) {
                            case "a":
                                $bar = 1;

                            case "b":
                                $foo = 2;
                                break;

                            default:
                                $foo = 3;
                                break;
                        }

                        $moo = $foo;
                    }',
                'assertions' => [
                    '$moo' => 'int',
                ],
            ],
            'secondLoopWithNotNullCheck' => [
                'code' => '<?php
                    /** @return void **/
                    function takesInt(int $i) {}

                    $a = null;

                    foreach ([1, 2, 3] as $i) {
                        if ($a !== null) takesInt($a);
                        $a = $i;
                    }',
            ],
            'secondLoopWithIntCheck' => [
                'code' => '<?php
                    /** @return void **/
                    function takesInt(int $i) {}

                    $a = null;

                    foreach ([1, 2, 3] as $i) {
                        if (is_int($a)) takesInt($a);
                        $a = $i;
                    }',
            ],
            'secondLoopWithIntCheckAndConditionalSet' => [
                'code' => '<?php
                    /** @return void **/
                    function takesInt(int $i) {}

                    $a = null;

                    foreach ([1, 2, 3] as $i) {
                        if (is_int($a)) takesInt($a);

                        if (rand(0, 1)) {
                            $a = $i;
                        }
                    }',
            ],
            'secondLoopWithIntCheckAndAssignmentsInIfAndElse' => [
                'code' => '<?php
                    /** @return void **/
                    function takesInt(int $i) {}

                    $a = null;

                    foreach ([1, 2, 3] as $i) {
                        if (is_int($a)) {
                            $a = 6;
                        } else {
                            $a = $i;
                        }
                    }',
            ],
            'secondLoopWithIntCheckAndLoopSet' => [
                'code' => '<?php
                    /** @return void **/
                    function takesInt(int $i) {}

                    $a = null;

                    foreach ([1, 2, 3] as $i) {
                        if (is_int($a)) takesInt($a);

                        while (rand(0, 1)) {
                            $a = $i;
                        }
                    }',
            ],
            'secondLoopWithReturnInElseif' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    class C extends A {}

                    $b = null;

                    foreach ([new A, new A] as $a) {
                        if ($a instanceof B) {

                        } elseif (!$a instanceof C) {
                            return "goodbye";
                        }

                        if ($b instanceof C) {
                            return "hello";
                        }

                        $b = $a;
                    }',
            ],
            'thirdLoopWithIntCheckAndLoopSet' => [
                'code' => '<?php
                    /** @return void **/
                    function takesInt(int $i) {}

                    $a = null;
                    $b = null;

                    foreach ([1, 2, 3] as $i) {
                        if ($b !== null) {
                            takesInt($b);
                        }

                        if ($a !== null) {
                            takesInt($a);
                            $b = $a;
                        }

                        $a = $i;
                    }',
            ],
            'issetOfVariableUnsetInPreviousForeachIteration' => [
                'code' => '<?php
                    class A {
                        public function noop(): void {
                            echo 1;
                        }
                    }

                    $a = new A();
                    foreach ([1, 2] as $_) {
                        if (isset($a)) {
                            $a->noop();
                        }
                        unset($a);
                    }',
            ],
            'unsetInLoop' => [
                'code' => '<?php
                    $a = null;

                    foreach ([1, 2, 3] as $i) {
                        $a = $i;
                        unset($i);
                    }',
            ],
            'assignInsideForeach' => [
                'code' => '<?php
                    $b = false;

                    foreach ([1, 2, 3, 4] as $a) {
                        if ($a === rand(0, 10)) {
                            $b = true;
                        }
                    }',
                'assertions' => [
                    '$b' => 'bool',
                ],
            ],
            'assignInsideForeachWithBreak' => [
                'code' => '<?php
                    $b = false;

                    foreach ([1, 2, 3, 4] as $a) {
                        if ($a === rand(0, 10)) {
                            $b = true;
                            break;
                        }
                    }',
                'assertions' => [
                    '$b' => 'bool',
                ],
            ],
            'nullCheckInsideForeachWithContinue' => [
                'code' => '<?php
                    class A {
                        /** @return array<A|null> */
                        public static function loadMultiple()
                        {
                            return [new A, null];
                        }

                        /** @return void */
                        public function barBar() {

                        }
                    }

                    foreach (A::loadMultiple() as $a) {
                        if ($a === null) {
                            continue;
                        }

                        $a->barBar();
                    }',
            ],
            'loopWithArrayKey' => [
                'code' => '<?php
                    /**
                     * @param array<array<int, array<string, string>>> $args
                     * @return array[]
                     */
                    function get_merged_dict(array $args) {
                        $merged = array();

                        foreach ($args as $group) {
                            foreach ($group as $key => $value) {
                                if (isset($merged[$key])) {
                                    $merged[$key] = array_merge($merged[$key], $value);
                                } else {
                                    $merged[$key] = $value;
                                }
                            }
                        }

                        return $merged;
                    }',
            ],
            'loopWithIfElseNoParadox' => [
                'code' => '<?php
                    $a = [];
                    $b = rand(0, 10) > 5;

                    foreach ([1, 2, 3] as $i) {
                      if (rand(0, 5)) {
                        $a[] = 5;
                        continue;
                      }

                      if ($b) {
                        continue; // if this is removed, no failure
                      } else {} // if else is removed, no failure
                    }

                    if ($a) {}',
            ],
            'bleedVarIntoOuterContextWithEmptyLoop' => [
                'code' => '<?php
                    $tag = null;
                    foreach (["a", "b", "c"] as $tag) {
                    }',
                'assertions' => [
                    '$tag' => 'string',
                ],
            ],
            'bleedVarIntoOuterContextWithRedefinedAsNull' => [
                'code' => '<?php
                    $tag = null;
                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        $tag = null;
                      } else {
                        $tag = null;
                      }
                    }',
                'assertions' => [
                    '$tag' => 'null',
                ],
            ],
            'bleedVarIntoOuterContextWithRedefinedAsNullAndBreak' => [
                'code' => '<?php
                    $tag = null;
                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        $tag = null;
                        break;
                      } elseif ($tag === "b") {
                        $tag = null;
                        break;
                      } else {
                        $tag = null;
                        break;
                      }
                    }',
                'assertions' => [
                    '$tag' => 'null',
                ],
            ],
            'bleedVarIntoOuterContextWithBreakInElse' => [
                'code' => '<?php
                    $tag = null;
                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        $tag = null;
                      } else {
                        break;
                      }
                    }',
                'assertions' => [
                    '$tag' => 'null|string',
                ],
            ],
            'bleedVarIntoOuterContextWithBreakInIf' => [
                'code' => '<?php
                    $tag = null;
                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        break;
                      } else {
                        $tag = null;
                      }
                    }',
                'assertions' => [
                    '$tag' => 'null|string',
                ],
            ],
            'bleedVarIntoOuterContextWithBreakInElseAndIntSet' => [
                'code' => '<?php
                    $tag = null;
                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        $tag = 5;
                      } else {
                        break;
                      }
                    }',
                'assertions' => [
                    '$tag' => 'int|null|string',
                ],
            ],
            'bleedVarIntoOuterContextWithRedefineAndBreak' => [
                'code' => '<?php
                    $tag = null;
                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        $tag = null;
                      } else {
                        $tag = null;
                        break;
                      }
                    }',
                'assertions' => [
                    '$tag' => 'null',
                ],
            ],
            'nullToMixedWithNullCheckNoContinue' => [
                'code' => '<?php
                    function getStrings(): array {
                        return ["hello", "world"];
                    }

                    $a = null;

                    foreach (getStrings() as $s) {
                      if ($a === null) {
                        $a = $s;
                      }
                    }',
                'assertions' => [
                    '$a' => 'mixed',
                ],
                'ignored_issues' => [
                    'MixedAssignment',
                ],
            ],
            'noMixedAssignmentWithIfAssertion' => [
                'code' => '<?php
                    $object = new stdClass();
                    $reflection = new ReflectionClass($object);

                    foreach ($reflection->getProperties() as $property) {
                        $message = $property->getValue($reflection->newInstance());

                        if (!is_string($message)) {
                            throw new RuntimeException();
                        }
                    }',
            ],
            'noMixedAssignmentWithAssertion' => [
                'code' => '<?php
                    $object = new stdClass();
                    $reflection = new ReflectionClass($object);

                    foreach ($reflection->getProperties() as $property) {
                        $message = $property->getValue($reflection->newInstance());
                        assert(is_string($message));
                    }',
            ],
            'nullToMixedWithNullCheckAndContinue' => [
                'code' => '<?php
                    $a = null;

                    function getStrings(): array {
                        return ["hello", "world"];
                    }

                    $a = null;

                    foreach (getStrings() as $s) {
                      if ($a === null) {
                        $a = $s;
                        continue;
                      }
                    }',
                'assertions' => [
                    '$a' => 'mixed',
                ],
                'ignored_issues' => [
                    'MixedAssignment',
                ],
            ],
            'falseToBoolExplicitBreak' => [
                'code' => '<?php
                    $a = false;

                    foreach (["a", "b", "c"] as $tag) {
                      $a = true;
                      break;
                    }',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'falseToBoolExplicitContinue' => [
                'code' => '<?php
                    $a = false;

                    foreach (["a", "b", "c"] as $tag) {
                      $a = true;
                      continue;
                    }',
                'assertions' => [
                    '$a' => 'true',
                ],
            ],
            'falseToBoolInBreak' => [
                'code' => '<?php
                    $a = false;

                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        $a = true;
                        break;
                      } else {
                        $a = true;
                        break;
                      }
                    }',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'falseToBoolInContinue' => [
                'code' => '<?php
                    $a = false;

                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        $a = true;
                        continue;
                      }
                    }',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'falseToBoolInBreakAndContinue' => [
                'code' => '<?php
                    $a = false;

                    foreach (["a", "b", "c"] as $tag) {
                      if ($tag === "a") {
                        $a = true;
                        break;
                      }

                      if ($tag === "b") {
                        $a = true;
                        continue;
                      }
                    }',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'falseToBoolInNestedForeach' => [
                'code' => '<?php
                    $a = false;

                    foreach (["d", "e", "f"] as $l) {
                        foreach (["a", "b", "c"] as $tag) {
                            if (!$a) {
                                if (rand(0, 10)) {
                                    $a = true;
                                    break;
                                } else {
                                    $a = true;
                                    break;
                                }
                            }
                        }
                    }',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'falseToBoolAfterContinueAndBreak' => [
                'code' => '<?php
                    $a = false;
                    foreach ([1, 2, 3] as $i) {
                      if ($i > 1) {
                        $a = true;
                        continue;
                      }

                      break;
                    }',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'variableDefinedInForeachAndIf' => [
                'code' => '<?php
                    foreach ([1,2,3,4] as $i) {
                        if ($i === 1) {
                            $a = true;
                        } else {
                            $a = false;
                        }

                        echo $a;
                    }',
            ],
            'noRedundantConditionAfterIsNumeric' => [
                'code' => '<?php
                    $ids = [];
                    foreach (explode(",", "hello,5,20") as $i) {
                      if (!is_numeric($i)) {
                        continue;
                      }

                      $ids[] = $i;
                    }',
            ],
            'mixedArrayAccessNoPossiblyUndefinedVar' => [
                'code' => '<?php
                    function foo(array $arr): void {
                      $r = [];
                      foreach ($arr as $key => $value) {
                        if ($value["foo"]) {}
                        $r[] = $key;
                      }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment', 'MixedArrayAccess',
                ],
            ],
            'foreachLoopWithOKManipulation' => [
                'code' => '<?php
                    $list = [1, 2, 3];
                    foreach ($list as $i) {
                      $i = 5;
                    }',
            ],
            'foreachLoopDuplicateList' => [
                'code' => '<?php
                    $list = [1, 2, 3];
                    foreach ($list as $i) {
                      foreach ($list as $j) {}
                    }',
            ],
            'arrayKeyJustSetInLoop' => [
                'code' => '<?php
                    $a = null;
                    $arr = [];

                    foreach ([1, 2, 3] as $_) {
                        if (rand(0, 1)) {
                            $arr["a"]["c"] = "foo";
                            $a = $arr["a"]["c"];
                        } else {
                            $arr["b"]["c"] = "bar";
                            $a = $arr["b"]["c"];
                        }
                    }',
            ],
            'updateExistingValueAfterLoopContinue' => [
                'code' => '<?php
                    $i = false;
                    $b = (bool) rand(0, 1);
                    foreach ([$b] as $n) {
                        $i = $n;
                        if ($i) {
                            continue;
                        }
                    }
                    if ($i) {}',
            ],
            'possiblyUndefinedVariableInForeach' => [
                'code' => '<?php
                    foreach ([1, 2, 3, 4] as $b) {
                        $car = "Volvo";
                    }

                    echo $car;',
            ],
            'possiblyUndefinedVariableInForeachDueToBreakAfter' => [
                'code' => '<?php
                    foreach ([1, 2, 3, 4] as $b) {
                        $car = "Volvo";
                        if (rand(0, 1)) {
                            break;
                        }
                    }

                    echo $car;',
            ],
            'iteratorAggregateIteration' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class C implements IteratorAggregate
                    {
                        public function getIterator(): Iterator
                        {
                            return new ArrayIterator([]);
                        }
                    }

                    function loopT(Traversable $coll): void
                    {
                        foreach ($coll as $item) {}
                    }

                    function loopI(IteratorAggregate $coll): void
                    {
                        foreach ($coll as $item) {}
                    }

                    loopT(new C);
                    loopI(new C);',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment', 'UndefinedThisPropertyAssignment',
                ],
            ],
            'intersectionIterator' => [
                'code' => '<?php
                    /**
                     * @param \Traversable<int, int>&\Countable $object
                     */
                    function doSomethingUseful($object) : void {
                        echo count($object);
                        foreach ($object as $foo) {}
                    }',
            ],
            'intersectionWithATemplateOfATraversable' => [
                'code' => '<?php
                    interface Named {}

                    /**
                     * @template T of Traversable<int, string>
                     * @template TShape of object{size: int}
                     * @param Named&T $a
                     * @param Countable&T $b
                     * @param TShape&Traversable<int, string> $c
                     */
                    function f($a, $b, $c): void {
                        foreach ($a as $k => $v) {
                            /** @psalm-check-type-exact $k = int */;
                            /** @psalm-check-type-exact $v = string */;
                        }
                        foreach ($b as $v) {
                            /** @psalm-check-type-exact $v = string */;
                        }
                        foreach ($c as $v) {
                            /** @psalm-check-type-exact $v = string */;
                        }
                    }',
            ],
            'templateIntersectedWithATraversable' => [
                'code' => '<?php
                    /**
                     * @template T of Countable
                     * @template TAny
                     * @param T&Traversable<int, string> $a
                     * @param TAny&Traversable<int, string> $b
                     */
                    function f($a, $b): void {
                        foreach ($a as $v) {
                            /** @psalm-check-type-exact $v = string */;
                        }
                        foreach ($b as $v) {
                            /** @psalm-check-type-exact $v = string */;
                        }
                    }',
            ],
            'intersectionWithAPureTraversableIsPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param Countable&Traversable[pure]<int, int> $a
                     * @param Traversable[pure]<int, int>&Countable $b
                     */
                    function sum($a, $b): int {
                        $sum = 0;
                        foreach ($a as $v) {
                            $sum += $v;
                        }
                        foreach ($b as $v) {
                            $sum += $v;
                        }
                        return $sum;
                    }',
            ],
            'aggregateReturningAnInterfaceOtherThanIterator' => [
                'code' => '<?php
                    final class Item {}
                    /** @psalm-suppress MissingTemplateParam */
                    interface ItemIterator extends Iterator {
                        public function current(): Item;
                    }
                    /** @psalm-suppress MissingTemplateParam */
                    abstract class Items implements IteratorAggregate {
                        abstract public function getIterator(): ItemIterator;
                    }
                    /** @psalm-suppress MissingTemplateParam */
                    abstract class Names implements IteratorAggregate {
                        /** @return SeekableIterator<int, string> */
                        abstract public function getIterator(): SeekableIterator;
                    }

                    function f(Items $items, Names $names): void {
                        foreach ($items as $item) {
                            /** @psalm-check-type-exact $item = Item */;
                        }
                        foreach ($names as $name) {
                            /** @psalm-check-type-exact $name = string */;
                        }
                    }',
            ],
            'aggregateReturningItself' => [
                'code' => '<?php
                    /** @psalm-suppress MissingTemplateParam */
                    class Loop implements IteratorAggregate {
                        public function getIterator(): Loop { return $this; }
                    }
                    foreach (new Loop() as $_) {}',
            ],
            'rawIteratorIteration' => [
                'code' => '<?php
                    class Item {
                      /**
                       * @var string
                       */
                      public $prop = "var";
                    }

                    /**
                     * @return Iterator<int, Item>
                     */
                    function getIterator(): Iterator {
                        return new ArrayIterator([new Item()]);
                    }

                    foreach (getIterator() as $item) {
                        echo $item->prop;
                    }',
            ],
            'seekableIteratorIteration' => [
                'code' => '<?php
                    class Item {
                        /**
                         * @var string
                         */
                        public $prop = "var";
                    }

                    /**
                     * @return SeekableIterator<int, Item>
                     */
                    function getIterator(): \SeekableIterator {
                        return new ArrayIterator([new Item()]);
                    }

                    foreach (getIterator() as $item) {
                        echo $item->prop;
                    }',
            ],
            'arrayIteratorIteration' => [
                'code' => '<?php
                    class Item {
                        /**
                         * @var string
                         */
                        public $prop = "var";
                    }

                    /**
                     * @return ArrayIterator<int, Item>
                     */
                    function getIterator(): \SeekableIterator {
                        return new ArrayIterator([new Item()]);
                    }

                    foreach (getIterator() as $item) {
                        echo $item->prop;
                    }',
            ],
            'templatedIteratorAggregateIteration' => [
                'code' => '<?php
                    class Item {
                      /**
                       * @var string
                       */
                      public $prop = "var";
                    }

                    /**
                     * @implements IteratorAggregate<array-key, Item>
                     */
                    class Collection implements IteratorAggregate {
                      /**
                       * @var Item[]
                       */
                      private $items = [];

                      public function add(Item $item): void
                      {
                          $this->items[] = $item;
                      }

                      /**
                        * @return ArrayIterator<array-key, Item>
                        */
                      public function getIterator(): \ArrayIterator
                      {
                          return new ArrayIterator($this->items);
                      }
                    }

                    $collection = new Collection();
                    $collection->add(new Item());
                    foreach ($collection as $item) {
                        echo $item->prop;
                    }',
            ],
            'traversableExtendedWithATemplateInsideAnotherTypeGetsTheTypeArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @extends Traversable<int, T|null>
                     */
                    interface Stream extends Traversable {}

                    /**
                     * @template T
                     * @extends Traversable<int, list<T>>
                     */
                    interface Batches extends Traversable {}

                    /**
                     * @template U
                     * @extends Stream<list<U>>
                     */
                    interface Chained extends Stream {}

                    /**
                     * @template T
                     * @extends ArrayAccess<int, T|null>
                     */
                    interface Row extends ArrayAccess {}

                    /** @param Stream<int> $x */
                    function sum(Stream $x): int {
                        $total = 0;
                        foreach ($x as $v) {
                            if ($v !== null) {
                                $total += $v;
                            }
                        }
                        return $total;
                    }

                    /** @return Stream<string> */
                    function strings(): Stream {
                        throw new Exception();
                    }

                    /** @return Batches<string> */
                    function batches(): Batches {
                        throw new Exception();
                    }

                    /** @return Chained<string> */
                    function chained(): Chained {
                        throw new Exception();
                    }

                    /** @return Row<string> */
                    function row(): Row {
                        throw new Exception();
                    }

                    $string = null;
                    foreach (strings() as $string) {}
                    $batch = [];
                    foreach (batches() as $batch) {}
                    $chained = null;
                    foreach (chained() as $chained) {}
                    [$cell] = row();',
                'assertions' => [
                    '$string===' => 'null|string',
                    '$batch===' => 'list<string>',
                    '$chained===' => 'list<string>|null',
                    '$cell===' => 'null|string',
                ],
            ],
            'foreachIntersectionTraversable' => [
                'code' => '<?php
                    /** @var Countable&Traversable<int> */
                    $c = null;
                    foreach ($c as $i) {}',
            ],
            'iterateOverNonEmptyConstant' => [
                'code' => '<?php
                    class A {
                        const ARR = [0, 1, 2];

                        public function test() : int
                        {
                            foreach (self::ARR as $val) {
                                $max = $val;
                            }

                            return $max;
                        }
                    }',
            ],
            'ifSpecificMaybeEmptyValues' => [
                'code' => '<?php
                    foreach ([0, 1, 2, 3] as $i) {
                        $a = $i;
                    }

                    if ($a) {}',
            ],
            'ifSpecificMaybeEmptyStringValues' => [
                'code' => '<?php
                    foreach (["", "1", "2", "3"] as $i) {
                        $a = $i;
                    }

                    if ($a) {}',
            ],
            'domNodeListIterator' => [
                'code' => '<?php
                    function foo(DOMNodeList $list) : void {
                        foreach ($list as $item) {}
                    }',
            ],
            'loopOverArrayChunk' => [
                'code' => '<?php
                    /**
                    * @return array<int, array<array-key, int>>
                    */
                    function Foo(int $a, int $b, int ...$ints) : array {
                      array_unshift($ints, $a, $b);

                      return array_chunk($ints, 2);
                    }

                    foreach(Foo(1, 2, 3, 4, 5) as $ints) {
                      echo $ints[0], ", ", ($ints[1] ?? "n/a"), "\n";
                    }',
            ],
            'iteratorClassCurrent' => [
                'code' => '<?php
                    class Value {}

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class ValueCollection implements \Countable, \IteratorAggregate {
                        /**
                         * @var Value[]
                         */
                        private $items = [];

                        private function add(Value $item): void
                        {
                            $this->items[] = $item;
                        }

                        /**
                         * @return Value[]
                         */
                        public function toArray(): array
                        {
                            return $this->items;
                        }

                        public function getIterator(): ValueCollectionIterator
                        {
                            return new ValueCollectionIterator($this);
                        }

                        public function count(): int
                        {
                            return \count($this->items);
                        }

                        public function isEmpty(): bool
                        {
                            return empty($this->items);
                        }

                        public function contains(Value $item): bool
                        {
                            foreach ($this->items as $_item) {
                                if ($_item === $item) {
                                    return true;
                                }
                            }

                            return false;
                        }
                    }

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class ValueCollectionIterator implements \Countable, \Iterator
                    {
                        /**
                         * @var Value[]
                         */
                        private $items;

                        /**
                         * @var int
                         */
                        private $position = 0;

                        public function __construct(ValueCollection $collection)
                        {
                            $this->items = $collection->toArray();
                        }

                        public function count(): int
                        {
                            return \iterator_count($this);
                        }

                        public function rewind(): void
                        {
                            $this->position = 0;
                        }

                        public function valid(): bool
                        {
                            return $this->position < \count($this->items);
                        }

                        public function key(): int
                        {
                            return $this->position;
                        }

                        public function current(): Value
                        {
                            return $this->items[$this->position];
                        }

                        public function next(): void
                        {
                            $this->position++;
                        }
                    }

                    function foo(ValueCollection $v) : void {
                        foreach ($v as $value) {}
                    }',
            ],
            'possibleRawObjectIterationFromIssetSuppressed' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress RawObjectIteration
                     * @psalm-suppress MixedAssignment
                     */
                    function foo(array $a) : void {
                        if (isset($a["a"]["b"])) {
                            foreach ($a["a"] as $c) {}
                        }
                    }',
            ],
            'aggregateOrObjectWithMagicMethods' => [
                'code' => <<<'PHP'
                    <?php
                    /** @method void foo() */
                    final class M {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @param M|ArrayObject<int, string> $x */
                    function loop(M|ArrayObject $x): void {
                        /** @psalm-suppress PossibleRawObjectIteration */
                        foreach ($x as $k => $v) {
                            /** @psalm-check-type-exact $k = int */;
                            /** @psalm-check-type-exact $v = string */;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'iteratorOrObjectWithMagicMethods' => [
                'code' => <<<'PHP'
                    <?php
                    /** @method void foo() */
                    final class M {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @param M|ArrayIterator<string, int> $x */
                    function f(M|ArrayIterator $x): void {
                        /** @psalm-suppress PossibleRawObjectIteration */
                        foreach ($x as $k => $v) {
                            /** @psalm-check-type-exact $k = string */;
                            /** @psalm-check-type-exact $v = int */;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'simpleXmlIterator' => [
                'code' => '<?php
                    function f(SimpleXMLElement $elt): void {
                        foreach ($elt as $item) {
                            f($item);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'loopOverIteratorWithTooFewParams' => [
                'code' => '<?php
                    /**
                     * @param Iterator<string> $arr
                     */
                    function foo(Iterator $arr) : void {
                        foreach ($arr as $a) {}
                    }',
            ],
            'foreachLoopInvalidation' => [
                'code' => '<?php
                    $list = [1, 2, 3];
                    foreach ($list as $i) {
                        $list = [4, 5, 6];
                    }',
            ],
            'createNestedArrayInLoop' => [
                'code' => '<?php
                    function foo() : void {
                        $arr = [];

                        foreach ([1, 2, 3] as $i) {
                            $arr[$i]["a"] ??= 0;

                            $arr[$i]["a"] += 5;
                        }
                    }',
            ],
            'foreachAlwaysEnteredKeepsWhatItsBodyAssignsAVariableNarrowerThanBefore' => [
                'code' => '<?php
                    function f(?int $x): int {
                        foreach ([1, 2] as $_) {
                            $x = 1;
                        }
                        /** @psalm-check-type-exact $x = 1 */;
                        return $x;
                    }',
            ],
            'nestedForeachCountsInAVariableTheInnerLoopDefines' => [
                'code' => '<?php
                    function f(): int {
                        $total = 0;
                        foreach ([1, 2] as $_) {
                            foreach ([3, 4] as $_) {
                                while (rand(0, 1)) {
                                    $n = ($n ?? 0) + 1;
                                    $total += $n;
                                }
                            }
                        }
                        /** @psalm-check-type-exact $total = int<0, max> */;
                        return $total;
                    }',
            ],
            'nestedForeachConcatenatesInAVariableTheInnerLoopDefines' => [
                'code' => '<?php
                    /** @param list<list<non-empty-string>> $lists */
                    function f(array $lists): string {
                        $s = "";
                        foreach ($lists as $l) {
                            foreach ($l as $item) {
                                $acc = ($acc ?? "") . $item;
                                $s .= $acc;
                            }
                        }
                        /** @psalm-check-type-exact $s = string */;
                        return $s;
                    }',
            ],
            'iteratorForeach' => [
                'code' => '<?php
                    /**
                     * @implements Iterator<int, string>
                     */
                    class FooIterator implements \Iterator {
                        private ?int $key = null;

                        public function current(): string
                        {
                            return "a";
                        }

                        public function next(): void
                        {
                            $this->key = $this->key === null ? 0 : $this->key + 1;
                        }

                        public function key(): int
                        {
                            if ($this->key === null) {
                                throw new \Exception();
                            }
                            return $this->key;
                        }

                        public function valid(): bool
                        {
                            return $this->key !== null && $this->key <= 3;
                        }

                        public function rewind(): void
                        {
                            $this->key = null;
                            $this->next();
                        }
                    }

                    foreach (new FooIterator() as $key => $value) {
                        echo $key . " " . $value;
                    }',
            ],
            'loopClosure' => [
                'code' => '<?php
                    /**
                     * @param list<0> $currentIndexes
                     */
                    function cartesianProduct(array $currentIndexes): void {
                        while (rand(0, 1)) {
                            array_map(
                                function ($index) { echo $index; },
                                $currentIndexes
                            );

                            /** @psalm-suppress PossiblyUndefinedArrayOffset */
                            $currentIndexes[0]++;
                        }
                    }',
            ],
            'loopCanUpdateOuterWithoutBreak' => [
                'code' => '<?php
                    /**
                     * @param array<int> $mappings
                     */
                    function foo(string $id, array $mappings) : void {
                        if ($id === "a") {
                            foreach ($mappings as $value) {
                                $id = $value;
                            }
                        }

                        if (is_int($id)) {}
                    }',
            ],
            'loopCanUpdateOuterWithBreak' => [
                'code' => '<?php
                    /**
                     * @param array<int> $mappings
                     */
                    function foo(string $id, array $mappings) : void {
                        if ($id === "a") {
                            foreach ($mappings as $value) {
                                if (rand(0, 1)) {
                                    $id = $value;
                                    break;
                                }
                            }
                        }

                        if (is_int($id)) {}
                    }',
            ],
            'loopCanUpdateOuterWithContinue' => [
                'code' => '<?php
                    /**
                     * @param array<int> $mappings
                     */
                    function foo(string $id, array $mappings) : void {
                        if ($id === "a") {
                            foreach ($mappings as $value) {
                                if (rand(0, 1)) {
                                    $id = $value;
                                    continue;
                                }
                            }
                        }

                        if (is_int($id)) {}
                    }',
            ],
            'loopVarRedefinedAtLoopStart' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<string, string> $files
                     */
                    function foo(array $files): void
                    {
                        $file = reset($files);
                        foreach ($files as $file) {
                            strlen($file);
                            $file = 0;
                        }
                    }',
            ],
            'arrayIsNotEmptyInForeachLoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return non-empty-array */
                    function f(array $a): array {
                        foreach ($a as $_) {
                            return $a;
                        }
                        throw new RuntimeException;
                    }
                    PHP,
            ],
            'generatorWithUnspecifiedSend' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return Generator<int,int> */
                    function gen() : Generator {
                        return yield 1;
                    }
                    $gen = gen();
                    foreach ($gen as $i) {}
                PHP,
            ],
            'generatorWithMixedSend' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return Generator<int,int, mixed, mixed> */
                    function gen() : Generator {
                        return yield 1;
                    }
                    $gen = gen();
                    foreach ($gen as $i) {}
                PHP,
            ],
            'generatorWithVoidSend' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @return Generator<string, int, void, void>
                     */
                    function test(): Generator {
                        yield 'test' => 1;
                    }

                    foreach (test() as $_) {
                    }
                PHP,
            ],
            'nullableGenerator' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return Generator<int,int|null> */
                    function gen() : Generator {
                        yield null;
                        yield 1;
                    }
                    $gen = gen();
                    $a = "";
                    foreach ($gen as $i) {
                        $a = $i;
                    }
                PHP,
                'assertions' => [
                    '$a===' => "''|int|null",
                ],
            ],
            'nonNullableGenerator' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return Generator<int,int> */
                    function gen() : Generator {
                        yield 1;
                    }
                    $gen = gen();
                    $a = "";
                    foreach ($gen as $i) {
                $a = $i;
                    }
                PHP,
                'assertions' => [
                    '$a===' => "''|int",
                ],
            ],
            'weakMapKeyTypeKeptOnPhp80' => [
                'code' => '<?php
                    interface Action {}

                    /** @var WeakMap<Action, null> $map */
                    $map = new WeakMap();
                    foreach ($map as $action => $_) {
                        /** @psalm-check-type-exact $action = Action */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'foreachByReferenceKeepsTheItemTypesWhenAClosureCapturedTheArrayByReference' => [
                'code' => '<?php
                    $a = [1, 2];
                    $write = function (int $k) use (&$a): void {
                        $a[$k] = 5;
                    };

                    foreach ($a as $k => &$v) {
                        $v = "x";
                        $write($k);
                    }

                    unset($v);',
                'assertions' => [
                    // what the loop writes, and what the closure leaves from the types it was created with
                    '$a===' => "non-empty-array<int, 'x'|1|2|5>",
                ],
            ],
            'foreachByReferenceReplacesTheItemTypesWhenAClosureCapturedTheArrayByValue' => [
                'code' => '<?php
                    $a = [1, 2];
                    $read = function (int $k) use ($a): int {
                        return $a[$k];
                    };

                    foreach ($a as $k => &$v) {
                        $v = "x";
                        $read($k);
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x', 'x'}",
                ],
            ],
            'foreachByReferenceThatUnsetsTheValueVariableKeepsTheItemTypes' => [
                'code' => '<?php
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        if (rand(0, 1)) {
                            unset($v);
                        }

                        $v = "x";
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceThatAssignsTheValueVariableByReferenceKeepsTheItemTypes' => [
                'code' => '<?php
                    $a = [1, 2];
                    $o = ["k" => 5];
                    foreach ($a as &$v) {
                        $v = &$o["k"];
                        $v = "x";
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceThatDestructuresByReferenceIntoTheValueVariableKeepsTheItemTypes' => [
                'code' => '<?php
                    $a = [1, 2];
                    $o = [5];
                    foreach ($a as &$v) {
                        [&$v] = $o;
                        $v = "x";
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceThatDestructuresAKeyByReferenceIntoTheValueVariableKeepsTheItemTypes' => [
                'code' => '<?php
                    $a = [1, 2];
                    $o = ["k" => 5];
                    foreach ($a as &$v) {
                        list("k" => &$v) = $o;
                        $v = "x";
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceWithAGotoKeepsTheItemTypes' => [
                'code' => '<?php
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        if (rand(0, 1)) {
                            goto skip;
                        }

                        $v = "x";
                        skip:
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceKeepsTheItemTypesWhenTheBodyWritesTheArray' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getList(): array {
                        return [1, 2];
                    }

                    $a = getList();

                    foreach ($a as $k => &$v) {
                        $v = "x";
                        $a[$k] = 5;
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => 'list<\'x\'|int>',
                ],
            ],
            'foreachByReferenceKeepsTheItemTypesWhenTheBodyPassesTheArrayByReference' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getList(): array {
                        return [1, 2];
                    }

                    /**
                     * @param list<int> $arr
                     * @param-out list<int> $arr
                     */
                    function fill(array &$arr): void {
                        foreach ($arr as $k => $_) {
                            $arr[$k] = 5;
                        }
                    }

                    $a = getList();

                    foreach ($a as &$v) {
                        $v = "x";
                        fill($a);
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => 'list<\'x\'|int>',
                ],
            ],
            'foreachByReferenceKeepsTheItemTypesWhenANestedForeachAssignsTheArray' => [
                'code' => '<?php
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        $v = "x";
                        foreach ([[1, 2]] as $a) {
                        }
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceKeepsTheItemTypesWhenTheBodyBindsTheArrayToAReference' => [
                'code' => '<?php
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        $v = "x";
                        $b = &$a;
                        $b[0] = 1;
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceKeepsTheItemTypesWhenTheBodyDestructuresTheArrayByReference' => [
                'code' => '<?php
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        $v = "x";
                        [&$b] = $a;
                        $b = 1;
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceKeepsTheItemTypesWhenTheBodyBindsAnItemToAnArrayByReference' => [
                'code' => '<?php
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        $v = "x";
                        $b = [&$a[0]];
                        $b[0] = 1;
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceKeepsTheItemTypesWhenTheBodyEvaluatesCode' => [
                'code' => '<?php
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        $v = "x";
                        eval("\$a[0] = 1;");
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x'|1, 'x'|2}",
                ],
            ],
            'foreachByReferenceReplacesTheItemTypesWhenTheBodyPassesTheArrayByValueToAMethod' => [
                'code' => '<?php
                    $a = [1, 2];
                    $o = new ArrayObject();
                    foreach ($a as &$v) {
                        $v = "x";
                        $o->offsetSet(0, $a);
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x', 'x'}",
                ],
            ],
            'foreachByReferenceReplacesTheItemTypesWhenTheBodyIteratesALiteralByReference' => [
                'code' => '<?php
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        $v = "x";
                        foreach ([3, 4] as &$n) {
                            $n++;
                        }
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x', 'x'}",
                ],
            ],
            'foreachByReferenceReplacesTheItemTypesWhenTheBodyPassesTheArrayToAnyCallable' => [
                'code' => '<?php
                    /** @var callable */
                    $f = "count";
                    $a = [1, 2];
                    foreach ($a as &$v) {
                        $v = "x";
                        $f($a);
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => "list{'x', 'x'}",
                ],
            ],
            'foreachByReferenceOverAPropertyKeepsTheItemTypesWhenTheBodyCallsAMethod' => [
                'code' => '<?php
                    final class Bag {
                        /** @var list<int|string> */
                        public array $items = [1, 2];

                        public function reset(): void {
                            $this->items = [5, 5];
                        }

                        public function run(): void {
                            foreach ($this->items as &$item) {
                                $item = "x";
                                $this->reset();
                            }

                            unset($item);

                            /** @psalm-check-type-exact $this->items = list<int|string> */;
                        }
                    }',
            ],
            'foreachByReferenceReplacesTheItemTypesWhenTheBodyWritesAnotherArray' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getList(): array {
                        return [1, 2];
                    }

                    $a = getList();
                    $lengths = [];

                    foreach ($a as $k => &$v) {
                        $lengths[$k] = strlen((string) $v);
                        $v = "x";
                    }

                    unset($v);',
                'assertions' => [
                    '$a===' => 'list<\'x\'>',
                ],
            ],
            'foreachByReferenceWritingEveryItemReplacesTheItemTypes' => [
                'code' => '<?php
                    /**
                     * @param list<string> $names
                     * @return array<string, array<string, true>>
                     */
                    function nest(array $names): array {
                        $outers = [];
                        $inners = [];

                        foreach ($names as $name) {
                            $outers[$name] = true;
                            $inners[$name] = true;
                        }

                        foreach ($outers as &$outer) {
                            $outer = $inners;
                        }

                        return $outers;
                    }

                    function shape(): void {
                        $letters = ["a", "b", "c"];

                        foreach ($letters as &$letter) {
                            $letter = false;
                        }

                        unset($letter);

                        /** @psalm-check-type-exact $letters = list{false, false, false} */;
                    }

                    function partly(): void {
                        $numbers = [1, 2];

                        foreach ($numbers as &$number) {
                            if (rand(0, 1)) {
                                $number = "x";
                            }
                        }

                        unset($number);

                        /** @psalm-check-type-exact $numbers = list{\'x\'|1|2, \'x\'|1|2} */;
                    }

                    function leftEarly(): void {
                        $numbers = [1, 2];

                        foreach ($numbers as &$number) {
                            $number = "y";

                            if (rand(0, 1)) {
                                break;
                            }
                        }

                        unset($number);

                        /** @psalm-check-type-exact $numbers = list{\'y\'|1, \'y\'|2} */;
                    }',
            ],
            'foreachBreakOfSwitchLeavingAVariableUndefinedIsNotABreakOfTheLoop' => [
                'code' => '<?php
                    foreach ([1, 2] as $x) {
                        if (rand(0, 1)) {
                            $a = 1;
                            break;
                        }

                        $a = 2;

                        switch ($x) {
                            case 1:
                                break;
                        }
                    }

                    echo $a;',
            ],
            'foreachBreakOfSwitchIsNotABreakOfTheLoop' => [
                'code' => '<?php
                    foreach ([1, 2] as $x) {
                        switch ($x) {
                            case 1:
                                break;
                            default:
                                break;
                        }

                        $a = 1;

                        if (rand(0, 1)) {
                            break;
                        }
                    }

                    echo $a;',
            ],
            'foreachDefinedBeforeEveryBreak' => [
                'code' => '<?php
                    foreach ([1, 2, 3, 4] as $_) {
                        if (rand(0, 1)) {
                            $car = "Audi";
                            break;
                        }

                        $car = "Volvo";

                        if (rand(0, 1)) {
                            break;
                        }
                    }

                    echo $car;',
            ],
            'foreachValueVariableHoldsItsValueAtABreakAfterTheLoop' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $list */
                    function search(array $list): void {
                        foreach ($list as $s) {
                            if ($s > 5) {
                                break;
                            }
                        }
                        if ($s > 5) {
                            echo "found";
                        }
                    }',
            ],
            'variableReassignedByAForeachWhoseBodyAlwaysReturnsKeepsItsValue' => [
                'code' => '<?php
                    final class XA {
                        /** @return list<XB> */
                        public function query(): array {
                            return [new XB];
                        }
                    }
                    final class XB {}

                    function plain(): ?string {
                        $var = new XA();
                        foreach ($var->query() as $var) {
                            return "x";
                        }
                        foreach ($var->query() as $var) {
                            return "y";
                        }
                        return null;
                    }',
            ],
            'incrementInsideAnAssignmentInLoopIsNotFoldedLikeALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    $counts = ['one' => 0];
                    $previous = 0;

                    foreach ([1, 2, 3] as $_) {
                        $previous = $counts['one']++;
                    }
                    PHP,
                'assertions' => [
                    '$counts===' => 'array{one: int<1, max>}',
                    '$previous===' => 'int<0, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readOfAnItemTheLoopDoesNotChangeIsFoldedLikeALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    $config = ['step' => 1];
                    $counts = ['one' => 0];
                    $next = 0;

                    foreach ([1, 2, 3] as $_) {
                        $counts['one']++;
                        $next = $config['step'] + 1;
                    }
                    PHP,
                'assertions' => [
                    '$next===' => '2',
                    '$counts===' => 'array{one: int<1, max>}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readOfAPropertyOfAnObjectPassedToACallInLoopIsNotFoldedLikeALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    function bump(Counter $c): void {
                        $c->count++;
                    }

                    $counter = new Counter();
                    $counter->count = 1;
                    $nested = new Counter();
                    $nested->next = new Counter();
                    $nested->next->count = 1;

                    foreach ([1, 2, 3] as $_) {
                        bump($counter);
                        bump($nested->next);
                        $direct = $counter->count + 1;
                        $deep = $nested->next->count + 1;
                    }
                    PHP,
                'assertions' => [
                    '$direct===' => 'int',
                    '$deep===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readOfAPropertyOfAnObjectTheLoopDoesNotChangeIsFoldedNextToOneItPassesToACall' => [
                'code' => <<<'PHP'
                    <?php
                    class Counter {
                        public int $count = 0;
                    }

                    function bump(Counter $c): void {
                        $c->count++;
                    }

                    $counter = new Counter();
                    $counter->count = 1;
                    $other = new Counter();
                    $other->count = 1;

                    foreach ([1, 2, 3] as $_) {
                        bump($counter);
                        $other_next = $other->count + 1;
                    }
                    PHP,
                'assertions' => [
                    '$other_next===' => '2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyAFunctionWritesThroughItsParameterIsNotItsTypeBeforeTheLoopInTheNextIteration' => [
                'code' => <<<'PHP'
                    <?php
                    final class Job {
                        public bool $failed = false;
                    }

                    function runStep(Job $job, string $step): void {
                        if ($step === '') {
                            $job->failed = true;
                        }
                    }

                    /** @param list<string> $steps */
                    function runAll(Job $job, array $steps): void {
                        $job->failed = false;

                        foreach ($steps as $step) {
                            if ($job->failed) {
                                echo 'stopped before ' . $step;
                                break;
                            }

                            runStep($job, $step);
                        }
                    }

                    function runUntilFailed(Job $job, string $step): void {
                        $job->failed = false;

                        while (true) {
                            if ($job->failed) {
                                break;
                            }

                            runStep($job, $step);
                        }
                    }

                    /** @param list<string> $steps */
                    function runSkipped(Job $job, array $steps): void {
                        $job->failed = false;

                        foreach ($steps as $step) {
                            if ($job->failed) {
                                break;
                            }

                            if ($step === 'skip') {
                                runStep($job, $step);
                                continue;
                            }

                            echo $step;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'incrementOfAnItemInLoopIsNotFoldedLikeALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $elems */
                    function check(array $elems): bool {
                        $results = ['one' => 0, 'two' => 0];

                        foreach ($elems as $elem) {
                            $results[$elem]++;
                        }

                        return $results['one'] == 4;
                    }

                    class Counter {
                        public int $count = 0;
                    }

                    $counts = ['one' => 0];
                    $counter = new Counter();

                    foreach ([1, 2, 3] as $_) {
                        $counts['one']++;
                        $counter->count += 1;
                    }

                    $once = ['one' => 0];
                    $once['one']++;
                    PHP,
                'assertions' => [
                    '$counts===' => 'array{one: int<1, max>}',
                    '$once===' => 'array{one: 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachOverNonEmptyArrayVarAssignedBeforeContinueAndAtTheEndOfTheBody' => [
                'code' => '<?php
                    foreach ([1, 2] as $_) {
                        if (rand(0, 1)) {
                            $z = 1;
                            continue;
                        }
                        $z = 2;
                    }',
                'assertions' => [
                    '$z===' => '1|2',
                ],
            ],
            'foreachOverNonEmptyArrayVarAssignedBeforeTheContinueOfABodyEndingInAThrow' => [
                'code' => '<?php
                    function f(): int {
                        foreach ([1, 2] as $_) {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            throw new Exception();
                        }

                        return $z;
                    }',
            ],
            'foreachOverNonEmptyArrayOffsetNotAssignedBeforeOneOfTheContinuesKeepsItsType' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, ?int> */
                        public array $arr = [];
                    }

                    function f(C $c): void {
                        foreach ([1, 2] as $_) {
                            if (rand(0, 1)) {
                                $c->arr["x"] = 1;
                                continue;
                            }
                            if (rand(0, 1)) {
                                continue;
                            }
                            $c->arr["x"] = 2;
                        }

                        if (isset($c->arr["x"]) && $c->arr["x"] === 3) {
                            echo "three";
                        }
                    }',
            ],
            'foreachOverANullableArrayTakesTheKeyAndValueOfTheArray' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string>|null $a */
                    function f(?array $a): void {
                        foreach ($a as $k => $v) {
                            /** @psalm-check-type-exact $k = int<0, max> */
                            /** @psalm-check-type-exact $v = string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullIterator'],
            ],
            'foreachOverANullableAndFalsableArrayReportsOnlyTheNull' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, string>|null|false $a */
                    function f($a): void {
                        foreach ($a as $k => $v) {
                            /** @psalm-check-type-exact $k = int */
                            /** @psalm-check-type-exact $v = string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullIterator'],
            ],
            'foreachOverABuiltIteratorKeepsTheNullPutIntoIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int|null> $items */
                    function f(array $items): void {
                        foreach (new ArrayIterator($items) as $k => $v) {
                            /** @psalm-check-type-exact $k = int<0, max> */
                            /** @psalm-check-type-exact $v = int|null */
                        }

                        $queue = new SplQueue();
                        $queue->enqueue(1);
                        $queue->enqueue(null);
                        foreach ($queue as $queued) {
                            if ($queued === null) {
                                echo "null";
                            }
                        }

                        if (in_array(null, iterator_to_array(new ArrayIterator($items)), true)) {
                            echo "null";
                        }
                    }
                    PHP,
            ],
            'foreachOverABuiltIteratorWithoutNullLeavesOutTheNullOfItsEnd' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $items */
                    function f(array $items): void {
                        foreach (new ArrayIterator($items) as $v) {
                            /** @psalm-check-type-exact $v = int */
                        }
                    }
                    PHP,
            ],
            'iteratorToArrayOfABuiltEmptyIterator' => [
                'code' => <<<'PHP'
                    <?php
                    $a = iterator_to_array(new ArrayIterator([]));
                    PHP,
                'assertions' => [
                    '$a===' => 'array<never, never>',
                ],
            ],
            'foreachOverANullableIteratorTakesItsKeyAndValue' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param ArrayIterator<int, string>|null $a */
                    function f(?ArrayIterator $a): void {
                        foreach ($a as $k => $v) {
                            /** @psalm-check-type-exact $k = int */
                            /** @psalm-check-type-exact $v = string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullIterator'],
            ],
            'foreachOverAFalsableIteratorAggregateTakesItsKeyAndValue' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param IteratorAggregate<int, string>|false $a */
                    function f($a): void {
                        foreach ($a as $k => $v) {
                            /** @psalm-check-type-exact $k = int */
                            /** @psalm-check-type-exact $v = string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyFalseIterator'],
            ],
            'foreachOverANullableTemplateTakesTheValueOfItsBound' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of null|list<int>
                     * @param T $a
                     */
                    function f($a): void {
                        foreach ($a as $v) {
                            /** @psalm-check-type-exact $v = int */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullIterator'],
            ],
            'foreachOverANullableIterableTakesItsKeyAndValue' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable<int, string>|null $a */
                    function f(?iterable $a): void {
                        foreach ($a as $k => $v) {
                            /** @psalm-check-type-exact $k = int */
                            /** @psalm-check-type-exact $v = string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullIterator'],
            ],
            'foreachOverATemplateTakesTheValuesOfEveryTypeOfItsBound' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of list<int>|IteratorAggregate<int, string>
                     * @param T $a
                     */
                    function f($a): void {
                        foreach ($a as $v) {
                            /** @psalm-check-type-exact $v = int|string */
                        }
                    }
                    PHP,
            ],
            'foreachOverAnArrayOrAnAggregateTakesTheValuesOfBoth' => [
                'code' => <<<'PHP'
                    <?php
                    /** @implements IteratorAggregate<int, string> */
                    final class Names implements IteratorAggregate {
                        public function getIterator(): Traversable { return new ArrayIterator(['a']); }
                    }
                    /** @psalm-suppress MissingTemplateParam */
                    final class Data implements IteratorAggregate {
                        public function getIterator(): Traversable { return new ArrayIterator(['a']); }
                    }
                    /** @psalm-suppress MissingTemplateParam */
                    abstract class Letters implements IteratorAggregate {
                        /** @return SeekableIterator<int, string> */
                        abstract public function getIterator(): SeekableIterator;
                    }

                    /** @psalm-suppress MissingTemplateParam */
                    abstract class Numbered implements Iterator {
                        abstract public function key(): int;
                    }
                    /** @psalm-suppress MissingTemplateParam */
                    abstract class Rows implements IteratorAggregate {
                        abstract public function getIterator(): Numbered;
                    }

                    /**
                     * @param list<int>|IteratorAggregate<int, string> $a
                     * @param list<int>|Names $b
                     * @param list<int>|Letters $c
                     */
                    function f($a, $b, $c, ?Data $data, ?Rows $rows): void {
                        foreach ($a as $v) {
                            /** @psalm-check-type-exact $v = int|string */
                        }
                        foreach ($b as $v) {
                            /** @psalm-check-type-exact $v = int|string */
                        }
                        foreach ($c as $v) {
                            /** @psalm-check-type-exact $v = int|string */
                        }
                        /** @psalm-suppress MixedAssignment */
                        foreach ($data ?? [] as $v) {
                            /** @psalm-check-type-exact $v = mixed */
                        }
                        /** @psalm-suppress MixedAssignment */
                        foreach ($rows ?? [] as $k => $v) {
                            /** @psalm-check-type-exact $k = int */;
                            /** @psalm-check-type-exact $v = mixed */;
                        }
                    }
                    PHP,
            ],
            'foreachOverANullableTemplateBoundByATemplateTakesTheValueOfTheInnerBound' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template U of list<string>
                     * @template T of U|null
                     * @param T $a
                     */
                    function f($a): void {
                        foreach ($a as $v) {
                            /** @psalm-check-type-exact $v = string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullIterator'],
            ],
            'foreachOverAVariableTheConditionTestsKeepsWhatItWrites' => [
                'code' => '<?php
                    function replace(bool $show): bool {
                        $rows = [];
                        if (rand(0, 1)) {
                            $rows["a"] = 1;
                        }
                        if (rand(0, 1)) {
                            $rows["b"] = 2;
                        }

                        if ($show && $rows) {
                            foreach ($rows as $_) {
                                $rows = ["c" => 3];
                            }
                        }

                        /** @psalm-check-type-exact $rows = array{a?: 1, b?: 2}|array{c: 3} */
                        return isset($rows["c"]);
                    }

                    function onlyRead(bool $show): void {
                        $rows = [];
                        if (rand(0, 1)) {
                            $rows["a"] = 1;
                        }
                        if (rand(0, 1)) {
                            $rows["b"] = 2;
                        }

                        if ($show && $rows) {
                            foreach ($rows as $row) {
                                echo $row;
                            }
                        }

                        /** @psalm-check-type-exact $rows = array{a?: 1, b?: 2} */
                    }',
            ],
            'foreachOverAVariableTheConditionTestsKeepsWhatItWritesBeforeAContinue' => [
                'code' => '<?php
                    function replace(bool $show): bool {
                        $rows = [];
                        if (rand(0, 1)) {
                            $rows["a"] = 1;
                        }
                        if (rand(0, 1)) {
                            $rows["b"] = 2;
                        }

                        if ($show && $rows) {
                            foreach ($rows as $row) {
                                if (rand(0, 1)) {
                                    $rows = ["c" => 3];
                                    continue;
                                }
                                echo $row;
                            }
                        }

                        return isset($rows["c"]);
                    }',
            ],
            'foreachThatLeavesAVariableTheConditionTestsAsItIs' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string}|list<int> $x */
                    function f(array $x): int {
                        if (array_is_list($x)) {
                            foreach ([1, 2] as $i) {
                                if ($i === 1) {
                                    continue;
                                }
                                echo json_encode($x);
                            }
                        }

                        return $x[0] ?? 0;
                    }

                    /** @param array{a?: int, b?: string}|list<int> $x */
                    function leaving(array $x): int {
                        if (array_is_list($x)) {
                            foreach ([1, 2] as $_) {
                                if (rand(0, 1)) {
                                    continue;
                                }
                                if (rand(0, 1)) {
                                    $x = [];
                                    return 1;
                                }
                            }
                        }

                        return $x[0] ?? 0;
                    }

                    /** @param array{a?: int, b?: string}|list<int> $x */
                    function narrowing(array $x): int {
                        if (array_is_list($x)) {
                            foreach ([1, 2] as $_) {
                                if ($x === []) {
                                    continue;
                                }
                                if (rand(0, 1)) {
                                    $x = [];
                                    return 1;
                                }
                            }
                        }

                        return $x[0] ?? 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'foreachPassingAVariableTheConditionTestsToACallDoesNotWriteIt' => [
                'code' => '<?php
                    /** @return ($x is null ? null : string) */
                    function f(?string $x): ?string {
                        if ($x !== null) {
                            foreach ([1, 2] as $i) {
                                if (strlen($x) === $i) {
                                    continue;
                                }
                                echo strlen($x);
                            }
                            return $x;
                        }

                        return $x;
                    }',
            ],
            'foreachKeepsItsValueInAVariableTheConditionTests' => [
                'code' => '<?php
                    function f(bool $show, ?int $x): void {
                        if ($show && $x !== null) {
                            foreach (["a"] as $x) {
                                echo $x;
                            }
                        }

                        /** @psalm-check-type-exact $x = int|null|\'a\' */
                    }',
            ],
            'foreachOverANonEmptyArrayWithAContinueRunsAtLeastOnce' => [
                'code' => '<?php
                    final class Flag {
                        public function equals(Flag $other): bool {
                            return $this === $other;
                        }
                    }

                    /** @param non-empty-array<Flag> $items */
                    function withContinue(array $items): Flag {
                        $last = null;
                        foreach ($items as $item) {
                            if ($last === null) {
                                $last = $item;
                                continue;
                            }
                            if (!$last->equals($item)) {
                                return new Flag();
                            }
                        }
                        return $last;
                    }

                    /** @param array<Flag> $items */
                    function maybeEmpty(array $items): ?Flag {
                        $last = null;
                        foreach ($items as $item) {
                            if ($last === null) {
                                $last = $item;
                                continue;
                            }
                        }
                        /** @psalm-check-type-exact $last = Flag|null */;
                        return $last;
                    }

                    /** @param non-empty-list<int> $items */
                    function unchangedOnSomePaths(array $items): bool {
                        $seen = false;
                        foreach ($items as $item) {
                            if ($item > 3) {
                                $seen = true;
                                continue;
                            }
                        }
                        /** @psalm-check-type-exact $seen = bool */;
                        return $seen;
                    }',
            ],
            'itemKeyedByTheValueIsForgottenOnEachIteration' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, int|string> $r
                     * @param list<string> $keys
                     */
                    function f(array $r, array $keys): void {
                        $k = 'z';
                        $r[$k] = 1;
                        foreach ($keys as $k) {
                            $y = $r[$k];
                            /** @psalm-check-type-exact $y = int|string */;
                            $r[$k] = 1;
                        }
                    }
                PHP,
            ],
            'itemKeyedByTheValueIsForgottenOnEachIterationUnderANarrowedKey' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, int|string> $r
                     * @param list<string> $keys
                     */
                    function f(array $r, array $keys): void {
                        $k = 'z';
                        $r[$k] = 1;
                        foreach ($keys as $k) {
                            if ($k === 'a') {
                                $y = $r[$k];
                                /** @psalm-check-type-exact $y = int|string */;
                            }
                            $r[$k] = 1;
                        }
                    }
                PHP,
            ],
            'itemAtTheKeyOfTheIterationIsSet' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{adults?: int, children?: int} $tickets */
                    function countTickets(array $tickets): int
                    {
                        $total = 0;
                        foreach ($tickets as $category => $_count) {
                            $total += $tickets[$category];
                        }

                        return $total;
                    }
                PHP,
            ],
            'itemAtTheKeyOfTheIterationIsSetUnderANarrowedKey' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a?: int, b?: string} $row */
                    function f(array $row): void {
                        foreach ($row as $k => $_) {
                            if ($k === 'a') {
                                $a = $row[$k];
                                /** @psalm-check-type-exact $a = int */;
                            }
                            $any = $row[$k];
                            /** @psalm-check-type-exact $any = int|string */;
                        }
                    }
                PHP,
            ],
            'itemAtTheKeyOfTheIterationIsSetWhenTheBodyWritesOrUnsetsItAfterwards' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a?: int, b?: int} $row */
                    function f(array $row): void {
                        foreach ($row as $k => $_) {
                            $row[$k] = $row[$k] * 2;
                            printf('%s: %d', $k, $row[$k]);
                            unset($row[$k]);
                        }
                    }
                PHP,
            ],
            'itemAtTheKeyOfTheIterationIsSetWhenTheBodyPassesTheArrayByValue' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, int> $row */
                    function size(array $row): int {
                        return count($row);
                    }

                    /** @param array{a?: int, b?: int} $row */
                    function f(array $row): void {
                        foreach ($row as $k => $_) {
                            echo $row[$k] / count($row), $k === array_key_last($row) ? '' : ',', size($row);
                        }
                    }
                PHP,
            ],
            'itemAtTheKeyOfTheIterationOverAnItemOrAPropertyIsSet' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @var array{a?: int, b?: int} */
                        private array $row = [];

                        private int $total = 0;

                        private static int $grand_total = 0;

                        /** @param array{row: array{a?: int, b?: int}} $data */
                        public function sum(array $data): int {
                            $sum = 0;
                            foreach ($this->row as $k => $_) {
                                $sum += $this->row[$k];
                                $this->total += $this->row[$k];
                                self::$grand_total += $this->row[$k];
                            }
                            foreach ($data['row'] as $k => $_) {
                                $sum += $data['row'][$k];
                            }
                            return $sum;
                        }
                    }
                PHP,
            ],
            'checkOfTheItemAtTheKeyOfTheIterationIsNotRedundant' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a?: int, b?: int} $row */
                    function f(array $row): void {
                        foreach ($row as $k => $_) {
                            if ($k === 'a' && isset($row[$k])) {
                                echo 'a';
                            }
                            if (isset($row[$k])) {
                                echo 'set';
                            }
                            echo $row[$k] ?? 'none';
                            if (array_key_exists($k, $row)) {
                                echo 'exists';
                            }
                        }
                    }
                PHP,
            ],
            'foreachOverAListTheCovariantTemplateOfNewInferredAsNeverHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template-covariant T of Countable */
                    final class Bounded {
                        /** @return list<T> */
                        public function all(): array {
                            return [];
                        }
                    }

                    function f(): void {
                        foreach ((new Bounded())->all() as $x) {
                            echo count($x);
                        }
                    }
                PHP,
            ],
            'foreachOverAnEmptyArrayHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        foreach ([] as $x) {
                            echo count($x);
                        }
                    }
                PHP,
            ],
            'foreachOverAnEmptyArrayVariableHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $items = [];

                        foreach ($items as $item) {
                            echo count($item);
                        }
                    }
                PHP,
            ],
            'foreachOverAListOfNeverHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (nothing() as $x) {
                            echo count($x);
                        }
                    }
                PHP,
            ],
            'foreachOverAnArrayOfNeverHasNoKeyAndNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return array<string, never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (nothing() as $k => $v) {
                            echo strlen($k), count($v);
                        }
                    }
                PHP,
            ],
            'foreachDestructuringAListOfNeverHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (nothing() as [$a, $b]) {
                            echo count($a), count($b);
                        }
                    }
                PHP,
            ],
            'foreachOverAnIterableOfNeverHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable<int, never> $items */
                    function f(iterable $items): void {
                        foreach ($items as $k => $x) {
                            echo $k, count($x);
                        }
                    }
                PHP,
            ],
            'foreachOverATraversableOfNeverHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param Traversable<int, never> $items */
                    function f(Traversable $items): void {
                        foreach ($items as $x) {
                            echo count($x);
                        }
                    }
                PHP,
            ],
            'foreachOverAnIteratorAggregateOfNeverHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @implements IteratorAggregate<int, never> */
                    final class Nothing implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            return new ArrayIterator([]);
                        }
                    }

                    function f(Nothing $nothing): void {
                        foreach ($nothing as $x) {
                            echo count($x);
                        }
                    }
                PHP,
            ],
            'foreachByReferenceOverAnEmptyArrayHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $items = [];

                        foreach ($items as &$item) {
                            $item = count($item);
                        }

                        unset($item);
                    }
                PHP,
            ],
            'foreachOverNeverStillGivesTheVariablesTheBodyWritesTheirTypeOfAnyLoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): bool {
                        $found = false;
                        $total = 0;

                        foreach (nothing() as $x) {
                            if (count($x) > 1) {
                                $found = true;
                            }

                            $total += count($x);
                        }

                        /** @psalm-check-type-exact $found = bool */;
                        /** @psalm-check-type-exact $total = int<0, max> */;

                        return $found;
                    }
                PHP,
            ],
            'foreachOverAnArrayTheOuterLoopFillsAfterItsFirstIterationStillChecksItsItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $input */
                    function f(array $input): int {
                        $seen = [];
                        $sum = 0;

                        foreach ($input as $i) {
                            foreach ($seen as $s) {
                                /** @psalm-check-type-exact $s = int */;
                                $sum += $s;
                            }

                            $seen[] = $i;
                        }

                        return $sum;
                    }
                PHP,
            ],
            'foreachOverNeverReportsNothingForWhatTheBodyDoesWithTheItem' => [
                'code' => <<<'PHP'
                    <?php
                    final class User {
                        public int $id = 0;

                        public function name(): string {
                            return '';
                        }
                    }

                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function takesUser(User $user): void {
                        echo $user->id;
                    }

                    function f(): int {
                        foreach (nothing() as $key => $user) {
                            $copy = $user;
                            echo $copy->id, $user->id, $user->name(), $user['a'], $user + 1, 'a' . $user;
                            echo (string) $user;
                            takesUser($user);
                            $users = [$user];
                            $users[$user] = 1;
                            foreach ($user as $inner) {
                                echo $inner;
                            }
                            if ($user instanceof User) {
                                echo $key + 1;
                            }
                            $closure = fn() => $user->id;
                            $user->id = 5;
                            echo json_encode([$user, $closure]);

                            return $user;
                        }

                        return 0;
                    }

                    function g(): void {
                        foreach (nothing() as [$a, $b]) {
                            echo count($a), count($b);
                        }
                    }
                PHP,
            ],
            'foreachOverNeverReportsNothingForTheChecksCallsAndReturnsOfTheItem' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public const C = 1;

                        public static function m(): int {
                            return 1;
                        }
                    }

                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function takesInt(int $i): int {
                        return $i;
                    }

                    /** @return Generator<int, mixed> */
                    function gen(): Generator {
                        foreach (nothing() as $item) {
                            yield $item;
                        }
                    }

                    function f(): void {
                        foreach (nothing() as $item) {
                            if (is_string($item) || is_int($item) || is_array($item) || is_object($item)) {
                                echo 1;
                            }

                            if ($item instanceof Foo) {
                                echo 2;
                            }

                            if ($item === 1 || $item == 'a') {
                                echo 3;
                            }

                            echo match ($item) {
                                1 => 'a',
                                default => 'b',
                            };

                            switch ($item) {
                                case 1:
                                    echo 4;
                                    break;
                                default:
                                    echo 5;
                            }

                            $item();
                            $item::m();
                            echo $item::C;
                            $object = new $item();
                            $copy = clone $item;
                            echo takesInt($item);
                            $typed = static fn(): int => $item;
                            $typedToo = function () use ($item): int {
                                return $item;
                            };
                            echo "x {$item} y $item";
                            echo json_encode([$object, $copy, $typed, $typedToo]);
                        }
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'foreachOverAnEmptyListOrAListOfIntsHasIntItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never>|list<int> */
                    function items(): array {
                        return [];
                    }

                    function f(): int {
                        foreach (items() as $item) {
                            /** @psalm-check-type-exact $item = int */;

                            return $item;
                        }

                        return 0;
                    }
                PHP,
            ],
            'arithmeticOnAVariableAssignedInTheSamePassIsExact' => [
                'code' => '<?php
                    /** @param 2 $n */
                    function takesTwo(int $n): void {
                        echo $n;
                    }

                    /** @param list<string> $list */
                    function f(array $list): void {
                        $names = ["a", "b", "c"];

                        foreach ($list as $_) {
                            $i = 0;
                            echo $names[$i++];
                            echo $names[$i++];
                            takesTwo($i);

                            $j = 5;
                            $j -= 2;
                            $j--;
                            takesTwo($j);

                            $k = 1;
                            $k = $k + 1;
                            takesTwo($k);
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
            'variableNotAssignedBeforeAContinueInsideALoopIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param non-empty-list<string> $candidates */
                    function pick(array $candidates): void {
                        foreach ([1, 2] as $_) {
                            foreach ($candidates as $candidate) {
                                if ($candidate === "y") {
                                    continue;
                                }
                                $picked = $candidate;
                                if ($picked !== "x") {
                                    break;
                                }
                            }
                            echo $picked;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'offsetAssertedBeforeABreakOfALoopOverALiteralListIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param array{A?: string, B?: string} $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                            if (rand(0, 1)) {
                                break;
                            }
                        }
                        echo $payload["B"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedAfterAContinueOfALoopOverALiteralListIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param array{A?: string, B?: string} $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            if (rand(0, 1)) {
                                continue;
                            }
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedAtAKeyVariableTheLoopReassignsIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            if (rand(0, 1)) {
                                $key = "C";
                            }
                            if (!isset($payload[$key]) || !is_string($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemChangedByAnOperatorAfterAnotherBranchWroteItInAnEarlierIterationIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param list<string> $lines */
                    function parse(array $lines): array {
                        $state = 0;
                        $key = "";
                        $texts = [];

                        foreach ($lines as $line) {
                            if ($line === "id") {
                                $state = 1;
                                $key = "z";
                            } elseif ($line === "str" && $key) {
                                $state = 4;
                                $texts[$key] = $line;
                            } elseif ($state === 4 && $key) {
                                $texts[$key] .= $line;
                            }
                        }

                        return $texts;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:33',
            ],
            'offsetAssertedInAnArrayTheLoopReassignsIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param array<array-key, mixed> $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            $payload = [];
                            $payload[$key] = "x";
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedInAnArrayTheLoopPassesByReferenceIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /**
                     * @param array{A?: string, B?: string} $a
                     * @param-out array{A?: string, B?: string} $a
                     */
                    function unsetSome(array &$a): void {
                        unset($a["A"]);
                    }

                    /** @param array{A?: string, B?: string} $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            unsetSome($payload);
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedInAnItemOfAnArrayTheLoopPassesByReferenceIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /**
                     * @param array{A?: string, B?: string} $a
                     * @param-out array{A?: string, B?: string} $a
                     */
                    function unsetSome(array &$a): void {
                        unset($a["A"]);
                    }

                    /** @param array{x: array{A?: string, B?: string}} $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            unsetSome($payload["x"]);
                            if (!isset($payload["x"][$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["x"]["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedInAnArrayALoopWritesThroughAReferenceIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param array{A?: string, B?: string} $payload */
                    function f(array $payload): void {
                        $unsetA = function () use (&$payload): void {
                            unset($payload["A"]);
                        };
                        foreach (["A", "B"] as $key) {
                            $unsetA();
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedAtAKeyVariableTheLoopPassesByReferenceIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param-out string $k */
                    function renameKey(string &$k): void {
                        $k = "C";
                    }

                    /** @param array{A?: string, B?: string, C?: string} $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            renameKey($key);
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedAtAKeyVariableAClosureWritesIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param array{A?: string, B?: string, C?: string} $payload */
                    function f(array $payload): void {
                        $setKey = function () use (&$key): void {
                            $key = "C";
                        };
                        foreach (["A", "B"] as $key) {
                            $setKey();
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedInALoopThatEvaluatesCodeIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param array{A?: string, B?: string} $payload */
                    function f(array $payload, string $code): void {
                        foreach (["A", "B"] as $key) {
                            eval($code);
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedBeforeAGotoOutOfALoopOverALiteralListIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param array{A?: string, B?: string} $payload */
                    function f(array $payload): void {
                        foreach (["A", "B"] as $key) {
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                            if (rand(0, 1)) {
                                goto end;
                            }
                        }
                        end:
                        echo $payload["B"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedAtTheValueOfAListOfEitherLengthIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param array{A?: string, B?: string} $payload */
                    function f(array $payload): void {
                        $keys = ["A"];
                        if (rand(0, 1)) {
                            $keys[] = "B";
                        }
                        foreach ($keys as $key) {
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["B"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedAtTheValueOfAListOfLiteralUnionsIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /**
                     * @param array{A?: string, B?: string} $payload
                     * @param list{"A"|"B", "A"|"B"} $keys
                     */
                    function f(array $payload, array $keys): void {
                        foreach ($keys as $key) {
                            if (!isset($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedAtTheValueOfAListOfUnknownLengthIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /**
                     * @param array<array-key, mixed> $payload
                     * @param non-empty-list<"A"|"B"> $keys
                     */
                    function f(array $payload, array $keys): void {
                        foreach ($keys as $key) {
                            if (!isset($payload[$key]) || !is_string($payload[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $payload["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetAssertedInTheValueVariableIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param array{A: array<array-key, mixed>, B: array<array-key, mixed>} $rows */
                    function f(array $rows): void {
                        foreach ($rows as $key => $row) {
                            if (!isset($row[$key]) || !is_string($row[$key])) {
                                throw new Exception();
                            }
                        }
                        echo $row["A"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationUnsetBeforeTheReadIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        foreach ($row as $k => $_) {
                            if (rand(0, 1)) {
                                unset($row[$k]);
                            }
                            echo $row[$k];
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationUnsetByAnEarlierIterationIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        foreach ($row as $k => $_) {
                            echo $row[$k];
                            unset($row['b']);
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationUnsetAtAnUnknownKeyIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        foreach ($row as $k => $_) {
                            unset($row[$other]);
                            echo $row[$k];
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationUnsetAfterTheKeyChangedIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        foreach ($row as $k => $_) {
                            echo $row[$k];
                            $k = $other;
                            unset($row[$k]);
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOfAnArrayReplacedByAnEarlierIterationIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        foreach ($row as $k => $_) {
                            echo $row[$k];
                            $row = $others;
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOfAnArrayPassedByReferenceIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param-out array{a?: int, b?: int} $row */
                    function clear(array &$row): void {
                        $row = [];
                    }

                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        foreach ($row as $k => $_) {
                            echo $row[$k];
                            clear($row);
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtAnotherKeyThanTheOneOfTheIterationIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        foreach ($row as $k => $_) {
                            $k = $other;
                            echo $row[$k];
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemOfAnotherArrayAtTheKeyOfTheIterationIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        foreach ($row as $k => $_) {
                            echo $others[$k];
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOfAnArrayWrittenThroughAReferenceIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array{a?: int, b?: int} $row
                     * @param array{a?: int, b?: int} $others
                     * @param 'a'|'b' $other
                     */
                    function f(array $row, array $others, string $other): void {
                        $reference = &$row;
                        foreach ($row as $k => $_) {
                            echo $row[$k];
                            $reference = [];
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'foreachKeyThatIsAlsoAnOffsetOfTheIteratedArrayReadsAnotherArray' => [
                'code' => <<<'PHP'
                    <?php
                    function takesInt(int $_i): void {}

                    /** @param array{a: array{a?: int, b?: int}, b: array{a?: string, b?: string}} $data */
                    function f(array $data): void {
                        $k = 'a';
                        foreach ($data[$k] as $k => $_) {
                            takesInt($data[$k][$k] ?? 0);
                        }
                    }
                PHP,
                'error_message' => 'InvalidScalarArgument',
            ],
            'foreachValueAssignedToTheIteratedArrayHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{row: array{a?: int, b?: int}} $data */
                    function f(array $data): void {
                        foreach ($data['row'] as $k => $data['row']) {
                            echo $data['row'][$k];
                        }
                    }
                PHP,
                'error_message' => 'InvalidArrayAccess',
            ],
            'foreachValueBoundToTheIteratedArrayHasNoItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a?: int, b?: int} $row */
                    function f(array $row): void {
                        $v = &$row;
                        foreach ($row as $k => $v) {
                            echo $row[$k];
                        }
                    }
                PHP,
                'error_message' => 'InvalidArrayAccess',
            ],
            'itemAtTheKeyOfTheIterationOverAnOffsetTheBodyChangesIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, array{a?: int, b?: int}> $data */
                    function f(array $data, string $i): void {
                        foreach ($data[$i] as $k => $_) {
                            echo $data[$i][$k];
                            $i = 'y';
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOverAnOffsetNamedLikeTheStartOfTheArrayIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, array{a?: int, b?: int}> $items */
                    function f(array $items, string $i): void {
                        foreach ($items[$i] as $k => $_) {
                            echo $items[$i][$k];
                            $i = 'y';
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOverAPropertyOfAReplacedObjectIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @var array{a?: int, b?: int} */
                        public array $row = [];
                    }

                    function f(A $a, A $other): void {
                        foreach ($a->row as $k => $_) {
                            echo $a->row[$k];
                            $a = $other;
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOverAPropertyWrittenThroughAnotherVariableIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @var array{a?: int, b?: int} */
                        public array $row = [];
                    }

                    function f(A $a, A $same): void {
                        foreach ($a->row as $k => $_) {
                            echo $a->row[$k];
                            $same->row = [];
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOverAGlobalAFunctionWritesIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    function resetRow(): void {
                        global $row;
                        $row = [];
                    }

                    /** @var array{a?: int, b?: int} $row */
                    $row = json_decode('{}', true);
                    foreach ($row as $k => $_) {
                        echo $row[$k];
                        resetRow();
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOverAGlobalWrittenThroughGlobalsIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array{a?: int, b?: int} $row */
                    $row = json_decode('{}', true);
                    foreach ($row as $k => $_) {
                        echo $row[$k];
                        $GLOBALS['row'] = [];
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationUnsetAfterTheKeyWasPassedByReferenceIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    function nextKey(string &$k): void {
                        $k = 'b';
                    }

                    /** @param array{a?: int, b?: int} $row */
                    function f(array $row): void {
                        foreach ($row as $k => $_) {
                            echo $row[$k];
                            nextKey($k);
                            unset($row[$k]);
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationUnsetAfterACharacterOfTheKeyWasWrittenIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a?: int, b?: int} $row */
                    function f(array $row): void {
                        foreach ($row as $k => $_) {
                            echo $row[$k];
                            $k[0] = 'b';
                            unset($row[$k]);
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationUnsetAfterAReferenceToTheKeyWasWrittenIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a?: int, b?: int} $row */
                    function f(array $row): void {
                        $k = 'a';
                        $reference = &$k;
                        foreach ($row as $k => $_) {
                            echo $row[$k];
                            $reference = 'b';
                            unset($row[$k]);
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOverAStaticPropertyWrittenThroughStaticIsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        /** @var array{a?: int, b?: int} */
                        public static array $row = [];

                        public function f(): void {
                            foreach (self::$row as $k => $_) {
                                echo self::$row[$k];
                                static::$row = [];
                            }
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'itemAtTheKeyOfTheIterationOverAPropertyIsPossiblyUndefinedAfterAYield' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @var array{a?: int, b?: int} */
                        public array $row = [];

                        /** @return Generator<int, int> */
                        public function f(): Generator {
                            foreach ($this->row as $k => $_) {
                                yield 1;
                                echo $this->row[$k];
                            }
                        }
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'undefinedVariableReadInALoopIsMixedOnEveryIteration' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    /** @param list<string> $rows */
                    function render(array $rows): void {
                        foreach ($rows as $_row) {
                            takesInt($campaignid);
                        }
                    }',
                'error_message' => 'MixedArgument',
                'error_levels' => ['UndefinedVariable'],
            ],
            'undefinedVariableAssignedOnAnotherPathIsMixedOnEveryIterationOfALoop' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    /** @param list<string> $rows */
                    function render(array $rows): void {
                        if (rand(0, 1)) {
                            $campaignid = 5;
                            return;
                        }
                        foreach ($rows as $_row) {
                            takesInt($campaignid);
                        }
                    }',
                'error_message' => 'MixedArgument',
                'error_levels' => ['UndefinedVariable'],
            ],
            'variableReadWhereUndefinedOnOnePathBeforeALoopKeepsWhatTheLoopAssigns' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    /** @param list<string> $rows */
                    function f(array $rows): void {
                        if (rand(0, 1)) {
                            $x = 1;
                        } else {
                            /** @psalm-suppress UndefinedVariable, MixedArgument */
                            takesInt($x);
                        }
                        foreach ($rows as $row) {
                            if (isset($x)) {
                                takesInt($x);
                            }
                            $x = $row;
                        }
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:42 - Argument 1 of takesInt expects int, but 1|string provided',
            ],
            'byRefOutParamAfterAnUndefinedReadInALoopKeepsItsType' => [
                'code' => '<?php
                    function takesString(string $_s): void {}

                    /** @param list<string> $rows */
                    function f(array $rows): void {
                        foreach ($rows as $row) {
                            /** @psalm-suppress UndefinedVariable, MixedArgument */
                            if (is_string($matches)) {
                                takesString($matches);
                            }
                            if (preg_match("/a/", $row, $matches)) {
                                takesString($matches[0]);
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'invalidGeneratorIteratorShowsTheRefinedSendType' => [
                'code' => '<?php
                    /** @return Generator<int, int, non-empty-string, void> */
                    function g(): Generator {
                        $x = yield 1;
                        echo $x;
                    }

                    foreach (g() as $_) {}',
                'error_message' => 'non-null send() type Generator<int, int, non-empty-string',
            ],
            'possiblyInvalidGeneratorIteratorShowsTheSendType' => [
                'code' => '<?php
                    /** @param list<int>|Generator<int, int, string, void> $a */
                    function f($a): void {
                        foreach ($a as $_) {}
                    }',
                'error_message' => 'Cannot iterate over generator with non-null send() type Generator<int, int, string',
            ],
            'nullableIteratorShowsTheRefinedType' => [
                'code' => '<?php
                    /** @param list{5, non-empty-string}|null $a */
                    function f(?array $a): void {
                        foreach ($a as $_) {}
                    }',
                'error_message' => 'PossiblyNullIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34 - Cannot iterate over nullable var list{5, non-empty-string}|null',
            ],
            'propertyNarrowedBeforeTheLoopIsForgottenAfterABreakReassigningItsObject' => [
                'code' => '<?php
                    final class D {
                        public function imm(): string {
                            return "";
                        }
                    }

                    final class O {
                        public ?D $p = null;
                    }

                    /** @param list<int> $l */
                    function reassign(O $o, array $l): string {
                        if ($o->p === null) {
                            return "";
                        }

                        foreach ($l as $_) {
                            $o = new O();
                            break;
                        }

                        return $o->p->imm();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'propertyNarrowedBeforeNestedLoopsIsForgottenAfterABreak2ReassigningItsObject' => [
                'code' => '<?php
                    final class D {
                        public function imm(): string {
                            return "";
                        }
                    }

                    final class O {
                        public ?D $p = null;
                    }

                    /** @param list<int> $l */
                    function reassign(O $o, array $l): string {
                        if ($o->p === null) {
                            return "";
                        }

                        foreach ($l as $_) {
                            while (true) {
                                $o = new O();
                                break 2;
                            }
                        }

                        return $o->p->imm();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'offsetNarrowedBeforeTheLoopIsForgottenAfterABreakReassigningItsArray' => [
                'code' => '<?php
                    /** @param array{k: int|null} $a */
                    function reassign(array $a): int {
                        if ($a["k"] === null) {
                            return 0;
                        }

                        foreach ([1] as $_) {
                            $a = ["k" => null];
                            break;
                        }

                        return $a["k"] + 1;
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'varUnsetBeforeContinueIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $items */
                    function f(array $items): void {
                        $x = 0;
                        foreach ($items as $i) {
                            if ($i) {
                                unset($x);
                                continue;
                            }
                            $x = 5;
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varConditionallyUnsetInTheBodyIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function f(array $items): void {
                        $x = 0;
                        foreach ($items as $i) {
                            if ($i) {
                                unset($x);
                            }
                            echo $i;
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varUnsetBeforeBreakIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function f(array $items): void {
                        $x = 0;
                        foreach ($items as $i) {
                            if ($i) {
                                unset($x);
                                break;
                            }
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varUnsetBeforeOneOfSeveralBreaksIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function f(array $items, bool $other): void {
                        $x = 0;
                        foreach ($items as $i) {
                            if ($i) {
                                unset($x);
                                break;
                            }
                            if ($other) {
                                break;
                            }
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varUnsetBeforeOneOfSeveralContinuesIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @param list<int> $items */
                    function f(array $items, bool $other): void {
                        $x = 0;
                        foreach ($items as $i) {
                            if ($i) {
                                unset($x);
                                continue;
                            }
                            if ($other) {
                                continue;
                            }
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varUnsetBeforeContinueOfTheOuterLoopIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /**
                     * @param list<int> $a
                     * @param list<int> $b
                     */
                    function f(array $a, array $b): void {
                        $x = 0;
                        foreach ($a as $v) {
                            foreach ($b as $w) {
                                if ($w) {
                                    unset($x);
                                    continue 2;
                                }
                            }
                            $x = 1;
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'foreachIteratedExpressionAssertedTwiceInTheLoop' => [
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
                    }

                    function f(Entity $entity): void {
                        foreach ([$entity->getIdAssert(), $entity->getIdAssert()] as $_) {
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'foreachOverATemplateReportsEveryTypeOfItsBound' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T of int|stdClass
                     * @param T|list<int> $a
                     */
                    function f($a): void {
                        foreach ($a as $_) {}
                    }
                    PHP,
                'error_message' => 'PossibleRawObjectIteration',
            ],
            'foreachOverANullableIntReportsTheInt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param int|null $a */
                    function f($a): void {
                        /** @psalm-suppress PossiblyNullIterator */
                        foreach ($a as $_) {}
                    }
                    PHP,
                'error_message' => 'InvalidIterator',
            ],
            'foreachOverANullableRegularObjectReportsTheObject' => [
                'code' => <<<'PHP'
                    <?php
                    function f(?stdClass $a): void {
                        /** @psalm-suppress PossiblyNullIterator */
                        foreach ($a as $_) {}
                    }
                    PHP,
                'error_message' => 'RawObjectIteration',
            ],
            'foreachOverANullableIteratorInAPureFunctionIsImpure' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-pure
                     * @param ArrayIterator<int, string>|null $a
                     */
                    function f(?ArrayIterator $a): int {
                        /** @psalm-suppress PossiblyNullIterator */
                        foreach ($a as $_) {}

                        return 1;
                    }
                    PHP,
                'error_message' => 'ImpureMethodCall',
            ],
            'foreachLiteralSelectedByAComparisonOfItselfStaysAUnionOfLiterals' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $words */
                    function f(array $words): int {
                        $a = 0;
                        foreach ($words as $_) {
                            $a = ($a > 5 ? 1 : 2) + 1;
                        }
                        return $a;
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:15',
            ],
            'foreachReadBeforeAReferenceAssignment' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $arr): void {
                        foreach ($arr as $k => $_) {
                            if ($k) {
                                echo $r;
                            }
                            $r = &$arr[$k];
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:18',
            ],
            'foreachKeyBoundByReferenceToTheValueAssignsItTheNextKey' => [
                'code' => <<<'PHP'
                    <?php
                    final class C {
                        public function run(): void {}
                    }

                    /** @param list<C> $xs */
                    function f(array $xs): void {
                        foreach ($xs as $k => $v) {
                            $v->run();
                            $k =& $v;
                        }
                    }
                    PHP,
                'error_message' => 'InvalidMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:13',
            ],
            'foreachReadOfAVariableAssignedOnlyBeforeContinue' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $arr): void {
                        foreach ($arr as $v) {
                            if (rand(0, 1)) {
                                echo $x;
                            }
                            if ($v) {
                                $x = 1;
                                continue;
                            }
                            break;
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:18',
                'error_levels' => ['MixedAssignment'],
            ],
            'foreachReadBeforeTheValueOfAnInnerForeach' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $xs, array $ys): void {
                        foreach ($xs as $_) {
                            if (rand(0, 1)) {
                                echo $v;
                            }
                            foreach ($ys as $v) {}
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:18',
            ],
            'foreachReadBeforeTheKeyOfAnInnerForeachOverANonEmptyArray' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $xs): void {
                        foreach ($xs as $_) {
                            if (rand(0, 1)) {
                                echo $k;
                            }
                            foreach (["a" => 1] as $k => $_v) {}
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:18',
            ],
            'foreachReadBeforeAStaticDeclaration' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $xs): void {
                        foreach ($xs as $_) {
                            if (rand(0, 1)) {
                                echo $s;
                            }
                            static $s = 1;
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:18',
            ],
            'foreachReadBeforeANestedListAssignment' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $xs): void {
                        foreach ($xs as $_) {
                            if (rand(0, 1)) {
                                echo $n;
                            }
                            [[$n]] = [[1]];
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:18',
            ],
            'counterNoIterationGetsToTheIncrementOfKeepsItsValue' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $args */
                    function f(array $args): void {
                        $position = 0;
                        foreach ($args as $arg) {
                            if ($arg !== "" && $position === 0) {
                                continue;
                            }
                            echo $arg !== "" ? $position++ : "none";
                        }
                    }
                    PHP,
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:15',
            ],
            'counterOnlyIncrementedPastWhatItStartsWithKeepsItsValue' => [
                'code' => <<<'PHP'
                    <?php
                    $i = 0;
                    while (rand(0, 1)) {
                        if ($i > 0) {
                            $i++;
                        }
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:9',
            ],
            'counterOnlyIncrementedInAnElseifPastWhatItStartsWithKeepsItsValue' => [
                'code' => <<<'PHP'
                    <?php
                    $i = 0;
                    while (rand(0, 1)) {
                        if ($i === 0) {
                            echo "a";
                        } elseif (rand(0, 1)) {
                            $i++;
                        }
                    }
                    PHP,
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:9',
            ],
            'counterOnlyIncrementedInAnElsePastWhatItStartsWithKeepsItsValue' => [
                'code' => <<<'PHP'
                    <?php
                    $i = 0;
                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            echo "a";
                        } elseif ($i === 0) {
                            echo "b";
                        } else {
                            $i++;
                        }
                    }
                    PHP,
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:15',
            ],
            'counterOnlyIncrementedInAnExpressionPastWhatItStartsWithKeepsItsValue' => [
                'code' => <<<'PHP'
                    <?php
                    $i = 0;
                    while (rand(0, 1)) {
                        echo $i > 0 ? $i++ : "none";
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:10',
            ],
            'listOnlyPushedToWhenNotEmptyStaysEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    $list = [];
                    while (rand(0, 1)) {
                        if ($list === []) {
                            continue;
                        }
                        $list[] = 1;
                    }
                    PHP,
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:9',
            ],
            'arrayIteratedByForeachIsNotNonEmptyAfterIt' => [
                'code' => '<?php
                    /** @param non-empty-array<int> $vals */
                    function check(array $vals): void {
                        foreach ($vals as $_val) {
                        }

                        if ($vals) {
                            echo 1;
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'foreachBreakBeforeDefinitionInAFunction' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $items */
                    function f(array $items): void {
                        foreach ($items as $item) {
                            if (rand()) {
                                break;
                            }

                            $x = $item;

                            if (rand()) {
                                break;
                            }
                        }

                        echo $x;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:10',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'foreachBreakOfTheOuterLoopBeforeDefinition' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        for ($i = 0; $i < 3; $i++) {
                            foreach ([1, 2] as $j) {
                                if (rand()) {
                                    break 2;
                                }

                                $z = 1;
                            }
                        }

                        echo $z;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:10',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'variableAssignedBeforeABreakOfTheOuterLoopIsUndefinedAfterTheInnerLoop' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, bool $c): void {
                        foreach ($l as $_) {
                            while (true) {
                                if ($c) {
                                    $r = 1;
                                    break 2;
                                }
                                break;
                            }
                            echo $r;
                        }
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:34 - Cannot find referenced variable $r',
            ],
            'variableAssignedBeforeABreakOfTheCaseIsUndefinedAfterTheInnerLoop' => [
                'code' => '<?php
                    function f(string $s, bool $c, bool $d): void {
                        switch ($s) {
                            case "A":
                                while (true) {
                                    if ($d) {
                                        echo "d";
                                    } elseif ($c) {
                                        $r = 1;
                                        break 2;
                                    }
                                    break;
                                }
                                echo $r;
                                break;
                        }
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:38 - Cannot find referenced variable $r',
            ],
            'variableAssignedInACaseLeavingTwoLoopsIsUndefinedAfterTheInnerLoop' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, int $s): void {
                        foreach ($l as $_) {
                            foreach ($l as $_k) {
                                switch ($s) {
                                    case 1:
                                        $r = 1;
                                        break 3;
                                }
                            }
                            echo $r;
                        }
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:34 - Cannot find referenced variable $r',
            ],
            'variableAssignedBeforeAContinueOfTheOuterLoopIsPossiblyUndefinedAfterTheInnerLoop' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, bool $c): void {
                        foreach ($l as $_) {
                            while (true) {
                                if ($c) {
                                    $r = 1;
                                    continue 2;
                                }
                                break;
                            }
                            echo $r;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:34',
            ],
            'variableAssignedInAnElseBeforeABreakOfTheOuterLoopIsUndefinedAfterTheInnerLoop' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, bool $c): void {
                        foreach ($l as $_) {
                            while (true) {
                                if (!$c) {
                                    echo "c";
                                } else {
                                    $r = 1;
                                    break 2;
                                }
                                break;
                            }
                            echo $r;
                        }
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:34 - Cannot find referenced variable $r',
            ],
            'variableAssignedBeforeABreakOfTheOuterLoopInTheInnerLoopBodyIsUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l, bool $b): void {
                        foreach ($l as $_) {
                            while ($b) {
                                $r = 1;
                                break 2;
                            }
                            echo $r;
                        }
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34 - Cannot find referenced variable $r',
            ],
            'variableTheConditionOfTheInnerLoopAssignsIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /**
                     * @param list<int> $l
                     * @param resource $h
                     */
                    function f(array $l, $h): void {
                        foreach ($l as $i) {
                            while ($i > 0 && ($b = fgets($h)) !== false) {
                                break 2;
                            }
                            var_dump($b);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:38 - Possibly undefined variable $b',
            ],
            'variableThePostExpressionsAssignIsPossiblyUndefinedAfterALoopWhoseBodyContinues' => [
                'code' => '<?php
                    function f(int $n, bool $c): void {
                        for ($i = 0; $i < $n; $i++, $p = $i) {
                            if ($c) {
                                continue;
                            }
                            return;
                        }
                        echo $p;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:30 - Possibly undefined variable $p',
            ],
            'variableThePostExpressionsOfAnInnerLoopAssignIsPossiblyUndefinedAfterItWhenItsBodyContinues' => [
                'code' => '<?php
                    function f(int $n, bool $c): void {
                        while (rand(0, 1)) {
                            for ($i = 0; $i < $n; $i++, $p = $i) {
                                if ($c) {
                                    continue;
                                }
                                break 2;
                            }
                            echo $p;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34 - Possibly undefined variable $p',
            ],
            'variableAssignedBeforeABreakOfTheOuterLoopInAnInnerLoopThatRunsAgainIsUndefinedAfterIt' => [
                'code' => '<?php
                    function f(bool $a, bool $b, bool $c): void {
                        while ($a) {
                            while ($b) {
                                $g = 1;
                                if ($c) {
                                    break 2;
                                }
                                return;
                            }
                            echo $g;
                        }
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:34 - Cannot find referenced variable $g',
            ],
            'variableAssignedInAFinallyABreakRunsIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    function f(bool $c): void {
                        while (true) {
                            if ($c) {
                                try {
                                    break;
                                } finally {
                                    $r = 1;
                                }
                            }
                            break;
                        }
                        echo $r;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:30',
            ],
            'variableAssignedInAFinallyABreakOfACaseRunsIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    function f(int $s): void {
                        while (true) {
                            switch ($s) {
                                case 1:
                                    try {
                                        break 2;
                                    } finally {
                                        $r = 1;
                                    }
                            }
                            break;
                        }
                        echo $r;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:30',
            ],
            'variableTheTryAndTheFinallyABreakRunsAssignIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    function f(bool $x, bool $c): void {
                        while (true) {
                            if ($x) {
                                try {
                                    if ($c) {
                                        break;
                                    }
                                    $r = 1;
                                } finally {
                                    $r = 2;
                                }
                                return;
                            }
                            break;
                        }
                        echo $r;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:30 - Possibly undefined variable $r',
            ],
            'variableAssignedInAFinallyAContinueOfTheOuterLoopRunsIsPossiblyUndefinedInItsNextIteration' => [
                'code' => '<?php
                    function f(bool $c, int $n): void {
                        for ($i = 0; $i < $n; $i++) {
                            while (true) {
                                if ($c) {
                                    try {
                                        continue 2;
                                    } finally {
                                        $s = 1;
                                    }
                                }
                                break;
                            }
                            echo $s;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:34 - Possibly undefined variable $s',
            ],
            'variableAssignedInTheFinallysAContinueOfTheOuterLoopRunsIsPossiblyUndefinedInItsNextIteration' => [
                'code' => '<?php
                    function f(bool $c, int $n): void {
                        for ($i = 0; $i < $n; $i++) {
                            while (true) {
                                if ($c) {
                                    try {
                                        try {
                                            continue 2;
                                        } finally {
                                            $r = 1;
                                        }
                                    } finally {
                                        $s = 1;
                                    }
                                }
                                break;
                            }
                            echo $s . $r;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:34 - Possibly undefined variable $s',
            ],
            'variableAssignedInTheFinallysABreakRunsIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    function f(bool $c): void {
                        while (true) {
                            if ($c) {
                                try {
                                    try {
                                        break;
                                    } finally {
                                        $r = 1;
                                    }
                                } finally {
                                    $q = 1;
                                }
                            }
                            break;
                        }
                        echo $q . $r;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:30 - Possibly undefined variable $q',
            ],
            'issetOfAKeyTheItemsDoNotHaveInAForeachByReferenceKeepsTheLaterReadInvalid' => [
                'code' => '<?php
                    /** @param list<string> $labels */
                    function dump(array $labels): void {
                        $rows = [];

                        foreach ($labels as $l) {
                            $rows[] = ["label" => $l, "value" => ""];
                        }

                        foreach ($rows as &$row) {
                            /** @psalm-suppress InvalidArrayOffset */
                            if (isset($row["name"])) {
                                $row["value"] = "y";
                            }
                        }

                        unset($row);

                        foreach ($rows as $item) {
                            echo $item["name"];
                        }
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:34',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'iteratorCurrentNullStaysWhenTheTemplateValueIsNullable' => [
                'code' => '<?php
                    class Foo {
                        public function bar(): void {}
                    }

                    /**
                     * @implements Iterator<int, Foo|null>
                     */
                    class FooIterator implements Iterator {
                        /** @var list<Foo> */
                        private array $items = [];
                        private int $position = 0;

                        public function current(): ?Foo {
                            return $this->items[$this->position] ?? null;
                        }

                        public function next(): void {
                            $this->position++;
                        }

                        public function key(): ?int {
                            return $this->valid() ? $this->position : null;
                        }

                        public function valid(): bool {
                            return $this->position < count($this->items);
                        }

                        public function rewind(): void {
                            $this->position = 0;
                        }
                    }

                    function f(FooIterator $iterator): void {
                        foreach ($iterator as $foo) {
                            $foo->bar();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'variableAssignedOnlyInTheRightOperandOfAnOrConditionIsPossiblyUndefinedInTheLoopBody' => [
                'code' => '<?php
                    function check(string $value): bool {
                        return $value === "a";
                    }

                    /** @param list<string> $items */
                    function collect(array $items): void {
                        foreach ($items as $item) {
                            if (rand(0, 1) || check($file = $item)) {
                                echo $file;
                            }
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:38',
            ],
            'variableAssignedAfterABreakTwoLevelsOutIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param non-empty-list<non-empty-list<string>> $rows */
                    function pick(array $rows): void {
                        foreach ([1, 2] as $_) {
                            foreach ($rows as $row) {
                                foreach ($row as $cell) {
                                    if ($cell === "x") {
                                        break 2;
                                    }
                                    $picked = $cell;
                                }
                            }
                            echo $picked;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedBeforeABreakTwoLevelsOutButNotBeforeAnEarlierBreakIsPossiblyUndefined' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $xs
                     * @param list<int> $ys
                     */
                    function pick(array $xs, array $ys): void {
                        foreach ($xs as $x) {
                            if ($x === 3) {
                                break;
                            }
                            foreach ($ys as $y) {
                                if ($y === 1) {
                                    $picked = 1;
                                    break 2;
                                }
                            }
                            $picked = 2;
                        }
                        echo $picked;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedAfterABreakInsideALoopIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    /** @param non-empty-list<string> $candidates */
                    function pick(array $candidates): void {
                        foreach ([1, 2] as $_) {
                            foreach ($candidates as $candidate) {
                                if ($candidate === "x") {
                                    break;
                                }
                                $picked = $candidate;
                            }
                            echo $picked;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'foreachKeyAndDestructuredValueNotNullAfterBreakingLoopOnNonEmptyArray' => [
                'code' => '<?php
                    /** @param non-empty-array<int, array{int, string|null}> $argument_map */
                    function f(array $argument_map, int $offset): ?string {
                        $start_pos = null;
                        $end_pos = null;
                        $reference = null;
                        foreach ($argument_map as $start_pos => [$end_pos, $possible_reference]) {
                            if ($offset < $start_pos) {
                                break;
                            }
                            if ($offset > $end_pos) {
                                continue;
                            }
                            $reference = $possible_reference;
                        }
                        if ($reference === null || $start_pos === null || $end_pos === null) {
                            return null;
                        }
                        return $reference;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'switchVariableWithContinueOnce' => [
                'code' => '<?php
                    foreach (["a", "b", "c"] as $letter) {
                        switch ($letter) {
                            case "b":
                                $foo = 1;
                                break;
                            case "c":
                                $foo = 2;
                                break;
                            default:
                                continue;
                        }

                        $moo = $foo;
                    }',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
                'error_levels' => ['ContinueTargetingSwitch'],
            ],
            'possiblyUndefinedArrayInForeach' => [
                'code' => '<?php
                    foreach ($_GET as $_b) {
                        $array[] = "hello";
                    }

                    echo $array;',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - Possibly undefined ' .
                    'global variable $array, first seen on line 3',
            ],
            'possibleUndefinedVariableInForeachAndIfWithBreak' => [
                'code' => '<?php
                    foreach ([1,2,3,4] as $i) {
                        if ($i === 1) {
                            $a = true;
                            break;
                        }
                    }

                    echo $a;',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:26 - Possibly undefined ' .
                    'global variable $a, first seen on line 4',
            ],
            'possibleUndefinedVariableInForeachAndIf' => [
                'code' => '<?php
                    foreach ([1,2,3,4] as $i) {
                        if ($i === 1) {
                            $a = true;
                        }

                        echo $a;
                    }',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30 - Possibly undefined ' .
                    'global variable $a, first seen on line 4',
            ],
            'implicitFourthLoopWithBadReturnType' => [
                'code' => '<?php
                    function test(): int {
                      $x = 0;
                      $y = 1;
                      $z = 2;
                      foreach ([0, 1, 2] as $i) {
                        $x = $y;
                        $y = $z;
                        $z = "hello";
                      }
                      return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'possiblyNullCheckInsideForeachWithNoLeaveStatement' => [
                'code' => '<?php
                    class A {
                        /** @return array<A|null> */
                        public static function loadMultiple()
                        {
                            return [new A, null];
                        }

                        /** @return void */
                        public function barBar() {

                        }
                    }

                    foreach (A::loadMultiple() as $a) {
                        if ($a === null) {
                            // do nothing
                        }

                        $a->barBar();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'redundantConditionInForeachIf' => [
                'code' => '<?php
                    $a = false;

                    foreach (["a", "b", "c"] as $tag) {
                        if (!$a) {
                            $a = true;
                            break;
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'redundantConditionInForeachWithIfElse' => [
                'code' => '<?php
                    $a = false;

                    foreach (["a", "b", "c"] as $tag) {
                        if (!$a) {
                            if (rand(0, 1)) {
                                $a = true;
                                break;
                            } else {
                                $a = true;
                                break;
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'continueTooManyLevels' => [
                'code' => '<?php
                    foreach ([1, 2] as $i) {
                        continue 2;
                    }',
                'error_message' => 'ContinueOutsideLoop - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'breakTooManyLevels' => [
                'code' => '<?php
                    foreach ([1, 2] as $i) {
                        foreach ([3, 4] as $j) {
                            break 3;
                        }
                    }',
                'error_message' => 'ContinueOutsideLoop - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'continueTooManyLevelsInSwitch' => [
                'code' => '<?php
                    foreach ([1, 2] as $i) {
                        switch ($i) {
                            case 1:
                                continue 3;
                        }
                    }',
                'error_message' => 'ContinueOutsideLoop - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'continueThreeFromThreeLoopsSkipsTheRestOfTheMiddleLoop' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function f(array $a): void {
                        foreach ($a as $_) {
                            $x = null;
                            foreach ($a as $_b) {
                                if ($x !== null) {
                                    echo "seen";
                                }
                                foreach ($a as $v) {
                                    if ($v === 1) {
                                        $x = 1;
                                        continue 3;
                                    }
                                }
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37',
            ],
            'possiblyUndefinedVariableInForeachDueToBreakBefore' => [
                'code' => '<?php
                    foreach ([1, 2, 3, 4] as $b) {
                        if (rand(0, 1)) {
                            break;
                        }
                        $car = "Volvo";
                    }

                    echo $car;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'continueOutsideLoop' => [
                'code' => '<?php
                    continue;',
                'error_message' => 'ContinueOutsideLoop',
            ],
            'invalidIterator' => [
                'code' => '<?php
                    foreach (5 as $a) {

                    }',
                'error_message' => 'InvalidIterator',
            ],
            'rawObjectIteration' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;
                    }

                    $arr = new A;

                    foreach ($arr as $a) {}',
                'error_message' => 'RawObjectIteration',
            ],
            'possibleRawObjectIteration' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;
                    }

                    class B extends A {}

                    function bar(A $a): void {}

                    $arr = [];

                    if (rand(0, 10) > 5) {
                        $arr[] = new A;
                    } else {
                        $arr = new B;
                    }

                    foreach ($arr as $a) {
                        bar($a);
                    }',
                'error_message' => 'PossibleRawObjectIteration',
            ],
            'possibleRawObjectIterationInAUnionWithAnIterator' => [
                'code' => '<?php
                    final class A {}

                    /** @param Iterator<int, string>|A $a */
                    function f($a): void {
                        foreach ($a as $_) {}
                    }',
                'error_message' => 'PossibleRawObjectIteration',
            ],
            'undefinedMagicMethodCalledInTheLoopOverAUnionWithAnIterator' => [
                'code' => <<<'PHP'
                    <?php
                    /** @method void foo() */
                    final class M {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @param M|ArrayIterator<string, int> $x */
                    function f(M|ArrayIterator $x): void {
                        /** @psalm-suppress PossibleRawObjectIteration */
                        foreach ($x as $_) {
                            $x->current();
                        }
                    }
                    PHP,
                'error_message' => 'UndefinedMagicMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:13',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyInvalidIteratorInAUnionWithAnIterator' => [
                'code' => '<?php
                    /** @param Iterator<int, string>|int $a */
                    function f($a): void {
                        /** @psalm-suppress MixedAssignment */
                        foreach ($a as $_) {}
                    }',
                'error_message' => 'PossiblyInvalidIterator',
            ],
            'possiblyInvalidIteratorInAUnionWithATraversable' => [
                'code' => '<?php
                    /** @param Traversable<int, string>|int $a */
                    function f($a): void {
                        foreach ($a as $_) {}
                    }',
                'error_message' => 'PossiblyInvalidIterator',
            ],
            'intersectionWithATemplateMayBeAnyTypeOfItsBound' => [
                'code' => '<?php
                    interface Named {}
                    /** @implements Iterator<int, int> */
                    abstract class Ints implements Iterator {
                        /** @psalm-mutation-free */
                        abstract public function current(): int;
                        /** @psalm-mutation-free */
                        abstract public function key(): int;
                        /** @psalm-mutation-free */
                        abstract public function valid(): bool;
                        /** @psalm-mutation-free */
                        abstract public function next(): void;
                        /** @psalm-mutation-free */
                        abstract public function rewind(): void;
                    }
                    /** @implements Iterator<int, int> */
                    abstract class Printed implements Iterator {
                        public function current(): int { echo 1; return 1; }
                        public function key(): int { echo 1; return 1; }
                        public function valid(): bool { echo 1; return false; }
                        public function next(): void { echo 1; }
                        public function rewind(): void { echo 1; }
                    }

                    /**
                     * @template T of Ints|Printed
                     * @param Named&T $a
                     * @psalm-pure
                     */
                    function sum($a): int {
                        $sum = 0;
                        foreach ($a as $v) {
                            $sum += $v;
                        }
                        return $sum;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'possibleRawObjectIterationFromIsset' => [
                'code' => '<?php
                    function foo(array $a) : void {
                        if (isset($a["a"]["b"])) {
                            foreach ($a["a"] as $c) {}
                        }
                    }',
                'error_message' => 'PossibleRawObjectIteration',
            ],
            'ifSpecificNonEmptyValues' => [
                'code' => '<?php
                    foreach ([1, 2, 3] as $i) {
                        $a = $i;
                    }

                    if ($a) {}',
                'error_message' => 'RedundantCondition',
            ],
            'ifSpecificNonEmptyStringValues' => [
                'code' => '<?php
                    foreach (["1", "2", "3"] as $i) {
                        $a = $i;
                    }

                    if ($a) {}',
                'error_message' => 'RedundantCondition',
            ],
            'arrayCanBeEmptyOutsideTheLoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return non-empty-array */
                    function f(array $a): array {
                        foreach ($a as $_) {
                        }
                        return $a;
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'generatorWithNonNullableSend' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return Generator<int,int,string,string> */
                    function gen() : Generator {
                        return yield 1;
                    }
                    $gen = gen();
                    foreach ($gen as $i) {}
                PHP,
                'error_message' => 'InvalidIterator',
            ],
            'foreachBreakBeforeDefinitionAndBreakAfter' => [
                'code' => '<?php
                    foreach ([1, 2, 3, 4] as $_) {
                        if (rand(0, 1)) {
                            break;
                        }

                        $car = "Volvo";

                        if (rand(0, 1)) {
                            break;
                        }
                    }

                    echo $car;',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:26',
            ],
            'foreachOverNonEmptyArrayVarNotAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        foreach ([1, 2] as $_) {
                            if (rand(0, 1)) {
                                continue;
                            }
                            $z = 2;
                        }

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'foreachWidenedArgumentOfAnObjectIsNoOtherType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }
                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /** @param Collection<string> $strings */
                    function takesStrings(Collection $strings): void { $strings->add("a"); }

                    function f(): void {
                        $m = new Collection([1]);
                        foreach ([1, 2, 3, 4, 5] as $_) {
                            $m = $m->map(fn(int $i): int => $i + 1);
                        }
                        takesStrings($m);
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'foreachOverNeverLeavesAVariableOnlyItsBodyAssignsPossiblyUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): int {
                        foreach (nothing() as $x) {
                            $seen = 1;
                        }

                        return $seen;
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:16',
            ],
            'foreachOverNeverDoesNotSilenceTheRestOfTheLoopItIsIn' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    /** @param list<int> $ints */
                    function f(array $ints): void {
                        foreach ($ints as $i) {
                            foreach (nothing() as $x) {
                                echo count($x);
                            }

                            echo strlen($i);
                        }
                    }
                PHP,
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:25',
            ],
            'foreachOverAListOfNeverStillReportsUndefinedFunctionOfTheBody' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (nothing() as $item) {
                            echo count($item);
                            undefined_function();
                        }
                    }
                PHP,
                'error_message' => 'UndefinedFunction',
            ],
            'propertyAFunctionWritesThroughItsParameterOnlyBeforeABreakKeepsItsTypeBeforeTheLoop' => [
                'code' => <<<'PHP'
                    <?php
                    final class Job {
                        public bool $failed = false;
                    }

                    function runStep(Job $job, string $step): void {
                        if ($step === '') {
                            $job->failed = true;
                        }
                    }

                    /** @param list<string> $steps */
                    function runLast(Job $job, array $steps): void {
                        $job->failed = false;

                        foreach ($steps as $step) {
                            if ($job->failed) {
                                echo 'never';
                            }

                            if ($step === 'last') {
                                runStep($job, $step);
                                break;
                            }
                        }
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:13',
            ],
            'foreachOverAStaleEmptyPropertyStillReportsUndefinedFunctionOfTheBody' => [
                'code' => <<<'PHP'
                    <?php
                    final class Collector {
                        /** @var list<int> */
                        public array $ids = [];
                    }

                    function f(): void {
                        $c = new Collector();
                        $c->ids = [];
                        // a closure called through a variable: what it writes is not followed, so $c->ids stays []
                        $fill = function (Collector $c): void {
                            $c->ids[] = 1;
                        };
                        $fill($c);

                        foreach ($c->ids as $item) {
                            echo count($item);
                            undefined_function();
                        }
                    }
                PHP,
                'error_message' => 'UndefinedFunction',
            ],
            'foreachOverAListOfNeverStillReportsUndefinedVariableOfTheBody' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (nothing() as $item) {
                            echo count($item);
                            echo $undefined;
                        }
                    }
                PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'foreachOverAStaleEmptyPropertyStillReportsUndefinedVariableOfTheBody' => [
                'code' => <<<'PHP'
                    <?php
                    final class Collector {
                        /** @var list<int> */
                        public array $ids = [];
                    }

                    function f(): void {
                        $c = new Collector();
                        $c->ids = [];
                        // a closure called through a variable: what it writes is not followed, so $c->ids stays []
                        $fill = function (Collector $c): void {
                            $c->ids[] = 1;
                        };
                        $fill($c);

                        foreach ($c->ids as $item) {
                            echo count($item);
                            echo $undefined;
                        }
                    }
                PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'foreachOverAListOfNeverStillReportsInvalidArgumentOfTheBody' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (nothing() as $item) {
                            echo count($item);
                            echo strlen([]);
                        }
                    }
                PHP,
                'error_message' => 'InvalidArgument',
            ],
            'foreachOverAStaleEmptyPropertyStillReportsInvalidArgumentOfTheBody' => [
                'code' => <<<'PHP'
                    <?php
                    final class Collector {
                        /** @var list<int> */
                        public array $ids = [];
                    }

                    function f(): void {
                        $c = new Collector();
                        $c->ids = [];
                        // a closure called through a variable: what it writes is not followed, so $c->ids stays []
                        $fill = function (Collector $c): void {
                            $c->ids[] = 1;
                        };
                        $fill($c);

                        foreach ($c->ids as $item) {
                            echo count($item);
                            echo strlen([]);
                        }
                    }
                PHP,
                'error_message' => 'InvalidArgument',
            ],
            'foreachOverNeverMethodCallOnTheItemDoesNotHideTheRestOfTheBody' => [
                'code' => <<<'PHP'
                    <?php
                    final class User {
                        public function name(): string {
                            return '';
                        }
                    }

                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (nothing() as $user) {
                            $user->name();
                            undefined_function();
                        }
                    }
                PHP,
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:13',
            ],
            'foreachOverNeverMethodCallOnTheItemDoesNotHideAnInvalidArgumentAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class User {
                        public function name(): string {
                            return '';
                        }
                    }

                    /** @return list<never> */
                    function nothing(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (nothing() as $user) {
                            $user->name();
                            echo strlen([]);
                        }
                    }
                PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:25',
            ],
            'foreachOverAnEmptyListOrAListOfIntsStillChecksItsInts' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return list<never>|list<int> */
                    function items(): array {
                        return [];
                    }

                    function f(): void {
                        foreach (items() as $item) {
                            echo strlen($item);
                        }
                    }
                PHP,
                'error_message' => 'InvalidScalarArgument',
            ],
            'foreachOverAPossiblyEmptyListStillChecksItsItems' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $items */
                    function f(array $items): void {
                        foreach ($items as $item) {
                            echo strlen($item);
                        }
                    }
                PHP,
                'error_message' => 'InvalidScalarArgument',
            ],
            'arithmeticOnAVariableThatMayHoldAnEarlierIterationsValueIsARange' => [
                'code' => '<?php
                    /** @param 1 $n */
                    function takesOne(int $n): void {
                        echo $n;
                    }

                    /** @param list<string> $list */
                    function f(array $list, bool $carry): void {
                        $previous = 0;

                        foreach ($list as $_) {
                            $i = 0;

                            if ($carry) {
                                $i = $previous;
                            }

                            $i++;
                            $previous = $i;
                            takesOne($i);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:38 - Argument 1 of takesOne expects 1, but parent type int<1, max> provided',
            ],
            'arithmeticInAnInnerLoopOnAVariableAssignedInTheOuterPassIsARange' => [
                'code' => '<?php
                    /** @param 1 $n */
                    function takesOne(int $n): void {
                        echo $n;
                    }

                    /** @param list<string> $list */
                    function f(array $list): void {
                        foreach ($list as $_) {
                            $i = 0;

                            while (rand(0, 1)) {
                                $i++;
                                takesOne($i);
                            }
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:42 - Argument 1 of takesOne expects 1, but parent type int<1, max> provided',
            ],
        ];
    }
}
