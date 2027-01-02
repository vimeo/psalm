<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Countable;
use DateTime;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Perf\Collector;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function array_filter;
use function array_map;
use function implode;
use function ksort;
use function range;
use function sort;
use function str_repeat;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;
use const PHP_VERSION_ID;

final class PropertyTypeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testIssetTestedAgainByAnElseifIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class K {
                    public ?string $a = null;
                }

                function failed(K $k): int {
                    if (isset($k->a)) {
                        return 1;
                    } elseif (isset($k->a)) {
                        return 2;
                    }
                    return 3;
                }

                function succeeded(K $k): int {
                    if (!isset($k->a)) {
                        return 1;
                    } elseif (isset($k->a)) {
                        return 2;
                    }
                    return 3;
                }

                function negated(K $k): int {
                    if (isset($k->a)) {
                        return 1;
                    } elseif (!isset($k->a)) {
                        return 2;
                    }
                    return 3;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['TypeDoesNotContainType:9', 'RedundantCondition:18', 'RedundantCondition:27'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testDisjointDocblockListsWithSelfClassRefineTheNativeArray(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Node {
                    /** @var list{self::class}|list{int, self::class, string} */
                    public array $names = [self::class];
                }

                $node = new Node();
                if (is_array($node->names)) {}
                if (array_is_list($node->names)) {}',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['RedundantCondition:8', 'RedundantConditionGivenDocblockType:9'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testUndefinedStaticPropertyIsReportedOncePerWrite(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class K {
                    public static int $real = 0;
                }

                /** @param class-string<K> $class */
                function f(K $object, string $class): void {
                    K::$nope = 1;
                    $object::$nope = 1;
                    $class::$nope = 1;
                    K::$other ??= 1;
                    [K::$list] = [1];
                    K::$real = 2;

                    for ($i = 0; $i < 3; $i++) {
                        K::$concatenated .= "a";
                        K::$incremented++;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
            array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => str_starts_with($issue->type, 'UndefinedProperty'),
            ),
        );
        sort($issues);

        self::assertSame(
            [
                'UndefinedPropertyAssignment:10',
                'UndefinedPropertyAssignment:11',
                'UndefinedPropertyAssignment:12',
                'UndefinedPropertyAssignment:16',
                'UndefinedPropertyAssignment:17',
                'UndefinedPropertyAssignment:8',
                'UndefinedPropertyAssignment:9',
                'UndefinedPropertyFetch:16',
                'UndefinedPropertyFetch:17',
            ],
            $issues,
        );
    }

    public function testMaxShapedArraySizeLimitsTheSuggestedPropertyType(): void
    {
        $this->testConfig->max_shaped_array_size = 150;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Tags {
                    private $tags = [' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => $i", range(0, 119))) . '];
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('does not have a declared type - consider array{t0: int, t100: int, t101: int');

        $this->analyzeFile($file_path, new Context());
    }

    public function testStaticPropertyFetchOnAPossiblyNullTemplateIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class K {
                    public static int $k = 1;
                }

                final class B {
                    public static int $k = 2;
                }

                /**
                 * @template T of ?K
                 * @param T $x
                 */
                function alone($x): void {
                    echo $x::$k;
                }

                /**
                 * @template T of ?K
                 * @param T|B $x
                 */
                function withAClass($x): void {
                    echo $x::$k;
                }

                /**
                 * @template T of ?K
                 * @param T|null $x
                 */
                function withNull($x): void {
                    echo $x::$k;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['PossiblyNullPropertyFetch:15', 'PossiblyNullPropertyFetch:23', 'PossiblyNullPropertyFetch:31'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testStaticPropertyFetchOfAMixedPropertyOnANullsafeChainIsNullable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class K {
                    public static mixed $m = 1;
                }

                final class N {
                    public K $nb;

                    public function __construct() {
                        $this->nb = new K();
                    }
                }

                function f(?N $a): int {
                    return $a?->nb::$m;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertContains(
            'NullableReturnStatement',
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testForgetPropertyAssignments(): void
    {
        $this->expectExceptionMessage('NullableReturnStatement');
        $this->expectException(CodeException::class);
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class XCollector {
                    /** @var X[] */
                    private static array $xs = [];

                    public static function modify() : void {
                        foreach (self::$xs as $x) {
                            $x->x = null;
                        }
                    }
                }

                class X {
                    public ?int $x = null;

                    public function getX(): int {
                        $this->x = 5;

                        XCollector::modify();

                        return $this->x;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testFirstClassCallableOfAStaticMethodKeepsPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                final class Job {
                    private ?string $value = null;

                    public function set(string $value): void {
                        $this->value = $value;
                    }

                    public static function notify(): void {
                        echo "done";
                    }

                    public function load(): string {
                        if ($this->value === null) {
                            throw new Exception();
                        }

                        $callback = self::notify(...);
                        echo get_class($callback);

                        return $this->value;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testStaticCallStillForgetsPropertyRefinements(): void
    {
        $this->expectExceptionMessage('NullableReturnStatement');
        $this->expectException(CodeException::class);
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Job {
                    private ?string $value = null;

                    public function set(string $value): void {
                        $this->value = $value;
                    }

                    public static function notify(): void {
                        echo "done";
                    }

                    public function load(): string {
                        if ($this->value === null) {
                            throw new Exception();
                        }

                        self::notify();

                        return $this->value;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForgetPropertyAssignmentsPassesNormally(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class XCollector {
                    /** @var X[] */
                    private static array $xs = [];

                    public static function modify() : void {
                        foreach (self::$xs as $x) {
                            $x->x = null;
                        }
                    }
                }

                class X {
                    public ?int $x = null;

                    public function getX(): int {
                        $this->x = 5;

                        XCollector::modify();

                        return $this->x;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMagicMethodsThatForgetPropertiesKeepWhatPropertyExistsFound(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    private int $reads = 0;

                    public function __get(string $name): mixed {
                        $this->reads++;

                        return $name;
                    }

                    public function twice(bool $b): void {
                        if (!property_exists($this, "zz")) {
                            return;
                        }

                        if ($b) {
                            echo gettype($this->zz);
                        }

                        echo gettype($this->zz);
                    }

                    public function readBoth(): void {
                        if (property_exists($this, "yy") && property_exists($this, "zz")) {
                            echo gettype($this->yy);
                            echo gettype($this->zz);
                        }
                    }
                }

                class S {
                    private int $writes = 0;

                    public function __set(string $name, mixed $value): void {
                        $this->writes++;
                    }

                    public function writeBoth(): void {
                        if (property_exists($this, "yy") && property_exists($this, "zz")) {
                            $this->yy = 1;
                            $this->zz = 1;
                        }
                    }
                }

                class Holder {
                    public function __construct(public ?A $a) {
                    }

                    public function read(): mixed {
                        return $this->a && property_exists($this->a, "zz") ? $this->a->zz : null;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPropertyExistsGuardsTheWriteAfterSeveralReadsWhenUnusedVariablesAreReported(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->project_analyzer->getCodebase()->reportUnusedVariables();

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    private int $reads = 0;

                    public function __get(string $name): mixed {
                        $this->reads++;

                        return $name;
                    }

                    public function afterPropertyExists(): void {
                        if (property_exists($this, "zz")) {
                            echo gettype($this->zz);
                            echo gettype($this->zz);
                            $this->zz = 1;
                        }
                    }

                    public function afterIsset(): void {
                        if (isset($this->zz)) {
                            echo gettype($this->zz);
                            $this->zz = 1;
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForgetPropertyAssignmentsInBranch(): void
    {
        $this->markTestSkipped('Never actually worked: https://github.com/vimeo/psalm/issues/13923');
        /*Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class XCollector {
                    /** @var X[] * /
                    private static array $xs = [];

                    public static function modify() : void {
                        foreach (self::$xs as $x) {
                            $x->x = null;
                        }
                    }
                }

                class X {
                    public ?int $x = null;
                }

                function testX(X $x, int $v): void {
                    $x->x = 5;

                    if ($v) {
                        XCollector::modify();
                    }

                    if ($x->x === null) {}
                }',
        );

        $this->analyzeFile('somefile.php', new Context());*/
    }

    public function testFooBar(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                    class A {
                        private ?int $bar = null;

                        public function baz(): void
                        {
                            $this->bar = null;

                            foreach (range(1, 5) as $part) {
                                if ($part === 3) {
                                    $this->foo();
                                }
                            }

                            if ($this->bar === null) {}
                        }

                        private function foo() : void {
                            $this->bar = 5;
                        }
                    }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForgetFinalMethodCalls(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class XCollector {
                    /** @var X[] */
                    private static array $xs = [];

                    public static function modify() : void {
                        foreach (self::$xs as $x) {
                            $x->x = null;
                        }
                    }
                }

                class X {
                    public ?int $x = null;

                    public function __construct(?int $x) {
                        $this->x = $x;
                    }

                    public final function getX() : ?int {
                        return $this->x;
                    }
                }

                function testX(X $x): void {
                    if (is_int($x->getX())) {
                        XCollector::modify();
                        if ($x->getX() === null) {}
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testRememberImmutableMethodCalls(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->expectExceptionMessage('TypeDoesNotContainNull - somefile.php:22:29');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class XCollector {
                    public static function modify() : void {}
                }

                /** @psalm-immutable */
                class X {
                    public ?int $x = null;

                    public function __construct(?int $x) {
                        $this->x = $x;
                    }

                    public function getX() : ?int {
                        return $this->x;
                    }
                }

                function testX(X $x): void {
                    if ($x->getX() !== null) {
                        XCollector::modify();
                        if ($x->getX() === null) {}
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testRememberImmutableProperties(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->expectExceptionMessage('TypeDoesNotContainNull - somefile.php:18:29');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class XCollector {
                    public static function modify() : void {}
                }

                /** @psalm-immutable */
                class X {
                    public ?int $x = null;

                    public function __construct(?int $x) {
                        $this->x = $x;
                    }
                }

                function testX(X $x): void {
                    if ($x->x !== null) {
                        XCollector::modify();
                        if ($x->x === null) {}
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testReadonlyPropertySeenAsUninitializedIsForgottenAfterCall(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        Config::getInstance()->setCustomErrorLevel('RedundantPropertyInitializationCheck', Config::REPORT_SUPPRESS);
        Config::getInstance()->setCustomErrorLevel('InaccessibleProperty', Config::REPORT_SUPPRESS);
        Config::getInstance()->setCustomErrorLevel('MissingConstructor', Config::REPORT_SUPPRESS);
        Config::getInstance()->setCustomErrorLevel('RiskyTruthyFalsyComparison', Config::REPORT_SUPPRESS);
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                final class L {
                    public readonly int $x;
                    public readonly ?string $s;

                    public function get(): int {
                        if (!isset($this->x)) {
                            $this->init();
                            return $this->x;
                        }
                        return $this->x;
                    }

                    public function str(): string {
                        if (!isset($this->s)) {
                            $this->init();
                            $s = $this->s;
                            return $s ?? "";
                        }
                        return $this->s;
                    }

                    public function viaVariable(L $l): int {
                        if (!isset($l->x)) {
                            $l->get();
                            return $l->x;
                        }
                        return $l->x;
                    }

                    public function emptyCheck(): string {
                        if (empty($this->s)) {
                            $this->init();
                            if ($this->s === "a") {
                                return "initialized";
                            }
                        }
                        return "";
                    }

                    public function notEmptyElse(): string {
                        if (!empty($this->s)) {
                            return $this->s;
                        }
                        $this->init();
                        if ($this->s === "a") {
                            return "initialized";
                        }
                        return "";
                    }

                    private function init(): void {
                        $this->x = 5;
                        $this->s = "a";
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testRememberReadonlyPropertiesAfterCall(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                final class Box {
                    public int $v = 0;
                }

                function poke(Box $b): void {
                    $b->v = 1;
                }

                final class Num {
                    public function __construct(public readonly ?int $n) {}
                }

                final class Holder {
                    public function __construct(public readonly ?int $own, public readonly Num $num) {}

                    public function own(Box $b): int {
                        if ($this->own === null) {
                            return 0;
                        }
                        poke($b);
                        return $this->own;
                    }

                    public function nested(Box $b): int {
                        if ($this->num->n === null) {
                            return 0;
                        }
                        poke($b);
                        return $this->num->n;
                    }
                }

                function param(Num $num, Box $b): int {
                    if ($num->n === null) {
                        return 0;
                    }
                    poke($b);
                    return $num->n;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testRememberReadonlyPropertyWithAPropertyTagAfterCall(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                final class Box {
                    public int $v = 0;
                }

                function poke(Box $b): void {
                    $b->v = 1;
                }

                /** @property-read ?int $own */
                final class Holder {
                    public function __construct(public readonly ?int $own) {}

                    public function own(Box $b): int {
                        if ($this->own === null) {
                            return 0;
                        }
                        poke($b);
                        return $this->own;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForgetReadonlyPropertyOfAWritablePropertyAfterCall(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:22:32');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Box {
                    public int $v = 0;
                }

                function poke(Box $b): void {
                    $b->v = 1;
                }

                final class Num {
                    public function __construct(public readonly ?int $n) {}
                }

                final class Holder {
                    public function __construct(public Num $num) {}

                    public function nested(Box $b): int {
                        if ($this->num->n === null) {
                            return 0;
                        }
                        poke($b);
                        return $this->num->n;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForgetReadonlyPropertyOfAGlobalACallMayReplace(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:18:32');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Num {
                    public function __construct(public readonly ?int $n) {}
                }

                /** @var Num $num */
                $num = new Num(1);

                function replace(): void {
                    global $num;
                    $num = new Num(null);
                }

                function read(): int {
                    global $num;
                    if ($num->n !== null) {
                        replace();
                        return $num->n;
                    }
                    return 0;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForgetReadonlyPropertyWithPrivateMutationAfterCall(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:21:32');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Box {
                    public int $v = 0;
                }

                function poke(Box $b): void {
                    $b->v = 1;
                }

                final class Num {
                    /**
                     * @psalm-readonly-allow-private-mutation
                     */
                    public ?int $n = null;

                    public function get(Box $b): int {
                        if ($this->n === null) {
                            return 0;
                        }
                        poke($b);
                        return $this->n;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoCrashInTryCatch(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                function maybeMutates() : void {}

                class X {
                    public int $f = 0;

                    public function validate(): void {
                        try {
                        } finally {
                            $this->f = 1;
                            maybeMutates();
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAssertionInsideWhileOne(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {
                    public array $a = [];
                    public array $b = [];
                    public array $c = [];

                    public function one(): bool {
                        $has_changes = false;

                        while ($this->a) {
                            $has_changes = true;
                            $this->alter();
                        }

                        return $has_changes;
                    }

                    public function alter() : void {
                        if (rand(0, 1)) {
                            array_pop($this->a);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->b);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->c);
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAssertionInsideWhileTwo(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {
                    public array $a = [];
                    public array $b = [];

                    public function two(): bool {
                        $has_changes = false;

                        while ($this->a || $this->b) {
                            $has_changes = true;
                            $this->alter();
                        }

                        return $has_changes;
                    }

                    public function alter() : void {
                        if (rand(0, 1)) {
                            array_pop($this->a);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->b);
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAssertionInsideWhileThree(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {
                    public array $a = [];
                    public array $b = [];
                    public array $c = [];

                    public function three(): bool {
                        $has_changes = false;

                        while ($this->a || $this->b || $this->c) {
                            $has_changes = true;
                            $this->alter();
                        }

                        return $has_changes;
                    }

                    public function alter() : void {
                        if (rand(0, 1)) {
                            array_pop($this->a);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->b);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->c);
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAssertionInsideWhileFour(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {
                    public array $a = [];
                    public array $b = [];
                    public array $c = [];

                    public function four(): bool {
                        $has_changes = false;

                        while (($this->a && $this->b) || $this->c) {
                            $has_changes = true;
                            $this->alter();
                        }

                        return $has_changes;
                    }

                    public function alter() : void {
                        if (rand(0, 1)) {
                            array_pop($this->a);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->b);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->c);
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAssertionInsideWhileFive(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {
                    public array $a = [];
                    public array $b = [];
                    public array $c = [];

                    public function five(): bool {
                        $has_changes = false;

                        while ($this->a || ($this->b && $this->c)) {
                            $has_changes = true;
                            $this->alter();
                        }

                        return $has_changes;
                    }

                    public function alter() : void {
                        if (rand(0, 1)) {
                            array_pop($this->a);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->b);
                        }

                        if (rand(0, 1)) {
                            array_pop($this->c);
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUniversalObjectCrates(): void
    {
        Config::getInstance()->addUniversalObjectCrate(DateTime::class);

        $this->addFile(
            'somefile.php',
            '<?php
                $f = new \DateTime();
                // reads are fine
                $f->bar;

                // sets are fine
                $f->buzz = false;
        ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUniversalObjectCratesOfAnInterface(): void
    {
        Config::getInstance()->addUniversalObjectCrate(Countable::class);

        $this->addFile(
            'somefile.php',
            '<?php
                interface Sized extends \\Countable {}

                class A implements \\Countable {
                    public function count(): int {
                        return 0;
                    }
                }

                class B implements Sized {
                    public function count(): int {
                        return 0;
                    }
                }

                function reads(\\Countable $c, A $a, B $b, Sized $s): void {
                    $c->foo;
                    $a->foo;
                    $b->foo;
                    $s->foo;
                }

                function sets(\\Countable $c, A $a, B $b, Sized $s): void {
                    $c->foo = 1;
                    $a->foo = 2;
                    $b->foo = 3;
                    $s->foo = 4;
                }
        ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUniversalObjectCratesOfAParentClass(): void
    {
        Config::getInstance()->addUniversalObjectCrate(DateTime::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class MyDate extends \\DateTime {}
                class MyOtherDate extends MyDate {}

                function reads(MyDate $a, MyOtherDate $b): void {
                    $a->foo;
                    $b->foo;
                }

                function sets(MyDate $a, MyOtherDate $b): void {
                    $a->foo = 1;
                    $b->foo = 2;
                }
        ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUniversalObjectCratesDoNotMatchOtherClassesOnFetch(): void
    {
        Config::getInstance()->addUniversalObjectCrate(Countable::class);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UndefinedPropertyFetch');

        $this->addFile(
            'somefile.php',
            '<?php
                class Plain {}

                function read(Plain $p): void {
                    $p->foo;
                }
        ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUniversalObjectCratesDoNotMatchOtherClassesOnAssignment(): void
    {
        Config::getInstance()->addUniversalObjectCrate(Countable::class);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UndefinedPropertyAssignment');

        $this->addFile(
            'somefile.php',
            '<?php
                class Plain {}

                function set(Plain $p): void {
                    $p->foo = 1;
                }
        ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForgetPropertyAssignmentsInBranchWithThrowNormally(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class XCollector {
                    /** @var X[] */
                    private static array $xs = [];

                    public static function modify() : void {
                        foreach (self::$xs as $x) {
                            $x->x = null;
                        }
                    }
                }

                class X {
                    /** @var ?int **/
                    public $x;

                    public function getX(bool $b): int {
                        $this->x = 5;

                        if ($b) {
                            XCollector::modify();
                            throw new \Exception("bad");
                        }

                        return $this->x;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * A parameter type naming a missing class makes the analysis of a constructor skip its body, but the properties
     * the body sets are still initialised in the subclasses.
     */
    #[DataProvider('providerSubclassesOfAConstructorWithAMissingParamClass')]
    public function testConstructorWithAMissingParamClassInitialisesSubclassProperties(string $child_code): void
    {
        $this->testConfig->throw_exception = false;

        $parent_file = self::$src_dir_path . 'parent.php';
        $child_file = self::$src_dir_path . 'child.php';

        $this->addFile($parent_file, '<?php
            namespace Fixture;

            class ParentClass {
                protected string $name;

                /** @param MissingClass $finder */
                public function __construct($finder = null) {
                    $this->name = "name";
                }
            }
        ');
        $this->addFile($child_file, $child_code);

        $this->analyzeFile($child_file, new Context());

        $issues = [];

        foreach ([$parent_file, $child_file] as $file) {
            foreach (IssueBuffer::getIssuesDataForFile($file) as $issue) {
                $issues[] = $issue->type . ' ' . $issue->file_name . ':' . $issue->line_from;
            }
        }

        self::assertSame(['UndefinedDocblockClass src' . DIRECTORY_SEPARATOR . 'parent.php:7'], $issues);
    }

    /**
     * A parameter type naming a missing class makes the regular analysis of a constructor skip its body, but the pass
     * that collects the properties it initialises reports the issues of the body.
     */
    public function testSkippedBodyOfAConstructorThatAssignsItsPropertiesFirstIsAnalysed(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            abstract class Base {
                public function __construct(int $level) {}
            }

            final class Handler extends Base {
                private string $name;

                public function __construct(Client $client, string $level) {
                    $this->name = "handler";
                    parent::__construct($level);
                }
            }
        ');

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ':' . $issue->line_from;
        }

        sort($issues);

        self::assertSame(['InvalidScalarArgument:11', 'UnanalyzedCode:10', 'UndefinedClass:9'], $issues);
    }

    /**
     * The regular analysis skips the body of a method with a parameter type naming a missing class: only the pass that
     * collects the properties the constructor initialises reports the issues of a closure in it.
     */
    public function testClosureInASkippedBodyThatTheConstructorReachesIsAnalysed(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class A {
                private Closure $callback;

                public function __construct() {
                    $this->init(null);
                }

                private function init(?Missing $missing): void {
                    $this->callback = function (): int { return strlen(5); };
                }
            }
        ');

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ':' . $issue->line_from;
        }

        self::assertContains('InvalidScalarArgument:10', $issues);
    }

    public function testMethodOfAnIgnoredFileThatCannotReachThisIsNotFollowedFromTheConstructor(): void
    {
        $this->testConfig->throw_exception = false;

        $parent_path = self::getIgnoredFilePath();
        $this->addFile($parent_path, '<?php
            abstract class Command {
                protected string $name;
                protected int $notSet;

                public function __construct() {
                    $this->init($this->describe());
                }

                private function init(string $name): void {
                    $this->validate($name);
                    $this->name = $name;
                }

                private function validate(string $name): void {
                    if ($name === "") {
                        throw new InvalidArgumentException();
                    }
                }

                private function describe(): string {
                    return static::class;
                }
            }
        ');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class A extends Command {}
            final class B extends Command {}
        ');

        // each reading of the clock is 10 ms after the previous one, so that every pass is long enough to be listed
        $now_ns = 0;
        Collector::setClock(static function () use (&$now_ns): int {
            return $now_ns += 10_000_000;
        });
        Collector::start(null, []);

        try {
            $this->analyzeFile($file_path, new Context());

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
            Collector::setClock(null);
        }

        self::assertNotNull($result);

        $passes = [];
        foreach ($result['hot']['functions'] as $function) {
            if ($function['pass'] === 'initializations' && str_starts_with($function['id'], 'Command::')) {
                $passes[$function['id']] = $function['passes'];
            }
        }

        ksort($passes);

        self::assertSame(['Command::__construct' => 2, 'Command::init' => 2], $passes);

        self::assertSame(
            ['PropertyNotSetInConstructor:2', 'PropertyNotSetInConstructor:3'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    private static function getIgnoredFilePath(): string
    {
        return self::$src_dir_path . implode(DIRECTORY_SEPARATOR, ['Psalm', 'Internal', 'Stubs', 'parent.php']);
    }

    #[DataProvider('providerMethodsOfAnIgnoredFileThatTheConstructorDependsOn')]
    public function testMethodOfAnIgnoredFileThatTheConstructorDependsOnIsFollowed(string $parent_code): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $this->addFile(self::getIgnoredFilePath(), $parent_code);

        $this->addFile(self::$src_dir_path . 'initSides.php', '<?php $this->sides = 4;');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Square extends Shape {}
        ');

        $this->analyzeFile($file_path, new Context());

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerMethodsOfAnIgnoredFileThatTheConstructorDependsOn(): iterable
    {
        yield 'throws' => ['<?php
            abstract class Shape {
                protected int $sides;

                public function __construct() {
                    if (rand(0, 1)) {
                        $this->sides = 4;

                        return;
                    }

                    $this->fail();
                }

                private function fail(): void {
                    throw new LogicException();
                }
            }
        '];

        yield 'callsAMethodStatically' => ['<?php
            abstract class Shape {
                protected int $sides;

                public function __construct() {
                    $this->init();
                }

                private function init(): int {
                    self::initSides();
                    return 1;
                }

                private function initSides(): void {
                    $this->sides = 4;
                }
            }
        '];

        yield 'includesAFile' => ['<?php
            abstract class Shape {
                protected int $sides;

                public function __construct() {
                    $this->init();
                }

                private function init(): void {
                    include dirname(__DIR__, 3) . "/initSides.php";
                }
            }
        '];

        yield 'promotesAProperty' => ['<?php
            abstract class Base {
                public function __construct(protected int $sides) {
                    return;
                }
            }

            abstract class Shape extends Base {
                protected int $area;

                public function __construct() {
                    parent::__construct(4);
                    $this->area = $this->sides;
                }
            }
        '];
    }

    public function testCodeAfterAnInvalidStaticPropertyAssignmentIsAnalyzed(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class S {
                public static int $x = 0;
                /** @var list<int> */
                public static array $l = [];
            }

            function possiblyInvalid(int|float $v): void {
                S::$x = $v;
                undefinedFunction1();
            }

            function invalid(float $v): void {
                S::$x = $v;
                undefinedFunction2();
            }

            function invalidOffset(): void {
                S::$l[] = "x";
                undefinedFunction3();
            }
        ');

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ':' . $issue->line_from;
        }

        self::assertSame(
            [
                'PossiblyInvalidPropertyAssignmentValue:9',
                'UndefinedFunction:10',
                'InvalidPropertyAssignmentValue:14',
                'UndefinedFunction:15',
                'InvalidPropertyAssignmentValue:19',
                'UndefinedFunction:20',
            ],
            $issues,
        );
    }

    public function testEachPromotedPropertyIsReportedBeforePhp8(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class A {
                public function __construct(
                    public int $a,
                    int $b,
                    private int $c,
                ) {}
            }
        ');

        $this->project_analyzer->setPhpVersion('7.4', 'tests');
        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ':' . $issue->line_from . ' ' . $issue->message;
        }

        self::assertSame(
            [
                'ParseError:4 Constructor property promotion is only available in PHP 8.0 and later, but A::$a uses it',
                'ParseError:6 Constructor property promotion is only available in PHP 8.0 and later, but A::$c uses it',
            ],
            $issues,
        );
    }

    public function testAReturnOfACallOfAnUndefinedClassIsAReturnOfTheMethodThatConstructorCalls(): void
    {
        Config::getInstance()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public int $a;

                    public function __construct(bool $b) {
                        if ($b) {
                            $this->a = 1;

                            return;
                        }

                        $this->log();
                    }

                    private function log(): int {
                        return Undefined::log();
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['UndefinedClass:16', 'PropertyNotSetInConstructor:3'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testReportsAVariablePropertyAssignmentOfATraitOnce(): void
    {
        Config::getInstance()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                trait Sets {
                    public function set(string $name): void {
                        $this->$name = 5;
                    }
                }
                final class A {
                    use Sets;
                    public int $a = 0;
                }
                final class B {
                    use Sets;
                    public int $b = 0;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['DynamicPropertyAssignment:4'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerSubclassesOfAConstructorWithAMissingParamClass(): iterable
    {
        yield 'inheriting the constructor' => ['<?php
            namespace Fixture;

            class ChildClass extends ParentClass {}
        '];
        yield 'calling the constructor' => ['<?php
            namespace Fixture;

            class ChildClass extends ParentClass {
                public function __construct() {
                    parent::__construct();
                }
            }
        '];
    }

    public function testPropertyOfABuiltinClassKnownOnlyThroughReflectionHasItsNativeType(): void
    {
        if (PHP_VERSION_ID < 8_04_00) {
            $this->markTestSkipped('Dom\DocumentType is defined from PHP 8.4.');
        }

        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                function doctype(): Dom\DocumentType {
                    throw new RuntimeException();
                }

                $entities = doctype()->entities;
                $entityCount = $entities->length;',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        self::assertSame('Dom\DtdNamedNodeMap', $context->vars_in_scope['$entities']->getId(true));
        self::assertSame('int', $context->vars_in_scope['$entityCount']->getId(true));
    }

    public function testPossiblyNullAndPossiblyFalseAssignmentsToAPropertyAreBothReported(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public int $i = 0;

                    /** @param int|null|false $i */
                    public function set($i): void {
                        $this->i = $i;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame(['PossiblyFalsePropertyAssignmentValue', 'PossiblyNullPropertyAssignmentValue'], $types);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'initializationCheckInWakeupOfAnImmutableClass' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    final class Some {
                        private string $locale;

                        public function __construct(string $locale) {
                            $this->locale = $locale;
                        }

                        public function __wakeup(): void {
                            if (false === isset($this->locale)) {
                                $this->locale = "";
                            }
                        }

                        public function getLocale(): string {
                            return $this->locale;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'staticPropertyFetchOnANullsafeChainKeepsItsNull' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    final class N {
                        public K $nb;

                        public function __construct() {
                            $this->nb = new K();
                        }

                        public function nm(): K {
                            return new K();
                        }
                    }

                    function f(?N $a): void {
                        $property = $a?->nb::$k;
                        /** @psalm-check-type-exact $property = int|null */;
                        $call = $a?->nm()::$k;
                        /** @psalm-check-type-exact $call = int|null */;
                        $coalesced = $a?->nb::$k ?? 0;
                        /** @psalm-check-type-exact $coalesced = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyFetchOnAPossiblyNullObjectHasThePropertyType' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    function f(?K $x): void {
                        /** @psalm-suppress PossiblyNullPropertyFetch */
                        $r = $x::$k;
                        /** @psalm-check-type-exact $r = int */;
                    }',
            ],
            'staticPropertyFetchOnAPossiblyNullTemplateHasThePropertyType' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    /**
                     * @template T of ?K
                     * @param T $x
                     */
                    function f($x): void {
                        /** @psalm-suppress PossiblyNullPropertyFetch */
                        $r = $x::$k;
                        /** @psalm-check-type-exact $r = int */;
                    }',
            ],
            'declaredPropertiesOfDomAndDateIntervalAreWritableAndStdClassTakesAnyProperty' => [
                'code' => '<?php
                    function f(DateInterval $i, DOMDocument $d, DOMNode $n, DOMElement $e, stdClass $s): void {
                        $i->d = 3;
                        $i->f = 0.5;
                        $i->invert = 1;
                        $d->formatOutput = true;
                        $n->nodeValue = "x";
                        $e->nodeValue = "y";
                        $s->anything = 1;
                    }',
            ],
            'initializationCheckInUnserialize' => [
                'code' => '<?php
                    final class Some {
                        private string $locale;

                        public function __construct(string $locale) {
                            $this->locale = $locale;
                        }

                        public function __unserialize(array $data): void {
                            if (!isset($this->locale)) {
                                $this->locale = (string) ($data["locale"] ?? "");
                            }
                        }

                        public function getLocale(): string {
                            return $this->locale;
                        }
                    }',
            ],
            'initializationCheckInUnserializeOfSerializable' => [
                'code' => '<?php
                    final class Some implements Serializable {
                        private string $locale;

                        public function __construct(string $locale) {
                            $this->locale = $locale;
                        }

                        public function serialize(): string {
                            return $this->locale;
                        }

                        public function unserialize($data): void {
                            if (!isset($this->locale)) {
                                $this->locale = $data;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax', 'DeprecatedInterface', 'MissingParamType'],
            ],
            'readonlyPropertyInitializedInWakeup' => [
                'code' => '<?php
                    final class Some {
                        private readonly string $locale;

                        public function __construct(string $locale) {
                            $this->locale = $locale;
                        }

                        public function __wakeup(): void {
                            if (!isset($this->locale)) {
                                $this->locale = "";
                            }
                        }

                        public function getLocale(): string {
                            return $this->locale;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
                'php_version' => '8.1',
            ],
            'propertyReadInWakeupWithoutACheck' => [
                'code' => '<?php
                    final class Some {
                        private string $locale;

                        public function __construct(string $locale) {
                            $this->locale = $locale;
                        }

                        public function __wakeup(): void {
                            echo $this->locale;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'untypedPropertyBeforePhp74' => [
                'code' => '<?php
                    final class A {
                        /** @var int */
                        public $foo = 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.3',
            ],
            'typedPropertyInPhp74' => [
                'code' => '<?php
                    final class A {
                        public int $foo = 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'propertyOfAnArgumentKeptByACycleOfCallsThatWritesNothing' => [
                'code' => '<?php
                    final class Obj {
                        public ?int $p = null;
                    }

                    function test(): int {
                        $o = new Obj();
                        $o->p = 5;
                        n($o);

                        return $o->p;
                    }

                    function n(Obj $a): void {
                        n2($a);
                    }

                    function n2(Obj $a): void {
                        if ($a->p === 100) {
                            n($a);
                        }
                    }',
            ],
            'propertyAssignedToAnObjectCastOfAnArrayIsReadAfterABranch' => [
                'code' => '<?php
                    function reassignedInBranch(bool $b): void {
                        $o = (object) ["p" => 1];
                        $o->p = 2;
                        if ($b) {
                            $o = (object) ["p" => "a"];
                        }
                        $p = $o->p;
                        /** @psalm-check-type-exact $p = "a"|2 */
                    }

                    function compoundWrites(): void {
                        $o = (object) ["n" => 1, "s" => "a"];
                        $o->n++;
                        $o->s .= "x";
                        $n = $o->n;
                        $s = $o->s;
                        /** @psalm-check-type-exact $n = 2 */
                        /** @psalm-check-type-exact $s = "ax" */
                    }

                    function assignedInBranch(bool $b): void {
                        $o = (object) ["p" => 1];
                        if ($b) {
                            $o->p = "b";
                        }
                        $p = $o->p;
                        /** @psalm-check-type-exact $p = "b"|1 */
                    }

                    function appended(): void {
                        $o = (object) ["list" => [1]];
                        $o->list[] = "x";
                        /** @psalm-check-type-exact $o = object{list: list{1, "x"}}&stdClass */
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'objectAnalyzedOnceUnderOneOfSeveralNames' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public string $b = "";
                    }

                    $objects = [new A(), new A(), new A()];
                    $i = 0;
                    $n = rand(0, 1) ? "a" : "b";
                    $objects[$i++]->$n = "x";',
                'assertions' => [
                    '$i===' => '1',
                ],
            ],
            'objectAnalyzedOnceUnderASingleLiteralName' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public string $b = "";
                    }

                    $objects = [new A(), new A(), new A()];
                    $i = 0;
                    $n = "a";
                    $objects[$i++]->$n = "x";',
                'assertions' => [
                    '$i===' => '1',
                ],
            ],
            'objectAnalyzedOnceUnderAnyName' => [
                'code' => '<?php
                    function f(string $n): void {
                        $objects = [new stdClass(), new stdClass(), new stdClass()];
                        $i = 0;
                        $objects[$i++]->$n = "x";
                        /** @psalm-check-type-exact $i = 1 */;
                    }',
            ],
            'objectOfAnIncrementedPropertyIsEvaluatedOnce' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public static int $total = 0;
                    }

                    $counters = [new Counter(), new Counter()];
                    $i = 0;
                    $counters[$i++]->count++;

                    $names = ["count"];
                    $j = 0;
                    $counters[0]->{$names[$j++]}++;

                    $classes = [Counter::class];
                    $k = 0;
                    $classes[$k++]::$total++;',
                'assertions' => [
                    '$i===' => '1',
                    '$j===' => '1',
                    '$k===' => '1',
                ],
            ],
            'keysOfTheObjectOfAPropertyWrittenFromItsValueAreEvaluatedOnce' => [
                'code' => '<?php
                    final class Node {
                        public int $n = 0;
                        /** @var array<int, int> */
                        public array $list = [0];
                        /** @var array<int, Node> */
                        public array $nodes = [];
                    }

                    $node = new Node();
                    $i = 0;
                    $node->nodes[$i++]->list[0]++;

                    $j = 0;
                    $node->nodes[$j++]->nodes[$j++]->n += 1;',
                'assertions' => [
                    '$i===' => '1',
                    '$j===' => '2',
                ],
            ],
            'nameOfAnIncrementedStaticPropertyIsEvaluatedOnce' => [
                'code' => '<?php
                    final class Counter {
                        public static int $total = 0;
                    }

                    $names = ["total"];
                    $i = 0;
                    --Counter::${$names[$i++]};',
                'assertions' => [
                    '$i===' => '1',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedOperand'],
            ],
            'nameOfAStaticPropertyOfAnObjectIsEvaluatedOnce' => [
                'code' => '<?php
                    final class A {
                        public static int $total = 0;
                    }

                    final class B {
                        public static int $total = 0;
                    }

                    $object = rand(0, 1) ? new A() : new B();
                    $names = ["total", "total", "total"];
                    $i = 0;
                    $total = $object::${$names[$i++]};
                    $j = 0;
                    $object::${$names[$j++]} = 1;
                    $k = 0;
                    A::${$names[$k++]} = 1;',
                'assertions' => [
                    '$total===' => 'int',
                    '$i===' => '1',
                    '$j===' => '1',
                    '$k===' => '1',
                ],
            ],
            'keyOfAnIncrementedPropertyItemIsEvaluatedOnce' => [
                'code' => '<?php
                    final class Box {
                        /** @var list<int> */
                        public array $items = [1, 2];

                        /** @var list<int> */
                        public static array $all = [1, 2];
                    }

                    $b = new Box();
                    $i = 0;
                    $b->items[$i++]++;

                    $j = 0;
                    Box::$all[$j++]++;',
                'assertions' => [
                    '$i===' => '1',
                    '$j===' => '1',
                ],
            ],
            'intAssignedToAFloatPropertyIsConvertedToFloat' => [
                'code' => '<?php
                    final class Invoice {
                        public float $total = 0.0;
                        public ?float $discount = null;
                        public static float $sum = 0.0;
                    }

                    /**
                     * @param int<1, 3> $range
                     * @param list<int> $list
                     */
                    function f(Invoice $i, int $int, ?int $nullable, int $range, array $list): void {
                        $i->total = 0;
                        /** @psalm-check-type-exact $i->total = 0.0 */;
                        $i->total = $int;
                        /** @psalm-check-type-exact $i->total = float */;
                        $i->total = $range;
                        /** @psalm-check-type-exact $i->total = 1.0|2.0|3.0 */;
                        [$i->total] = [4];
                        /** @psalm-check-type-exact $i->total = 4.0 */;
                        foreach ($list as $i->total) {
                            /** @psalm-check-type-exact $i->total = float */;
                        }
                        $i->discount = $nullable;
                        /** @psalm-check-type-exact $i->discount = float|null */;
                        Invoice::$sum = 5;
                        /** @psalm-check-type-exact Invoice::$sum = 5.0 */;
                        Invoice::$sum = $int;
                        /** @psalm-check-type-exact Invoice::$sum = float */;
                    }',
            ],
            'intAssignedToAFloatPropertyIsNotAContradictionOfItsFloatValue' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class Invoice {
                        private float $total = 0.0;

                        public function reset(int $count): void {
                            $this->total = $count;

                            if ($this->total === 0.0) {
                                echo "zero";
                            }
                        }
                    }',
            ],
            'valueOfAnAssignmentOfAnIntToAFloatPropertyIsTheFloat' => [
                'code' => '<?php
                    final class Invoice {
                        public float $total = 0.0;
                        public float|int $either = 0.0;
                        public ?float $discount = null;
                        public static float $sum = 0.0;
                    }

                    /** @param int<1, 3> $range */
                    function f(Invoice $i, int $int, ?int $nullable, int $range): void {
                        $a = $i->total = 5;
                        /** @psalm-check-type-exact $a = 5.0 */;
                        $b = Invoice::$sum = $int;
                        /** @psalm-check-type-exact $b = float */;
                        $c = $i->total = $range;
                        /** @psalm-check-type-exact $c = 1.0|2.0|3.0 */;
                        $d = $i->discount = $nullable;
                        /** @psalm-check-type-exact $d = float|null */;
                        $e = $i->either = 5;
                        /** @psalm-check-type-exact $e = 5 */;
                        $g = $h = $i->total = $int;
                        /** @psalm-check-type-exact $g = float */;
                        /** @psalm-check-type-exact $h = float */;

                        $same = $i->total = $int;
                        if ($same === 5.0) {
                            echo "five";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnAssignmentToAPropertyNamedByAVariableIsNotTheConvertedValueOfAPreviousPass' => [
                'code' => '<?php
                    final class Invoice {
                        public float $total = 0.0;
                        public int $count = 0;
                    }

                    function f(Invoice $i, bool $b): void {
                        $name = "total";
                        for ($k = 0; $k < 3; $k++) {
                            $z = $i->{$name} = 5;
                            /** @psalm-check-type-exact $z = 5 */;
                            $name = $b ? "total" : "count";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnAssignmentToAStaticPropertyOfEachClassOfAUnionIsCombined' => [
                'code' => '<?php
                    final class Invoice {
                        public static float $sum = 0.0;
                    }

                    final class Other {
                        public static float|int $sum = 0;
                    }

                    /** @param class-string<Invoice>|class-string<Other> $cls */
                    function f(string $cls): void {
                        $w = $cls::$sum = 5;
                        /** @psalm-check-type-exact $w = 5|5.0 */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnAssignmentToAStaticPropertyOfEachClassOfAUnionIsCombinedWithAMixedOne' => [
                'code' => '<?php
                    final class Invoice {
                        public static float $sum = 0.0;
                    }

                    final class Untyped {
                        /** @var mixed */
                        public static $sum = 0;
                    }

                    /** @param class-string<Invoice>|class-string<Untyped> $cls */
                    function f(string $cls): void {
                        $w = $cls::$sum = 5;
                        /** @psalm-check-type-exact $w = 5|5.0 */;
                    }

                    /** @param class-string<Untyped>|class-string<Invoice> $cls */
                    function g(string $cls): void {
                        $w = $cls::$sum = 5;
                        /** @psalm-check-type-exact $w = 5|5.0 */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnAssignmentToAStaticPropertyIsTheFloat' => [
                'code' => '<?php
                    final class Invoice {
                        public static float $sum = 0.0;
                    }

                    $x = Invoice::$sum = 5;
                    /** @psalm-check-type-exact $x = 5.0 */;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intOfATemplateAssignedToAFloatPropertyIsConvertedToFloat' => [
                'code' => '<?php
                    final class Box {
                        public float $value = 0.0;
                    }

                    /**
                     * @template T of int
                     * @param T $int
                     */
                    function f(Box $box, int $int): void {
                        $box->value = $int;
                        /** @psalm-check-type-exact $box->value = float */;
                    }',
            ],
            'otherTypesOfATemplateAssignedToAFloatPropertyStayOfTheTemplate' => [
                'code' => '<?php
                    final class Box {
                        public float|DateTime|null $value = null;
                    }

                    /**
                     * @template T of int|DateTime
                     * @param T $v
                     * @return T|null
                     */
                    function f(Box $box, int|DateTime $v): int|DateTime|null {
                        $box->value = $v;

                        if (is_float($box->value)) {
                            return null;
                        }

                        return $box->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfATemplateAssignedToAFloatPropertyIsRemovedByANullCheck' => [
                'code' => '<?php
                    final class Box {
                        public ?float $value = null;
                    }

                    /**
                     * @template T of int|null
                     * @param T $v
                     */
                    function f(Box $box, ?int $v): float {
                        $box->value = $v;

                        return $box->value ?? 1.0;
                    }',
            ],
            'intAssignedToAPropertyOfOneOfSeveralClassesIsConvertedForTheFloatOne' => [
                'code' => '<?php
                    final class FloatBox {
                        /** @var float|ArrayObject<int, int> */
                        public float|ArrayObject $value = 0.0;
                    }

                    final class IntBox {
                        /** @var int|ArrayObject<int, int> */
                        public int|ArrayObject $value = 0;
                    }

                    /** @param int|ArrayObject<int, int> $v */
                    function f(FloatBox|IntBox $a, IntBox|FloatBox $b, int|ArrayObject $v): void {
                        $a->value = $v;
                        /** @psalm-check-type-exact $a->value = int|float|ArrayObject<int, int> */;
                        $b->value = $v;
                        /** @psalm-check-type-exact $b->value = int|float|ArrayObject<int, int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intWrittenToAFloatPropertyPassedByReferenceIsConvertedToFloat' => [
                'code' => '<?php
                    final class Box {
                        public float $value = 0.0;
                        public static float $sum = 0.0;
                    }

                    /** @param-out int $x */
                    function reset_to_one(float &$x): void {
                        $x = 1;
                    }

                    function f(Box $box): void {
                        reset_to_one($box->value);
                        /** @psalm-check-type-exact $box->value = float */;
                        reset_to_one(Box::$sum);
                        /** @psalm-check-type-exact Box::$sum = float */;
                    }',
            ],
            'intAssignedToAFloatUnionPropertyIsConvertedToFloat' => [
                'code' => '<?php
                    final class Box {
                        public float|string $value = "";
                    }

                    function f(Box $box, int|string $v): void {
                        $box->value = $v;
                        /** @psalm-check-type-exact $box->value = float|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intAssignedToAPropertyOfAFloatOrAGenericObjectIsConvertedToFloat' => [
                'code' => '<?php
                    final class Box {
                        /** @var float|ArrayObject<int, int> */
                        public float|ArrayObject $value = 0.0;
                    }

                    /** @param int|ArrayObject<int, int> $v */
                    function f(Box $box, int|ArrayObject $v): void {
                        $box->value = $v;
                        /** @psalm-check-type-exact $box->value = float|ArrayObject<int, int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intAssignedToAPropertyThatTakesAnIntStaysAnInt' => [
                'code' => '<?php
                    final class Box {
                        public int|float $native = 0.0;
                        /** @var float */
                        public $docblock = 0.0;
                    }

                    $box = new Box();
                    $box->native = 1;
                    /** @psalm-check-type-exact $box->native = 1 */;
                    $box->docblock = 1;
                    /** @psalm-check-type-exact $box->docblock = 1 */;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectOfAPropertyAssignedFromItsValueIsEvaluatedOnce' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public ?string $n = null;
                        public int $x = 0;
                        public static string $s = "";
                    }

                    $objects = [new A(), new A(), new A()];
                    $i = 0;
                    $objects[$i++]->a .= "x";

                    $j = 0;
                    $objects[$j++]->n ??= "x";

                    $names = ["a"];
                    $k = 0;
                    $objects[0]->{$names[$k++]} .= "x";

                    $classes = [A::class];
                    $l = 0;
                    $classes[$l++]::$s .= "x";

                    $m = 0;
                    $objects[$m++]->x += ($v = $m);',
                'assertions' => [
                    '$i===' => '1',
                    '$j===' => '1',
                    '$k===' => '1',
                    '$l===' => '1',
                    '$m===' => '1',
                    '$v===' => '1',
                ],
            ],
            'intersectionOfClassConstantsWithACommonValueAsAPropertyType' => [
                'code' => '<?php
                    namespace App;

                    class Base {
                        const A = 1;
                        const B = 2;
                    }

                    final class Flags extends Base {
                        /** @var self::A&int<1, 1> */
                        public int $one = 1;
                    }',
            ],
            'intersectionOfClassConstantsOfTheUsingClassInATraitMethodDocblock' => [
                'code' => '<?php
                    namespace App;

                    trait Flagged {
                        /** @param self::A&self::B $flag */
                        public function set(int $flag): void {}

                        /** @param static::A&static::B $flag */
                        public function setLate(int $flag): void {}
                    }

                    final class Flags {
                        use Flagged;

                        const A = 1;
                        const B = 1;
                    }',
            ],
            'intersectionOfClassConstantsInThePropertyTypeOfAParentUsesItsConstants' => [
                'code' => '<?php
                    final class Child extends Base {}

                    class Base {
                        private const A = 1;

                        /** @var self::A&int<0, 5> */
                        public int $flag = 1;
                    }',
            ],
            'propertyAMethodSetsReadInAnArgumentOfALaterCall' => [
                'code' => '<?php
                    final class A {
                        public string $p;
                        public string $q;

                        public function __construct() {
                            $this->setP("a");
                            $this->setQ($this->p);
                            echo $this->q;
                        }

                        private function setP(string $p): void {
                            $this->p = $p;
                        }

                        private function setQ(string $q): void {
                            $this->q = $q;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'staticInThePropertyTypeOfAParentIsTheClassOfTheObjectRead' => [
                'code' => '<?php
                    class Node {
                        /** @var ?static */
                        public ?self $next = null;
                        /** @var ?self */
                        public ?self $prev = null;
                    }
                    final class Leaf extends Node {}
                    $leaf = new Leaf();
                    $next = $leaf->next;
                    $prev = $leaf->prev;
                    $vars = get_object_vars($leaf);
                    $column = array_column([$leaf], "next");',
                'assertions' => [
                    '$next===' => 'Leaf|null',
                    '$prev===' => 'Node|null',
                    '$vars===' => 'array{next: Leaf|null, prev: Node|null}',
                    '$column===' => 'list{Leaf|null}',
                ],
            ],
            'assignedUnionHasItsWidenedGenericReplaced' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Box {
                        /**
                         * @param list<T> $v
                         */
                        public function __construct(public array $v) {}
                    }

                    final class H {
                        /** @var Box<int>|null */
                        public ?Box $b = null;
                    }

                    /** @return Box<never>|null */
                    function emptyBox(): ?Box {
                        return null;
                    }

                    $h = new H();
                    $h->b = emptyBox();
                    $b = $h->b;',
                'assertions' => [
                    '$b===' => 'Box<int>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertySetToAStaticPropertyWithoutDefaultIsInitialized' => [
                'code' => '<?php
                    final class Locale {
                        public static string $default;
                        private string $name;

                        private string $fallback;
                        private string $copy;

                        public function __construct(bool $c) {
                            self::load();
                            $this->name = self::$default;
                            echo $this->name;
                            $this->fallback = $c ? self::$default : "x";
                            $default = self::$default;
                            $this->copy = $default;
                        }

                        private static function load(): void {
                            self::$default = "en";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyWithoutDefaultInitializedLazilyInTheConstructorIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        private static \\Closure $create;
                        /** @var array<string, int> */
                        private static $keys;
                        private static string $prefix;

                        public function __construct() {
                            self::$create ??= static fn(string $s): string => $s . "x";
                            if (!isset(self::$keys)) {
                                self::$keys = ["a" => 1];
                            }
                            echo self::$prefix ?? "default";
                        }

                        public function get(): \\Closure {
                            return self::$create;
                        }

                        public static function has(string $k): bool {
                            return isset(self::$keys[$k]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteInitializesAnUninitializedArrayProperty' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string> */
                        private array $values;

                        public function __construct(string $name)
                        {
                            $this->values["name"] = $name;
                        }

                        /** @return array<string, string> */
                        public function all(): array
                        {
                            return $this->values;
                        }
                    }',
            ],
            'appendAndNestedOffsetWriteInitializeAnUninitializedArrayProperty' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var list<string> */
                        private array $items;

                        /** @var array<string, array<string, string>> */
                        private array $nested;

                        public function __construct(string $x)
                        {
                            $this->items[] = $x;
                            $this->nested["a"]["b"] = $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetWriteInitializesAnUninitializedPropertyWithoutType' => [
                'code' => '<?php
                    final class A {
                        public $list;
                        public $nested;
                        public $default;
                        public $destructured;

                        public function __construct() {
                            $this->list[] = 1;
                            $this->nested["a"]["b"] = 1;
                            $this->default["a"] ??= 1;
                            [$this->destructured["a"]] = [1];
                            echo count($this->list);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MissingPropertyType',
                    'MixedArgument',
                    'MixedArrayAccess',
                    'MixedArrayAssignment',
                ],
            ],
            'appendInitializesAnUninitializedPropertyOfAUnionWithArray' => [
                'code' => '<?php
                    final class Executor
                    {
                        /** @var list<string>|string */
                        private array|string $statements;

                        public function __construct(string $table)
                        {
                            $this->statements[] = "DELETE FROM " . $table;
                        }

                        /** @return list<string>|string */
                        public function get(): array|string
                        {
                            return $this->statements;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteInitializesAnUninitializedPropertyOfAUnionWithArrayAndArrayAccess' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var ArrayAccess<string, string>|array<string, string> */
                        public ArrayAccess|array $values;

                        public function __construct(string $name)
                        {
                            $this->values["name"] = $name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteInitializesAnUninitializedIterableProperty' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var iterable<string, string> */
                        public iterable $values;

                        public function __construct(string $name)
                        {
                            $this->values["name"] = $name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteToAnUninitializedIterablePropertyCreatesAnArrayWithArrayKeys' => [
                'code' => '<?php
                    final class Bag
                    {
                        public iterable $values;

                        public function __construct()
                        {
                            $this->values["a"] = 1;
                            /** @psalm-check-type-exact $values = array{a: 1, ...<array-key, mixed>} */
                            $values = $this->values;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteInitializesAnUninitializedPropertyOfAUnionWithFalse' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string>|false */
                        public array|false $values;

                        public function __construct(string $name)
                        {
                            $this->values["name"] = $name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWritesInitializeAnUninitializedPropertyOfAUnionWithInt' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string>|int */
                        public array|int $values;

                        public function __construct(string $name)
                        {
                            $this->values["name"] = $name;
                            $this->values["other"] = $name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'appendAndNestedOffsetWriteInitializeAnUninitializedNullableArrayProperty' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var list<string>|null */
                        public ?array $items;

                        /** @var array<string, array<string, string>>|false */
                        public array|false $nested;

                        public function __construct(string $x)
                        {
                            $this->items[] = $x;
                            $this->nested["a"]["b"] = $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteInitializesAnUninitializedPropertyOfATrait' => [
                'code' => '<?php
                    trait HasValues
                    {
                        /** @var array<string, string>|false */
                        public array|false $values;
                    }

                    final class Bag
                    {
                        use HasValues;

                        public function __construct(string $name)
                        {
                            $this->values["name"] = $name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteInATryInitializesAnUninitializedPropertyOfAUnion' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string>|false */
                        public array|false $values;

                        public function __construct(string $name)
                        {
                            try {
                                $this->values["name"] = $name;
                            } catch (Exception $e) {
                                $this->values = false;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyThatAnAssignmentUnderAnUnknownNameMayHaveInitialized' => [
                'code' => '<?php
                    abstract class Model {
                        /** @var string */
                        protected $name;

                        /** @param array<string, string> $values */
                        public function __construct(array $values) {
                            foreach ($values as $key => $value) {
                                $this->{$key} = $value;
                            }

                            $this->name = $this->name ?: "none";
                        }
                    }

                    final class User extends Model {
                        /** @var string */
                        protected $role;

                        /** @var string */
                        protected $copy;

                        /** @param array<string, string> $values */
                        public function __construct(array $values) {
                            parent::__construct($values);
                            $this->copy = $this->role;
                            $this->role = $this->role ?: "guest";
                        }

                        public function getRole(): string {
                            return $this->role . $this->copy;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DynamicPropertyAssignment', 'RiskyTruthyFalsyComparison'],
            ],
            'propertyThatAMethodMayHaveInitializedUnderAnUnknownName' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $name;

                        public function __construct(string $key) {
                            $this->set($key);
                            echo $this->name;
                            $this->name = "b";
                        }

                        private function set(string $key): void {
                            $this->$key = "a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DynamicPropertyAssignment'],
            ],
            'privatePropertyThatATraitMayHaveInitializedUnderAnUnknownName' => [
                'code' => '<?php
                    trait Fills {
                        public function __construct(string $key) {
                            $this->$key = "a";
                            echo $this->name;
                            $this->name = "b";
                        }
                    }

                    final class A {
                        use Fills;

                        private string $name;
                    }',
                'assertions' => [],
                'ignored_issues' => ['DynamicPropertyAssignment'],
            ],
            'propertyThatAnAssignmentUnderOneOfSeveralNamesMayHaveInitialized' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $a;

                        /** @var string */
                        public $b;

                        public function __construct(string $value) {
                            foreach (["a", "b"] as $key) {
                                $this->$key = $value;
                            }

                            echo $this->a . $this->b;
                            $this->a = $this->b = "c";
                        }
                    }',
            ],
            'propertyThatAWriteToAnOffsetUnderAnUnknownNameMayHaveInitialized' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string> */
                        public $list;

                        public function __construct(string $key) {
                            $this->$key[] = "a";
                            echo count($this->list);
                            $this->list = [];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment'],
            ],
            'propertyThatAReferenceTakenUnderAnUnknownNameMayHaveInitialized' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string> */
                        public $matches;

                        public function __construct(string $key) {
                            preg_match("/a/", "a", $this->$key);
                            echo count($this->matches);
                            $this->matches = [];
                        }
                    }',
            ],
            'propertyNamedByOneOfSeveralLiteralsHasTheTypeOfEach' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public bool $y = false;
                    }

                    final class B {
                        public int $x = 1;
                        public float $y = 1.2;
                    }

                    final class C {
                        public string $x = "";
                        private int $z = 0;

                        /** @param "x"|"z" $p */
                        public function own(string $p): int|string {
                            return $this->{$p};
                        }
                    }

                    /** @param "x"|"y" $p */
                    function get(A|B $o, string $p): bool|float|string|int {
                        return $o->{$p};
                    }

                    $p = rand(0, 1) ? "x" : "y";
                    $value = (new A())->{$p};',
                'assertions' => [
                    '$value===' => 'bool|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'coalesceOfAPropertyNamedByOneOfSeveralLiterals' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                    }

                    /** @param "x"|"w" $p */
                    function coalesce(A $o, string $p): string {
                        return $o->{$p} ?? "d";
                    }',
            ],
            'issetGuardsThePropertyNamedByOneOfSeveralLiterals' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"w" $p */
                    function guarded(A $o, string $p): void {
                        if (isset($o->{$p})) {
                            takesString($o->{$p});
                        }
                    }',
            ],
            'notNullNarrowsThePropertyNamedByOneOfSeveralLiterals' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"n" $p */
                    function narrowed(A $o, string $p): void {
                        if ($o->{$p} !== null) {
                            takesString($o->{$p});
                        }
                    }

                    /** @param "x"|"n" $p */
                    function returned(A $o, string $p): string {
                        if ($o->{$p} === null) {
                            return "";
                        }

                        return $o->{$p};
                    }

                    /** @param "x"|"n" $p */
                    function otherObjectWritten(A $o, A $o2, string $p): void {
                        if ($o->{$p} !== null) {
                            $o2->n = null;
                            takesString($o->{$p});
                        }
                    }',
            ],
            'propertyNamedByOneOfSeveralLiteralsSurvivesAnUnrelatedWrite' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                        public ?string $m = null;
                        public ?string $a = null;
                        public ?string $b = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"m" $p */
                    function namedWrite(A $o, string $p): void {
                        if ($o->{$p} !== null) {
                            $o->n = null;
                            takesString($o->{$p});
                        }
                    }

                    /**
                     * @param "x"|"m" $p
                     * @param "a"|"b" $q
                     */
                    function dynamicWrite(A $o, string $p, string $q): void {
                        if ($o->{$p} !== null) {
                            $o->{$q} = null;
                            takesString($o->{$p});
                        }
                    }',
            ],
            'propertyOfAValueThatIsNotAnObjectIsNotReportedInIssetEmptyAndCoalesce' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;
                        public ?User $parent = null;
                    }

                    /** @param User|false $user */
                    function viaIsset(User|bool $user): bool {
                        return isset($user->name);
                    }

                    /** @param User|false $user */
                    function viaCoalesce(User|bool $user): ?string {
                        return $user->name ?? null;
                    }

                    /**
                     * @param User|false $user
                     * @psalm-suppress RiskyTruthyFalsyComparison
                     */
                    function viaEmpty(User|bool $user): bool {
                        return empty($user->name);
                    }

                    /** @param User|string|int $user */
                    function ofSeveralScalars(string|int|User $user): bool {
                        return isset($user->name);
                    }

                    /** @param User|false $user */
                    function nested(User|bool $user): bool {
                        return isset($user->parent->name);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonNullablePropertyOfAValueThatMayNotBeAnObjectIsNullInIssetAndCoalesce' => [
                'code' => '<?php
                    final class A {
                        public string $name = "";
                    }

                    /** @param A|false $a */
                    function viaIsset(A|bool $a): string {
                        if (isset($a->name)) {
                            return $a->name;
                        }

                        return "x";
                    }

                    /** @param A|false $a */
                    function viaNegatedIsset(A|bool $a): string {
                        if (!isset($a->name)) {
                            return "y";
                        }

                        return $a->name;
                    }

                    /** @param A|false $a */
                    function viaCoalesce(A|bool $a): string|int {
                        return $a->name ?? 5;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'issetOfThePropertyOfAValueThatIsNeverAnObject' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (isset($s->x)) {
                            return 1;
                        }

                        return 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'issetGuardsAMagicPropertyNamedByOneOfSeveralLiterals' => [
                'code' => '<?php
                    /**
                     * @property-read string|null $primary
                     * @property-read string|null $unique
                     */
                    final class Fluent {
                        public function __get(string $k): mixed {
                            return null;
                        }

                        public function __isset(string $k): bool {
                            return false;
                        }
                    }

                    function takesString(string $s): void {}

                    /** @param "primary"|"unique" $index */
                    function f(Fluent $column, string $index): void {
                        if (isset($column->{$index})) {
                            takesString($column->{$index});
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorWritingAPropertyNamedByAForeachKeyKeepsTheParentsInitialisations' => [
                'code' => '<?php
                    class Base {
                        protected string $pluginId;
                        public function __construct(string $id) { $this->pluginId = $id; }
                    }

                    final class Source extends Base {
                        private bool $cacheCounts = false;
                        private bool $skipCount = false;

                        public function __construct(string $id, array $configuration) {
                            parent::__construct($id);
                            foreach (["cacheCounts" => "cache_counts", "skipCount" => "skip_count"] as $property => $key) {
                                if (isset($configuration[$key])) {
                                    $this->$property = (bool) $configuration[$key];
                                }
                            }
                        }
                    }',
            ],
            'constructorWritingAPropertyNamedByOneOfSeveralLiteralsKeepsTheOtherInitialisations' => [
                'code' => '<?php
                    final class Own {
                        private string $a;
                        private bool $x = false;
                        private bool $y = false;

                        /** @param "x"|"y" $p */
                        public function __construct(string $p) {
                            $this->a = "v";
                            $this->{$p} = true;
                        }
                    }',
            ],
            'writeOfAPropertyNamedByOneOfSeveralLiteralsKeepsWhatIsKnownOfTheOthers' => [
                'code' => '<?php
                    final class Narrow {
                        public ?string $n = null;
                        public ?string $m = null;
                        public bool $x = false;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"m" $p */
                    function narrowedOther(Narrow $o, string $p): void {
                        if ($o->n !== null) {
                            $o->{$p} = null;
                            takesString($o->n);
                        }
                    }',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesNarrowsNone' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public string $b = "";
                    }

                    $o = new A();
                    $o->a = "p";
                    $n = rand(0, 1) ? "a" : "b";
                    $o->$n = "x";
                    $r = $o->a;',
                'assertions' => [
                    '$r===' => '\'p\'|\'x\'',
                ],
            ],
            'propertyExistsGuardsTheAssignmentOfAnUndeclaredProperty' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(): void {
                            if (property_exists($this, "zz")) {
                                $this->zz = "x";
                            }
                        }
                    }',
            ],
            'propertyExistsGuardsTheAssignmentAfterAnEarlyReturn' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(): void {
                            if (!property_exists($this, "zz")) {
                                return;
                            }

                            $this->zz = "x";
                        }
                    }',
            ],
            'propertyExistsGuardsTheAssignmentOfAnotherObject' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    class C {}

                    interface I {}

                    /** @param B|C $u */
                    function f(B $b, I $i, object $u): void {
                        if (property_exists($b, "zz")) {
                            $b->zz = "x";
                        }

                        if (property_exists($i, "zz")) {
                            $i->zz = "x";
                        }

                        if (property_exists($u, "zz")) {
                            $u->zz = "x";
                        }
                    }',
            ],
            'propertyExistsGuardsTheReadOfAnUndeclaredPropertyOfAnInterface' => [
                'code' => '<?php
                    interface I {}

                    function read(I $i): void {
                        if (property_exists($i, "zz")) {
                            echo gettype($i->zz);
                        }
                    }',
            ],
            'propertyExistsGuardsTheAssignmentAfterATryWhoseCatchLeaves' => [
                'code' => '<?php
                    final class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        try {
                            if (!property_exists($b, "zz")) {
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $_) {
                            return;
                        }

                        $b->zz = "x";
                    }',
            ],
            'propertyExistsGuardsTheReadOfAnUndeclaredProperty' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        /** @return mixed */
                        public function get() {
                            if (property_exists($this, "zz")) {
                                return $this->zz;
                            }

                            return null;
                        }
                    }',
            ],
            'propertyExistsGuardsTheReadOfAnUndeclaredPropertyInAClassWithAMagicGetter' => [
                'code' => '<?php
                    class A {
                        private int $reads = 0;

                        /** @return mixed */
                        public function __get(string $name) {
                            $this->reads++;

                            return $name;
                        }

                        /** @return mixed */
                        public function read() {
                            return property_exists($this, "zz") ? $this->zz : null;
                        }
                    }

                    class B extends A {
                        /** @return mixed */
                        public function readInherited() {
                            if (!property_exists($this, "yy")) {
                                return null;
                            }

                            return $this->yy;
                        }
                    }',
            ],
            'propertyExistsGuardsEveryReadAndWriteAfterAReadInAClassWithAMagicGetter' => [
                'code' => '<?php
                    class A {
                        private int $reads = 0;

                        /** @return mixed */
                        public function __get(string $name) {
                            $this->reads++;

                            return $name;
                        }

                        public function twice(bool $b): void {
                            if (!property_exists($this, "zz")) {
                                return;
                            }

                            if ($b) {
                                echo gettype($this->zz);
                            }

                            echo gettype($this->zz);
                            $this->zz = 1;
                        }
                    }',
            ],
            'propertyExistsGuardsTheReadOfAnUndeclaredPropertyOfAPropertyWithAMagicGetter' => [
                'code' => '<?php
                    class A {
                        private int $reads = 0;

                        /** @return mixed */
                        public function __get(string $name) {
                            $this->reads++;

                            return $name;
                        }
                    }

                    class Holder {
                        public ?A $a;

                        public function __construct(?A $a) {
                            $this->a = $a;
                        }

                        /** @return mixed */
                        public function read() {
                            return $this->a && property_exists($this->a, "zz") ? $this->a->zz : null;
                        }
                    }',
            ],
            'propertyExistsGuardsTheReadOfAnUndeclaredPropertyOfAUnionWithMagicGetters' => [
                'code' => '<?php
                    class A {
                        private int $reads = 0;

                        /** @return mixed */
                        public function __get(string $name) {
                            $this->reads++;

                            return $name;
                        }
                    }

                    class B {
                        private int $reads = 0;

                        /** @return mixed */
                        public function __get(string $name) {
                            $this->reads++;

                            return $name;
                        }
                    }

                    /**
                     * @param A|B $o
                     * @return mixed
                     */
                    function f(object $o) {
                        return property_exists($o, "zz") ? $o->zz : null;
                    }',
            ],
            'propertyExistsGuardsTheReadOnceTheObjectIsPassedToABuiltinThatWritesNoProperty' => [
                'code' => '<?php
                    final class B {
                        public function __toString(): string {
                            return "a";
                        }
                    }

                    function f(B $b): void {
                        if (property_exists($b, "zz")) {
                            /** @psalm-suppress ForbiddenCode */
                            var_dump($b);
                            /** @psalm-suppress MixedArgument */
                            echo $b->zz;
                        }
                    }

                    function g(B $b): void {
                        if (property_exists($b, "zz")) {
                            /** @psalm-suppress ImplicitToStringCast */
                            $path = realpath($b);
                            /** @psalm-suppress MixedArgument */
                            echo $path, $b->zz;
                        }
                    }

                    /** @psalm-pure */
                    function nothing(B $_b): int {
                        return 1;
                    }

                    function h(B $b): void {
                        if (property_exists($b, "zz")) {
                            forward_static_call("nothing", $b);
                            /** @psalm-suppress MixedArgument */
                            echo $b->zz;
                        }
                    }',
            ],
            'propertyExistsGuardsTheAssignmentsOfAnUndeclaredPropertyInAClassWithAMagicSetter' => [
                'code' => '<?php
                    class A {
                        private int $writes = 0;

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                            $this->writes++;
                        }

                        /** @param "yy"|"zz" $n */
                        public function set(string $n): void {
                            if (property_exists($this, "zz")) {
                                $this->zz = "x";
                                $this->zz = "y";
                            }

                            if (property_exists($this, $n)) {
                                $this->$n = "x";
                            }
                        }
                    }',
            ],
            'issetGuardsTheAssignmentOfAnUndeclaredProperty' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(): void {
                            if (isset($this->zz)) {
                                $this->zz = "x";
                            }
                        }
                    }

                    class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        if (isset($b->zz)) {
                            $b->zz = "x";
                        }

                        $b = new B();

                        if (isset($b->zz)) {
                            $b->zz = "x";
                        }
                    }',
            ],
            'issetGuardsTheAssignmentOfAnUndeclaredPropertyOfANullableObject' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(?B $b): void {
                        if (isset($b->zz)) {
                            $b->zz = "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'propertyExistsGuardsTheAssignmentAfterACallThatWritesNoProperty' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        /** @psalm-mutation-free */
                        public function name(): string {
                            return $this->a;
                        }

                        public function set(): void {
                            if (property_exists($this, "zz")) {
                                echo $this->name(), strlen($this->a);
                                $this->zz = "x";
                            }
                        }
                    }',
            ],
            'issetGuardsTheAssignmentAfterAParentMethodThatWritesNoProperty' => [
                'code' => '<?php
                    abstract class P {
                        public string $a = "";

                        public function boot(): void {
                        }
                    }

                    final class A extends P {
                        public function set(): void {
                            if (isset($this->zz)) {
                                parent::boot();
                                $this->zz = "x";
                            }
                        }
                    }',
            ],
            'notEmptyGuardsTheAssignmentOfAnUndeclaredProperty' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        if (!empty($b->zz)) {
                            $b->zz = "x";
                        }
                    }',
            ],
            'propertyExistsGuardsTheAssignmentUnderSeveralLiteralNames' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        /** @param "a"|"zz" $n */
                        public function set(string $n): void {
                            if (property_exists($this, $n)) {
                                $this->$n = "x";
                            }
                        }
                    }',
            ],
            'issetGuardsTheAssignmentUnderSeveralLiteralNames' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        /** @param "a"|"zz" $n */
                        public function set(string $n): void {
                            if (isset($this->$n)) {
                                $this->$n = "x";
                            }
                        }
                    }',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesOfAValueOneOfThemTakes' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public int $i = 0;

                        /** @param "a"|"i" $n */
                        public function set(string $n): void {
                            $this->$n = 1;
                        }
                    }',
            ],
            'variablePropertyAssignmentUnderTheKeysOfAShape' => [
                'code' => '<?php
                    final class Mapping {
                        public string $field = "";
                        public ?int $length = null;
                        public bool $nullable = false;

                        /** @param array{field: string, length?: int|null, nullable?: bool} $mapping */
                        public static function fromArray(array $mapping): self {
                            $m = new self();
                            foreach ($mapping as $key => $value) {
                                $m->$key = $value;
                            }
                            return $m;
                        }
                    }',
            ],
            'variablePropertyAssignmentUnderAnIntNameThroughMagicSetter' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        /** @param numeric-string $n */
                        public function __set(string $n, int $v): void {}
                    }

                    function set(S $s, int $i): void {
                        $s->$i = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesThroughMagicSetterEvaluatesTheValueOnce' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        public function __set(string $n, int $v): void {}
                    }

                    $s = new S();
                    $i = 0;
                    $n = rand(0, 1) ? "a" : "b";
                    $s->$n = ++$i;',
                'assertions' => [
                    '$i===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variablePropertyAssignmentUnderOtherNamesThanThoseOfDeclaredProperties' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        public function __set(string $n, mixed $v): void {}
                    }

                    /** @param "p"|"q" $n */
                    function set(S $s, stdClass $o, string $n, int $i, string $any): void {
                        $s->$n = 1;
                        $s->$i = 1;
                        $o->$n = 1;
                        $o->$i = 1;
                        $s->$any = 1;
                    }

                    final class A {
                        public string $a = "";

                        public function set(string $any): void {
                            $this->$any = "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DynamicPropertyAssignment'],
                'php_version' => '8.0',
            ],
            'finalClassInitialisesThePropertyThroughAnAliasedTraitMethod' => [
                'code' => '<?php
                    interface H {}

                    trait T {
                        private H $h;

                        public function setH(H $h): void {
                            $this->h = $h;
                        }

                        public function getH(): H {
                            return $this->h;
                        }
                    }

                    final class C {
                        use T { setH as public init; }

                        public function __construct(H $h) {
                            $this->init($h);
                        }
                    }',
            ],
            'finalClassInitialisesThePropertyThroughAMethodOfANestedTrait' => [
                'code' => '<?php
                    interface H {}

                    trait T {
                        private H $h;

                        public function setH(H $h): void {
                            $this->h = $h;
                        }

                        public function getH(): H {
                            return $this->h;
                        }
                    }

                    trait T2 {
                        use T;
                    }

                    final class C {
                        use T2;

                        public function __construct(H $h) {
                            $this->setH($h);
                        }
                    }',
            ],
            'propertyInitialisedThroughACallableArrayOfThisCalledInTheConstructor' => [
                'code' => '<?php
                    final class ViaCallUserFunc {
                        private int $prop;

                        public function __construct(int $prop) {
                            call_user_func([$this, "init"], $prop);
                        }

                        private function init(int $prop): void {
                            $this->prop = $prop;
                        }

                        public function get(): int {
                            return $this->prop;
                        }
                    }

                    final class ViaCallUserFuncArray {
                        private int $prop;

                        public function __construct(int $prop) {
                            call_user_func_array([$this, "init"], func_get_args());
                        }

                        private function init(int $prop): void {
                            $this->prop = $prop;
                        }

                        public function get(): int {
                            return $this->prop;
                        }
                    }

                    final class ViaArrayCall {
                        private int $prop;

                        public function __construct(int $prop) {
                            [$this, "init"]($prop);
                        }

                        private function init(int $prop): void {
                            $this->prop = $prop;
                        }

                        public function get(): int {
                            return $this->prop;
                        }
                    }',
            ],
            'classInitialisesThePropertyThroughAPrivateMethodCalledFromTheConstructorOfItsTrait' => [
                'code' => '<?php
                    interface H {}

                    trait TCtorPriv {
                        private H $hc;

                        public function __construct(H $h) {
                            $this->setHc($h);
                        }

                        private function setHc(H $h): void {
                            $this->hc = $h;
                        }

                        public function getHc(): H {
                            return $this->hc;
                        }
                    }

                    final class CtorInTraitPrivate {
                        use TCtorPriv;
                    }',
            ],
            'classInitialisesThePropertyThroughPrivateMethodsOfItsTraitCalledOneFromAnother' => [
                'code' => '<?php
                    interface H {}

                    trait T2Priv {
                        private H $h2;

                        private function outer(H $h): void {
                            $this->inner($h);
                        }

                        private function inner(H $h): void {
                            $this->h2 = $h;
                        }

                        public function getH2(): H {
                            return $this->h2;
                        }
                    }

                    final class NestedPrivate {
                        use T2Priv;

                        public function __construct(H $h) {
                            $this->outer($h);
                        }
                    }',
            ],
            'finalClassInitialisesThePropertyThroughATraitMethodItCalls' => [
                'code' => '<?php
                    interface ViewHandler {}

                    trait ControllerTrait {
                        private ViewHandler $handler;

                        public function setHandler(ViewHandler $handler): void {
                            $this->handler = $handler;
                        }

                        public function getHandler(): ViewHandler {
                            return $this->handler;
                        }
                    }

                    final class Controller {
                        use ControllerTrait;

                        public function __construct(ViewHandler $handler) {
                            $this->setHandler($handler);
                        }
                    }',
            ],
            'propertyInitialisedByParentConstructorInEveryNonThrowingBranch' => [
                'code' => '<?php
                    class X {
                        public string $y;

                        public function __construct(string $y)
                        {
                            $this->y = $y;
                        }
                    }

                    final class Y extends X {
                        public function __construct(string $y)
                        {
                            if ($y === \'a\' || $y === \'b\' || $y === \'c\') {
                                parent::__construct($y);
                            } else {
                                throw new InvalidArgumentException();
                            }
                        }
                    }

                    final class Z extends X {
                        public function __construct(string $y)
                        {
                            switch ($y) {
                                case \'a\':
                                case \'b\':
                                case \'c\':
                                    parent::__construct($y);
                                    return;
                                default:
                                    throw new InvalidArgumentException();
                            }
                        }
                    }

                    final class ZZ extends X {
                        public function __construct(string $y)
                        {
                            match ($y) {
                                \'a\', \'b\', \'c\' => parent::__construct($y),
                                default => throw new InvalidArgumentException()
                            };
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertySetInConstructorStaysSetAfterAnIfNarrowingThis' => [
                'code' => '<?php
                    interface Configurable {
                        public function setConfiguration(array $c): void;
                    }

                    interface Aggregate {}

                    abstract class PluginBase {
                        protected array $configuration;

                        public function __construct(array $configuration) {
                            $this->configuration = $configuration;
                        }
                    }

                    class PluginDefault extends PluginBase {
                        public function __construct(array $configuration) {
                            parent::__construct($configuration);
                            if ($this instanceof Configurable) {
                                $this->setConfiguration($configuration);
                            }
                        }
                    }

                    class QueryBase {
                        protected string $condition;
                        protected ?string $aggregate = null;

                        public function __construct(string $c) {
                            $this->condition = $c;
                            if ($this instanceof Aggregate) {
                                $this->aggregate = $c;
                            }
                        }
                    }',
            ],
            'propertyOfThisIsNarrowedAgainWithThisAfterAnIfOnlyNarrowingThis' => [
                'code' => '<?php
                    final class A {
                        public array $uses = [];
                    }

                    final class B {
                        public array $params = [];
                    }

                    final class C {
                        public string $name = "";
                    }

                    /** @template-covariant T as A|B|C */
                    abstract class Analyzer {
                        /** @param T $function */
                        public function __construct(protected A|B|C $function) {}

                        /** @param list<int> $ids */
                        public function run(array $ids): void {
                            if ($this instanceof ClosureAnalyzer && $this->function instanceof A) {
                                foreach ($this->function->uses as $_) {
                                    $this->touch();
                                }
                            } elseif ($this instanceof ClosureAnalyzer && $this->function instanceof B) {
                                foreach ($this->function->params as $_) {
                                    echo 1;
                                }
                            }

                            foreach ($ids as $id) {
                                if ($this instanceof MethodAnalyzer && $id === 1) {
                                    echo $this->function->name;
                                }
                            }
                        }

                        public function touch(): void {}
                    }

                    /** @extends Analyzer<A|B> */
                    final class ClosureAnalyzer extends Analyzer {}

                    /** @extends Analyzer<C> */
                    final class MethodAnalyzer extends Analyzer {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'declaredPropertyOfAStdClassSubclassKeepsItsTypeAndAnUndeclaredOneStaysDynamic' => [
                'code' => '<?php
                    final class Item extends stdClass {
                        /** @var list<string> */
                        public array $tags = [];

                        public int $count = 0;

                        public ?string $note = null;
                    }

                    function write(Item $item): void {
                        $item->tags = ["a"];
                        $item->count = 2;
                        $item->extra = "x";
                    }

                    function read(Item $item): void {
                        $tags = $item->tags;
                        $count = $item->count;
                        $note = $item->note;
                        $extra = $item->extra;

                        /** @psalm-check-type-exact $tags = list<string> */
                        /** @psalm-check-type-exact $count = int */
                        /** @psalm-check-type-exact $note = null|string */
                        /** @psalm-check-type-exact $extra = mixed */
                        echo count($tags), $count, $note;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'staticOfTheCallerIsNotTheStaticPropertyOfAnotherClassOfTheSameName' => [
                'code' => '<?php
                    final class Other {
                        public static ?int $p = null;

                        public static function clear(): void {
                            self::$p = null;
                        }
                    }

                    final class A {
                        public static ?int $p = null;

                        public static function get(): int {
                            static::$p = 1;
                            Other::clear();

                            return static::$p;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parentStaticPropertyRedeclaredByTheParentIsNotTheOneOfTheGrandparent' => [
                'code' => '<?php
                    class G {
                        public static ?int $p = null;
                    }

                    class P extends G {
                        public static ?int $p = null;
                    }

                    final class A extends P {
                        public static function clear(): void {
                            parent::$p = null;
                        }
                    }

                    function get(): int {
                        G::$p = 1;
                        A::clear();

                        return G::$p;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'definedStaticPropertyAssignedByReference' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    function f(int &$v): void {
                        A::$p = &$v;
                    }',
            ],
            'rebindingAStaticPropertyByReferenceKeepsTheVariablesThatShareIt' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    function rebind(): int {
                        $x = 1;
                        $y = 2;
                        A::$p = &$x;
                        A::$p = &$y;
                        return $x;
                    }

                    function keep(): int {
                        $y = 2;
                        $z = &A::$p;
                        A::$p = &$y;
                        return $z;
                    }',
            ],
            'staticPropertyOfATraitIsOnePropertyPerUsingClass' => [
                'code' => '<?php
                    trait Holder {
                        public static ?int $v = null;
                    }

                    final class A {
                        use Holder;

                        public static function clear(): void {
                            self::$v = null;
                        }
                    }

                    final class B {
                        use Holder;

                        public static function get(): int {
                            self::$v = 1;
                            A::clear();

                            return self::$v;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyAssignedThroughStaticInAParentCallIsForgottenInTheCallingClass' => [
                'code' => '<?php
                    class Base {
                        public static bool $flag = false;

                        public static function prepare(): void {
                            static::$flag = true;
                        }
                    }

                    final class Child extends Base {
                        public static bool $flag = false;

                        public static function run(): bool {
                            Child::$flag = false;
                            parent::prepare();

                            if (Child::$flag) {
                                return true;
                            }

                            return false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyAssignedByAStaticMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Counter {
                        public static bool $ready = false;

                        public static function prepare(): void {
                            self::$ready = true;
                        }

                        public static function run(): void {
                            self::$ready = false;
                            self::prepare();

                            if (self::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'staticPropertyWrittenByClosurePassedInsideMethodIsForgotten' => [
                'code' => '<?php
                    final class Parser {
                        public static bool $hasError = false;

                        /** @param list<int> $values */
                        public static function run(array $values): void {
                            array_map(function (int $value): int {
                                self::$hasError = true;
                                return $value;
                            }, $values);
                        }
                    }

                    function check(): bool {
                        Parser::$hasError = false;
                        Parser::run([1]);
                        /** @psalm-check-type-exact $error = bool */
                        $error = Parser::$hasError;
                        return $error;
                    }',
            ],
            'staticPropertyAssignedByAStaticMethodPassedToACallIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Parser {
                        private static bool $hasError = false;

                        private static function parse(string $line): int {
                            if (!is_numeric($line)) {
                                self::$hasError = true;
                            }

                            return (int) $line;
                        }

                        /** @param list<string> $lines */
                        public static function sum(array $lines): ?int {
                            self::$hasError = false;
                            $numbers = array_map(self::parse(...), $lines);

                            if (self::$hasError) {
                                return null;
                            }

                            return array_sum($numbers);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticPropertyAssignedByAClosurePassedToACallIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Parser {
                        private static bool $hasError = false;

                        /** @param list<string> $lines */
                        public static function sum(array $lines): ?int {
                            self::$hasError = false;
                            $numbers = array_map(function (string $line): int {
                                if (!is_numeric($line)) {
                                    self::$hasError = true;
                                }

                                return (int) $line;
                            }, $lines);

                            if (self::$hasError) {
                                return null;
                            }

                            return array_sum($numbers);
                        }
                    }',
            ],
            'staticPropertyPassedByReferenceByAClosureIsForgottenAfterTheCall' => [
                'code' => '<?php
                    function writeBool(bool &$value): void {
                        $value = true;
                    }

                    final class Parser {
                        private static bool $hasError = false;

                        /** @param list<string> $lines */
                        public static function sum(array $lines): ?int {
                            self::$hasError = false;
                            $numbers = array_map(function (string $line): int {
                                if (!is_numeric($line)) {
                                    writeBool(self::$hasError);
                                }

                                return (int) $line;
                            }, $lines);

                            if (self::$hasError) {
                                return null;
                            }

                            return array_sum($numbers);
                        }
                    }',
            ],
            'staticPropertyAssignedByAMethodAClosureCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Parser {
                        private static bool $hasError = false;

                        private static function parse(string $line): int {
                            if (!is_numeric($line)) {
                                self::$hasError = true;
                            }

                            return (int) $line;
                        }

                        /** @param list<string> $lines */
                        public static function sum(array $lines): ?int {
                            self::$hasError = false;
                            $numbers = array_map(fn(string $line): int => self::parse($line), $lines);

                            if (self::$hasError) {
                                return null;
                            }

                            return array_sum($numbers);
                        }
                    }',
            ],
            'staticPropertyAssignedByAMethodOfAnotherClassAClosureCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Registry {
                        public static bool $ready = false;

                        public static function mark(string $step): bool {
                            self::$ready = $step !== "";

                            return self::$ready;
                        }
                    }

                    final class Boot {
                        /** @param list<string> $steps */
                        public static function start(array $steps): void {
                            Registry::$ready = false;
                            array_map(fn(string $step): bool => Registry::mark($step), $steps);

                            if (Registry::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedByAnInheritedMethodAClosureCallsIsForgottenOnTheCalledClass' => [
                'code' => '<?php
                    class Base {
                        public static bool $ready = false;

                        public static function mark(string $step): bool {
                            static::$ready = $step !== "";

                            return static::$ready;
                        }
                    }

                    final class Child extends Base {
                        public static bool $ready = false;

                        /** @param list<string> $steps */
                        public static function run(array $steps): void {
                            self::$ready = false;
                            array_map(fn(string $step): bool => self::mark($step), $steps);

                            if (self::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'transitiveCallbackWritesThroughBothInheritedMethodIds' => [
                'code' => '<?php
                    abstract class Base {
                        public static bool $ready = false;

                        public static function mark(string $step): void {
                            static::$ready = $step !== "";
                        }
                    }

                    final class First extends Base {
                        public static bool $ready = false;
                    }

                    final class Second extends Base {
                        public static bool $ready = false;
                    }

                    function markBoth(string $step): string {
                        First::mark($step);
                        Second::mark($step);
                        return $step;
                    }

                    /** @param list<string> $steps */
                    function run(array $steps): void {
                        First::$ready = false;
                        Second::$ready = false;
                        array_map(fn(string $step): string => markBoth($step), $steps);

                        if (First::$ready && Second::$ready) {
                            echo "ready";
                        }
                    }',
            ],
            'staticPropertyAssignedByAnInvokedClosureIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Parser {
                        private static bool $hasError = false;

                        public static function parse(string $line): ?int {
                            self::$hasError = false;
                            $parseLine = function () use ($line): int {
                                if (!is_numeric($line)) {
                                    self::$hasError = true;
                                }

                                return (int) $line;
                            };
                            $result = $parseLine();

                            if (self::$hasError) {
                                return null;
                            }

                            return $result;
                        }
                    }',
            ],
            'staticPropertyAssignedByAClosureOfATraitMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    trait ParserTrait {
                        private static bool $hasError = false;

                        /** @param list<string> $lines */
                        public static function sum(array $lines): ?int {
                            self::$hasError = false;
                            $numbers = array_map(function (string $line): int {
                                if (!is_numeric($line)) {
                                    self::$hasError = true;
                                }

                                return (int) $line;
                            }, $lines);

                            if (self::$hasError) {
                                return null;
                            }

                            return array_sum($numbers);
                        }
                    }

                    final class Parser {
                        use ParserTrait;
                    }',
            ],
            'staticPropertyAssignedByAnInvokedFunctionIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Registry {
                        public static bool $ready = false;
                    }

                    function markReady(): void {
                        Registry::$ready = true;
                    }

                    function boot(): void {
                        Registry::$ready = false;
                        markReady();

                        if (Registry::$ready) {
                            echo "ready";
                        }
                    }',
            ],
            'staticPropertyAssignedByAStaticClosurePassedToACallIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Parser {
                        private static bool $hasError = false;

                        /** @param list<string> $lines */
                        public static function sum(array $lines): ?int {
                            self::$hasError = false;
                            $numbers = array_map(static function (string $line): int {
                                if (!is_numeric($line)) {
                                    self::$hasError = true;
                                }

                                return (int) $line;
                            }, $lines);

                            if (self::$hasError) {
                                return null;
                            }

                            return array_sum($numbers);
                        }
                    }',
            ],
            'staticPropertyAssignedByACallableArrayPassedToACallIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Parser {
                        private static bool $hasError = false;

                        private static function parse(string $line): int {
                            if (!is_numeric($line)) {
                                self::$hasError = true;
                            }

                            return (int) $line;
                        }

                        /** @param list<string> $lines */
                        public static function sum(array $lines): ?int {
                            self::$hasError = false;
                            $numbers = array_map([self::class, "parse"], $lines);

                            if (self::$hasError) {
                                return null;
                            }

                            return array_sum($numbers);
                        }
                    }',
            ],
            'propertyPassedByReferenceToAMethodOfAnotherOrANewObjectIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Helper {
                        /** @param list<string> $items */
                        public function clear(array &$items): void {
                            $items = [];
                        }
                    }

                    final class Queue {
                        /** @var list<string> */
                        public array $q = [];

                        public function __construct(private Helper $h) {}

                        private function viaProperty(): void {
                            $this->h->clear($this->q);
                        }

                        private function viaNew(): void {
                            (new Helper())->clear($this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->viaProperty();

                                if (!$this->q) {
                                    echo "empty";
                                }
                            }

                            if ($this->q !== []) {
                                $this->viaNew();

                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyPassedByReferenceToAMethodOfANewObjectOfTheClassIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Base {
                        /** @param list<string> $items */
                        public function clear(array &$items): void {
                            $items = [];
                        }
                    }

                    final class Queue extends Base {
                        /** @var list<string> */
                        public array $q = [];

                        private function viaSelf(): void {
                            (new self())->clear($this->q);
                        }

                        private function viaStatic(): void {
                            (new static())->clear($this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->viaSelf();

                                if (!$this->q) {
                                    echo "empty";
                                }
                            }

                            if ($this->q !== []) {
                                $this->viaStatic();

                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }

                    class Box {
                        /** @param list<string> $items */
                        public function clear(array &$items): void {
                            $items = [];
                        }
                    }

                    final class Crate extends Box {
                        /** @var list<string> */
                        public array $q = [];

                        private function viaParent(): void {
                            (new parent())->clear($this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->viaParent();

                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyPassedByNameToAByReferenceVariadicIsForgottenAfterTheCall' => [
                'code' => '<?php
                    function reset_all(int &...$refs): void {
                        foreach ($refs as &$ref) {
                            $ref = 0;
                        }
                    }

                    final class Counter {
                        public int $n = 0;

                        private function reset(): void {
                            reset_all(n: $this->n);
                        }

                        public function run(): void {
                            $this->n = 5;
                            $this->reset();
                            if ($this->n === 5) {
                                echo "unchanged";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyPassedByReferenceToAMethodOfAnInheritedNullablePropertyIsForgottenAfterTheCall' => [
                'code' => '<?php
                    interface Clearer {
                        /** @param list<string> $items */
                        public function clear(array &$items): void;
                    }

                    final class Helper implements Clearer {
                        public function clear(array &$items): void {
                            $items = [];
                        }
                    }

                    abstract class Base {
                        protected ?Clearer $h = null;
                    }

                    final class Queue extends Base {
                        /** @var list<string> */
                        public array $q = [];

                        private function viaProperty(): void {
                            $this->h?->clear($this->q);
                        }

                        private function outer(): void {
                            $this->viaProperty();
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->viaProperty();

                                if (!$this->q) {
                                    echo "empty";
                                }
                            }

                            if ($this->q !== []) {
                                $this->outer();

                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticPropertyAssignedByAMethodTheCalledMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class B {
                        /** @var list<int> */
                        private static array $q = [];

                        private static function clear(): void {
                            self::$q = [];
                        }

                        private static function nested(): void {
                            self::clear();
                        }

                        public static function run(): void {
                            if (self::$q !== []) {
                                self::nested();

                                if (!self::$q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedByAMethodTheCalledInstanceMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class B {
                        /** @var list<int> */
                        private static array $q = [];

                        private function clear(): void {
                            self::$q = [];
                        }

                        private function nested(): void {
                            $this->clear();
                        }

                        public function run(): void {
                            if (self::$q !== []) {
                                $this->nested();

                                if (!self::$q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedThroughThreeCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class B {
                        public static bool $ready = false;

                        private static function a(): void {
                            self::$ready = true;
                        }

                        private static function b(): void {
                            self::a();
                        }

                        private static function c(): void {
                            self::b();
                        }

                        public static function run(): void {
                            self::$ready = false;
                            self::c();

                            if (self::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedByARecursiveMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class B {
                        public static int $depth = 0;

                        private static function down(int $n): void {
                            self::$depth = $n;

                            if ($n > 0) {
                                self::up($n - 1);
                            }
                        }

                        private static function up(int $n): void {
                            self::down($n);
                        }

                        public static function run(): void {
                            self::$depth = 0;
                            self::up(3);

                            if (self::$depth === 0) {
                                echo "zero";
                            }
                        }
                    }',
            ],
            'staticPropertyWhoseItemsACalledMethodWritesAndAMethodFurtherAssignsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class B {
                        /** @var list<int>|null */
                        private static ?array $q = null;

                        private static function outer(): void {
                            self::add();
                        }

                        private static function add(): void {
                            self::$q[] = 1;
                            self::nested();
                        }

                        private static function nested(): void {
                            self::clear();
                        }

                        private static function clear(): void {
                            self::$q = null;
                        }

                        public static function run(): void {
                            self::$q = [1];
                            self::outer();

                            if (self::$q === null) {
                                echo "cleared";
                            }
                        }
                    }',
            ],
            'propertyWhoseItemsACalledMethodWritesAndAMethodFurtherAssignsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class B {
                        /** @var list<int>|null */
                        private ?array $q = null;

                        private function outer(): void {
                            $this->add();
                        }

                        private function add(): void {
                            $this->q[] = 1;
                            $this->nested();
                        }

                        private function nested(): void {
                            $this->clear();
                        }

                        private function clear(): void {
                            $this->q = null;
                        }

                        public function run(): void {
                            $this->q = [1];
                            $this->outer();

                            if ($this->q === null) {
                                echo "cleared";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedThroughStaticTwoCallsAwayIsForgottenInTheCallingClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $x = null;

                        protected static function outer(): void {
                            static::set();
                        }

                        protected static function set(): void {
                            static::$x = 1;
                        }
                    }

                    final class Child extends Base {
                        public static ?int $x = null;

                        public static function run(): void {
                            self::$x = null;
                            parent::outer();

                            if (self::$x !== null) {
                                echo "set";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedByAMethodOfAnotherClassTheCalledMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Registry {
                        public static bool $ready = false;

                        public static function mark(): void {
                            self::$ready = true;
                        }
                    }

                    final class Boot {
                        public static function start(): void {
                            Registry::mark();
                        }
                    }

                    final class App {
                        public static function run(): void {
                            Registry::$ready = false;
                            Boot::start();

                            if (Registry::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedByAParentMethodThroughParentIsForgottenInTheChildClass' => [
                'code' => '<?php
                    class Base {
                        public static bool $ready = false;

                        public static function mark(): void {
                            self::$ready = true;
                        }
                    }

                    final class Child extends Base {
                        public static function mark(): void {
                            parent::mark();
                        }

                        public static function run(): void {
                            Base::$ready = false;
                            self::mark();

                            if (Base::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedByAnInheritedMethodIsTheOneOfTheClassTheMethodAppearsIn' => [
                'code' => '<?php
                    class RBase {
                        public static bool $p = false;

                        public static function mark(): void {
                            self::$p = true;
                        }
                    }

                    final class RChild extends RBase {
                        public static bool $p = false;

                        public static function go(): void {
                            self::mark();
                        }
                    }

                    function a(): void {
                        RBase::$p = false;
                        RChild::go();

                        if (RBase::$p) {
                            echo "written";
                        }
                    }',
            ],
            'staticPropertyAssignedByAnInstanceMethodIsForgottenInALoop' => [
                'code' => '<?php
                    final class Widget {
                        private static bool $isSomething = false;

                        /** @param list<string> $values */
                        public function run(array $values): void {
                            self::$isSomething = false;

                            foreach ($values as $value) {
                                if (self::$isSomething) {
                                    echo $value;
                                    continue;
                                }

                                $this->helper();
                            }
                        }

                        private function helper(): void {
                            static::$isSomething = true;
                        }
                    }',
            ],
            'staticPropertyAssignedThroughParentIsForgottenInTheNamedClass' => [
                'code' => '<?php
                    class Base {
                        public static bool $ready = false;
                    }

                    final class Child extends Base {
                        public static function prepare(): void {
                            parent::$ready = true;
                        }

                        public static function run(): void {
                            Base::$ready = false;
                            self::prepare();

                            if (Base::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedThroughTheNamedClassIsForgottenAsSelf' => [
                'code' => '<?php
                    class Base {
                        public static bool $ready = false;
                    }

                    final class Child extends Base {
                        public static function prepare(): void {
                            Base::$ready = true;
                        }

                        public static function run(): void {
                            self::$ready = false;
                            self::prepare();

                            if (self::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedThroughAChildClassIsForgottenInTheParentClass' => [
                'code' => '<?php
                    class Base {
                        public static bool $ready = false;
                    }

                    final class Child extends Base {
                        public static function prepare(): void {
                            Child::$ready = true;
                        }

                        public static function run(): void {
                            Base::$ready = false;
                            self::prepare();

                            if (Base::$ready) {
                                echo "ready";
                            }
                        }
                    }',
            ],
            'staticPropertyRedeclaredByAChildClassIsAnotherPropertyThanTheOneAssigned' => [
                'code' => '<?php
                    class Base {
                        public static bool $flag = false;
                    }

                    final class Child extends Base {
                        public static bool $flag = false;

                        public static function prepare(): void {
                            Base::$flag = true;
                        }

                        public static function run(): void {
                            Child::$flag = false;
                            self::prepare();

                            /** @psalm-check-type-exact $flag = false */
                            $flag = Child::$flag;
                        }
                    }',
            ],
            'firstClassCallableOfAMethodThatAssignsAStaticPropertyKeepsItsType' => [
                'code' => '<?php
                    final class Counter {
                        public static bool $ready = false;

                        public static function prepare(): void {
                            self::$ready = true;
                        }

                        public static function run(): void {
                            self::$ready = false;
                            $callback = self::prepare(...);

                            /** @psalm-check-type-exact $ready = false */
                            $ready = self::$ready;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'selfInAnInheritedMethodIsTheClassThatDeclaresItNotTheRedeclaringChild' => [
                'code' => '<?php
                    class Base {
                        public static bool $flag = false;

                        public static function prepare(): void {
                            self::$flag = true;
                        }
                    }

                    final class Child extends Base {
                        public static bool $flag = false;

                        public static function runChild(): void {
                            Child::$flag = false;
                            Child::prepare();

                            /** @psalm-check-type-exact $child = false */
                            $child = Child::$flag;
                        }

                        public static function runBase(): void {
                            Base::$flag = false;
                            Child::prepare();

                            /** @psalm-check-type-exact $base = bool */
                            $base = Base::$flag;
                        }
                    }',
            ],
            'staticInAnInheritedMethodIsTheClassItIsCalledOn' => [
                'code' => '<?php
                    class Base {
                        public static bool $flag = false;

                        public static function prepare(): void {
                            static::$flag = true;
                        }
                    }

                    final class Child extends Base {
                        public static bool $flag = false;

                        public static function run(): void {
                            Child::$flag = false;
                            Base::$flag = false;
                            Child::prepare();

                            /** @psalm-check-type-exact $child = bool */
                            $child = Child::$flag;
                            /** @psalm-check-type-exact $base = false */
                            $base = Base::$flag;
                        }
                    }',
            ],
            'selfInAMethodOfATraitIsTheClassUsingTheTraitNotTheClassItIsCalledOn' => [
                'code' => '<?php
                    trait Prepares {
                        public static function prepare(): void {
                            self::$flag = true;
                        }
                    }

                    class Base {
                        use Prepares;

                        public static bool $flag = false;
                    }

                    final class Child extends Base {
                        public static bool $flag = false;

                        public static function runChild(): void {
                            Child::$flag = false;
                            Child::prepare();

                            /** @psalm-check-type-exact $child = false */
                            $child = Child::$flag;
                        }

                        public static function runBase(): void {
                            Base::$flag = false;
                            Child::prepare();

                            /** @psalm-check-type-exact $base = bool */
                            $base = Base::$flag;
                        }
                    }',
            ],
            'staticPropertyIncrementedByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Holder {
                        public static int $n = 0;

                        public static function change(): void {
                            self::$n++;
                        }

                        public static function run(): void {
                            self::$n = 0;
                            self::change();

                            /** @psalm-check-type-exact $n = int */
                            $n = self::$n;
                        }
                    }',
            ],
            'staticPropertyPreDecrementedByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Holder {
                        public static int $n = 0;

                        public static function change(): void {
                            --self::$n;
                        }

                        public static function run(): void {
                            self::$n = 0;
                            self::change();

                            /** @psalm-check-type-exact $n = int */
                            $n = self::$n;
                        }
                    }',
            ],
            'staticPropertyInAListAssignedByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Holder {
                        public static int $n = 0;

                        public static function change(): void {
                            [self::$n] = [1];
                        }

                        public static function run(): void {
                            self::$n = 0;
                            self::change();

                            /** @psalm-check-type-exact $n = int */
                            $n = self::$n;
                        }
                    }',
            ],
            'staticPropertyAForeachTargetOfAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Holder {
                        public static int $n = 0;

                        public static function change(): void {
                            foreach ([1] as self::$n) {}
                        }

                        public static function run(): void {
                            self::$n = 0;
                            self::change();

                            /** @psalm-check-type-exact $n = int */
                            $n = self::$n;
                        }
                    }',
            ],
            'staticPropertyAssignedByAClosureOfAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Holder {
                        public static int $n = 0;

                        public static function change(): void {
                            $set = function (): void {
                                self::$n = 1;
                            };
                            $set();
                        }

                        public static function run(): void {
                            self::$n = 0;
                            self::change();

                            /** @psalm-check-type-exact $n = int */
                            $n = self::$n;
                        }
                    }',
            ],
            'staticPropertyAssignedByAConstructorIsAKnownLimit' => [
                'code' => '<?php
                    final class Holder {
                        public static int $n = 0;

                        public static function run(): void {
                            self::$n = 0;
                            new Setter();

                            /** @psalm-check-type-exact $n = 0 */
                            $n = self::$n;
                        }
                    }

                    final class Setter {
                        public function __construct() {
                            Holder::$n = 1;
                        }
                    }',
            ],
            'staticPropertyAssignedByACalledFirstClassCallableIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Holder {
                        public static int $n = 0;

                        public static function change(): void {
                            self::$n = 1;
                        }

                        public static function run(): void {
                            self::$n = 0;
                            $change = self::change(...);
                            $change();

                            /** @psalm-check-type-exact $n = int */
                            $n = self::$n;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticArrayPropertyChangedByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<int> */
                        private static array $items = [];

                        public static function add(int $item): void {
                            self::$items[] = $item;
                        }

                        public static function hasItems(): bool {
                            self::$items = [];
                            self::add(1);

                            if (self::$items) {
                                return true;
                            }

                            return false;
                        }
                    }',
            ],
            'nonNullStaticPropertyStaysNonNullAfterACallThatOnlyWritesItemsOfIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @var list<int>|null */
                        private static ?array $s = null;

                        private static function add(): void {
                            if (self::$s !== null) {
                                self::$s[] = 1;
                            }
                        }

                        /** @return list<int> */
                        public static function get(): array {
                            if (self::$s === null) {
                                self::$s = [2];
                            }

                            self::add();

                            return self::$s;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonNullStaticPropertyOfANamedClassStaysNonNullAfterACallThatOnlyWritesItemsOfIt' => [
                'code' => <<<'PHP'
                    <?php
                    class Registry {
                        /** @var list<int>|null */
                        public static ?array $items = null;
                    }

                    final class Adder {
                        public static function add(): void {
                            Registry::$items[] = 1;
                        }
                    }

                    final class User {
                        /** @return list<int> */
                        public static function get(): array {
                            if (Registry::$items === null) {
                                Registry::$items = [2];
                            }

                            Adder::add();

                            return Registry::$items;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullStaticPropertyMayHoldAnArrayAfterACallThatWritesItemsOfIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @var list<int>|null */
                        private static ?array $s = null;

                        private static function add(): void {
                            self::$s[] = 1;
                        }

                        public static function get(): void {
                            self::$s = null;
                            self::add();

                            $after = self::$s;

                            /** @psalm-check-type-exact $after = list<int>|null */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyPassedByReferenceToABuiltinByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    class Queue {
                        /** @var list<string> */
                        public array $q = [];

                        public function pop(): void {
                            array_pop($this->q);
                        }

                        public function viaIsset(): void {
                            if (isset($this->q[0])) {
                                $this->pop();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }

                        public function viaCompare(): void {
                            if ($this->q !== []) {
                                $this->pop();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'propertyPassedByReferenceToANamedParameterOfABuiltinIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var array<array-key, string> */
                        private array $q = [];

                        private function change(): void {
                            preg_match(subject: "a", pattern: "/b/", matches: $this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->change();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyPassedByReferenceToAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        private array $q = [];

                        /** @param list<string> $items */
                        private static function clear(array &$items): void {
                            $items = [];
                        }

                        private function change(): void {
                            self::clear($this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->change();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'propertyAssignedByAParentMethodIsForgottenAfterTheParentCall' => [
                'code' => '<?php
                    class Form {
                        protected ?string $error = null;

                        protected function validate(string $email): bool {
                            $this->error = str_contains($email, "@") ? null : "invalid email";

                            return true;
                        }

                        protected function check(string $email): void {
                            $this->validate($email);
                        }

                        /** @psalm-mutation-free */
                        final public function getError(): ?string {
                            return $this->error;
                        }
                    }

                    final class SignupForm extends Form {
                        public function submit(string $email): string {
                            $this->error = "not validated";
                            parent::validate($email);

                            if ($this->error === null) {
                                return "sent";
                            }

                            return $this->error;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAMethodTheAncestorMethodCallsIsForgottenAfterTheCallNamingTheAncestor' => [
                'code' => '<?php
                    class Form {
                        protected ?string $error = null;

                        protected function validate(string $email): bool {
                            $this->error = str_contains($email, "@") ? null : "invalid email";

                            return true;
                        }

                        protected function check(string $email): void {
                            $this->validate($email);
                        }

                        /** @psalm-mutation-free */
                        final public function getError(): ?string {
                            return $this->error;
                        }
                    }

                    class SignupForm extends Form {}

                    final class ShortSignupForm extends SignupForm {
                        public function submit(string $email): string {
                            $this->error = "not validated";
                            Form::check($email);

                            return $this->error === null ? "sent" : $this->error;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideThatAnInheritedMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByTheImplementationOfAnAbstractMethodThatAnInheritedMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        abstract protected function afterSale(): void;
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideThatAParentMethodCallsIsForgottenAfterTheParentCall' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            parent::finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function finish(): void {}

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideIsForgottenAfterAMethodCallingTheInheritedMethod' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->sellOne();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        private function sellOne(): void {
                            $this->finish();
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideThatAnotherOverrideReachesIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}

                        protected function clean(): void {
                            $this->reset();
                        }

                        protected function reset(): void {}
                    }

                    abstract class DrinkMachine extends Machine {
                        #[Override]
                        protected function afterSale(): void {
                            $this->clean();
                        }
                    }

                    final class CoffeeMachine extends DrinkMachine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function reset(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAMethodThatATraitMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    trait Sells {
                        protected function finish(): void {
                            $this->afterSale();
                        }

                        abstract protected function afterSale(): void;
                    }

                    final class CoffeeMachine {
                        use Sells;

                        private int $coins = 0;

                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideThatAClosureOfAnInheritedMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            array_map(function (int $_): void {
                                $this->afterSale();
                            }, [1]);
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'itemsOfAPropertyWrittenByAnOverrideThatAnInheritedMethodCallsAreForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        /** @var array{coins: int} */
                        protected array $state = ["coins" => 0];

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->state = ["coins" => 2];
                            $this->finish();

                            return $this->state["coins"] === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->state["coins"] = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfAHeldObjectAssignedByAnOverrideThatAnInheritedMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Till {
                        public int $coins = 0;
                    }

                    abstract class Machine {
                        public function __construct(protected Till $till) {}

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->till->coins = 2;
                            $this->finish();

                            return $this->till->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->till->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfAnArgumentAssignedByAnOverrideThatItsInheritedMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        public int $coins = 0;

                        public function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }

                    function finish(CoffeeMachine $machine): void {
                        $machine->finish();
                    }

                    function sell(CoffeeMachine $machine): string {
                        $machine->coins = 2;
                        finish($machine);

                        return $machine->coins === 0 ? "empty" : "not empty";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideThatACallableMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        public function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            call_user_func([$this, "finish"]);

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'privatePropertyAssignedByAnOverrideIsForgottenThoughTheParentAssignsItsOwnOfThatName' => [
                'code' => '<?php
                    abstract class Machine {
                        private int $coins = 0;

                        protected function finish(): void {
                            $this->coins = 1;
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}

                        public function getCoins(): int {
                            return $this->coins;
                        }
                    }

                    final class CoffeeMachine extends Machine {
                        private int $coins = 0;

                        public function sell(): string {
                            $this->coins = 2;
                            parent::finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticPropertyAssignedByAnOverrideThatAnInheritedMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        protected static int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            self::$coins = 2;
                            $this->finish();

                            return self::$coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            self::$coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticPropertyAssignedByAStaticOverrideThatAnInheritedMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        public static int $coins = 0;

                        public static function finish(): void {
                            static::afterSale();
                        }

                        protected static function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        #[Override]
                        protected static function afterSale(): void {
                            self::$coins = 0;
                        }
                    }

                    Machine::$coins = 2;
                    CoffeeMachine::finish();
                    echo Machine::$coins === 0 ? "empty" : "not empty";',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'globalAssignedByAnOverrideThatAnInheritedMethodCallsIsReadAgainAfterTheCall' => [
                'code' => '<?php
                    $coins = 0;

                    abstract class Machine {
                        public function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        #[Override]
                        protected function afterSale(): void {
                            global $coins;
                            $coins = 0;
                        }
                    }

                    function sell(CoffeeMachine $machine): string {
                        /** @var int $coins */
                        global $coins;
                        $coins = 2;
                        $machine->finish();

                        return $coins === 0 ? "empty" : "not empty";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'globalAssignedByAStaticOverrideThatAnInheritedMethodCallsIsReadAgainAfterTheCall' => [
                'code' => '<?php
                    $coins = 0;

                    abstract class Machine {
                        public static function finish(): void {
                            static::afterSale();
                        }

                        protected static function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        #[Override]
                        protected static function afterSale(): void {
                            global $coins;
                            $coins = 0;
                        }
                    }

                    function sell(): string {
                        /** @var int $coins */
                        global $coins;
                        $coins = 2;
                        CoffeeMachine::finish();

                        return $coins === 0 ? "empty" : "not empty";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'globalAssignedByAnOverrideThatAnInheritedConstructorCallsIsReadAgainAfterTheNew' => [
                'code' => '<?php
                    $coins = 0;

                    abstract class Machine {
                        public function __construct() {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        #[Override]
                        protected function afterSale(): void {
                            global $coins;
                            $coins = 0;
                        }
                    }

                    function sell(): string {
                        /** @var int $coins */
                        global $coins;
                        $coins = 2;
                        new CoffeeMachine();

                        return $coins === 0 ? "empty" : "not empty";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAMethodThatATraitMethodCallsOnSelfIsForgottenAfterTheCall' => [
                'code' => '<?php
                    trait Sells {
                        protected function finish(): void {
                            self::afterSale();
                        }
                        abstract protected function afterSale(): void;
                    }

                    final class C {
                        use Sells;
                        private int $coins = 0;
                        public function f(): string {
                            $this->coins = 2;
                            $this->finish();
                            return $this->coins === 0 ? "a" : "b";
                        }
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfAnArgumentAssignedByAnOverrideThatAnInheritedMethodPassesItToIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Till {
                        public int $coins = 0;
                    }

                    abstract class Machine {
                        public function finish(Till $till): void {
                            $this->afterSale($till);
                        }
                        protected function afterSale(Till $till): void {}
                    }

                    final class C extends Machine {
                        #[Override]
                        protected function afterSale(Till $till): void {
                            $till->coins = 0;
                        }
                    }

                    function f(C $c, Till $till): string {
                        $till->coins = 2;
                        $c->finish($till);
                        return $till->coins === 0 ? "a" : "b";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfAnArgumentAssignedByAnOverrideThatAnInheritedConstructorPassesItToIsForgottenAfterTheNew' => [
                'code' => '<?php
                    final class Till {
                        public int $coins = 0;
                    }

                    abstract class Machine {
                        public function __construct(Till $till) {
                            $this->init($till);
                        }
                        protected function init(Till $till): void {}
                    }

                    final class C extends Machine {
                        #[Override]
                        protected function init(Till $till): void {
                            $till->coins = 0;
                        }
                    }

                    function f(Till $till): string {
                        $till->coins = 2;
                        new C($till);
                        return $till->coins === 0 ? "a" : "b";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticPropertyAssignedByAnOverrideIsForgottenAfterTheCallNamingTheAncestor' => [
                'code' => '<?php
                    abstract class Machine {
                        public static int $total = 0;
                        public function finish(): void {
                            $this->afterSale();
                        }
                        protected function afterSale(): void {}
                    }

                    final class C extends Machine {
                        public function sell(): string {
                            self::$total = 2;
                            Machine::finish();
                            return self::$total === 0 ? "a" : "b";
                        }
                        #[Override]
                        protected function afterSale(): void {
                            self::$total = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'globalAssignedByAnOverrideIsReadAgainAfterTheCallNamingTheAncestor' => [
                'code' => '<?php
                    abstract class Machine {
                        public function finish(): void {
                            $this->afterSale();
                        }
                        protected function afterSale(): void {}
                    }

                    final class C extends Machine {
                        public function sell(): string {
                            /** @var int $gcoins */
                            global $gcoins;
                            $gcoins = 2;
                            Machine::finish();
                            return $gcoins === 0 ? "a" : "b";
                        }
                        #[Override]
                        protected function afterSale(): void {
                            global $gcoins;
                            $gcoins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'globalAssignedByAnOverrideThatAParentMethodCallsIsReadAgainAfterTheParentCall' => [
                'code' => '<?php
                    abstract class Machine {
                        public function finish(): void {
                            $this->afterSale();
                        }
                        protected function afterSale(): void {}
                    }

                    final class C extends Machine {
                        public function sell(): string {
                            /** @var int $gcoins */
                            global $gcoins;
                            $gcoins = 2;
                            parent::finish();
                            return $gcoins === 0 ? "a" : "b";
                        }
                        #[Override]
                        protected function afterSale(): void {
                            global $gcoins;
                            $gcoins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideIsForgottenAfterTheCallOfAClosureCallingTheParentMethod' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;
                        public function finish(): void {
                            $this->afterSale();
                        }
                        protected function afterSale(): void {}
                    }

                    final class C extends Machine {
                        public function viaThis(): string {
                            $this->coins = 2;
                            array_map(function (int $_): void { $this->finish(); }, [1]);
                            return $this->coins === 0 ? "a" : "b";
                        }
                        public function viaParent(): string {
                            $this->coins = 2;
                            array_map(function (int $_): void { parent::finish(); }, [1]);
                            return $this->coins === 0 ? "a" : "b";
                        }
                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfACapturedObjectAssignedByAnOverrideIsForgottenAfterTheCallOfTheClosure' => [
                'code' => '<?php
                    abstract class Machine {
                        public int $coins = 0;
                        public function finish(): void {
                            $this->afterSale();
                        }
                        protected function afterSale(): void {}
                    }

                    final class C extends Machine {
                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }

                    function f(C $c): string {
                        $c->coins = 2;
                        array_map(function (int $_) use ($c): void { $c->finish(); }, [1]);
                        return $c->coins === 0 ? "a" : "b";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticPropertyAssignedByAnOverrideThatACallableMethodCallsIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        public static int $total = 0;
                        public function finish(): void {
                            $this->afterSale();
                        }
                        protected function afterSale(): void {}
                    }

                    final class C extends Machine {
                        #[Override]
                        protected function afterSale(): void {
                            self::$total = 0;
                        }
                    }

                    function f(C $c): string {
                        Machine::$total = 2;
                        call_user_func([$c, "finish"]);
                        return Machine::$total === 0 ? "a" : "b";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'privatePropertyPassedByReferenceByAnOverrideIsForgottenThoughTheParentAssignsItsOwnOfThatName' => [
                'code' => '<?php
                    function wipe(int &$i): void {
                        $i = 0;
                    }

                    abstract class Machine {
                        private int $coins = 0;
                        protected function finish(): void {
                            $this->coins = 1;
                            $this->afterSale();
                        }
                        protected function afterSale(): void {}
                        public function getCoins(): int {
                            return $this->coins;
                        }
                    }

                    final class C extends Machine {
                        private int $coins = 0;
                        public function sell(): string {
                            $this->coins = 2;
                            parent::finish();
                            return $this->coins === 0 ? "a" : "b";
                        }
                        #[Override]
                        protected function afterSale(): void {
                            wipe($this->coins);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'privatePropertyIsKeptAfterAParentCallReachingAnOverrideThatAssignsAnotherOneOfThatName' => [
                'code' => '<?php
                    abstract class Base {
                        protected function run(): void {
                            $this->hook();
                        }
                        protected function hook(): void {}
                    }

                    abstract class Middle extends Base {
                        private ?string $value = null;
                        #[Override]
                        protected function hook(): void {
                            $this->value = null;
                        }
                        public function get(): ?string {
                            return $this->value;
                        }
                    }

                    final class Leaf extends Middle {
                        private ?string $value = null;
                        public function f(): string {
                            $this->value = "a";
                            parent::run();
                            return $this->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'privatePropertyIsKeptAfterACallReachingAnInheritedOverrideThatAssignsAnotherOneOfThatName' => [
                'code' => '<?php
                    abstract class Base {
                        protected function run(): void {
                            $this->hook();
                        }
                        protected function hook(): void {}
                    }

                    abstract class Middle extends Base {
                        private ?string $value = null;
                        #[Override]
                        protected function hook(): void {
                            $this->value = null;
                        }
                        public function get(): ?string {
                            return $this->value;
                        }
                    }

                    final class Leaf extends Middle {
                        private ?string $value = null;
                        public function f(): string {
                            $this->value = "a";
                            $this->run();
                            return $this->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfAnArgumentAssignedByAnOverrideIsForgottenAfterAFunctionCallingTheInheritedMethod' => [
                'code' => '<?php
                    final class Till {
                        public int $coins = 0;
                    }

                    abstract class Machine {
                        public function finish(Till $till): void {
                            $this->afterSale($till);
                        }
                        protected function afterSale(Till $till): void {}
                    }

                    final class C extends Machine {
                        #[Override]
                        protected function afterSale(Till $till): void {
                            $till->coins = 0;
                        }
                    }

                    function close(C $c, Till $till): void {
                        $c->finish($till);
                    }

                    function f(C $c, Till $till): string {
                        $till->coins = 2;
                        close($c, $till);
                        return $till->coins === 0 ? "a" : "b";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideThatAnInheritedMethodPassesThisToIsForgottenAfterTheCall' => [
                'code' => '<?php
                    abstract class Machine {
                        public int $coins = 0;
                        public function finish(): void {
                            $this->afterSale($this);
                        }
                        protected function afterSale(Machine $m): void {}
                    }

                    final class C extends Machine {
                        #[Override]
                        protected function afterSale(Machine $m): void {
                            $m->coins = 0;
                        }
                    }

                    function f(C $c): string {
                        $c->coins = 2;
                        $c->finish();
                        return $c->coins === 0 ? "a" : "b";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfAnArgumentAssignedByAnOverrideIsForgottenAfterAClosureCallingTheInheritedMethod' => [
                'code' => '<?php
                    final class Till {
                        public int $coins = 0;
                    }

                    abstract class Machine {
                        public function finish(Till $till): void {
                            $this->afterSale($till);
                        }
                        protected function afterSale(Till $till): void {}
                    }

                    final class C extends Machine {
                        public function f(Till $till): string {
                            $till->coins = 2;
                            array_map(function (int $_) use ($till): void { $this->finish($till); }, [1]);
                            return $till->coins === 0 ? "a" : "b";
                        }
                        #[Override]
                        protected function afterSale(Till $till): void {
                            $till->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyIsKeptAfterAMethodOfAnotherObjectNamedAsOneOfTheReceiverThatAssignsIt' => [
                'code' => '<?php
                    final class Till {
                        public ?string $name = null;
                    }

                    final class Logger {
                        public function process(Till $till): void {
                            $this->log($till);
                        }
                        public function log(Till $till): void {
                            echo $till->name ?? "";
                        }
                    }

                    abstract class Machine {
                        public function finish(Till $till, Logger $logger): void {
                            $this->afterSale(); $logger->process($till);
                        }
                        protected function afterSale(): void {}
                    }

                    final class C extends Machine {
                        #[Override]
                        protected function afterSale(): void {
                            echo "x";
                        }
                        public function log(Till $till): void {
                            $till->name = null;
                        }
                    }

                    function f(C $c, Till $till, Logger $logger): string {
                        $till->name = "a";
                        $c->finish($till, $logger);
                        return $till->name;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'privatePropertyIsKeptAfterAClosureReachingAnInheritedOverrideThatAssignsAnotherOneOfThatName' => [
                'code' => '<?php
                    abstract class Base {
                        protected function run(): void {
                            $this->hook();
                        }
                        protected function hook(): void {}
                    }

                    abstract class Middle extends Base {
                        private ?string $value = null;
                        #[Override]
                        protected function hook(): void {
                            $this->value = null;
                        }
                        public function get(): ?string {
                            return $this->value;
                        }
                    }

                    final class Leaf extends Middle {
                        private ?string $value = null;
                        public function f(): string {
                            $this->value = "a";
                            array_map(function (int $_): void { $this->run(); }, [1]);
                            return $this->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideIsKeptAfterAMethodOfANestedTraitOfTheParentCallingTheMethodOnSelf' => [
                'code' => '<?php
                    trait T1 {
                        public function finish(): void {
                            self::afterSale();
                        }
                        protected function afterSale(): void {}
                    }

                    trait T {
                        use T1;
                    }

                    abstract class Machine {
                        use T; protected ?string $name = null;
                    }

                    final class C extends Machine {
                        public function f(): string {
                            $this->name = "a";
                            $this->finish();
                            return $this->name;
                        }
                        #[Override]
                        protected function afterSale(): void {
                            $this->name = null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAPrivateMethodNamedAsThePrivateOneThatATraitOfTheParentCallsIsKept' => [
                'code' => '<?php
                    trait Sells {
                        public function finish(): void {
                            $this->afterSale();
                        }

                        private function afterSale(): void {}
                    }

                    abstract class Machine {
                        use Sells;

                        protected ?string $name = null;
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->name = "a";
                            $this->finish();

                            return $this->name;
                        }

                        public function reset(): void {
                            $this->afterSale();
                        }

                        private function afterSale(): void {
                            $this->name = null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideOfAPrivateTraitMethodTheParentMakesProtectedIsForgottenAfterTheCall' => [
                'code' => '<?php
                    trait Sells {
                        public function finish(): void {
                            $this->afterSale();
                        }

                        private function afterSale(): void {}
                    }

                    abstract class Machine {
                        use Sells { afterSale as protected; }

                        protected int $coins = 0;
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        public function reset(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'callOfAnInheritedTraitMethodOnAClassUsingTraitsThatUseEachOther' => [
                'code' => '<?php
                    trait X {
                        use Y;
                    }

                    trait Y {
                        use X;
                    }

                    trait Sells {
                        public function finish(): void {
                            self::afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    abstract class Machine {
                        use Sells;
                    }

                    final class CoffeeMachine extends Machine {
                        use X;
                    }

                    function sell(CoffeeMachine $machine): void {
                        $machine->finish();
                    }',
                'assertions' => [],
                'ignored_issues' => ['CircularReference'],
                'php_version' => '8.3',
            ],
            'privatePropertyIsKeptAfterAnInheritedMethodPassesThisToAnOverrideThatAssignsAnotherOneOfThatName' => [
                'code' => '<?php
                    abstract class Base {
                        public function run(): void {
                            $this->hook($this);
                        }

                        protected function hook(Base $base): void {}
                    }

                    abstract class Middle extends Base {
                        private ?string $value = null;

                        #[Override]
                        protected function hook(Base $base): void {
                            if ($base instanceof self) {
                                $base->value = null;
                            }
                        }

                        public function get(): ?string {
                            return $this->value;
                        }
                    }

                    final class Leaf extends Middle {
                        private ?string $value = null;

                        public function name(): string {
                            $this->value = "a";
                            $this->run();

                            return $this->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAParentMethodIsForgottenInTheRestOfTheCondition' => [
                'code' => '<?php
                    class Counter {
                        protected int $count = 1;

                        protected function reset(): bool {
                            $this->count = random_int(0, 1);

                            return true;
                        }
                    }

                    final class PageCounter extends Counter {
                        public function restart(): void {
                            if ($this->count && parent::reset() && $this->count) {
                                echo "counting";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyWrittenByACallInTheMiddleOfAConditionIsForgottenInTheRestOfIt' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function inTheBody(bool $log): void {
                            if ($this->error !== null && $this->retry() && $log) {
                                if ($this->error === null) {
                                    echo "recovered";
                                }
                            }
                        }

                        public function inALaterOperand(bool $log): bool {
                            return $this->error !== null && $this->retry() && $log && $this->error === null;
                        }

                        public function afterTheNegatedCondition(bool $log): void {
                            if (!($this->error !== null && $this->retry() && $log)) {
                                return;
                            }

                            if ($this->error === null) {
                                echo "recovered";
                            }
                        }
                    }',
            ],
            'propertyACallDoesNotWriteIsStillNarrowedInTheRestOfTheCondition' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;

                        public function increment(): bool {
                            $this->count++;

                            return true;
                        }
                    }

                    final class Page {
                        public ?Counter $counter = null;
                        public ?string $title = null;

                        private function isLong(): bool {
                            return $this->title !== null && strlen($this->title) > 10;
                        }

                        private function clearTitle(): bool {
                            $this->title = random_int(0, 1) ? "new" : null;

                            return true;
                        }

                        public function count(bool $log): int {
                            if ($this->counter !== null && $this->counter->increment() && $log) {
                                return $this->counter->count;
                            }

                            return 0;
                        }

                        public function title(bool $log): string {
                            return $this->title !== null && $this->isLong() && $log ? $this->title : "";
                        }

                        public function titleTestedAgain(bool $log): string {
                            return $this->title !== null && $this->clearTitle() && $this->title !== null && $log
                                ? $this->title
                                : "";
                        }
                    }',
            ],
            'getterOfAPropertyAssignedByAParentMethodIsForgottenAfterTheParentCall' => [
                'code' => '<?php
                    class Form {
                        protected ?string $error = null;

                        protected function validate(string $email): bool {
                            $this->error = str_contains($email, "@") ? null : "invalid email";

                            return true;
                        }

                        protected function check(string $email): void {
                            $this->validate($email);
                        }

                        /** @psalm-mutation-free */
                        final public function getError(): ?string {
                            return $this->error;
                        }
                    }

                    final class SignupForm extends Form {
                        public function submit(string $email): string {
                            if ($this->getError() !== null) {
                                parent::validate($email);

                                if ($this->getError() === null) {
                                    return "sent";
                                }
                            }

                            return "error";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'getterIsKeptAfterAParentCallOfAnOverriddenMethodWritingNothing' => [
                'code' => '<?php
                    class Form {
                        protected ?string $error = null;

                        protected function log(): void {
                            $line = "log";
                            echo $line;
                        }

                        /** @psalm-mutation-free */
                        final public function getError(): ?string {
                            return $this->error;
                        }
                    }

                    final class SignupForm extends Form {
                        #[Override]
                        protected function log(): void {}

                        public function error(): string {
                            if ($this->getError() !== null) {
                                parent::log();

                                return $this->getError();
                            }

                            return "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'itemsOfAPropertyWrittenByAParentMethodAreForgottenAfterTheParentCall' => [
                'code' => '<?php
                    class Form {
                        /** @var array<string, string>|null */
                        protected ?array $errors = null;

                        protected function fail(string $field): void {
                            $this->errors[$field] = "invalid";
                        }
                    }

                    final class SignupForm extends Form {
                        public function submit(string $field): int {
                            $this->errors = [];
                            parent::fail($field);

                            return $this->errors === [] ? 0 : count($this->errors);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfAGenericParentAssignedByItsMethodHasTheTypeTheChildBinds' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var T|null */
                        protected mixed $value = null;

                        /** @param T $value */
                        protected function set(mixed $value): void {
                            $this->value = $value;
                        }
                    }

                    /** @extends Box<int> */
                    final class IntBox extends Box {
                        public function fill(): int {
                            $this->value = null;
                            parent::set(3);

                            return $this->value === null ? 0 : $this->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyOfAGenericParentAssignedByItsMethodHasTheTemplateOfTheGenericChild' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var list<T> */
                        protected array $all = [];

                        /** @param T $value */
                        protected function add(mixed $value): void {
                            $this->all[] = $value;
                        }
                    }

                    /**
                     * @template U of object
                     * @extends Box<U>
                     */
                    final class ObjectBox extends Box {
                        /**
                         * @param U $value
                         * @return list<U>
                         */
                        public function fill(object $value): array {
                            $this->all = [];
                            parent::add($value);

                            return $this->all === [] ? [$value] : $this->all;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'itemsOfAPropertyOfAGenericParentWrittenByItsMethodKeepTheTemplateOfTheGenericChild' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var list<T> */
                        protected array $all = [];

                        /** @param T $value */
                        protected function add(mixed $value): void {
                            $this->all[] = $value;
                        }
                    }

                    /**
                     * @template U of object
                     * @extends Box<U>
                     */
                    class ObjectBox extends Box {
                        /**
                         * @param U $value
                         * @return list<U>
                         */
                        public function fill(object $value): array {
                            $this->add($value);

                            return $this->all;
                        }

                        /** @param U $value */
                        protected function push(object $value): void {
                            $this->all[] = $value;
                        }
                    }

                    /**
                     * @template W of object
                     * @extends ObjectBox<W>
                     */
                    final class NamedBox extends ObjectBox {
                        /**
                         * @param W $value
                         * @return list<W>
                         */
                        public function fillNamed(object $value): array {
                            $this->push($value);

                            return $this->all;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'itemsOfAPropertyOfAGenericParentWrittenByItsMethodHaveTheTypeTheReceiverBinds' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var list<T> */
                        public array $all = [];

                        /** @param T $value */
                        public function add(mixed $value): void {
                            $this->all[] = $value;
                        }
                    }

                    /**
                     * @template U of object
                     * @extends Box<U>
                     */
                    final class ObjectBox extends Box {}

                    /** @return ObjectBox<stdClass> */
                    function bound(): ObjectBox {
                        return new ObjectBox();
                    }

                    function unbound(): ObjectBox {
                        return new ObjectBox();
                    }

                    $bound = bound();
                    $bound->add(new stdClass());
                    $bound_items = $bound->all;
                    $unbound = unbound();
                    $unbound->add(new stdClass());
                    $unbound_items = $unbound->all;',
                'assertions' => [
                    '$bound_items===' => 'list<stdClass>',
                    '$unbound_items===' => 'list<object>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'selfOfATraitPropertyWrittenByAMethodIsTheClassUsingTheTrait' => [
                'code' => '<?php
                    trait Linked {
                        public ?self $next = null;

                        public function advance(): void {
                            $this->next = $this->next?->next;
                        }
                    }

                    /** @template T */
                    final class Box {
                        use Linked;

                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @return Box<int> */
                    function box(): Box {
                        return new Box(1);
                    }

                    $box = box();
                    $box->advance();
                    $next = $box->next;',
                'assertions' => [
                    '$next===' => 'Box|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'itemsOfAPropertyWrittenByAMethodOfAClassInBetweenHaveTheTypeTheReceiverBinds' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var list<T> */
                        public array $all = [];
                    }

                    /**
                     * @template U of object
                     * @extends Box<U>
                     */
                    class ObjectBox extends Box {
                        /** @param U $value */
                        public function push(object $value): void {
                            $this->all[] = $value;
                        }
                    }

                    /**
                     * @template W of object
                     * @extends ObjectBox<W>
                     */
                    final class NamedBox extends ObjectBox {}

                    final class Foo {}

                    /** @return NamedBox<stdClass> */
                    function named(): NamedBox {
                        return new NamedBox();
                    }

                    /**
                     * @param NamedBox<Foo> $box
                     * @return list<Foo>
                     */
                    function foos(NamedBox $box): array {
                        $box->push(new Foo());
                        return $box->all;
                    }

                    $named = named();
                    $named->push(new stdClass());
                    $named_items = $named->all;',
                'assertions' => [
                    '$named_items===' => 'list<stdClass>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'itemsOfAPropertyOfTheParentWrittenByAMethodOfThisKeepTheTemplateOfTheClass' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var list<T> */
                        public array $all = [];
                    }

                    /**
                     * @template U of object
                     * @extends Box<U>
                     */
                    final class ObjectBox extends Box {
                        /** @param U $value */
                        public function push(object $value): void {
                            $this->all[] = $value;
                        }

                        /**
                         * @param U $value
                         * @return list<U>
                         */
                        public function pushed(object $value): array {
                            $this->push($value);
                            return $this->all;
                        }
                    }',
            ],
            'privatePropertyWithTheNameOfAPrivateOneAssignedByAParentMethodIsKept' => [
                'code' => '<?php
                    class Form {
                        private ?string $name = null;

                        protected function rename(?string $name): void {
                            $this->name = $name;
                        }

                        public function name(): ?string {
                            return $this->name;
                        }
                    }

                    final class SignupForm extends Form {
                        private ?string $name = null;

                        public function submit(): string {
                            $this->name = "signup";
                            parent::rename(null);

                            return $this->name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'privatePropertyWithTheNameOfAPrivateOneOfTheGrandparentAssignedByAParentMethodIsKept' => [
                'code' => '<?php
                    class Form {
                        private ?string $name = null;

                        protected function rename(?string $name): void {
                            $this->name = $name;
                        }

                        public function name(): ?string {
                            return $this->name;
                        }
                    }

                    class NamedForm extends Form {
                        protected function clear(): void {
                            $this->rename(null);
                        }
                    }

                    final class SignupForm extends NamedForm {
                        private ?string $name = null;

                        public function submit(): string {
                            $this->name = "signup";
                            parent::clear();

                            return $this->name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'privatePropertyOfATraitTheParentUsesTooIsKeptAfterTheParentCall' => [
                'code' => '<?php
                    trait Named {
                        private ?string $name = null;
                    }

                    class Form {
                        use Named;

                        protected function clear(): void {
                            $this->name = null;
                        }
                    }

                    final class SignupForm extends Form {
                        use Named;

                        public function submit(): string {
                            $this->name = "signup";
                            parent::clear();

                            return $this->name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByTheConstructorOfABuiltinParentIsForgottenAfterTheParentCall' => [
                'code' => '<?php
                    final class InvalidEmail extends Exception {
                        public function __construct(string $email) {
                            $this->message = "invalid";
                            parent::__construct("invalid " . $email);

                            if ($this->message === "invalid a") {
                                echo "a";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'magicPropertyAssignedByAParentMethodIsForgottenAfterTheParentCall' => [
                'code' => '<?php
                    /** @property ?string $error */
                    class Form {
                        /** @var array<string, ?string> */
                        private array $data = [];

                        public function __get(string $name): ?string {
                            return $this->data[$name] ?? null;
                        }

                        public function __set(string $name, ?string $value): void {
                            $this->data[$name] = $value;
                        }

                        protected function clear(): void {
                            $this->error = null;
                        }
                    }

                    /** @property ?string $error */
                    final class SignupForm extends Form {
                        public function submit(): string {
                            $this->error = "not validated";
                            parent::clear();

                            return $this->error === null ? "sent" : "error";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyPassedByReferenceToAFunctionThroughAnotherMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    /** @param list<string> ...$items */
                    function clear(int $count, array &...$items): void {
                        $items[$count] = [];
                    }

                    final class Queue {
                        /** @var list<string> */
                        private array $q = [];

                        private function change(): void {
                            $this->inner();
                        }

                        private function inner(): void {
                            clear(0, $this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->change();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'propertyWrittenThroughAReferenceByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        private array $q = [];

                        private function change(): void {
                            $items = &$this->q;
                            $items = [];
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->change();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'propertyAMethodBindsToAPropertyOfAnotherObjectKeepsItsTypeAfterTheCall' => [
                'code' => '<?php
                    final class Entity {
                        private ?string $label = null;

                        private function share(): self {
                            $translation = clone $this;
                            $translation->label = &$this->label;

                            return $translation;
                        }

                        public function run(): string {
                            if ($this->label === null) {
                                return "";
                            }

                            $this->share();

                            return $this->label;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedPropertyReferenceUsage'],
            ],
            'propertyWrittenThroughAReferenceInAnArrayByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        private array $q = [];

                        private function change(): void {
                            $holder = [&$this->q];
                            $holder[0] = [];
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->change();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'itemOfAPropertyPassedByReferenceByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var array{a: list<string>} */
                        private array $q = ["a" => []];

                        private function pop(): void {
                            array_pop($this->q["a"]);
                        }

                        /** @param list<string> $items */
                        private static function clear(array &$items): void {
                            $items = [];
                        }

                        private function clearItem(): void {
                            self::clear($this->q["a"]);
                        }

                        public function run(): void {
                            if ($this->q["a"] !== []) {
                                $this->pop();
                                if (!$this->q["a"]) {
                                    echo "empty";
                                }
                            }

                            if ($this->q["a"] !== []) {
                                $this->clearItem();
                                if (!$this->q["a"]) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'propertyIteratedByReferenceByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Numbers {
                        /** @var array{a: int} */
                        private array $q = ["a" => 0];

                        private function increment(): void {
                            foreach ($this->q as &$number) {
                                $number++;
                            }
                        }

                        public function run(): void {
                            $this->q = ["a" => 0];
                            $this->increment();
                            if ($this->q["a"] === 1) {
                                echo "incremented";
                            }
                        }
                    }',
            ],
            'propertyOfAnArgumentPassedByReferenceByAFunctionIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        public array $q = [];

                        /** @param list<string> $items */
                        public function clear(array &$items): void {
                            $items = [];
                        }
                    }

                    function pop(Queue $queue): void {
                        array_pop($queue->q);
                    }

                    function clear(Queue $queue): void {
                        $queue->clear($queue->q);
                    }

                    function run(Queue $queue): void {
                        if ($queue->q !== []) {
                            pop($queue);
                            if (!$queue->q) {
                                echo "empty";
                            }
                        }

                        if ($queue->q !== []) {
                            clear($queue);
                            if (!$queue->q) {
                                echo "empty";
                            }
                        }
                    }',
            ],
            'propertyOfAnObjectHeldByAnObjectMadeFromAnArrayPassedByReferenceIsForgottenAfterTheCall' => [
                'code' => '<?php
                    function clear(array &$items): void {
                        $items = [];
                    }

                    function clearList(stdClass $x): void {
                        clear($x->o->list);
                    }

                    $x = (object) ["o" => (object) ["list" => ["a"]]];
                    clearList($x);
                    if ($x->o->list === []) {
                        echo "empty";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedPropertyFetch', 'MixedArgument', 'MixedAssignment', 'MixedPropertyAssignment'],
            ],
            'propertyOfACapturedVariablePassedByReferenceByAClosureIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        public array $q = [];

                        /** @param list<string> $items */
                        public function clear(array &$items): void {
                            $items = [];
                        }
                    }

                    function run(Queue $queue): void {
                        $clear = function () use ($queue): void {
                            $queue->clear($queue->q);
                        };

                        if ($queue->q !== []) {
                            $clear();
                            if (!$queue->q) {
                                echo "empty";
                            }
                        }
                    }',
            ],
            'staticPropertyPassedByReferenceToABuiltinByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        private static array $q = [];

                        private static function pop(): void {
                            array_pop(self::$q);
                        }

                        public static function run(): void {
                            if (self::$q !== []) {
                                self::pop();
                                if (!self::$q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'nullablePropertyPassedToAByReferenceArrayParameterByAMethodStaysNotNullAfterTheCall' => [
                'code' => '<?php
                    final class Numbers {
                        /** @var list<int>|null */
                        private ?array $list = null;

                        private function sortBuiltin(): void {
                            if ($this->list !== null) {
                                sort($this->list);
                            }
                        }

                        /** @param list<int> $list */
                        private static function reverse(array &$list): void {
                            $list = array_reverse($list);
                        }

                        private function reverseList(): void {
                            if ($this->list !== null) {
                                self::reverse($this->list);
                            }
                        }

                        /** @return list<int> */
                        public function sorted(): array {
                            if ($this->list === null) {
                                $this->list = [2, 1];
                            }
                            $this->sortBuiltin();

                            return $this->list;
                        }

                        /** @return list<int> */
                        public function reversed(): array {
                            if ($this->list === null) {
                                $this->list = [2, 1];
                            }
                            $this->reverseList();

                            return $this->list;
                        }
                    }',
            ],
            'propertyOfAHeldObjectPassedByReferenceByAMethodAssigningAnotherOneIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Data {
                        public int $a = 0;

                        /** @var list<string> */
                        public array $list = [];
                    }

                    final class Holder {
                        private Data $data;

                        public function __construct() {
                            $this->data = new Data();
                        }

                        /** @param list<string> $items */
                        private static function clear(array &$items): void {
                            $items = [];
                        }

                        private function change(): void {
                            $this->data->a = 1;
                            self::clear($this->data->list);
                        }

                        public function run(): void {
                            if ($this->data->list !== []) {
                                $this->change();
                                if (!$this->data->list) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'otherPropertyOfAHeldObjectIsKeptAfterACallThatPassesOneByReference' => [
                'code' => '<?php
                    final class Data {
                        public ?int $n = null;

                        /** @var list<string> */
                        public array $list = [];
                    }

                    final class Holder {
                        private Data $data;

                        public function __construct() {
                            $this->data = new Data();
                        }

                        /** @param list<string> $items */
                        private static function clear(array &$items): void {
                            $items = [];
                        }

                        private function change(): void {
                            self::clear($this->data->list);
                        }

                        public function run(): int {
                            if ($this->data->n !== null) {
                                $this->change();

                                return $this->data->n;
                            }

                            return 0;
                        }
                    }',
            ],
            'propertyWhoseItemsAMethodDestructuresByReferenceIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Letters {
                        /** @var array{string} */
                        private array $q = ["a"];

                        /** @var list<array{string}> */
                        private array $rows = [["a"]];

                        private function change(): void {
                            [&$letter] = $this->q;
                            $letter = "b";
                        }

                        private function changeRows(): void {
                            foreach ($this->rows as [&$letter]) {
                                $letter = "b";
                            }
                        }

                        public function run(): void {
                            $this->q = ["a"];
                            $this->change();
                            if ($this->q[0] === "b") {
                                echo "changed";
                            }

                            $this->rows = [["a"]];
                            $this->changeRows();
                            if ($this->rows === [["b"]]) {
                                echo "changed";
                            }
                        }
                    }',
            ],
            'staticPropertyPassedByReferenceToAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        private static array $q = [];

                        /** @param list<string> $items */
                        private static function clear(array &$items): void {
                            $items = [];
                        }

                        private static function change(): void {
                            self::clear(self::$q);
                        }

                        private function changeFromAnInstance(): void {
                            self::clear(static::$q);
                        }

                        public function run(): void {
                            if (self::$q !== []) {
                                self::change();
                                if (!self::$q) {
                                    echo "empty";
                                }
                            }

                            if (self::$q !== []) {
                                $this->changeFromAnInstance();
                                if (!self::$q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedByNamedClassIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class Flag {
                        public static bool $raised = false;

                        public function raise(): void {
                            Flag::$raised = true;
                        }
                    }

                    final class Runner {
                        public static function run(): bool {
                            Flag::$raised = false;
                            (new Flag())->raise();

                            if (Flag::$raised) {
                                return true;
                            }

                            return false;
                        }
                    }',
            ],
            'propertyReadOnlyWhereIssetHoldsInATraitMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    trait CancelsTheCanary {
                        public function cancel(): void {
                            if (isset($this->canary)) {
                                $this->canary->cancel();
                            }
                        }
                    }

                    final class Response {
                        use CancelsTheCanary;

                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck'],
            ],
            'propertyInitialisedByFinallyOfConstructorThatReturns' => [
                'code' => '<?php
                    final class A {
                        private string $value;

                        public function __construct() {
                            try {
                                return;
                            } finally {
                                $this->value = "ok";
                            }
                        }
                    }',
            ],
            'propertyInitialisedByAMethodCalledInFinallyOfInheritedConstructorThatReturns' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            try {
                                return;
                            } finally {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        #[Override]
                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'propertyInitialisedByAMethodCalledInFinallyOfInheritedConstructorWithAConditionalReturn' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct(bool $b) {
                            try {
                                if ($b) {
                                    return;
                                }
                            } finally {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        #[Override]
                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'propertyInitialisedByFinallyOfInheritedConstructorWithAConditionalReturn' => [
                'code' => '<?php
                    abstract class Command {
                        public string $result;

                        public function __construct(bool $b) {
                            try {
                                if ($b) {
                                    return;
                                }
                            } finally {
                                $this->result = "set";
                            }
                        }
                    }

                    final class Plain extends Command {}',
            ],
            'propertyInitialisedByAMethodCalledInFinallyOfConstructorWithAConditionalReturn' => [
                'code' => '<?php
                    final class Conditional {
                        public string $p;

                        public function __construct(bool $b) {
                            try {
                                if ($b) {
                                    return;
                                }
                            } finally {
                                $this->init();
                            }
                        }

                        private function init(): void {
                            $this->p = "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyInitialisedByAMethodCalledInFinallyOfConstructorThatReturnsInACatch' => [
                'code' => '<?php
                    final class InACatch {
                        public string $p;

                        public function __construct() {
                            try {
                                $this->risky();
                            } catch (\Exception $e) {
                                return;
                            } finally {
                                $this->init();
                            }
                        }

                        private function risky(): void {}

                        private function init(): void {
                            $this->p = "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyInitialisedByAMethodCalledInFinallyOfConstructorThatReturnsInANestedTry' => [
                'code' => '<?php
                    final class Nested {
                        public string $p;

                        public function __construct(bool $b) {
                            try {
                                try {
                                    if ($b) {
                                        return;
                                    }
                                } finally {
                                    echo "inner";
                                }
                            } finally {
                                $this->init();
                            }
                        }

                        private function init(): void {
                            $this->p = "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyInitialisedByAMethodCalledInFinallyOfAnAbstractParentConstructorThatReturns' => [
                'code' => '<?php
                    abstract class ParentWithFinally {
                        public string $p;

                        public function __construct(bool $b) {
                            try {
                                if ($b) {
                                    return;
                                }
                            } finally {
                                $this->init();
                            }
                        }

                        private function init(): void {
                            $this->p = "x";
                        }
                    }

                    final class ChildOfParentWithFinally extends ParentWithFinally {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyInitialisedByAMethodCalledInFinallyOfConstructorWithoutAReturn' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            try {
                                echo "x";
                            } finally {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        #[Override]
                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'propertyCheckedWithIssetMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {}

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function cancel(): void {
                            if (isset($this->canary)) {
                                echo "cancelled";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck'],
            ],
            'propertyReadOnlyWhereIssetHoldsMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): void {
                            isset($this->canary) && $this->canary->cancel();
                        }

                        public function b(): ?Canary {
                            return isset($this->canary) ? $this->canary : null;
                        }

                        public function c(): ?Canary {
                            return $this->canary ?? null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck', 'RedundantCondition'],
            ],
            'propertyReadOnlyThroughCoalesceMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function canary(): ?Canary {
                            return $this->canary ?? null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck', 'RedundantCondition'],
            ],
            'propertyReadOnlyWhereANegatedIssetDoesNotHoldMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): void {
                            if (!isset($this->canary)) {
                                echo "none";
                            } else {
                                $this->canary->cancel();
                            }
                        }

                        public function b(): ?Canary {
                            return !isset($this->canary) ? null : $this->canary;
                        }

                        public function c(): void {
                            if (!isset($this->canary)) {
                                return;
                            }

                            $this->canary->cancel();
                        }

                        public function d(): void {
                            !isset($this->canary) || $this->canary->cancel();
                        }

                        public function e(bool $skip): void {
                            if ($skip || !isset($this->canary)) {
                                echo "none";
                            } elseif (rand(0, 1)) {
                                $this->canary->cancel();
                            }
                        }

                        public function f(bool $skip): void {
                            if (!isset($this->canary) or $skip) {
                                return;
                            }

                            $this->canary->cancel();
                        }

                        public function g(bool $log): void {
                            if (!isset($this->canary)) {
                                return;
                            } elseif ($log) {
                                echo "set";
                            } else {
                                echo "quiet";
                            }

                            $this->canary->cancel();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck', 'RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'propertyReadOnlyWhereEmptyDoesNotHoldMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): void {
                            if (!empty($this->canary)) {
                                $this->canary->cancel();
                            }
                        }

                        public function b(): void {
                            if (empty($this->canary)) {
                                return;
                            }

                            $this->canary->cancel();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck', 'RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'propertyReadOnlyWhereIssetHoldsInAWhileOrALogicalAndMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): void {
                            if (isset($this->canary) and rand(0, 1)) {
                                $this->canary->cancel();
                            }
                        }

                        public function b(): void {
                            while (isset($this->canary)) {
                                $this->canary->cancel();
                            }
                        }

                        public function c(): void {
                            isset($this->canary) and $this->canary->cancel();
                        }

                        public function d(): void {
                            !isset($this->canary) or $this->canary->cancel();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck', 'RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'propertyReadOnlyThroughACoalesceAssignmentMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): Canary {
                            return $this->canary ??= new Canary();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck', 'RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'nullablePropertyReadOnlyWhereIssetHoldsMayBeLeftUninitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class A {
                        private ?stdClass $x;

                        public function __construct(bool $b) {
                            if ($b) {
                                return;
                            }

                            $this->x = new stdClass();
                        }

                        public function has(): bool {
                            return isset($this->x);
                        }
                    }',
            ],
            'nullablePropertyReadOnlyWhereIssetHoldsMayBeLeftUninitialisedByAReturnOfTheConstructorOfATrait' => [
                'code' => '<?php
                    trait Init {
                        public function __construct(bool $b) {
                            if ($b) {
                                return;
                            }

                            $this->x = new stdClass();
                        }

                        public function has(): bool {
                            return isset($this->x);
                        }
                    }

                    final class A {
                        use Init;

                        private ?stdClass $x;
                    }',
            ],
            'propertyInitialisedBeforeEveryReturnOfConstructor' => [
                'code' => '<?php
                    final class A {
                        private string $value;

                        public function __construct(string $v) {
                            if ($v !== "") {
                                $this->value = "foo";
                                return;
                            }

                            throw new InvalidArgumentException("empty");
                        }
                    }

                    final class B {
                        private string $value;

                        public function __construct(string $v) {
                            if ($v === "a") {
                                $this->value = "a";
                                return;
                            }

                            if ($v === "b") {
                                $this->value = "b";
                                return;
                            }

                            $this->value = "c";
                        }
                    }

                    final class C {
                        private string $value;

                        public function __construct(string $v) {
                            $this->value = "x";

                            if ($v === "") {
                                return;
                            }

                            $this->value = $v;
                        }
                    }',
            ],
            'propertyInitialisedByAMethodThatReturnsOrThrows' => [
                'code' => '<?php
                    final class Plain {
                        public int $a;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            if (random_int(0, 1) === 1) {
                                $this->a = 1;

                                return;
                            }

                            throw new Exception();
                        }
                    }

                    final class AfterAReturn {
                        public int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->init();
                        }

                        private function init(): void {
                            switch (random_int(0, 1)) {
                                case 1:
                                    $this->a = 1;

                                    return;
                                default:
                                    throw new Exception();
                            }
                        }
                    }

                    final class InACondition {
                        public int $a;

                        public function __construct(bool $b) {
                            if ($this->init() || $b) {
                                $this->a = 1;
                            }
                        }

                        private function init(): bool {
                            if (random_int(0, 1) === 1) {
                                throw new Exception();
                            }

                            $this->a = 2;

                            return random_int(0, 1) === 1;
                        }
                    }',
            ],
            'propertyInitialisedBeforeReturnOfConstructorThatElseCallsAMethodThatAlwaysThrows' => [
                'code' => '<?php
                    final class A {
                        public int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->fail($b);
                        }

                        private function fail(bool $b): void {
                            if ($b) {
                                throw new LogicException();
                            }

                            $this->throwIt();
                        }

                        private function throwIt(): void {
                            throw new Exception();
                        }
                    }',
            ],
            'propertyInitialisedBeforeReturnOfConstructorThatElseCallsAMethodWhoseReturnIsNotReached' => [
                'code' => '<?php
                    final class ReturnAfterTheCall {
                        public int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->fail();
                        }

                        private function fail(): int {
                            $this->throwIt();

                            return 1;
                        }

                        private function throwIt(): void {
                            throw new Exception();
                        }
                    }

                    final class ReturnOfTheCall {
                        public int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->fail();
                        }

                        private function fail(): int {
                            return $this->throwIt();
                        }

                        private function throwIt(): int {
                            throw new Exception();
                        }
                    }',
            ],
            'propertyInitialisedBeforeReturnOfConstructorThatElseCallsAMethodOfItsParentThatAlwaysThrows' => [
                'code' => '<?php
                    abstract class P {
                        protected function fail(): void {
                            throw new Exception();
                        }
                    }

                    final class A extends P {
                        public int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->fail();
                        }
                    }',
            ],
            'propertyInitialisedBeforeReturnOfConstructorThatElseCallsAMethodWhoseFinallyThrows' => [
                'code' => '<?php
                    final class A {
                        public int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->fail();
                        }

                        private function fail(): int {
                            try {
                                return 1;
                            } finally {
                                throw new Exception();
                            }
                        }
                    }',
            ],
            'propertyInitialisedBeforeTheOnlyReachedReturnOfConstructor' => [
                'code' => '<?php
                    final class A {
                        public int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->throwIt();

                            return;
                        }

                        private function throwIt(): void {
                            throw new Exception();
                        }
                    }',
            ],
            'propertyInitialisedByAMethodOfATraitThatReturnsOrThrows' => [
                'code' => '<?php
                    trait Init {
                        private function init(): void {
                            if (random_int(0, 1) === 1) {
                                $this->a = 1;

                                return;
                            }

                            throw new Exception();
                        }
                    }

                    final class A {
                        use Init;

                        public int $a;

                        public function __construct() {
                            $this->init();
                        }
                    }',
            ],
            'propertyInitialisedByMethodBeforeReturnOfConstructor' => [
                'code' => '<?php
                    final class A {
                        private string $value;

                        public function __construct(string $v) {
                            if ($v !== "") {
                                $this->init($v);
                                return;
                            }

                            throw new InvalidArgumentException("empty");
                        }

                        private function init(string $v): void {
                            $this->value = $v;
                        }
                    }',
            ],
            'privateTraitPropertyInitializedByTheUsingClassIsNotCheckedInSubclasses' => [
                'code' => '<?php
                    trait IdTrait {
                        private int $id;

                        private function initializeId(): void {
                            $this->id = 5;
                        }

                        public function id(): int {
                            return $this->id;
                        }
                    }

                    class BaseUser {
                        use IdTrait;

                        public function __construct() {
                            $this->initializeId();
                        }
                    }

                    class Admin extends BaseUser {}

                    class Client extends BaseUser {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
            ],
            'privateTemplatedPropertyInitializedByAFinalParentConstructorChain' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Box {
                        /**
                         * @return Box<int>
                         */
                        public static function factory(): self {
                            /** @var Box<int> $instance */
                            $instance = new self();

                            return $instance;
                        }
                    }

                    abstract class Base {
                        final public function __construct() {
                            $this->init();
                        }

                        abstract protected function init(): void;
                    }

                    final class Child extends Base {
                        /** @var Box<int> */
                        private $box;

                        protected function init(): void {
                            $this->box = Box::factory();
                        }

                        public function get(): Box {
                            return $this->box;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOfAnInterfaceMethodInAConstructorHasItsReturnType' => [
                'code' => '<?php
                    interface Limits {
                        public static function minimum(): int;
                    }

                    abstract class Value implements Limits {
                        public int $value;

                        public function __construct(int $value) {
                            $minimum = self::minimum();
                            $static_minimum = static::minimum();

                            if ($value < $minimum || $value < $static_minimum) {
                                throw new InvalidArgumentException((string) $minimum);
                            }

                            $this->value = $value;
                        }
                    }',
            ],
            'staticMethodWithABodyCalledInAConstructorKeepsItsReturnType' => [
                'code' => '<?php
                    class Value {
                        public int $value;

                        public function __construct() {
                            $default = self::defaultValue();
                            $this->value = $default;
                        }

                        public static function defaultValue(): int {
                            return 1;
                        }
                    }',
            ],
            'assignPrivatePropertyOfCurrentClassOnChildInstance' => [
                'code' => '<?php
                    class A {
                        private int $value = 0;

                        public function handle(A $v): void {
                            if ($v instanceof B) {
                                $v->value = 123;
                            } else {
                                $v->value = 321;
                            }
                        }
                    }

                    class B extends A {}',
            ],
            'readPrivatePropertyOfCurrentClassOnChildInstanceIntersectedWithAnInterface' => [
                'code' => '<?php
                    interface Tagged {}

                    class A {
                        private int $value = 0;

                        public function read(): int {
                            if ($this instanceof B && $this instanceof Tagged) {
                                return $this->value;
                            }

                            return 0;
                        }
                    }

                    class B extends A {}',
            ],
            'readPrivatePropertyOfCurrentClassOnCallableChildInstance' => [
                'code' => '<?php
                    class A {
                        private int $value = 0;

                        public function read(): int {
                            if ($this instanceof B && is_callable($this)) {
                                return $this->value;
                            }

                            return 0;
                        }
                    }

                    class B extends A {}',
            ],
            'protectedPropertyRedeclaredInASubclassAccessedFromASibling' => [
                'code' => '<?php
                    class A
                    {
                        protected string $prop = "";
                    }

                    class B extends A
                    {
                        protected string $prop = "b";
                    }

                    class C extends A
                    {
                        public B $b;

                        public function __construct()
                        {
                            $this->b = new B();
                        }

                        public function read(): string
                        {
                            return $this->b->prop;
                        }
                    }',
            ],
            'protectedPropertyOfTheTraitOfAParentRedeclaredInASubclassAccessedFromASibling' => [
                'code' => '<?php
                    trait T
                    {
                        protected string $prop = "";
                    }

                    class A
                    {
                        use T;
                    }

                    class B extends A
                    {
                        protected string $prop = "b";
                    }

                    class C extends A
                    {
                        public function read(B $b): string
                        {
                            $b->prop = "c";

                            return $b->prop;
                        }
                    }',
            ],
            'protectedPropertyRedeclaredByATraitAccessedFromASibling' => [
                'code' => '<?php
                    class A
                    {
                        protected string $prop = "";
                    }

                    trait Mangler
                    {
                        protected string $prop = "";
                    }

                    class B extends A
                    {
                        use Mangler;
                    }

                    class C extends A
                    {
                        public B $b;

                        public function __construct()
                        {
                            $this->b = new B();
                        }

                        public function write(): void
                        {
                            $this->b->prop = "x";
                        }
                    }',
            ],
            'newVarInIf' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var mixed
                         */
                        public $foo = "hello";

                        /** @return void */
                        public function barBar()
                        {
                            if (rand(0,10) === 5) {
                                $this->foo = [];
                            }

                            if (!is_array($this->foo)) {
                                // do something
                            }
                        }
                    }',
            ],
            'propertyWithoutTypeSuppressingIssue' => [
                'code' => '<?php
                    class A {
                        public $foo = "hello";
                    }

                    $a = (new A)->foo;',
                'assertions' => [],
                'ignored_issues' => [
                    'MissingPropertyType',
                    'MixedAssignment',
                ],
            ],
            'promotedPropertyNoExtendedConstructor' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public string $name,
                        ) {}
                    }

                    class B extends A
                    {
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesTheParentConstructorSetsAreReadAfterIt' => [
                'code' => '<?php
                    class P {
                        public string $title;

                        public function __construct(public string $name) {
                            $this->title = $name;
                        }
                    }

                    final class Q extends P {
                        public int $count;

                        public function __construct(string $n) {
                            $this->count = 1;
                            parent::__construct($n . $this->count);
                            echo $this->name, $this->title;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyReadInTheBodyOfAParentConstructor' => [
                'code' => '<?php
                    class A
                    {
                        public string $copy;

                        public function __construct(public string $title)
                        {
                            $this->copy = $this->title;
                        }
                    }

                    final class B extends A
                    {
                        public function __construct()
                        {
                            parent::__construct("b");
                        }
                    }

                    final class C extends A
                    {
                        public function __construct()
                        {
                            A::__construct("c");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyOfAncestorConstructorCalledByItsName' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public string $name,
                        ) {}
                    }

                    class B extends A {}

                    final class C extends B
                    {
                        public function __construct()
                        {
                            A::__construct("c");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyOverwrittenNoConstructor' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public array $abc,
                        ) {}
                    }

                    class B extends A
                    {
                        public array $abc;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyOverwrittenNoConstructorDeep' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public array $abc,
                        ) {}
                    }

                    class B extends A
                    {
                    }

                    class C extends B
                    {
                        public array $abc;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyOverwrittenNoConstructorDeep2' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public array $abc,
                        ) {}
                    }

                    class B extends A
                    {
                        public array $abc;
                    }

                    class C extends B
                    {
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedPromotedPropertyOverwrittenNoConstructor' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            protected array $abc,
                        ) {}
                    }

                    class B extends A
                    {
                        protected array $abc;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyOverwrittenInitializedByParentConstructorCall' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public array $abc,
                        ) {}
                    }

                    class B extends A
                    {
                        public array $abc;

                        public function __construct()
                        {
                            parent::__construct([]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyWithoutTypeSuppressingIssueAndAssertingNull' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        function foo() {
                            $boop = $this->foo === null && rand(0,1);

                            echo $this->foo->baz;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'UndefinedThisPropertyFetch',
                    'MixedAssignment',
                    'MixedArgument',
                    'MixedMethodCall',
                    'MixedPropertyFetch',
                ],
            ],
            'sharedPropertyInIf' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $foo = 0;
                    }
                    class B {
                        /** @var string */
                        public $foo = "";
                    }

                    $a = rand(0, 10) ? new A(): (rand(0, 10) ? new B() : null);
                    $b = null;

                    if ($a instanceof A || $a instanceof B) {
                        $b = $a->foo;
                    }',
                'assertions' => [
                    '$b' => 'int|null|string',
                ],
            ],
            'sharedPropertyInElseIf' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $foo = 0;
                    }
                    class B {
                        /** @var string */
                        public $foo = "";
                    }

                    $a = rand(0, 10) ? new A() : new B();
                    if (rand(0, 1)) {
                        $a = null;
                    }
                    $b = null;

                    if (rand(0, 10) === 4) {
                        // do nothing
                    }
                    elseif ($a instanceof A || $a instanceof B) {
                        $b = $a->foo;
                    }',
                'assertions' => [
                    '$b' => 'int|null|string',
                ],
            ],
            'nullablePropertyCheck' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $aa = "";
                    }

                    class B {
                        /** @var A|null */
                        public $bb;
                    }

                    $b = rand(0, 10) ? new A() : new B();

                    if ($b instanceof B && isset($b->bb) && $b->bb->aa === "aa") {
                        echo $b->bb->aa;
                    }',
            ],
            'nullablePropertyAfterGuard' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        public $aa;
                    }

                    $a = new A();

                    if (!$a->aa) {
                        $a->aa = "hello";
                    }

                    echo substr($a->aa, 1);',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'nullableStaticPropertyWithIfCheck' => [
                'code' => '<?php
                    class A {
                        /** @var A|null */
                        public static $fooFoo;

                        public static function getFoo(): A {
                            if (!self::$fooFoo) {
                                self::$fooFoo = new A();
                            }

                            return self::$fooFoo;
                        }
                    }',
            ],
            'reflectionProperties' => [
                'code' => '<?php
                    class Foo {
                    }

                    $a = new \ReflectionMethod(Foo::class, "__construct");

                    echo $a->name . " - " . $a->class;',
            ],
            'grandparentReflectedProperties' => [
                'code' => '<?php
                    $a = new DOMElement("foo");
                    $owner = $a->ownerDocument;',
                'assertions' => [
                    '$owner' => 'DOMDocument|null',
                ],
            ],
            'propertyMapHydration' => [
                'code' => '<?php
                    function foo(DOMElement $e) : void {
                        echo $e->attributes->length;
                    }',
            ],
            'genericTypeFromPropertyMap' => [
                'code' => '<?php
                    function foo(DOMElement $e) : ?DOMAttr {
                        return $e->attributes->item(0);
                    }',
            ],
            'propertyMapKeyMatchesDeclaredCase' => [
                'code' => '<?php
                    namespace Parle;

                    class Parser {
                        public $reduceId;

                        public function __construct() {
                            $this->reduceId = 1;
                        }
                    }

                    class RParser {
                        public $reduceId;

                        public function __construct() {
                            $this->reduceId = 1;
                        }
                    }

                    $parser = new Parser();
                    $rparser = new RParser();
                    $parserId = $parser->reduceId;
                    $rparserId = $rparser->reduceId;',
                'assertions' => [
                    '$parserId===' => 'int',
                    '$rparserId===' => 'int',
                ],
            ],
            'propertyMapNestedNamespaceKeyMatchesDeclaredCase' => [
                'code' => '<?php
                    namespace MongoDB\Driver\Exception;

                    class CommandException extends \Exception {
                        public $resultDocument;

                        public function __construct() {
                            $this->resultDocument = new \stdClass();
                        }
                    }

                    class RuntimeException extends \Exception {
                        public $errorLabels;

                        public function __construct() {
                            $this->errorLabels = null;
                        }
                    }

                    $command = new CommandException();
                    $runtime = new RuntimeException();
                    $document = $command->resultDocument;
                    $labels = $runtime->errorLabels;',
                'assertions' => [
                    '$document===' => 'object',
                    '$labels===' => 'array<array-key, mixed>|null',
                ],
            ],
            'propertyMapTypesCamelCaseProperties' => [
                'code' => '<?php
                    namespace MongoDB\Driver;

                    final class WriteConcernError {}

                    final class WriteResult {
                        /** @var mixed */
                        public $insertedCount = null;
                        /** @var mixed */
                        public $writeConcernError = null;
                    }

                    $r = new WriteResult();
                    $inserted = $r->insertedCount;
                    $error = $r->writeConcernError;',
                'assertions' => [
                    '$inserted===' => 'int|null',
                    '$error===' => 'MongoDB\Driver\WriteConcernError|null',
                ],
            ],
            'variablePropertyAssignment' => [
                'code' => '<?php
                    class MyClass
                    {
                        protected int $num;

                        public function __construct()
                        {
                            $myString = "num";
                            $this->$myString = 5;
                        }
                    }',
            ],
            'variablePropertyAssignmentWithStringName' => [
                'code' => '<?php
                    class MyClass
                    {
                        protected int $num;

                        public function __construct()
                        {
                            $this->{"num"} = 5;
                        }
                    }',
            ],
            'variablePropertyAssignmentNarrowsTheProperty' => [
                'code' => '<?php
                    final class A
                    {
                        public int $p = 0;
                    }

                    $a = new A();
                    $name = "p";
                    $a->$name = 5;
                    $b = $a->p;',
                'assertions' => [
                    '$b===' => '5',
                ],
            ],
            'variablePropertyAssignmentOnAnObjectThatTakesAnyName' => [
                'code' => '<?php
                    final class Magic
                    {
                        public int $p = 0;

                        public function __set(string $_name, mixed $_value): void {}
                    }

                    #[AllowDynamicProperties]
                    class Allowed {}
                    final class AllowedChild extends Allowed {}

                    function f(string $name, stdClass $std, Magic $magic, AllowedChild $allowed): void
                    {
                        $std->$name = 5;
                        $magic->$name = 5;
                        $allowed->$name = 5;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'undeclaredPropertyOfAnObjectThatAllowsDynamicProperties' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    class Node {
                        public function mark(): void {
                            $this->marked = true;
                            $this->tags["a"] = 1;
                        }

                        public function isMarked(): bool {
                            return (bool) $this->marked;
                        }
                    }
                    final class ChildNode extends Node {}

                    function f(Node $node, ChildNode $child): void {
                        $node->checked = true;
                        $child->checked = true;
                        unset($node->old);
                    }

                    function g(Node $node, ChildNode $child, Countable&Node $counted): void {
                        $a = $node->checked;
                        /** @psalm-check-type-exact $a = mixed */
                        $b = $child->checked;
                        /** @psalm-check-type-exact $b = mixed */
                        $c = $counted->checked;
                        /** @psalm-check-type-exact $c = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAssignment'],
                'php_version' => '8.2',
            ],
            'undeclaredPropertyOfAnObjectThatAllowsDynamicPropertiesAndHasAMagicGetter' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class Lazy {
                        public function __get(string $name): mixed {
                            return $this->config = $name;
                        }
                    }

                    function f(Lazy $lazy): string {
                        return (string) $lazy->config;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'undeclaredPropertyOfAnObjectThatAllowsDynamicPropertiesAndHasAMagicSetter' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class Row {
                        public function __set(string $name, mixed $value): void {
                            $this->$name = $value;
                        }
                    }

                    function f(Row $row): void {
                        $row->id = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'magicMethodsCalledForAnUndeclaredPropertyOfAnObjectThatAllowsDynamicProperties' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class Row {
                        public function __get(string $name): mixed {
                            return $name;
                        }

                        public function __set(string $name, mixed $value): void {
                            $this->$name = $value;
                        }
                    }

                    function f(Row $row): string {
                        $row->__set("id", 1);

                        return (string) $row->__get("id");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'immutableClassWritesADynamicPropertyOfAnObjectItBuilds' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    #[AllowDynamicProperties]
                    final class Point {
                        public function __construct() {
                            $this->x = 1;
                        }

                        public function withX(): self {
                            $copy = clone $this;
                            $copy->x = 2;

                            return $copy;
                        }

                        public static function create(): self {
                            $point = new self();
                            $point->x = 3;

                            return $point;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'unsetOfADynamicPropertyOfAnImmutableObjectWithAMagicUnset' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    #[AllowDynamicProperties]
                    final class Point {
                        public function __unset(string $name): void {}
                    }

                    function f(Point $point): void {
                        unset($point->x);

                        if (isset($point->y)) {
                            unset($point->y);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'privatePropertyOfAParentIsADynamicPropertyOfTheChildThatAllowsThem' => [
                'code' => '<?php
                    class Node {
                        private int $id = 1;

                        public function getId(): int {
                            return $this->id;
                        }
                    }

                    #[AllowDynamicProperties]
                    final class ChildNode extends Node {
                        public function mark(): void {
                            $this->id = "a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'variablePropertyAssignmentUnderMoreLiteralNamesThanAreChecked' => [
                'code' => '<?php
                    final class A
                    {
                        public int $a = 0;
                        public int $b = 0;
                        public int $c = 0;
                        public int $d = 0;
                        public int $e = 0;
                        public int $f = 0;
                        public int $g = 0;
                        public int $h = 0;
                        public int $i = 0;
                    }

                    /** @param "a"|"b"|"c"|"d"|"e"|"f"|"g"|"h"|"i" $name */
                    function f(A $a, string $name): void
                    {
                        $a->$name = 5;
                    }',
            ],
            'variablePropertyAssignmentOnArrayElementOrMethodCall' => [
                'code' => '<?php
                    final class A
                    {
                        public int $p = 0;

                        /** @psalm-mutation-free */
                        public function self(): A
                        {
                            return $this;
                        }
                    }

                    /** @var array<int, A> */
                    $arr = [new A()];
                    $k = 0;
                    $name = "p";
                    $arr[$k]->$name = 5;
                    $b = $arr[$k]->p;

                    $o = new A();
                    $o->self()->$name = 5;
                    $c = $o->self()->p;',
                'assertions' => [
                    '$b===' => 'int',
                    '$c===' => 'int',
                ],
            ],
            'variablePropertyNameThatIsNotAnIdentifier' => [
                'code' => '<?php
                    $o = new stdClass();
                    $o->a = [1];
                    $o->{"a[0]"} = "x";
                    $v = $o->a[0];
                    $w = $o->{"a[0]"};',
                'assertions' => [
                    '$v===' => '1',
                    '$w===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'propertyNamedZeroKeepsItsType' => [
                'code' => '<?php
                    $o = new stdClass;
                    $o->{"0"} = 5;
                    $x = $o->{"0"};',
                'assertions' => [
                    '$x===' => '5',
                ],
            ],
            'variablePropertyAssignmentWithADash' => [
                'code' => '<?php
                    $o = new stdClass();
                    $o->{"a-b"} = 5;
                    $v = $o->{"a-b"};',
                'assertions' => [
                    '$v===' => '5',
                ],
            ],
            'nonEmptyArrayPropertyRefilledAfterUnset' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remove(string $key): void {
                            unset($this->types[$key]);
                            $this->types["default"] = 1;
                        }

                        public function refillIfEmpty(string $key): void {
                            unset($this->types[$key]);
                            if (!$this->types) {
                                $this->types = ["default" => 1];
                            }
                        }

                        public function refillInFinally(string $key): int {
                            try {
                                unset($this->types[$key]);
                                return 1;
                            } finally {
                                $this->types["default"] = 1;
                            }
                        }

                        public function refillInAMethod(string $key): void {
                            unset($this->types[$key]);
                            $this->refill();
                        }

                        private function refill(): void {
                            $this->types["default"] = 1;
                        }
                    }',
            ],
            'nonEmptyArrayPropertyThatUnsetMayEmptyBeforeAThrow' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remove(string $key): void {
                            unset($this->types[$key]);
                            if ($this->types === []) {
                                throw new Exception();
                            }
                        }

                        public function fail(string $key): never {
                            unset($this->types[$key]);
                            throw new Exception();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unsetOfAPropertyOfSeveralElementsDoesNotEmptyIt' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remove(string $key): void {
                            if (count($this->types) > 1) {
                                unset($this->types[$key]);
                            }
                        }

                        public function removeOfTwo(string $key): void {
                            if (count($this->types) === 2) {
                                unset($this->types[$key]);
                            }
                        }

                        public function removeAllButOne(string $key): void {
                            while (count($this->types) > 1) {
                                unset($this->types[$key]);
                            }
                        }

                        public function removeTwo(string $key, string $other): void {
                            if (count($this->types) >= 3) {
                                unset($this->types[$key], $this->types[$other]);
                            }
                        }

                        public function removeValue(int $value): void {
                            if (count($this->types) < 2) {
                                return;
                            }
                            foreach ($this->types as $key => $type) {
                                if ($type === $value) {
                                    unset($this->types[$key]);
                                    break;
                                }
                            }
                        }

                        public function removeAfterARefill(string $key, string $other): void {
                            unset($this->types[$key]);
                            $this->types[$key] = 1;
                            if (count($this->types) > 1) {
                                unset($this->types[$other]);
                            }
                        }
                    }',
            ],
            'listPropertyReindexedAfterUnset' => [
                'code' => '<?php
                    final class Registry {
                        /** @var list<int> */
                        public array $types = [1, 2];

                        public function remove(int $key): void {
                            unset($this->types[$key]);
                            $this->types = array_values($this->types);
                        }
                    }',
            ],
            'unsetOfAnOptionalKeyOfAShapeProperty' => [
                'code' => '<?php
                    final class Registry {
                        /** @var array{a: int, b?: int} */
                        public array $types = ["a" => 1, "b" => 2];

                        public function remove(): void {
                            unset($this->types["b"]);
                        }
                    }',
            ],
            'emptiedArrayNestedInAPropertyIsRemoved' => [
                'code' => '<?php
                    final class Registry {
                        /** @var array<string, non-empty-array<int, string>> */
                        public array $types = [];

                        public function remove(string $group, int $key): void {
                            unset($this->types[$group][$key]);
                            if (!$this->types[$group]) {
                                unset($this->types[$group]);
                            }
                        }

                        public function removeCounted(string $group, int $key): void {
                            unset($this->types[$group][$key]);
                            if (count($this->types[$group]) === 0) {
                                unset($this->types[$group]);
                            }
                        }

                        public function removeInAll(int $key): void {
                            foreach ($this->types as $group => $_) {
                                unset($this->types[$group][$key]);
                                if ($this->types[$group] === []) {
                                    unset($this->types[$group]);
                                    return;
                                }
                            }
                        }
                    }',
            ],
            'unsetThatMayEmptyAPropertyIsSuppressedWhereItIs' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remove(string $key): void {
                            /** @psalm-suppress PropertyTypeCoercion */
                            unset($this->types[$key]);
                        }

                        public function removeAndReturn(string $key): int {
                            /** @psalm-suppress PropertyTypeCoercion */
                            unset($this->types[$key]);
                            return 1;
                        }
                    }',
            ],
            'unsetOfAPropertyThatAlreadyHeldAWrongValueIsNotReported' => [
                'code' => '<?php
                    final class Registry {
                        /** @var array<string, int> */
                        public array $types = [];

                        public function load(string $json): void {
                            /** @psalm-suppress MixedPropertyTypeCoercion */
                            $this->types = (array) json_decode($json, true);
                            unset($this->types["version"]);
                        }
                    }',
            ],
            'unsetOfTheLastElementWithImportedFunctionsKeepsAPropertyAList' => [
                'code' => '<?php
                    namespace App;

                    use function array_key_last as lastKey;
                    use function count as size;

                    final class Registry {
                        /** @var list<int> */
                        public array $types = [];

                        public function removeLast(): void {
                            if ($this->types) {
                                unset($this->types[size($this->types) - 1]);
                            }
                        }

                        public function removeLastKey(): void {
                            if ($this->types) {
                                unset($this->types[lastKey($this->types)]);
                            }
                        }
                    }',
            ],
            'unsetOfTheLastElementOfAListPropertyKeepsItAList' => [
                'code' => '<?php
                    final class Registry {
                        /** @var list<int> */
                        public array $types = [];

                        public function removeLast(): void {
                            if ($this->types) {
                                unset($this->types[count($this->types) - 1]);
                            }
                        }

                        public function removeLastKey(): void {
                            if ($this->types) {
                                unset($this->types[array_key_last($this->types)]);
                            }
                        }
                    }',
            ],
            'goodArrayProperties' => [
                'code' => '<?php
                    interface I1 {}

                    class A1 implements I1{}

                    class B1 implements I1 {}

                    class C1 {
                        /** @var array<I1> */
                        public $is = [];
                    }

                    $c = new C1;
                    $c->is = [new A1];
                    $c->is = [new A1, new A1];
                    $c->is = [new A1, new B1];',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'issetPropertyDoesNotExist' => [
                'code' => '<?php
                    class A {
                    }

                    $a = new A();

                    if (isset($a->bar)) {

                    }',
            ],
            'notSetInConstructorButHasDefault' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a = 0;

                        public function __construct() { }
                    }',
            ],
            'propertySetInPrivateMethod' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            $this->foo();
                        }

                        private function foo(): void {
                            $this->a = 5;
                        }
                    }',
            ],
            'definedInTraitSetInConstructor' => [
                'code' => '<?php
                    trait A {
                        /** @var string **/
                        public $a;
                    }
                    class B {
                        use A;

                        public function __construct() {
                            $this->a = "hello";
                        }
                    }',
            ],
            'constructorAssignsSomePropertiesFirstAndAPrivateMethodTheOthers' => [
                'code' => '<?php
                    final class A {
                        private string $a;
                        private int $b;

                        public function __construct(string $a) {
                            $this->a = $a;
                            $this->init();
                        }

                        private function init(): void {
                            $this->b = strlen($this->a);
                        }
                    }',
            ],
            'privateMethodOfAParentConstructorNamedAsAPrivateOneOfTheChild' => [
                'code' => <<<'PHP'
                    <?php
                    abstract class Shape {
                        protected int $sides;
                        public function __construct() { $this->init(); }
                        private function init(): void { $this->sides = 4; }
                    }

                    final class Square extends Shape {
                        public function reset(): int { $this->init(); return $this->sides; }
                        private function init(): void {}
                    }
                    PHP,
            ],
            'privateMethodOfATraitOfAParentNamedAsAPrivateOneOfTheChild' => [
                'code' => <<<'PHP'
                    <?php
                    trait HasSides {
                        private function boot(): void { $this->init(); }
                        private function init(): void { $this->sides = 4; }
                    }

                    abstract class Shape {
                        use HasSides;
                        protected int $sides;
                        public function __construct() { $this->boot(); }
                    }

                    final class Square extends Shape {
                        public function reset(): int { $this->init(); return $this->sides; }
                        private function init(): void {}
                    }
                    PHP,
            ],
            'constructorAssignsAPrivatePropertyOfATraitFirst' => [
                'code' => '<?php
                    trait T {
                        private string $a;
                    }

                    final class A {
                        use T;

                        private int $b;

                        public function __construct(string $a, int $b) {
                            $this->a = $a;
                            $this->b = $b;
                        }
                    }',
            ],
            'constructorAssignsPropertiesFromAStaticFactoryFirst' => [
                'code' => '<?php
                    final class Factory {
                        public static function make(): int {
                            return 5;
                        }
                    }

                    final class A {
                        private int $a;
                        private int $b;

                        public function __construct() {
                            $this->a = Factory::make();
                            $this->b = Factory::make() * 2;
                        }
                    }',
            ],
            'constructorsWrittenInAnotherCaseInitialiseProperties' => [
                'code' => '<?php
                    class A {
                        protected int $a;

                        public function __Construct() {
                            $this->a = 1;
                        }
                    }

                    final class B extends A {
                        private int $b;

                        public function __CONSTRUCT(int $b) {
                            parent::__Construct();
                            $this->b = $b + $this->a;
                        }

                        public function get(): int {
                            return $this->b;
                        }
                    }',
            ],
            'promotedPropertyOfAParentConstructorCalledInAnotherCase' => [
                'code' => '<?php
                    class A {
                        public function __construct(public string $title) {}
                    }

                    final class B extends A {
                        public int $length;

                        public function __construct() {
                            parent::__Construct("a");
                            $this->length = strlen($this->title);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertySetToNullInADestructorWrittenInAnotherCase' => [
                'code' => '<?php
                    final class A {
                        /** @var int */
                        private $a = 1;

                        public function __Destruct() {
                            $this->a = null;
                        }
                    }',
            ],
            'immutableClassWithAConstructorWrittenInAnotherCase' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class A {
                        public int $a;

                        public function __Construct(int $a) {
                            $this->a = $a;
                        }
                    }',
            ],
            'propertySetInNestedPrivateMethod' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            $this->foo();
                        }

                        private function foo(): void {
                            $this->bar();
                        }

                        private function bar(): void {
                            $this->a = 5;
                        }
                    }',
            ],
            'propertyArrayIssetAssertion' => [
                'code' => '<?php
                    function bar(string $s): void { }

                    class A {
                        /** @var array<string, string> */
                        public $a = [];

                        private function foo(): void {
                            if (isset($this->a["hello"])) {
                                bar($this->a["hello"]);
                            }
                        }
                    }',
            ],
            'propertyArrayIssetAssertionWithVariableOffset' => [
                'code' => '<?php
                    function bar(string $s): void { }

                    class A {
                        /** @var array<string, string> */
                        public $a = [];

                        private function foo(): void {
                            $b = "hello";

                            if (!isset($this->a[$b])) {
                                return;
                            }

                            bar($this->a[$b]);
                        }
                    }',
            ],
            'staticPropertyArrayIssetAssertionWithVariableOffset' => [
                'code' => '<?php
                    function bar(string $s): void { }

                    class A {
                        /** @var array<string, string> */
                        public static $a = [];
                    }

                    function foo(): void {
                        $b = "hello";

                        if (!isset(A::$a[$b])) {
                            return;
                        }

                        bar(A::$a[$b]);
                    }',
            ],
            'staticPropertyArrayIssetAssertionWithVariableOffsetAndElse' => [
                'code' => '<?php
                    function bar(string $s): void { }

                    class A {
                        /** @var array<string, string> */
                        public static $a = [];
                    }

                    function foo(): void {
                        $b = "hello";

                        if (!isset(A::$a[$b])) {
                            $g = "bar";
                        } else {
                            bar(A::$a[$b]);
                            $g = "foo";
                        }

                        bar($g);
                    }',
            ],
            'traitConstructor' => [
                'code' => '<?php
                    trait T {
                      /** @var string **/
                      public $foo;

                      public function __construct() {
                        $this->foo = "hello";
                      }
                    }

                    class A {
                        use T;
                    }',
            ],
            'constructorCallsAClosureWhoseInferredTypeInitialisesAProperty' => [
                'code' => '<?php
                    final class A {
                        private int $a;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $make = function () { return 5; };
                            $this->a = $make();
                        }

                        public function getA(): int { return $this->a; }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'constructorCallsAClosureReturningANewCollectionWithOpenTemplates' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    /** @param Collection<int> $_ints */
                    function takesInts(Collection $_ints): void {}

                    /** @param Collection<string> $_strings */
                    function takesStrings(Collection $_strings): void {}

                    final class A {
                        private int $a;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $make = function () { return new Collection(); };
                            $strings = new Collection();
                            $strings->add("a");
                            $ints = $make();
                            $ints->add(1);
                            takesInts($ints);
                            takesStrings($strings);
                            $this->a = 1;
                        }

                        public function getA(): int { return $this->a; }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'constructorCallsAClosureThatAssignsAVariableByReference' => [
                'code' => '<?php
                    final class A {
                        private int $a;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $set = function () use (&$a): void { $a = 5; };
                            $set();

                            if (is_int($a)) {
                                $this->a = $a;
                            } else {
                                throw new Exception("no");
                            }
                        }

                        public function getA(): int { return $this->a; }
                    }',
            ],
            'constructorLeavesThroughAClosureThatNeverReturns' => [
                'code' => '<?php
                    final class A {
                        private string $a;

                        public function __construct(?string $a) {
                            $fail = function (): never { throw new Exception("no"); };

                            if ($a === null) {
                                $fail();
                            } else {
                                $this->a = $a;
                            }
                        }

                        public function getA(): string { return $this->a; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitMethodTheConstructorCallsStoresAClosure' => [
                'code' => '<?php
                    trait T {
                        /** @var Closure(): string */
                        private Closure $name;

                        private function init(): void {
                            $this->name = function (): string { return $this->prefix() . self::class; };
                        }
                    }

                    final class A {
                        use T;

                        public function __construct() { $this->init(); }
                        private function prefix(): string { return "a"; }
                        public function name(): string { return ($this->name)(); }
                    }

                    final class B {
                        use T;

                        public function __construct() { $this->init(); }
                        private function prefix(): string { return "b"; }
                        public function name(): string { return ($this->name)(); }
                    }',
            ],
            'traitConstructorAssignsThePropertiesOfTheClassFirst' => [
                'code' => '<?php
                    trait T {
                        public function __construct(string $a) {
                            $this->a = $a;
                        }
                    }

                    final class A {
                        use T;

                        private string $a;
                    }',
            ],
            'abstractClassWithNoConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $foo;
                    }',
            ],
            'abstractClassConstructorAndChildConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $foo;

                        public function __construct() {
                            $this->foo = "";
                        }
                    }

                    class B extends A {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
            ],
            'abstractClassConstructorAndImplicitChildConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $foo;

                        public function __construct(int $bar) {
                            $this->foo = (string)$bar;
                        }
                    }

                    class B extends A {}

                    class E extends \Exception{}',
            ],
            'notSetInEmptyConstructor' => [
                'code' => '<?php
                    /** @psalm-suppress PropertyNotSetInConstructor */
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() { }
                    }',
            ],
            'extendsClassWithPrivateConstructorSet' => [
                'code' => '<?php
                    namespace Q;

                    class Base
                    {
                        /**
                         * @var string
                         */
                        private $aString;

                        public function __construct()
                        {
                            $this->aString = "aa";
                            echo($this->aString);
                        }
                    }

                    class Descendant extends Base
                    {
                        /**
                         * @var bool
                         */
                        private $aBool;

                        public function __construct()
                        {
                            parent::__construct();
                            $this->aBool = true;
                        }
                    }',
            ],
            'extendsClassWithPrivateAndException' => [
                'code' => '<?php
                    abstract class A extends \Exception {
                        /** @var string **/
                        private $p;

                        /** @param string $p **/
                        final public function __construct($p) {
                            $this->p = $p;
                        }
                    }

                    final class B extends A {}',
            ],
            'setInAbstractMethod' => [
                'code' => '<?php
                    interface I {
                        public function foo(): void;
                    }

                    /** @psalm-suppress PropertyNotSetInConstructor */
                    abstract class A implements I {
                        /** @var string */
                        public $bar;

                        public function __construct() {
                            $this->foo();
                        }
                    }

                    class B extends A {
                        public function foo(): void {
                            $this->bar = "hello";
                        }
                    }',
            ],
            'callsPrivateParentMethodThenUsesParentInitializedProperty' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $bar;

                        public function __construct() {
                            $this->setBar();
                        }

                        private function setBar(): void {
                            $this->bar = "hello";
                        }
                    }

                    class B extends A {
                        public function __construct() {
                            parent::__construct();

                            echo $this->bar;
                        }
                    }',
            ],
            'setInFinalMethod' => [
                'code' => '<?php
                    class C
                    {
                        /**
                         * @var string
                         */
                        private $a;

                        /**
                         * @var string
                         */
                        private $b;

                        /**
                         * @param string[] $opts
                         * @psalm-param array{a:string,b:string} $opts
                         */
                        public function __construct(array $opts)
                        {
                            $this->setOptions($opts);
                        }

                        /**
                         * @param string[] $opts
                         * @psalm-param array{a:string,b:string} $opts
                         */
                        final public function setOptions(array $opts): void
                        {
                            $this->a = $opts["a"];
                            $this->b = $opts["b"];
                        }
                    }',
            ],
            'setInFinalClass' => [
                'code' => '<?php
                    final class C
                    {
                        /**
                         * @var string
                         */
                        private $a;

                        /**
                         * @var string
                         */
                        private $b;

                        /**
                         * @param string[] $opts
                         * @psalm-param array{a:string,b:string} $opts
                         */
                        public function __construct(array $opts)
                        {
                            $this->setOptions($opts);
                        }

                        /**
                         * @param string[] $opts
                         * @psalm-param array{a:string,b:string} $opts
                         */
                        public function setOptions(array $opts): void
                        {
                            $this->a = $opts["a"];
                            $this->b = $opts["b"];
                        }
                    }',
            ],
            'selfPropertyType' => [
                'code' => '<?php
                    class Node
                    {
                        /** @var self|null */
                        public $next;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->next = new Node();
                            }
                        }
                    }

                    $node = new Node();
                    $next = $node->next;',
                'assertions' => [
                    '$next' => 'Node|null',
                ],
            ],
            'selfClassInAPropertyTypeIsTheNameOfTheClass' => [
                'code' => '<?php
                    final class Other {}

                    final class Example {
                        /** @var list{Other::class|self::class} */
                        public array $names;

                        public function __construct(bool $b) {
                            $this->names = [$b ? self::class : Other::class];
                        }
                    }',
            ],
            'selfClassAndParentClassInAPropertyTypeAreThoseOfTheDeclaringClass' => [
                'code' => '<?php
                    class Base {}

                    class Node extends Base {
                        /** @var self::class */
                        public string $name = Node::class;

                        /** @var parent::class */
                        public string $parent = Base::class;

                        /** @var self::class */
                        public static string $static = Node::class;
                    }

                    final class ChildNode extends Node {}

                    $child = new ChildNode();
                    $child->name = Node::class;
                    $name = (new ChildNode())->name;
                    $parent = (new ChildNode())->parent;
                    $static = ChildNode::$static;',
                'assertions' => [
                    '$name===' => 'Node::class',
                    '$parent===' => 'Base::class',
                    '$static===' => 'Node::class',
                ],
            ],
            'selfClassAndParentClassAsKeysOfAShapeInAPropertyType' => [
                'code' => '<?php
                    class Base {}

                    final class Node extends Base {
                        /** @var array{self::class: int, parent::class?: string} */
                        public array $shape = [Node::class => 1];

                        /** @var array{parent::class: int}|array{other: string} */
                        public array $either = [Base::class => 1];

                        /** @var array{self: int} */
                        public array $string_key = ["self" => 1];
                    }

                    $shape = (new Node())->shape;
                    $either = (new Node())->either;
                    $string_key = (new Node())->string_key;',
                'assertions' => [
                    '$shape===' => 'array{Base::class?: string, Node::class: int}',
                    '$either===' => 'array{Base::class: int}|array{other: string}',
                    '$string_key===' => 'array{self: int}',
                ],
            ],
            'selfClassInAnInheritedDocblockPropertyTypeIsTheParentClass' => [
                'code' => '<?php
                    class Node {
                        /** @var self::class */
                        public string $name = Node::class;

                        /** @var array{self::class: int} */
                        public array $shape = [Node::class => 1];

                        /** @var array{self::class: int}|array{other: string} */
                        public array $either = [Node::class => 1];
                    }

                    final class ChildNode extends Node {
                        public string $name = Node::class;
                        public array $shape = [Node::class => 2];
                        public array $either = [Node::class => 2];
                    }

                    $child = new ChildNode();
                    $name = $child->name;
                    $shape = $child->shape;
                    $either = $child->either;',
                'assertions' => [
                    '$name===' => 'Node::class',
                    '$shape===' => 'array{Node::class: int}',
                    '$either===' => 'array{Node::class: int}|array{other: string}',
                ],
            ],
            'selfClassAndTheParentClassAreARequiredKeyOfAnInheritedDocblockShape' => [
                'code' => '<?php
                    class Node {
                        /** @var array{self::class: int}|array{Node::class: string} */
                        public array $either = [Node::class => 1];
                    }

                    final class ChildNode extends Node {
                        public array $either = [Node::class => 2];
                    }

                    $child = new ChildNode();
                    foreach ($child->either as $value) {}
                    $value_by_key = $child->either[Node::class];',
                'assertions' => [
                    '$value===' => 'int|string',
                    '$value_by_key===' => 'int|string',
                ],
            ],
            'selfClassAndTheParentClassAreTheSameKeyOfAnInheritedUnsealedDocblockShape' => [
                'code' => '<?php
                    class Node {
                        /** @var array{self::class: int, ...<string, bool>}|array{Node::class: string, ...<string, bool>} */
                        public array $either = [Node::class => "a"];
                    }

                    final class ChildNode extends Node {
                        public array $either = [Node::class => "b"];
                    }

                    foreach ((new ChildNode())->either as $value) {}',
                'assertions' => [
                    '$value===' => 'bool|int|string',
                ],
            ],
            'selfClassBesideAConstantKeyOfAnInheritedDocblockShapeIsTheParentClass' => [
                'code' => '<?php
                    class Node {
                        public const NAME = "name";

                        /** @var array{self::class: int, self::NAME: string} */
                        public array $shape = [Node::class => 1, "name" => "a"];
                    }

                    final class ChildNode extends Node {
                        public array $shape = [Node::class => 2, "name" => "b"];
                    }

                    $shape = (new ChildNode())->shape;',
                'assertions' => [
                    '$shape===' => 'array{Node::class: int, name: string}',
                ],
            ],
            'perPropertySuppress' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var int
                         * @psalm-suppress PropertyNotSetInConstructor
                         */
                        public $a;

                        public function __construct() { }
                    }',
            ],
            'perPropertySuppressAmongOtherIssues' => [
                'code' => '<?php
                    class A {
                        /** @psalm-suppress MissingPropertyType, PropertyNotSetInConstructor */
                        public int $a;

                        /**
                         * @psalm-suppress MissingPropertyType
                         * @psalm-suppress PropertyNotSetInConstructor
                         */
                        public int $b;

                        public function __construct() { }
                    }',
            ],
            'propertyTagNamedInTheDescriptionOfAProperty' => [
                'code' => '<?php
                    class A {
                        /** Replaces the @property tag of the class */
                        public int $a = 0;
                    }',
            ],
            'analyzePropertyMappedClass' => [
                'code' => '<?php
                    namespace PhpParser\Node\Stmt;

                    use PhpParser\Node;

                    class Finally_ extends Node\Stmt
                    {
                        /** @var list<Node\Stmt> Statements */
                        public $stmts;

                        /**
                         * Constructs a finally node.
                         *
                         * @param list<Node\Stmt> $stmts      Statements
                         * @param array<string, mixed>  $attributes Additional attributes
                         */
                        public function __construct(array $stmts = array(), array $attributes = array()) {
                            parent::__construct($attributes);
                            $this->stmts = $stmts;
                        }

                        public function getSubNodeNames() : array {
                            return array("stmts");
                        }

                        public function getType() : string {
                            return "Stmt_Finally";
                        }
                    }',
                'assertions' => [],
            ],
            'propertyMapOfPhpParserNodesAllowsWhatTheLibraryDeclares' => [
                'code' => '<?php
                    namespace PhpParser\Node {
                        interface Expr {}

                        class InterpolatedStringPart {}

                        class MatchArm {
                            /** @var mixed */
                            public $conds = null;
                        }
                    }

                    namespace PhpParser\Node\Expr {
                        class ShellExec {
                            /** @var mixed */
                            public $parts = [];
                        }
                    }

                    namespace App {
                        use PhpParser\Node\Expr;
                        use PhpParser\Node\Expr\ShellExec;
                        use PhpParser\Node\MatchArm;

                        function literalParts(ShellExec $e): int {
                            $literals = 0;

                            foreach ($e->parts as $part) {
                                if (!$part instanceof Expr) {
                                    $literals++;
                                }
                            }

                            return $literals;
                        }

                        function isDefault(MatchArm $arm): bool {
                            return $arm->conds === [] || $arm->conds === null;
                        }
                    }',
            ],
            'staticPropertyOfAStaticTypeInAFinalClassIsTheClass' => [
                'code' => '<?php
                    trait Singleton {
                        /** @var static|null */
                        private static $instance;

                        public static function get(): static {
                            return self::$instance ??= new static();
                        }

                        public static function reset(): void {
                            self::$instance = new static();
                        }
                    }

                    final class Registry {
                        use Singleton;
                    }

                    final class Config {
                        /** @var static|null */
                        public static $current;

                        public static function use(Config $config): void {
                            self::$current = $config;
                        }
                    }',
            ],
            'privatePropertyAccessible' => [
                'code' => '<?php
                    class A {
                      /** @var string */
                      private $foo;

                      public function __construct(string $foo) {
                        $this->foo = $foo;
                      }

                      private function bar() : void {}
                    }

                    class B extends A {
                      /** @var string */
                      private $foo;

                      public function __construct(string $foo) {
                        $this->foo = $foo;
                        parent::__construct($foo);
                      }
                    }',
            ],
            'privatePropertyAccessibleDifferentType' => [
                'code' => '<?php
                    class A {
                      /** @var int */
                      private $foo;

                      public function __construct(string $foo) {
                        $this->foo = 5;
                      }

                      private function bar() : void {}
                    }

                    class B extends A {
                      /** @var string */
                      private $foo;

                      public function __construct(string $foo) {
                        $this->foo = $foo;
                        parent::__construct($foo);
                      }
                    }',
            ],
            'privatePropertyReadOnChildWithGetterIsNotReadThroughIt' => [
                'code' => '<?php
                    class P {
                        private ?string $name = null;

                        public function show(C $c): ?string {
                            return $c->name;
                        }

                        public function isset(C $c): string {
                            if (isset($c->name)) {
                                return $c->name;
                            }

                            return "";
                        }
                    }

                    final class C extends P {
                        public function __get(string $n): int {
                            return strlen($n);
                        }
                    }',
            ],
            'privatePropertyAccessibleInTwoSubclasses' => [
                'code' => '<?php
                    class A {
                        public function __construct() {}
                    }
                    class B extends A {
                        /**
                         * @var int
                         */
                        private $prop;

                        public function __construct()
                        {
                            parent::__construct();
                            $this->prop = 1;
                        }
                    }
                    class C extends A {
                        /**
                         * @var int
                         */
                        private $prop;

                        public function __construct()
                        {
                            parent::__construct();
                            $this->prop = 2;
                        }
                    }',
            ],
            'noIssueWhenSuppressingMixedAssignmentForProperty' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        public $foo;

                        /** @param mixed $a */
                        public function barBar($a): void
                        {
                            $this->foo = $a;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment',
                ],
            ],
            'propertyAssignmentToMixed' => [
                'code' => '<?php
                    class C {
                        /** @var string|null */
                        public $foo;
                    }

                    /** @param mixed $a */
                    function barBar(C $c, $a): void
                    {
                        $c->foo = $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment',
                ],
            ],
            'propertyOfAMixedValueIsStillAnArrayAfterAnItemOfItIsWritten' => [
                'code' => '<?php
                    /** @param mixed $r */
                    function f($r, bool $b): int {
                        if (is_array($r->items) && $b) {
                            $r->items["a"] = 1;
                            $r->items["b"] = 2;
                            return count($r->items);
                        }
                        return 0;
                    }

                    /** @param mixed $r */
                    function g($r): int {
                        if (isset($r->items) && is_array($r->items)) {
                            $r->items["a"] = 1;
                            return count($r->items);
                        }
                        return 0;
                    }

                    /** @param mixed $r */
                    function h($r, bool $b): int {
                        if (is_array($r->items) && $b) {
                            while (rand(0, 1)) {
                                $r->items["a"] = 1;
                            }
                            return count($r->items);
                        }
                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedPropertyFetch', 'MixedPropertyAssignment'],
            ],
            'propertySetInBothIfBranches' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var int */
                        private $status;

                        public function __construct(int $in)
                        {
                            if (rand(0, 1)) {
                                $this->status = 1;
                            } else {
                                $this->status = $in;
                            }
                        }
                    }',
            ],
            'propertySetInPrivateMethodWithIfAndElse' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->foo();
                            } else {
                                $this->bar();
                            }
                        }

                        private function foo(): void {
                            $this->a = 5;
                        }

                        private function bar(): void {
                            $this->a = 5;
                        }
                    }',
            ],
            'allowMixedAssignmentWhenDesired' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var mixed
                         */
                        private $mixed = "hello";

                        /**
                         * @param mixed $value
                         */
                        public function setMixed($value): void
                        {
                            $this->mixed = $value;
                        }
                    }',
            ],
            'suppressUndefinedThisPropertyFetch' => [
                'code' => '<?php
                    class A {
                        public function __construct() {
                            /** @psalm-suppress UndefinedThisPropertyAssignment */
                            $this->bar = rand(0, 1) ? "hello" : null;
                        }

                        /** @psalm-suppress UndefinedThisPropertyFetch */
                        public function foo() : void {
                            if ($this->bar === null && rand(0, 1)) {}
                        }
                    }',
            ],
            'suppressUndefinedPropertyFetch' => [
                'code' => '<?php
                    class A {
                        public function __construct() {
                            /** @psalm-suppress UndefinedThisPropertyAssignment */
                            $this->bar = rand(0, 1) ? "hello" : null;
                        }
                    }

                    $a = new A();
                    /** @psalm-suppress UndefinedPropertyFetch */
                    if ($a->bar === null && rand(0, 1)) {}',
            ],
            'setPropertiesOfStdClass' => [
                'code' => '<?php
                    $a = new stdClass();
                    $a->b = "c";',
                'assertions' => [
                    '$a' => 'stdClass',
                    '$a->b' => 'string',
                ],
            ],
            'getPropertiesOfSimpleXmlElement' => [
                'code' => '<?php
                    $a = new SimpleXMLElement("<person><child role=\"son\"></child></person>");
                    $b = $a->b;',
                'assertions' => [
                    '$a' => 'SimpleXMLElement',
                    '$a->b' => 'SimpleXMLElement|null',
                    '$b' => 'SimpleXMLElement|null',
                ],
            ],
            'allowLessSpecificReturnTypeForOverriddenMethod' => [
                'code' => '<?php
                    class A {
                        public function aa(): ?string {
                            return "bar";
                        }
                    }

                    class B extends A {
                        public function aa(): ?string {
                            return rand(0, 1) ? "bar" : null;
                        }
                    }

                    class C extends A {
                        public function aa(): ?string {
                            return "bar";
                        }
                    }',
            ],
            'allowLessSpecificReturnTypeForInterfaceMethod' => [
                'code' => '<?php
                    interface Foo {
                        public static function foo(): ?string;
                    }

                    class Bar implements Foo {
                        public static function foo(): ?string
                        {
                            return "bar";
                        }
                    }

                    class Baz implements Foo {
                        /**
                         * @return string $baz
                         */
                        public static function foo(): ?string
                        {
                            return "baz";
                        }
                    }

                    class Bax implements Foo {
                        /**
                         * @return null|string $baz
                         */
                        public static function foo(): ?string
                        {
                            return "bax";
                        }
                    }

                    class Baw implements Foo {
                        /**
                         * @return null|string $baz
                         */
                        public static function foo(): ?string
                        {
                            /** @var null|string $val */
                            $val = "baw";

                            return $val;
                        }
                    }',
            ],
            'staticPropertyMethodCall' => [
                'code' => '<?php
                    class A {
                        /** @var self|null */
                        public static $instance;

                        /** @var string|null */
                        public $bat;

                        public function foo() : void {
                            if (self::$instance) {
                                self::$instance->bar();
                                echo self::$instance->bat;
                            }
                        }

                        public function bar() : void {}
                    }

                    if (A::$instance) {
                        A::$instance->bar();
                        echo A::$instance->bat;
                    }',
            ],
            'nonStaticPropertyMethodCall' => [
                'code' => '<?php
                    class A {
                        /** @var self|null */
                        public $instance;

                        /** @var string|null */
                        public $bat;

                        public function foo() : void {
                            if ($this->instance) {
                                $this->instance->bar();
                                echo $this->instance->bat;
                            }
                        }

                        public function bar() : void {}
                    }

                    $a = new A();

                    if ($a->instance) {
                        $a->instance->bar();
                        echo $a->instance->bat;
                    }',
            ],
            'staticPropertyOfStaticTypeMethodCall' => [
                'code' => '<?php
                    class A {
                        /** @var static|null */
                        public $instance;
                    }

                    class B extends A {
                        /** @var string|null */
                        public $bat;

                        public function foo() : void {
                            if ($this->instance) {
                                $this->instance->bar();
                                echo $this->instance->bat;
                            }
                        }

                        public function bar() : void {}
                    }',
            ],
            'classStringPropertyType' => [
                'code' => '<?php
                    class C {
                        /** @psalm-var array<class-string, int> */
                        public $member = [
                            InvalidArgumentException::class => 1,
                        ];
                    }',
            ],
            'allowPrivatePropertySetAfterInstanceof' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        private $foo;

                        public function bar() : void {
                            if (!$this instanceof B) {
                                return;
                            }

                            $this->foo = "hello";
                        }
                    }

                    class B extends A {}',
            ],
            'noCrashForAbstractConstructorWithInstanceofInterface' => [
                'code' => '<?php
                    abstract class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            if ($this instanceof I) {
                                $this->a = $this->bar();
                            } else {
                                $this->a = 6;
                            }
                        }
                    }

                    interface I {
                        public function bar() : int;
                    }',
            ],
            'instanceofInterfaceInAParentConstructorOfAFinalClass' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    class Command {
                        public string $result = "none";

                        public function __construct() {
                            if ($this instanceof HasName) {
                                $this->result = $this->name() . $this->result;
                            }
                        }
                    }

                    final class Plain extends Command {
                        private int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }

                        public function size(): int {
                            return $this->size;
                        }
                    }',
            ],
            'instanceofInterfaceInAParentConstructorOfAFinalClassThenCallableCheck' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    class Command {
                        public string $result = "none";

                        public function __construct() {
                            if ($this instanceof HasName && is_callable($this)) {
                                $this->result = get_debug_type($this()) . $this->name() . $this->result;
                            }
                        }
                    }

                    final class Plain extends Command {
                        private int $size;

                        public function __construct(int $size) {
                            parent::__construct();
                            $this->size = $size;
                        }

                        public function size(): int {
                            return $this->size;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isAInterfaceInAGenericParentConstructorOfAFinalClass' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    /** @template T */
                    class Command {
                        /** @var T */
                        protected $value;

                        /** @param T $value */
                        public function __construct($value) {
                            if (is_a($this, HasName::class)) {
                                $this->value = $value;
                                echo $this->name();
                            } else {
                                $this->value = $value;
                            }
                        }
                    }

                    /** @extends Command<int> */
                    final class Plain extends Command {
                        private int $size;

                        public function __construct(int $size) {
                            parent::__construct($size);
                            $this->size = $size + $this->value;
                        }

                        public function size(): int {
                            return $this->size;
                        }
                    }',
            ],
            'initialisedByAParentConstructorUnlessTheClassIsCallable' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            if (!is_callable($this)) {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'initialisedByAParentConstructorThatReturnsWhenTheClassIsCallable' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            if (is_callable($this)) {
                                return;
                            }

                            $this->setUp();
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'initialisedByAParentConstructorInTheElseOfACheckTheClassNeverPasses' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            if (is_callable($this)) {
                                echo "callable";
                            } else {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'initialisedByAParentConstructorAroundAnElseifTheClassNeverPasses' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            if (rand(0, 1) === 1) {
                                $this->setUp();
                            } elseif (is_callable($this)) {
                                echo "callable";
                            } else {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'initialisedByAParentConstructorInTheIfWhoseElseTheClassNeverReaches' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            if (!is_callable($this)) {
                                $this->setUp();
                            } else {
                                echo "callable";
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'initialisedByAParentConstructorUnlessTheClassImplementsAnInterface' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    abstract class Command {
                        public function __construct() {
                            if (!$this instanceof HasName) {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'initialisedByAParentConstructorWhenTheClassImplementsAnInterface' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    abstract class Command {
                        public function __construct() {
                            if ($this instanceof HasName) {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command implements HasName {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }

                        public function name(): string {
                            return $this->result;
                        }
                    }',
            ],
            'initialisedByAParentConstructorThatReturnsUnlessTheClassImplementsAnInterface' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    abstract class Command {
                        public function __construct() {
                            if (!$this instanceof HasName) {
                                return;
                            }

                            $this->setUp();
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command implements HasName {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }

                        public function name(): string {
                            return $this->result;
                        }
                    }',
            ],
            'initialisedByAParentConstructorInTheDefaultCaseOfASwitch' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            switch (true) {
                                case is_callable($this):
                                    echo "callable";
                                    break;
                                default:
                                    $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
            ],
            'abstractConstructorWithInstanceofClass' => [
                'code' => '<?php
                    abstract class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            if ($this instanceof B) {
                                $this->a = $this->bar();
                            } else {
                                $this->a = 6;
                            }
                        }
                    }

                    class B extends A {
                        public function bar() : int {
                            return 3;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'inheritDocPropertyTypes' => [
                'code' => '<?php
                    class X {
                        /**
                         * @var string|null
                         */
                        public $a;

                        /**
                         * @var string|null
                         */
                        public static $b;
                    }

                    class Y extends X {
                        public $a = "foo";
                        public static $b = "foo";
                    }

                    (new Y)->a = "hello";
                    echo (new Y)->a;
                    Y::$b = "bar";
                    echo Y::$b;',
            ],
            'subclassPropertySetInParentConstructor' => [
                'code' => '<?php
                    class Base {
                        /** @var string */
                        protected $prop;
                        public function __construct(string $s) {
                            $this->prop = $s;
                        }
                    }

                    class Child extends Base {
                        /** @var string */
                        protected $prop;
                    }',
            ],
            'callInParentContext' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $i = 1;
                    }

                    abstract class B
                    {
                        /**
                         * @var string
                         */
                        protected $foo;

                        /**
                         * @var A[]
                         */
                        private $as = [];

                        public function __construct()
                        {
                            $this->foo = "";
                            $this->bar();
                        }

                        public function bar(): void
                        {
                            \usort($this->as, function (A $a, A $b): int {
                                return $b->i <=> $a->i;
                            });
                        }
                    }

                    class C extends B
                    {
                        public function __construct()
                        {
                            parent::__construct();
                        }
                    }',
            ],
            'staticVarSelf' => [
                'code' => '<?php
                    class Foo {
                        /** @var self */
                        public static $current;
                    }

                    $a = Foo::$current;',
                'assertions' => [
                    '$a' => 'Foo',
                ],
            ],
            'noMixedErrorWhenAssignmentExpectsMixed' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, mixed> $bar */
                        public $bar = [];

                        /** @param mixed $b */
                        public function foo($b) : void {
                            $this->bar["a"] = $b;
                        }
                    }',
            ],
            'propertySetInGrandparentExplicitly' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var string
                         */
                        public $s;

                        public function __construct(string $s) {
                            $this->s = $s;
                        }
                    }
                    class B extends A {}
                    class C extends B {
                        public function __construct(string $s) {
                            A::__construct($s);
                        }
                    }',
            ],
            'propertySetInGrandparentImplicitly' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var string
                         */
                        public $s;

                        public function __construct(string $s) {
                            $this->s = $s;
                        }
                    }
                    class B extends A {}
                    class C extends B {}',
            ],
            'uninitializedPropertySuppressPropertyNotSetInConstructor' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo;

                        public function __construct() {
                            $this->setFoo(); // public method that circumvents checks
                            echo strlen($this->foo);
                        }

                        public function setFoo() : void {
                            $this->foo = "foo";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor'],
            ],
            'uninitializedPropertySuppressPropertyNotSetInAbstractConstructor' => [
                'code' => '<?php
                    abstract class A {
                          /** @readonly */
                          public string $s;

                          abstract public function __construct(string $s);
                    }',
            ],
            'setTKeyedArrayPropertyType' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @psalm-var array{from:bool, to:bool}
                         */
                        protected $changed = [
                            "from" => false,
                            "to" => false,
                        ];

                        /**
                         * @psalm-param "from"|"to" $property
                         */
                        public function ChangeThing(string $property) : void {
                            $this->changed[$property] = true;
                        }
                    }',
            ],
            'noRedundantConditionWhenCheckingInitializations' => [
                'code' => '<?php
                    final class Clazz {
                        /**
                         * @var bool
                         */
                        public $x;

                        /**
                         * @var int
                         */
                        public $y = 0;

                        public function func1 (): bool {
                            if ($this->y) {
                                return true;
                            }
                            return false;
                        }

                        public function func2 (): int {
                            if ($this->y) {
                                return 1;
                            }
                            return 2;
                        }

                        public function __construct () {
                            $this->x = false;
                            if ($this->func1()) {
                                $this->y = $this->func2();
                            }
                            $this->func2();
                        }
                    }',
            ],
            'noRedundantConditionWhenCheckingInitializationsEdgeCases' => [
                'code' => '<?php
                    final class Clazz {
                        /**
                         * @var bool
                         */
                        public $x;

                        /**
                         * @var int
                         */
                        public $y = 0;

                        public function func1 (): bool {
                            if ($this->y !== 0) {
                                return true;
                            }
                            return false;
                        }

                        public function func2 (): int {
                            if ($this->y !== 0) {
                                return $this->y;
                            }
                            return 2;
                        }

                        public function __construct () {
                            $this->x = false;
                            if ($this->func1()) {
                                $this->y = $this->func2();
                            }
                            $this->func2();
                        }
                    }',
            ],
            'propertySetInProtectedMethodWithConstant' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            $this->foo();
                        }

                        protected function foo(): void {
                            $this->a = 5;
                        }
                    }

                    class B extends A {
                        const HELLO = "HELLO";

                        protected function foo() : void {
                            $this->a = 6;

                            echo self::HELLO;
                        }
                    }',
            ],
            'setPropertyInParentProtectedMethodExplicitCall' => [
                'code' => '<?php
                    abstract class A {
                        public function __construct() {
                            $this->overriddenByB();
                        }

                        protected function overriddenByB(): void {
                            // do nothing
                        }
                    }

                    class B extends A {
                        /** @var int */
                        private $foo;

                        /** @var int */
                        protected $bar;

                        public function __construct() {
                            parent::__construct();
                        }

                        protected final function overriddenByB(): void {
                            $this->foo = 1;
                            $this->bar = 1;
                        }
                    }',
            ],
            'setPropertyInParentProtectedMethodImplicitCall' => [
                'code' => '<?php
                    abstract class A {
                        public function __construct() {
                            $this->overriddenByB();
                        }

                        protected function overriddenByB(): void {
                            // do nothing
                        }
                    }

                    class B extends A {
                        /** @var int */
                        private $foo;

                        /** @var int */
                        protected $bar;

                        protected final function overriddenByB(): void {
                            $this->foo = 1;
                            $this->bar = 1;
                        }
                    }',
            ],
            'inheritedPropertySetInAProtectedMethodWhenTheChildHasAPrivateProperty' => [
                'code' => '<?php
                    class Base {
                        protected int $p;

                        public function __construct() {
                            $this->init();
                        }

                        protected function init(): void {
                            $this->p = 1;
                        }
                    }

                    final class WithPrivate extends Base {
                        private int $q;

                        public function __construct() {
                            parent::__construct();
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }

                    final class WithProtected extends Base {
                        protected int $q;

                        public function __construct() {
                            parent::__construct();
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }

                    class NotFinal extends Base {
                        private int $q;

                        public function __construct() {
                            parent::__construct();
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
            ],
            'ownPropertySetInAProtectedMethodNextToAPrivateProperty' => [
                'code' => '<?php
                    class A {
                        private int $q;
                        protected int $p;

                        public function __construct() {
                            $this->init();
                            $this->q = 1;
                        }

                        protected function init(): void {
                            $this->p = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
            ],
            'privatePropertySetInAPrivateMethodThatAProtectedMethodCallsFirst' => [
                'code' => '<?php
                    class A {
                        private int $q;
                        protected int $p;

                        public function __construct() {
                            $this->init();
                            $this->setQ();
                        }

                        protected function init(): void {
                            $this->setQ();
                            $this->p = 1;
                        }

                        private function setQ(): void {
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
            ],
            'privatePropertySetBeforeAProtectedMethodSetsItAgain' => [
                'code' => '<?php
                    class A {
                        private int $q;
                        protected int $p;

                        public function __construct() {
                            $this->q = 1;
                            $this->init();
                        }

                        protected function init(): void {
                            $this->q = 2;
                            $this->p = $this->q;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
            ],
            'privatePropertySetThroughAParentMethodThatAProtectedMethodCallsFirst' => [
                'code' => '<?php
                    abstract class Base {
                        protected int $p;

                        public function __construct() {
                            $this->init();
                        }

                        protected function init(): void {
                            $this->boot();
                            $this->p = 1;
                        }

                        protected function boot(): void {
                            $this->setQ();
                        }

                        abstract protected function setQ(): void;
                    }

                    class Child extends Base {
                        private int $q;

                        public function __construct() {
                            $this->init();
                            parent::boot();
                        }

                        protected function init(): void {
                            parent::boot();
                            $this->p = 1;
                        }

                        final protected function setQ(): void {
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
            ],
            'protectedMethodReadsAPrivatePropertyThatTheChildDeclaresToo' => [
                'code' => '<?php
                    abstract class Input {
                        protected int $p;

                        public function __construct() {
                            $this->bind();
                        }

                        public function bind(): void {
                            $this->p = 1;
                            $this->parse();
                        }

                        abstract protected function parse(): void;
                    }

                    class ArgvInput extends Input {
                        /** @var list<string> */
                        private array $tokens;

                        public function __construct() {
                            $this->tokens = ["a"];
                            parent::__construct();
                        }

                        protected function parse(): void {
                            echo count($this->tokens);
                        }
                    }

                    final class CompletionInput extends ArgvInput {
                        private ?string $tokens;

                        public function __construct() {
                            parent::__construct();
                            $this->tokens = null;
                        }

                        public function get(): ?string {
                            return $this->tokens;
                        }
                    }',
            ],
            'privatePropertyReadOnAChildThatDeclaresItToo' => [
                'code' => '<?php
                    class A {
                        private int $q = 1;

                        public static function read(B $b): int {
                            return $b->q;
                        }
                    }

                    final class B extends A {
                        private string $q = "";

                        public function get(): string {
                            return $this->q;
                        }
                    }',
            ],
            'setPropertyInParentWithPrivateConstructor' => [
                'code' => '<?php
                    namespace NS;

                    class Base
                    {
                        /**
                         * @var int
                         */
                        protected $a;

                        final private function __construct()
                        {
                            $this->setA();
                        }

                        private function setA() : void {
                            $this->a = 5;
                        }

                        public static function getInstance(): self { return new static; }
                    }

                    class Concrete extends Base {}',
            ],
            'preventCrashWhenCallingInternalMethodInPropertyInitialisationChecks' => [
                'code' => '<?php
                    class Foo extends \RuntimeException {
                        /** @var array */
                        protected $serializableTrace;

                        public function __construct() {
                            parent::__construct("hello", 0);
                            $this->serializableTrace = $this->getTrace();
                        }
                    }

                    class Bar extends Foo {}',
            ],
            'inferPropertyTypesForSimpleConstructors' => [
                'code' => '<?php
                    class A {
                        private $foo;
                        private $bar;

                        public function __construct(int $foot, string $bart) {
                            $this->foo = $foot;
                            $this->bar = $bart;
                        }

                        public function getFoo() : int {
                            return $this->foo;
                        }

                        public function getBar() : string {
                            return $this->bar;
                        }
                    }',
            ],
            'nullableDocblockTypedPropertyNoConstructor' => [
                'code' => '<?php
                    class A {
                        /** @var ?bool */
                        private $foo;
                    }',
            ],
            'nullableDocblockTypedPropertyEmptyConstructor' => [
                'code' => '<?php
                    class A {
                        /** @var ?bool */
                        private $foo;

                        public function __construct() {}
                    }',
            ],
            'nullableDocblockTypedPropertyUseBeforeInitialised' => [
                'code' => '<?php
                    class A {
                        /** @var ?bool */
                        private $foo;

                        public function __construct() {
                            echo $this->foo;
                        }
                    }',
            ],
            'dontAlterClosureParams' => [
                'code' => '<?php
                    class C {
                      /** @var array */
                      public $i;

                      public function __construct() {
                        $this->i = [
                          function (Exception $e): void {},
                          function (LogicException $e): void {},
                        ];
                      }
                    }',
            ],
            'inferSpreadParamType' => [
                'code' => '<?php
                    class Tag {}
                    class EntityTags {
                        private $tags;

                        /** @no-named-arguments */
                        public function __construct(Tag ...$tags) {
                            $this->tags = $tags;
                        }
                    }',
            ],
            'staticPropertyDefaultWithStaticType' => [
                'code' => '<?php
                    class Test {
                        /** @var array<int, static> */
                        private static $t1 = [];

                        /** @var array<int, static> */
                        private $t2 = [];
                    }',
            ],
            'propagateIgnoreNullableOnPropertyFetch' => [
                'code' => '<?php
                    class A {
                        public string $s = "hey";
                    }

                    /**
                     * @psalm-ignore-nullable-return
                     */
                    function foo() : ?A {
                        return rand(0, 1) ? new A : null;
                    }

                    function takesString(string $_s) : void {}

                    $foo = foo();

                    if ($foo->s !== null) {}
                    echo $foo->s ?? "bar";
                    takesString($foo->s);',
            ],
            'noMissingPropertyWhenArrayTypeProvided' => [
                'code' => '<?php

                    class Foo {
                        private $bar;

                        /** @psalm-param array{key: string} $bar */
                        public function __construct(array $bar) {
                            $this->bar = $bar;
                        }

                        public function bar(): void {
                            echo $this->bar["key"];
                        }
                    }',
            ],
            'rememberThisPropertyAsssignmentsInMethod' => [
                'code' => '<?php
                    class A {
                        public bool $foo = false;

                        public function bar() : void {
                            $this->foo = false;
                            $this->maybeChange();

                            if ($this->foo) {}
                        }

                        public function maybeChange() : void {
                            if (rand(0, 1)) {
                                $this->foo = true;
                            }
                        }
                    }',
            ],
            'testRemoveClauseAfterReassignment' => [
                'code' => '<?php
                    class Test {
                        /** @var ?bool */
                        private $foo;

                        public function run(): void {
                            $this->foo = false;
                            $this->bar();
                            if ($this->foo === true) {}
                        }

                        private function bar(): void {
                            if (mt_rand(0, 1)) {
                                $this->foo = true;
                            }
                        }
                    }',
            ],
            'allowIssetOnTypedProperty' => [
                'code' => '<?php
                    class A {
                        public string $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = "hello";
                            }

                            if (isset($this->a)) {
                                echo $this->a;
                                $this->a = "bello";
                            }

                            $this->a = "bar";
                        }
                    }',
            ],
            'allowGoodArrayPushOnArrayValue' => [
                'code' => '<?php
                    class MyClass {
                        /**
                         * @var int[]
                         */
                        private $prop = [];

                        /**
                         * @return void
                         */
                        public function foo() {
                            array_push($this->prop, 5);
                        }
                    }',
            ],
            'someConditionalCallToParentConstructor' => [
                'code' => '<?php
                    class GrandParentClassDoesNotDefine {
                        public function __construct() {}
                    }

                    class ParentClassDefinesVar extends GrandParentClassDoesNotDefine {
                        protected string $val;

                        public function __construct() {
                            $this->val = "hello";
                            if (rand(0, 1)) {
                                parent::__construct();
                            }
                        }
                    }

                    class ChildClass extends ParentClassDefinesVar {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
            ],
            'noConditionalCallToParentConstructor' => [
                'code' => '<?php
                    class GrandParentClassDoesNotDefine {
                        public function __construct() {}
                    }

                    class ParentClassDefinesVar extends GrandParentClassDoesNotDefine {
                        protected string $val;

                        public function __construct() {
                            $this->val = "hello";
                            parent::__construct();
                        }
                    }

                    class ChildClass extends ParentClassDefinesVar {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
            ],
            'closureCalledInTheConstructorWritingThisKeepsTheInitialisedProperties' => [
                'code' => '<?php
                    abstract class ParentClass {
                        protected int $p;

                        protected function __construct() {
                            $this->p = 1;
                        }
                    }

                    final class ChildClass extends ParentClass {
                        private int $c;

                        public function __construct(int $c) {
                            parent::__construct();
                            $this->c = 1;
                            (function () use ($c): void {
                                if ($c > 1) {
                                    $this->c = $c;
                                }
                            })();
                        }

                        public function sum(): int {
                            return $this->p + $this->c;
                        }
                    }',
            ],
            'childConstructorAssignsItsPropertyFirstThenCallsTheParentConstructor' => [
                'code' => '<?php
                    class ParentClass {
                        private int $p;
                        protected int $q;

                        public function __construct() {
                            $this->p = 1;
                            $this->q = 2;
                        }
                    }

                    final class ChildClass extends ParentClass {
                        private string $c;

                        public function __construct(string $c) {
                            $this->c = $c;
                            parent::__construct();
                        }
                    }',
            ],
            'allowByReferenceAssignmentToUninitializedNullableProperty' => [
                'code' => '<?php
                    class C {
                        private ?\Closure $onCancel;

                        public function __construct() {
                            $this->foo($this->onCancel);
                        }

                        /**
                         * @param mixed $onCancel
                         * @param-out \Closure $onCancel
                         */
                        public function foo(&$onCancel) : void {
                            $onCancel = function (): void {};
                        }
                    }',
            ],
            'uninitializedPropertyWithoutNativeTypeTakenByReference' => [
                'code' => '<?php
                    final class Matcher {
                        /** @var array<array-key, string> */
                        private $matches;
                        /** @var array<int, int> */
                        private $filled;
                        /** @var list<string> */
                        private $aliased;
                        /** @var list<string> */
                        private $item;
                        /** @var list<string> */
                        private $nullable;

                        public function __construct() {
                            self::fillNullable($this->nullable);
                            preg_match("/a/", "a", $this->matches);
                            $this->fill($this->filled);
                            $aliased = &$this->aliased;
                            $aliased = ["a"];
                            $items = [&$this->item];
                            $items[0] = ["a"];
                            echo count($this->matches) + count($this->filled) + count($this->aliased);
                        }

                        /**
                         * @param mixed $x
                         * @param-out array<int, int> $x
                         */
                        private function fill(&$x): void {
                            $x = [1 => 1];
                        }

                        public function count(): int {
                            return count($this->matches) + count($this->filled)
                                + count($this->aliased) + count($this->item) + count($this->nullable);
                        }

                        /** @param-out list<string> $x */
                        private static function fillNullable(?array &$x): void {
                            $x = ["a"];
                        }
                    }',
            ],
            'uninitializedPropertyGivenByReferenceToATemplateParameter' => [
                'code' => '<?php
                    final class Runner {
                        /** @var array<array-key, mixed> */
                        private $out;
                        /** @var list<string> */
                        private $filled;
                        /** @var list<string> */
                        private $nullable;

                        public function __construct() {
                            exec("ls", $this->out);
                            self::fill($this->filled);
                            self::fillNullable($this->nullable);
                        }

                        public function count(): int {
                            return count($this->out) + count($this->filled) + count($this->nullable);
                        }

                        /**
                         * @template T as mixed
                         * @param T $x
                         * @param-out list<string> $x
                         */
                        private static function fill(&$x): void {
                            $x = ["a"];
                        }

                        /**
                         * @template T
                         * @param T $x
                         * @param-out list<string> $x
                         */
                        private static function fillNullable(?array &$x): void {
                            $x = ["a"];
                        }
                    }',
            ],
            'uninitializedPropertyComparedToNullAndTakenByReference' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        private $a;
                        /** @var string */
                        private $b;
                        /** @var string */
                        private $c;
                        /** @var string */
                        private $d;
                        /** @var array<array-key, string> */
                        private $e;

                        public function __construct() {
                            $a = &$this->a;
                            if ($this->a === null) {
                                $a = "a";
                            }
                            $b = &$this->b;
                            if ($this->b === null) {
                                $this->b = "b";
                            }
                            if ($this->c === null) {
                                $c = &$this->c;
                                $c = "c";
                            }
                            if (is_null($this->d)) {
                                echo 1;
                            }
                            $d = &$this->d;
                            $d = "d";
                            if ($this->e === null) {
                                preg_match("/e/", "e", $this->e);
                            }
                            echo strlen($this->a . $b . $this->b . $this->c . $this->d) + count($this->e);
                        }
                    }',
            ],
            'referenceToAnUninitializedPropertyWithANullableNativeType' => [
                'code' => '<?php
                    final class A {
                        private ?string $name;

                        public function __construct() {
                            $name = &$this->name;
                            $name = "a";
                            echo strlen($this->name);
                        }

                        public function getName(): ?string {
                            return $this->name;
                        }
                    }',
            ],
            'dontCarryAssertionsOver' => [
                'code' => '<?php
                    class A
                    {
                        private string $network;

                        public function __construct(string $s)
                        {
                            $this->network = $s;
                            $this->firstCheck();
                            $this->secondCheck();
                        }

                        public function firstCheck(): void
                        {
                            if ($this->network === "x") {
                                return;
                            }
                        }

                        public function secondCheck(): void
                        {
                            if ($this->network === "x") {
                                return;
                            }
                        }
                    }',
            ],
            'useVariableAccessInStatic' => [
                'code' => '<?php
                    class A2 {
                        public static string $title = "foo";
                        public static string $label = "bar";
                    }

                    $model = new A2();
                    $message = $model::$title;
                    $message .= $model::$label;
                    echo $message;',
            ],
            'staticPropertyInFinalMethod' => [
                'code' => '<?php
                    abstract class Foo {
                        /** @var static */
                        protected Foo $foo;
                    }

                    final class Bar extends Foo {
                        public function __construct(Bar $bar) {
                            $this->foo = $bar;
                        }

                        public function baz(): Bar {
                            return $this->foo;
                        }
                    }',
            ],
            'aliasedFinalMethod' => [
                'code' => '<?php
                    trait A {
                        private int $prop;
                        public final function setProp(int $prop): void {
                            $this->prop = $prop;
                        }
                    }

                    class B {
                        use A {
                            setProp as setPropFinal;
                        }

                        public function __construct() {
                            $this->setPropFinal(1);
                        }
                    }',
            ],
            'aliasedAsFinalMethod' => [
                'code' => '<?php
                    trait A {
                        private int $prop;
                        public function setProp(int $prop): void {
                            $this->prop = $prop;
                        }
                    }

                    class B {
                        use A {
                            setProp as final setPropFinal;
                        }

                        public function __construct() {
                            $this->setPropFinal(1);
                        }
                    }',
            ],
            'staticPropertyAssertion' => [
                'code' => '<?php
                    class Foo {
                        /** @var int */
                        private static $transactionDepth;

                        function bar(): void {
                            if (self::$transactionDepth === 0) {
                            } else {
                                --self::$transactionDepth;

                                if (self::$transactionDepth === 0) {

                                }
                            }
                        }
                    }',
            ],
            'dontMemoizePropertyTypeAfterRootVarAssertion' => [
                'code' => '<?php
                    class A {
                        public string $i = "";
                    }

                    class B {
                        public int $i = 0;
                    }

                    /** @param A|B $o */
                    function takesAorB(object $o) : void {
                        echo $o->i;
                        if ($o instanceof A) {
                            echo strlen($o->i);
                        }
                    }',
            ],
            'unionPropertyType' => [
                'code' => '<?php
                    class A {
                        public string|int $i;

                        public function __construct() {
                            $this->i = 5;
                            $this->i = "hello";
                        }
                    }

                    $a = new A();

                    if ($a->i === 3) {}
                    if ($a->i === "foo") {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'setClassStringOfStatic' => [
                'code' => '<?php
                    class A {
                        public static array $stack = [];

                        public static function foo() : void {
                            $class = get_called_class();
                            $class::$stack[] = 1;
                        }
                    }',
            ],
            'staticPropertyFetchViaGetClass' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    function f(A $a): int {
                        $class = get_class($a);
                        return $class::$p;
                    }',
            ],
            'staticPropertyFetchViaGetClassOfUnion' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    final class B {
                        public static string $p = "b";
                    }

                    function f(A|B $a): int|string {
                        $class = get_class($a);
                        return $class::$p;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyFetchUnderALiteralName' => [
                'code' => '<?php
                    final class A {
                        public static int $foo = 1;
                        public static ?string $bar = null;
                    }

                    $name = "bar";
                    $foo = A::${"foo"};
                    $bar = A::$$name;
                    $bar_of_object = (new A())::$$name;',
                'assertions' => [
                    '$foo===' => 'int',
                    '$bar===' => 'null|string',
                    '$bar_of_object===' => 'null|string',
                ],
            ],
            'staticPropertyCheckedOrAssignedUnderALiteralName' => [
                'code' => '<?php
                    final class A {
                        public static ?DateTime $a = null;
                        /** @var list<DateTime>|null */
                        public static ?array $list = null;

                        public static function assigned(): DateTime {
                            $name = "a";
                            if (self::$$name === null) {
                                self::$$name = new DateTime();
                            }

                            return self::$$name;
                        }

                        public static function coalesced(): DateTime {
                            self::${"a"} ??= new DateTime();

                            return self::$a;
                        }

                        public static function checked(): string {
                            return self::${"a"} !== null ? self::$a->format("c") : "";
                        }

                        public static function isSet(): string {
                            return isset(self::${"a"}) ? self::${"a"}->format("c") : "";
                        }

                        /** @return non-empty-list<DateTime> */
                        public static function pushed(): array {
                            self::${"list"} = [];
                            self::${"list"}[] = new DateTime();

                            return self::$list;
                        }

                        public static function known(): string {
                            self::$a = null;
                            self::${"a"} = new DateTime();

                            return self::$a->format("c");
                        }

                        public static function assignedInALoop(): DateTime {
                            self::${"a"} = null;
                            for (;;) {
                                if (self::${"a"} !== null) {
                                    break;
                                }
                                self::${"a"} = self::find();
                            }

                            return self::${"a"};
                        }

                        public static function assignedInACondition(): string {
                            if (!self::${"a"} && (self::${"a"} = self::find()) && self::${"a"}->format("Y") > 2000) {
                                return self::${"a"}->format("c");
                            }

                            return "";
                        }

                        private static function find(): ?DateTime {
                            return rand(0, 1) ? new DateTime() : null;
                        }
                    }',
            ],
            'staticPropertyFetchAfterExtract' => [
                'code' => '<?php
                    final class A {
                        public static int $foo = 1;
                    }

                    /** @param array<string, mixed> $values */
                    function f(array $values): int {
                        extract($values);

                        return A::$foo;
                    }',
            ],
            'staticPropertyFetchViaClassStringOfUnknownClass' => [
                'code' => '<?php
                    /** @param class-string $class */
                    function f(string $class): mixed {
                        return $class::$p;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyAssignmentViaClassString' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    /** @param class-string<A> $class */
                    function f(string $class): void {
                        $class::$p = 2;
                    }',
            ],
            'staticPropertyAssignmentViaClassStringOfUnknownClass' => [
                'code' => '<?php
                    /** @param class-string $class */
                    function f(string $class): void {
                        $class::$p = 2;
                    }',
            ],
            'staticPropertyAssignedThroughAClassStringMayHoldTheValueInTheNamedClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    /** @param class-string<Base> $class */
                    function f(string $class): void {
                        Base::$p = null;
                        $class::$p = 1;
                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = 1|null */;
                    }',
            ],
            'staticPropertyAssignedThroughAnUnknownClassStringMayHoldTheValueInTheNamedClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    /** @param class-string $class */
                    function f(string $class): void {
                        Base::$p = null;
                        $class::$p = 1;
                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = 1|null */;
                    }',
            ],
            'staticPropertyAssignedThroughAnObjectMayHoldTheValueInTheNamedClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    function f(Base $object): void {
                        Base::$p = null;
                        $object::$p = 1;
                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = 1|null */;
                    }',
            ],
            'staticPropertyAssignedThroughAnObjectOfAChildClassMayHoldTheValueInTheParentClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    final class Child extends Base {}

                    final class Other {
                        public static ?int $p = null;
                    }

                    function f(Child $child): void {
                        Base::$p = null;
                        Other::$p = null;
                        $child::$p = 1;
                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = 1|null */;
                        $other = Other::$p;
                        /** @psalm-check-type-exact $other = null */;
                    }',
            ],
            'staticPropertyAssignedThroughAnObjectOfAParentClassMayBeTheOneAChildClassRedeclares' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    final class Child extends Base {
                        public static ?int $p = null;
                    }

                    function f(Base $object): void {
                        Child::$p = null;
                        $object::$p = 1;
                        $p = Child::$p;
                        /** @psalm-check-type-exact $p = 1|null */;
                    }',
            ],
            'staticPropertyAssignedThroughAPossiblyNullObjectIsKeptInAnotherClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    final class Other {
                        public static ?int $p = null;
                    }

                    function f(?Base $object): void {
                        Other::$p = null;
                        /** @psalm-suppress PossiblyNullPropertyFetch */
                        $object::$p = 1;
                        $other = Other::$p;
                        /** @psalm-check-type-exact $other = null */;
                    }',
            ],
            'staticPropertyAssignedThroughAnObjectOfSeveralClassesHoldsWhatEachOneConvertsItTo' => [
                'code' => '<?php
                    final class A {
                        public static float $p = 0.0;
                    }

                    final class B {
                        public static int $p = 0;
                    }

                    final class C {
                        public static string $p = "";
                    }

                    /** @param A|B|C $object */
                    function f(object $object): void {
                        A::$p = 0.5;
                        B::$p = 0;
                        C::$p = "c";
                        /** @psalm-suppress PossiblyInvalidPropertyAssignmentValue */
                        $object::$p = 1;
                        $a = A::$p;
                        /** @psalm-check-type-exact $a = 0.5|1.0 */;
                        $b = B::$p;
                        /** @psalm-check-type-exact $b = 0|1 */;
                        $c = C::$p;
                        /** @psalm-check-type-exact $c = "c" */;
                    }',
            ],
            'staticPropertyAssignedAValuePhpConvertsThroughAChildClassIsForgottenInTheParentClass' => [
                'code' => '<?php
                    class Base {
                        public static string $p = "";
                    }

                    final class Child extends Base {}

                    function f(): void {
                        Base::$p = "a";
                        /** @psalm-suppress InvalidPropertyAssignmentValue */
                        Child::$p = 1;
                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = string */;
                    }',
            ],
            'staticPropertyAssignedThroughAnUnknownClassStringNextToAPropertyOfAMissingClass' => [
                'code' => '<?php
                    /** @param class-string $class */
                    function f(string $class): void {
                        /** @psalm-suppress UndefinedClass */
                        if (Missing::$p === 1) {
                            $class::$p = 2;
                        }
                    }',
            ],
            'staticPropertyInitializedAsStaticIsSetAsSelf' => [
                'code' => '<?php
                    class A {
                        private static ?A $private = null;
                        protected static ?A $protected = null;
                        /** @var array<string, int>|null */
                        protected static ?array $map = null;

                        final public function __construct() {}

                        public static function viaStatic(): A {
                            if (self::$private === null) {
                                static::$private = new A();
                            }

                            return self::$private;
                        }

                        public static function viaSelf(): A {
                            if (!static::$protected) {
                                self::$protected = new A();
                            }

                            return static::$protected;
                        }

                        public static function countMap(): int {
                            if (self::$map === null) {
                                static::$map = ["a" => 1];
                            }

                            return count(self::$map);
                        }
                    }

                    class B extends A {}',
                'assertions' => [],
                'ignored_issues' => ['UnsafeStaticAccess'],
            ],
            'staticPropertyAssignedAsSelfInALoopIsReadAsStatic' => [
                'code' => '<?php
                    class A {
                        public static int $n = 0;
                        private static ?A $a = null;

                        final public function __construct() {}

                        public static function f(int $k): void {
                            static::$n = 0;

                            while ($k-- > 0) {
                                if (static::$n === 5) {
                                    echo "again";
                                }

                                self::$n = 5;
                            }
                        }

                        /** @param list<int> $list */
                        public static function g(array $list): void {
                            foreach ($list as $_) {
                                if (self::$a === null) {
                                    static::$a = new A();
                                }

                                self::$a->h();
                            }
                        }

                        public function h(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeStaticAccess'],
            ],
            'staticPropertyWrittenByAPartialApplicationMayKeepItsValue' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    final class Child extends Base {}

                    /** @param-out int $i */
                    function set(int $value, ?int &$i): void {
                        $i = $value;
                    }

                    function f(): void {
                        Base::$p = null;
                        $set = set(?, Child::$p);
                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = int|null */;
                        $set(1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'staticPropertyInitializedThroughTheParentClassIsSetInTheChildClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    final class Child extends Base {}

                    /** @param-out int $i */
                    function set(?int &$i): void {
                        $i = 1;
                    }

                    function assigned(): int {
                        if (Child::$p === null) {
                            Base::$p = 1;
                        }

                        return Child::$p;
                    }

                    function passedByReference(): int {
                        if (Child::$p === null) {
                            set(Base::$p);
                        }

                        return Child::$p;
                    }',
            ],
            'staticPropertyAssignedAsSelfMayNotBeTheOneOfStaticAGrandchildClassRedeclares' => [
                'code' => '<?php
                    class A {
                        public static ?string $p = null;

                        public static function f(): void {
                            static::$p = "a";
                            self::$p = null;
                            $p = static::$p;
                            /** @psalm-check-type-exact $p = "a"|null */;
                        }
                    }

                    class B extends A {}

                    final class C extends B {
                        public static ?string $p = null;
                    }',
            ],
            'staticPropertyAssignedThroughAnObjectOfATemplateTypeIntersectedWithItsClass' => [
                'code' => '<?php
                    class A {}

                    class B {
                        public static int $p = 1;
                    }

                    /**
                     * @template T of A
                     * @param T&B $o
                     */
                    function f($o): int {
                        $o::$p = 2;

                        return $o::$p;
                    }',
            ],
            'staticPropertyReboundThroughAChildClassLeavesWhatItReferenced' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    final class Child extends Base {}

                    function f(): int {
                        $first = 1;
                        Base::$p = &$first;
                        $second = null;
                        Child::$p = &$second;

                        return $first;
                    }',
            ],
            'staticPropertyAssignedThroughAChildClassWritesToWhatItReferences' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    final class Child extends Base {}

                    function f(): void {
                        $first = 1;
                        Base::$p = &$first;
                        Child::$p = null;
                        /** @psalm-check-type-exact $first = null */;
                    }',
            ],
            'staticPropertyPassedByReferenceThroughAnObjectMayHoldTheValueInTheNamedClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    /** @param-out int $i */
                    function set(?int &$i): void {
                        $i = 5;
                    }

                    function f(Base $object): void {
                        Base::$p = null;
                        set($object::$p);
                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = int|null */;
                    }',
            ],
            'itemOfAStaticPropertyAssignedThroughAnObjectMayBeInTheNamedClass' => [
                'code' => '<?php
                    class Base {
                        /** @var array<string, int> */
                        public static array $list = [];
                    }

                    function f(Base $object): int {
                        Base::$list = [];
                        $object::$list["b"] = 2;

                        if (isset(Base::$list["b"])) {
                            return 1;
                        }

                        return 0;
                    }',
            ],
            'staticPropertyEmptiedThroughAnObjectMayBeFilledByACall' => [
                'code' => '<?php
                    class Base {
                        /** @var list<string> */
                        public static array $list = [];
                    }

                    function fill(): void {
                        Base::$list[] = "a";
                    }

                    function f(Base $object): bool {
                        $object::$list = [];
                        fill();

                        return $object::$list === ["a"];
                    }',
            ],
            'staticPropertyAssignedThroughAnObjectIsForgottenInTheClausesOfTheNamedClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    function f(Base $object): void {
                        if (Base::$p === null) {
                            $object::$p = 1;

                            if (Base::$p !== null) {
                                echo "set";
                            }
                        }
                    }',
            ],
            'staticPropertyAssignedThroughSelfInABranchMayHoldTheValueAsStatic' => [
                'code' => '<?php
                    class A {
                        public static ?string $p = null;

                        public static function f(bool $b): void {
                            static::$p = "a";

                            if ($b) {
                                self::$p = null;
                            }

                            $p = static::$p;
                            /** @psalm-check-type-exact $p = "a"|null */;
                        }
                    }',
            ],
            'staticPropertyAssignedThroughAChildClassInABranchMayHoldTheValueInTheParentClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    final class Child extends Base {}

                    function f(bool $b): void {
                        Base::$p = 1;
                        $b && Child::$p = null;
                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = 1|null */;
                    }',
            ],
            'staticPropertyAssignedThroughAChildClassInALoopMayHoldTheValueInTheParentClass' => [
                'code' => '<?php
                    class Base {
                        public static int $p = 0;
                    }

                    final class Child extends Base {}

                    function f(): void {
                        Base::$p = 0;

                        while (Base::$p < 3) {
                            Child::$p = Child::$p + 1;
                        }
                    }',
            ],
            'mixedAssignedToAStaticPropertyThroughAnObjectInABranchIsForgottenInTheNamedClass' => [
                'code' => '<?php
                    class Base {
                        public static ?int $p = null;
                    }

                    /** @psalm-suppress MixedAssignment */
                    function f(Base $object, mixed $value, bool $b): void {
                        Base::$p = null;

                        if ($b) {
                            $object::$p = $value;
                        }

                        $p = Base::$p;
                        /** @psalm-check-type-exact $p = int|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyAssignmentViaAnObjectOfATemplateType' => [
                'code' => '<?php
                    class A {
                        public static int $p = 1;
                    }

                    /**
                     * @template T of A
                     * @param T $o
                     */
                    function f($o): void {
                        $o::$p = 2;
                    }',
            ],
            'staticPropertyFetchViaThis' => [
                'code' => '<?php
                    trait T {
                        public function fromTrait(): int {
                            return $this::$declared_in_user;
                        }
                    }

                    class Base {
                        public static int $public_prop = 1;
                        private static int $private_prop = 2;
                        protected static int $protected_prop = 3;

                        public function fromBase(): int {
                            return $this::$private_prop + $this::$protected_prop;
                        }
                    }

                    final class Child extends Base {
                        use T;

                        public static int $declared_in_user = 4;

                        public function fromChild(): int {
                            return $this::$public_prop + $this::$protected_prop;
                        }
                    }',
            ],
            'staticPropertyFetchViaObjectOfUnknownClass' => [
                'code' => '<?php
                    function f(object $o): void {
                        /** @psalm-suppress MixedAssignment */
                        $x = $o::$p;
                        echo gettype($x);
                    }',
            ],
            'staticPropertyFetchViaIntersectionOfObjects' => [
                'code' => '<?php
                    class A {
                        public static int $p = 1;
                    }

                    function narrowed(Countable $o): int {
                        if ($o instanceof A) {
                            return $o::$p;
                        }

                        return 0;
                    }

                    /** @param Countable&A $o */
                    function fromDocblock($o): int {
                        return $o::$p;
                    }',
            ],
            'staticPropertyAssignmentViaIntersectionOfObjects' => [
                'code' => '<?php
                    class A {
                        public static int $p = 1;
                    }

                    /** @param Countable&A $o */
                    function f($o): void {
                        $o::$p = 2;
                    }',
            ],
            'staticPropertyFetchViaStaticObject' => [
                'code' => '<?php
                    class A {
                        public static int $p = 1;

                        /** @psalm-suppress UnsafeInstantiation */
                        public function f(): int {
                            $a = new static();
                            return $a::$p;
                        }
                    }

                    final class B extends A {}

                    function g(B $b): int {
                        return $b::$p;
                    }',
            ],
            'promotedPublicPropertyWithDefault' => [
                'code' => '<?php
                    class A {
                        public function __construct(public int $foo = 5) {}
                    }

                    echo (new A)->foo;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPublicPropertyWithoutDefault' => [
                'code' => '<?php
                    class A {
                        public function __construct(public int $foo) {}
                    }

                    echo (new A(5))->foo;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedProtectedProperty' => [
                'code' => '<?php
                    class A {
                        public function __construct(protected int $foo) {}
                    }

                    class AChild extends A {
                        public function bar() : int {
                            return $this->foo;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'skipConstructor' => [
                'code' => '<?php
                    class A {
                        protected string $s;

                        public function __construct() {
                            $this->s = "hello";
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        public function __construct()
                        {
                            parent::__construct();

                            echo $this->s;
                        }
                    }',
            ],
            'getPropertyThatMayNotBeSet' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MissingConstructor
                     */
                    class A {
                        public string $bar;

                        public function getBar() : string {
                            /** @psalm-suppress RedundantPropertyInitializationCheck */
                            if (!isset($this->bar)) {
                                return "hello";
                            }

                            return $this->bar;
                        }

                        public function getBarAgain() : string {
                            /** @psalm-suppress RedundantPropertyInitializationCheck */
                            if (isset($this->bar)) {
                                return $this->bar;
                            }

                            return "hello";
                        }
                    }',
            ],
            'propertyInitializedWhereAMethodTheConstructorCallsFindsItNotSet' => [
                'code' => '<?php
                    final class Theme {
                        private bool $isBlock;

                        public function __construct() {
                            $this->load();

                            echo $this->isBlock ? "block" : "classic";
                        }

                        private function load(): bool {
                            if (!isset($this->isBlock)) {
                                $this->isBlock = is_dir(__DIR__);
                            }

                            return $this->isBlock;
                        }
                    }

                    final class ThemeWithCoalesce {
                        private bool $isBlock;

                        public function __construct() {
                            $this->load();

                            echo $this->isBlock ? "block" : "classic";
                        }

                        private function load(): bool {
                            return $this->isBlock ??= is_dir(__DIR__);
                        }
                    }

                    final class ThemeWithReturn {
                        private bool $isBlock;

                        public function __construct() {
                            $this->load();

                            echo $this->isBlock ? "block" : "classic";
                        }

                        private function load(): bool {
                            if (isset($this->isBlock)) {
                                return $this->isBlock;
                            }

                            return $this->isBlock = is_dir(__DIR__);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck'],
                'php_version' => '8.1',
            ],
            'propertyReadWhereAnIssetOnTheLeftOfAnAndHoldsIsInitialized' => [
                'code' => '<?php
                    final class Input {
                        public string $name = "a";
                    }

                    final class Runtime {
                        private Input $input;

                        public function __construct(bool $debug) {
                            if (isset($this->input) && $debug) {
                                echo $this->input->name;
                            }

                            $this->input = new Input();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyReadAfterAReturnWhereIssetIsFalseIsInitialized' => [
                'code' => '<?php
                    final class Input {
                        public string $name = "a";
                    }

                    final class AfterAReturn {
                        private Input $input;

                        public function __construct(bool $debug) {
                            if (!isset($this->input) || $debug) {
                                $this->input = new Input();

                                return;
                            }

                            echo $this->input->name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyThatIsNotEmptyIsInitialized' => [
                'code' => '<?php
                    final class A {
                        public string $p;

                        /** @param array<string, mixed> $args */
                        public function __construct(array $args) {
                            if (isset($args["p"]) && is_string($args["p"])) {
                                $this->p = $args["p"];
                            }

                            if (empty($this->p)) {
                                $this->p = "default";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyInitializedInEveryBranchOfAMethodTheConstructorCalls' => [
                'code' => '<?php
                    final class Or_ {
                        private bool $p;

                        public function __construct() {
                            $this->load();
                        }

                        private function load(): void {
                            isset($this->p) || $this->p = true;
                        }
                    }

                    final class NullableProperty {
                        private ?bool $p;

                        public function __construct() {
                            $this->load();
                        }

                        private function load(): void {
                            if (!isset($this->p)) {
                                $this->p = null;
                            }
                        }
                    }

                    final class AssignedInTheElse {
                        private bool $p;

                        public function __construct() {
                            $this->load();
                        }

                        private function load(): void {
                            if (isset($this->p)) {
                                echo "set";
                            } else {
                                $this->p = true;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantPropertyInitializationCheck'],
                'php_version' => '8.1',
            ],
            'issetOfUninitializedPropertyInConstructor' => [
                'code' => '<?php
                    class X {
                        private string $x;

                        /** @param string[] $a */
                        public function __construct(array $a) {
                            foreach ($a as $key => $val) {
                                if ($key === "x") {
                                    $this->x = $val;
                                }
                            }

                            $this->x ??= "";
                        }
                    }

                    class Y {
                        private string $y;

                        public function __construct() {
                            $this->y ??= "";
                        }
                    }

                    class Z {
                        private string $z;

                        public function __construct() {
                            if (!isset($this->z)) {
                                $this->z = "";
                            }
                        }
                    }',
            ],
            'propertyWithoutANativeTypeAndANullablePropertyTagReadInConstructor' => [
                'code' => '<?php
                    /** @property int|null $p */
                    final class A {
                        public $p;

                        public function __construct() {
                            if ($this->p === null) {
                                $this->p = 1;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPropertyType'],
            ],
            'propertyWithAPropertyTagOfAStubbedParentReadAfterItsConstructor' => [
                'code' => '<?php
                    final class Foo {
                        public int $z = 0;
                    }

                    /** @extends ReflectionClass<Foo> */
                    final class FooReflection extends ReflectionClass {
                        private int $k;

                        public function __construct(int $k) {
                            parent::__construct(Foo::class);
                            $this->k = $k;
                            $class = $this->name;
                            echo (new $class)->z;
                        }

                        public function getK(): int {
                            return $this->k;
                        }
                    }',
            ],
            'narrowedMagicPropertyReadInAClosure' => [
                'code' => '<?php
                    /** @property int|null $p */
                    final class A {
                        public function __get(string $name): ?int {
                            return $name === "p" ? 1 : null;
                        }

                        /** @return Closure(): ?int */
                        public function read(): Closure {
                            if ($this->p === null) {
                                return fn(): ?int => null;
                            }

                            return fn(): ?int => $this->p;
                        }
                    }',
            ],
            'propertyWithoutNativeTypeIsComparedToNullInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $a;

                        /** @var string */
                        protected $b;

                        /** @var string */
                        protected $c;

                        /** @var string */
                        protected $d;

                        public function __construct() {
                            if (null === $this->a) {
                                $this->a = "a";
                            }
                            if ($this->b !== null) {
                                echo strlen($this->b);
                            } else {
                                $this->b = "b";
                            }
                            $this->c = $this->c === null ? "c" : $this->c;
                            if (is_null($this->d)) {
                                $this->d = "d";
                            }
                            echo $this->a . $this->b . $this->c . $this->d;
                        }
                    }',
            ],
            'propertyWithoutTypeIsComparedToNullInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        protected $a;

                        protected $b;

                        public function __construct() {
                            if ($this->a !== null) {
                                var_dump($this->a);
                            }
                            $this->a = 1;

                            if (!is_null($this->b)) {
                                var_dump($this->b);
                            }
                            $this->b = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ForbiddenCode', 'MissingPropertyType'],
            ],
            'propertyWithANonAsciiNameIsComparedToNullInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $été;

                        public function __construct() {
                            if ($this->été === null) {
                                $this->été = "a";
                            }
                            echo $this->été;
                        }
                    }',
            ],
            'propertyADynamicNameMayHaveSetIsComparedToNullInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $a;

                        /** @param "a"|"b" $name */
                        public function __construct(string $name) {
                            $this->$name = "x";
                            if ($this->a === null) {
                                $this->a = "a";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedThisPropertyAssignment'],
            ],
            'propertyWithoutNativeTypeGetsAnItemInTheConstructorWhereItIsNull' => [
                'code' => '<?php
                    abstract class A {
                        /** @var array<string, int> */
                        protected $foo;

                        public function __construct() {
                            if ($this->foo === null) {
                                $this->foo["a"] = 1;
                            }
                            echo count($this->foo);
                        }
                    }',
            ],
            'iterableAndUntypedPropertiesGetAnItemInTheConstructorWhereTheyAreNull' => [
                'code' => '<?php
                    abstract class A {
                        /** @var iterable<string, int> */
                        protected $foo;

                        /** @var mixed */
                        protected $bar;

                        protected $baz;

                        public function __construct() {
                            if ($this->foo === null) {
                                $this->foo["a"] = 1;
                            }
                            if ($this->bar === null) {
                                $this->bar["a"] = 1;
                            }
                            if ($this->baz === null) {
                                $this->baz["a"] = 1;
                            }
                            echo json_encode([$this->foo, $this->bar, $this->baz]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPropertyType'],
            ],
            'propertyWithoutNativeTypeGetsANestedItemInTheConstructorWhereItIsNull' => [
                'code' => '<?php
                    abstract class A {
                        /** @var array<string, array<string, int>> */
                        protected $foo;

                        public function __construct() {
                            if ($this->foo === null) {
                                $this->foo["a"]["b"] = 1;
                            }
                            echo count($this->foo);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAssignment'],
            ],
            'propertyWithoutNativeTypeIsComparedToNullInAMethodTheConstructorCalls' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            if ($this->foo === null) {
                                $this->foo = "foo";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'propertyWithoutNativeTypeIsComparedToNullInATraitTheClassUses' => [
                'code' => '<?php
                    trait T {
                        private function init(): void {
                            if ($this->foo === null) {
                                $this->foo = "foo";
                            }
                        }
                    }

                    abstract class A {
                        use T;

                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'propertyWithoutNativeTypeIsNotNullAfterTheConstructorThrowsWhereItIs' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                            if ($this->foo === null) {
                                throw new Exception();
                            }
                            echo $this->foo;
                        }

                        abstract protected function init(): void;
                    }',
            ],
            'propertyWhoseTemplateAChildClassMakesNullableIsCopiedInTheConstructor' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {
                        /** @var T */
                        protected $foo;

                        /** @param T $foo */
                        public function __construct($foo) {
                            $this->foo = $foo;
                        }
                    }

                    /** @extends A<?ArrayObject<int, int>> */
                    abstract class B extends A {
                        public function __construct() {
                            $copy = $this->foo;
                            echo $copy === null ? 0 : $copy->count();
                        }
                    }',
            ],
            'propertyWithANativeTypeThatAMethodAssertsToBeNullIsSet' => [
                'code' => '<?php
                    abstract class A {
                        protected ?string $foo;

                        public function __construct() {
                            $this->init();
                            echo (string) $this->foo;
                        }

                        /** @psalm-assert null $this->foo */
                        abstract protected function init(): void;
                    }',
            ],
            'uninitializedPropertyWithANativeTypeIsNotNull' => [
                'code' => '<?php
                    final class A {
                        public string $foo;

                        /** @param ArrayAccess<string, string> $bag */
                        public function __construct(ArrayAccess $bag) {
                            echo strlen($this->foo);
                            echo strlen(string: $this->foo);
                            echo strlen(...[$this->foo]);
                            echo $bag[$this->foo];
                            $bag["x"] = $this->foo;
                            $this->foo = "foo";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UninitializedProperty'],
                'php_version' => '8.0',
            ],
            'uninitializedPropertyWithANativeTypeOfAParentOrATraitIsNotNull' => [
                'code' => '<?php
                    abstract class Base {
                        protected string $foo;
                    }

                    trait HasBar {
                        private string $bar;
                    }

                    final class A extends Base {
                        use HasBar;

                        public function __construct() {
                            echo strlen($this->foo);
                            echo strlen($this->bar);
                            $this->foo = "foo";
                            $this->bar = "bar";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UninitializedProperty'],
            ],
            'memoizePropertyAfterSetting' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {
                            /** @psalm-suppress UndefinedThisPropertyAssignment */
                            $this->b = "c";
                            echo strlen($this->b);
                        }
                    }',
            ],
            'noErrorForSplatArgs' => [
                'code' => '<?php
                    class Foo {
                        protected array $b;

                        protected function __construct(?string ...$bb) {
                            $this->b = $bb;
                        }
                    }

                    class Bar extends Foo {}',
            ],
            'noUndefinedPropertyIssueAfterSuppressingOnInterface' => [
                'code' => '<?php
                    interface I {}

                    function bar(I $i) : void {
                        /**
                         * @psalm-suppress NoInterfaceProperties
                         * @psalm-suppress MixedArgument
                         */
                        echo $i->foo;
                    }',
            ],
            'noRedundantCastWhenCheckingProperties' => [
                'code' => '<?php
                    class Foo
                    {
                        public array $map;

                        public function __construct()
                        {
                            $this->map = [];
                            $this->map["test"] = "test";

                            $this->useMap();
                        }

                        public function useMap(): void
                        {
                            $keys = array_keys($this->map);
                            $key = reset($keys);
                            echo (string) $key;
                        }
                    }',
            ],
            'ignoreUndefinedMethodOnUnion' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class NullObject {
                        /**
                         * @return null
                         */
                        public function __get(string $s) {
                            return null;
                        }
                    }

                    class User {
                        public string $name = "Dave";
                    }

                    function takesNullableUser(User|NullObject $user) : ?string {
                        $name = $user->name;

                        if ($name === null) {}

                        return $name;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dynamicPropertyFetch' => [
                'code' => '<?php
                    class Foo {
                        public int $a = 0;
                    }

                    function takesFoo(?Foo $foo, string $b) : void {
                        /** @psalm-suppress MixedArgument */
                        echo $foo->{$b} ?? null;
                    }',
            ],
            'nullCoalesceWithNullablePropertyAccess' => [
                'code' => '<?php
                    class Bar {
                        public ?string $a = null;
                    }

                    function takesBar(?Bar $bar) : string {
                        return $bar?->a ?? "default";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'possiblyNullOnFunctionCallCoalesced' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var int */
                        public $a = 0;
                    }

                    function accessOnVar(?Foo $bar, string $b) : void {
                        /** @psalm-suppress MixedArgument */
                        echo $bar->{$b} ?? null;
                    }',
            ],
            'dontMemoizeConditionalAssignment' => [
                'code' => '<?php
                    class A {}

                    class B {
                        protected ?A $a = null;

                        public function test(): void {
                            if (!$this->a) {
                                $this->mayBeSetA();
                            }
                            if ($this->a instanceof A) {
                            }
                        }

                        protected function mayBeSetA(): void {
                            if (mt_rand(0, 1)) {
                                $this->a = new A();
                            }
                        }
                    }',
            ],
            'allowDefaultForTemplatedProperty' => [
                'code' => '<?php
                    /**
                     * @template T as string|null
                     */
                    abstract class A {
                        /** @var list<T> */
                        public $foo = [];
                    }

                    /**
                     * @extends A<string>
                     */
                    class AChild extends A {
                        public $foo = ["hello"];
                    }',
            ],
            'allowBuiltinPropertyDocblock' => [
                'code' => '<?php
                    class FooException extends LogicException {
                        /** @var int */
                        protected $code = 404;
                    }',
            ],
            'dontMemoizeFinalMutationFreeInferredMethod' => [
                'code' => '<?php
                    final class ExecutionMode
                    {
                        private bool $isAutoCommitEnabled = true;

                        public function enableAutoCommit(): void
                        {
                            $this->isAutoCommitEnabled = true;
                        }

                        public function disableAutoCommit(): void
                        {
                            $this->isAutoCommitEnabled = false;
                        }

                        public function isAutoCommitEnabled(): bool
                        {
                            return $this->isAutoCommitEnabled;
                        }
                    }

                    $mode = new ExecutionMode();
                    $mode->disableAutoCommit();
                    assert($mode->isAutoCommitEnabled() === false);

                    $mode->enableAutoCommit();
                    assert($mode->isAutoCommitEnabled() === true);',
            ],
            'promotedInheritedPropertyWithDocblock' => [
                'code' => '<?php
                    abstract class A {
                        /** @var array */
                        public array $arr;
                    }

                    final class B extends A {
                        /** @param array $arr */
                        protected function __construct(public array $arr){}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeShortCircuit' => [
                'code' => '<?php
                    class Foo {
                        private ?self $nullableSelf = null;

                        public function __construct(private self $self) {}

                        public function doBar(): ?self
                        {
                            return $this->nullableSelf?->self->self;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyFetchIdenticalConstAssertsNotNull' => [
                'code' => '<?php
                    class Foo {
                        public ?string $source = null;
                    }

                    function test(?Foo $v): Foo {
                        if ("db20" === $v?->source) {
                            return $v;
                        }

                        return new Foo();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyFetchIdenticalConstReversedAssertsNotNull' => [
                'code' => '<?php
                    class Foo {
                        public ?string $source = null;
                    }

                    function test(?Foo $v): Foo {
                        if ($v?->source === "db20") {
                            return $v;
                        }

                        return new Foo();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'impossibleIntersection' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    /** @psalm-suppress MissingConstructor */
                    class Baz
                    {
                        private Foo&Bar $foobar;
                    }
                    ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intersectionPropertyAccess' => [
                'code' => '<?php

                    /** @property int $test1 */
                    class a {
                        public function __get(string $name)
                        {
                            return 0;
                        }
                    }

                    /** @var a&object{test2: "lmao"} */
                    $r = null;

                    $test1 = $r->test1;
                    $test2 = $r->test2;',
                'assertions' => [
                    '$test1===' => 'int',
                    '$test2===' => "'lmao'",
                ],
            ],
            'virtualPropertyWithGetHookIsNotSetInConstructor' => [
                'code' => '<?php
                    final class WithConstructor {
                        public int $prop { get => 5 * 40; }

                        public function __construct() {}
                    }

                    final class WithoutConstructor {
                        public int $prop { get => 5 * 40; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedPropertyReadInConstructor' => [
                'code' => '<?php
                    abstract class Counter {
                        abstract public int $initial { get; }

                        /** @var positive-int */
                        public int $step { get => 5; }

                        public int $value;

                        public function __construct() {
                            $this->value = $this->initial + $this->step;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedPropertyTestedInConstructor' => [
                'code' => '<?php
                    abstract class Counter {
                        abstract public int $initial { get; set; }

                        abstract public int $step { get; set; }

                        abstract public int $limit { get; }

                        public int $value;

                        public function __construct() {
                            if (!isset($this->initial)) {
                                $this->initial = 1;
                            }

                            $this->step ??= 1;
                            $this->value = $this->limit ?? 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedPropertyReadInMethodCalledByConstructor' => [
                'code' => '<?php
                    abstract class Counter {
                        abstract public int $initial { get; }

                        public int $value;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $this->value = $this->initial;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedPropertyOfAParentTraitOrInterfaceReadInConstructor' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public int $a { get; }
                    }

                    trait Computed {
                        abstract public int $b { get; }

                        public int $c { get => 3; }
                    }

                    interface HasD {
                        public int $d { get; }
                    }

                    abstract class Counter extends Base implements HasD {
                        use Computed;

                        public int $value;

                        public function __construct() {
                            $this->value = $this->a + $this->b + $this->c + $this->d;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'virtualPropertyWithGetAndSetHooksIsNotSetInConstructor' => [
                'code' => '<?php
                    final class MyLocale {
                        public string $languageCode;

                        public string $countryCode {
                            set (string $countryCode) {
                                $this->countryCode = strtoupper($countryCode);
                            }
                        }

                        public string $combinedCode {
                            get => sprintf("%s_%s", $this->languageCode, $this->countryCode);
                            set (string $value) {
                                $parts = explode("_", $value, 2);
                                $this->languageCode = $parts[0];
                                $this->countryCode = $parts[1] ?? "";
                            }
                        }

                        public function __construct(string $languageCode, string $countryCode) {
                            $this->languageCode = $languageCode;
                            $this->countryCode = $countryCode;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyReadOnlyInClosureOfItsHookIsVirtual' => [
                'code' => '<?php
                    final class A {
                        public int $prop { get => (fn(): int => $this->prop)(); }

                        public function __construct() {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'nullsafeFetchOnAnUnreadNonNullPropertyReceiverIsNotNullable' => [
                'code' => '<?php
                    final class Item { public bool $flag = true; }
                    final class Holder { public function __construct(public Item $item) {} }

                    /** @var Holder $h */
                    $h = null;
                    $_r = $h->item?->flag;',
                'assertions' => ['$_r===' => 'bool'],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'nullsafeMethodCallOnAnUnreadNonNullPropertyReceiverIsNotNullable' => [
                'code' => '<?php
                    final class Item { public function get(): bool { return true; } }
                    final class Holder { public function __construct(public Item $item) {} }

                    /** @var Holder $h */
                    $h = null;
                    $_r = $h->item?->get();',
                'assertions' => ['$_r===' => 'bool'],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchOnAnUnreadNonNullPropertyChainIsNotNullable' => [
                'code' => '<?php
                    final class Item { public bool $flag = true; }
                    final class B { public function __construct(public Item $item) {} }
                    final class A { public function __construct(public B $b) {} }

                    /** @var A $a */
                    $a = null;
                    $_r = $a->b->item?->flag;',
                'assertions' => ['$_r===' => 'bool'],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchOnAnUnreadNullablePropertyReceiverStaysNullable' => [
                'code' => '<?php
                    final class Item { public bool $flag = true; }
                    final class Holder { public function __construct(public ?Item $item) {} }

                    /** @var Holder $h */
                    $h = null;
                    $_r = $h->item?->flag;',
                'assertions' => ['$_r===' => 'bool|null'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCallOnAnUnreadPropertyOfANullableHolderStaysNullable' => [
                'code' => '<?php
                    final class Item { public function get(): bool { return true; } }
                    final class Holder { public function __construct(public Item $item) {} }

                    /** @var ?Holder $h */
                    $h = null;
                    $_h = $h;
                    $_r = $h->item?->get();',
                'assertions' => ['$_h===' => 'Holder|null', '$_r===' => 'bool|null'],
                'ignored_issues' => ['PossiblyNullPropertyFetch'],
                'php_version' => '8.0',
            ],
            'nullsafeDoubleChainOnAnUnreadNonNullPropertyReceiverIsNotNullable' => [
                'code' => '<?php
                    final class Sub { public bool $flag = true; }
                    final class Item { public function __construct(public Sub $sub) {} }
                    final class Holder { public function __construct(public Item $item) {} }

                    /** @var Holder $h */
                    $h = null;
                    $_r = $h->item?->sub?->flag;',
                'assertions' => ['$_r===' => 'bool'],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'nullsafeDoubleChainWithANullableInnerPropertyStaysNullable' => [
                'code' => '<?php
                    final class Sub { public bool $flag = true; }
                    final class Item { public function __construct(public ?Sub $sub) {} }
                    final class Holder { public function __construct(public Item $item) {} }

                    /** @var Holder $h */
                    $h = null;
                    $_r = $h->item?->sub?->flag;',
                'assertions' => ['$_r===' => 'bool|null'],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchOnAMagicPropertyReceiverIsNotNullable' => [
                'code' => '<?php
                    final class Item { public bool $flag = true; }

                    /** @property Item $item */
                    final class Holder {
                        public function __get(string $name): mixed {
                            return new Item();
                        }
                    }

                    /** @var Holder $h */
                    $h = null;
                    $_r = $h->item?->flag;',
                'assertions' => ['$_r===' => 'bool'],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull', 'DocblockTypeContradiction'],
                'php_version' => '8.0',
            ],
            'nullsafeFetchOfANonNullablePropertyChecksTheReceiver' => [
                'code' => '<?php
                    final class T {}

                    final class U {
                        public function __construct(public T $valueType) {}
                    }

                    final class N {
                        public ?U $unsealed = null;
                    }

                    function truthy(N $n): bool {
                        if ($n->unsealed?->valueType) {
                            return get_class($n->unsealed->valueType) === T::class;
                        }

                        return false;
                    }

                    function notNull(N $n): bool {
                        if ($n->unsealed?->valueType !== null) {
                            return get_class($n->unsealed->valueType) === T::class;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeFetchOfANonNullablePropertyOfATemplateReceiverChecksTheReceiver' => [
                'code' => '<?php
                    final class U {
                        public string $s = "";
                    }

                    /**
                     * @template T of U
                     * @param T|null $u
                     */
                    function check($u): bool {
                        if ($u?->s !== null) {
                            return strlen($u->s) > 0;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainNotNullNarrowsEveryReceiver' => [
                'code' => '<?php
                    final class B {
                        public ?string $value = null;
                    }

                    final class A {
                        public ?B $b = null;
                    }

                    final class Root {
                        public ?A $a = null;
                    }

                    function t(Root $r): void {
                        if ($r->a?->b?->value !== null) {
                            echo strlen($r->a->b->value);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainIdenticalToNullNarrowsEveryReceiverOutsideTheCheck' => [
                'code' => '<?php
                    final class B {
                        public ?string $value = null;
                    }

                    final class A {
                        public ?B $b = null;
                    }

                    final class Root {
                        public ?A $a = null;
                    }

                    function afterReturn(Root $r): void {
                        if ($r->a?->b?->value === null) {
                            return;
                        }

                        echo strlen($r->a->b->value);
                    }

                    function inElse(Root $r): void {
                        if ($r->a?->b?->value === null) {
                            echo 1;
                        } else {
                            echo strlen($r->a->b->value);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeFetchOfANonNullablePropertyIdenticalToNullChecksTheReceiver' => [
                'code' => '<?php
                    final class T {}

                    final class U {
                        public function __construct(public T $valueType) {}
                    }

                    final class N {
                        public ?U $unsealed = null;
                    }

                    function identical(N $n): bool {
                        if ($n->unsealed?->valueType === null) {
                            return false;
                        }

                        return get_class($n->unsealed->valueType) === T::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyNotNullNarrowsTheReceiver' => [
                'code' => '<?php
                    final class B { public ?string $value = null; }
                    final class A { public ?B $b = null; }
                    /** @var A $a */
                    $a = $_GET["a"];
                    if ($a->b?->value !== null) {
                        $x = $a->b->value;
                    } else {
                        $x = "";
                    }',
                'assertions' => [
                    '$x===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyNotNullNarrowsTheNullsafeFetch' => [
                'code' => '<?php
                    final class B { public ?string $value = null; }
                    final class A { public ?B $b = null; }
                    /** @var A $a */
                    $a = $_GET["a"];
                    if ($a->b?->value !== null) {
                        $x = $a->b?->value;
                    } else {
                        $x = "";
                    }',
                'assertions' => [
                    '$x===' => 'string',
                ],
                'ignored_issues' => ['TypeDoesNotContainNull', 'RedundantCondition'],
                'php_version' => '8.0',
            ],
            'nullsafePropertyTruthyNarrowsTheReceiver' => [
                'code' => '<?php
                    final class B { public ?string $value = null; }
                    final class A { public ?B $b = null; }
                    /** @var A $a */
                    $a = $_GET["a"];
                    if ($a->b?->value) {
                        $x = $a->b;
                    } else {
                        $x = new B();
                    }',
                'assertions' => [
                    '$x===' => 'B',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'nullsafePropertyStaysNullableOutsideTheCheck' => [
                'code' => '<?php
                    final class B { public ?string $value = null; }
                    final class A { public ?B $b = null; }
                    /** @var A $a */
                    $a = $_GET["a"];
                    if ($a->b?->value !== null) {
                        echo "set";
                    }
                    $x = $a->b?->value;',
                'assertions' => [
                    '$x===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorCallingAMethodReturningStaticInAFinalChild' => [
                'code' => '<?php
                    abstract class Base
                    {
                        protected stdClass $prop;

                        public function __construct(stdClass $prop) {
                            $this->prop = $prop;
                            $this->touch();
                        }

                        /** @return $this */
                        public function touch(): static
                        {
                            return $this;
                        }
                    }

                    final class Child extends Base
                    {
                    }',
            ],
            'setInFinalMethodOfAParentClass' => [
                'code' => '<?php
                    abstract class Event {
                        protected string $uniqueId;

                        final protected function generateUniqueId(): void {
                            $this->uniqueId = "test";
                        }
                    }

                    final class SomeEvent extends Event {
                        public function __construct(string $someValue) {
                            $this->generateUniqueId();
                        }
                    }',
            ],
            'setInPrivateTraitMethodByAParentConstructor' => [
                'code' => '<?php
                    trait CreatedAt {
                        protected DateTimeImmutable $createdAt;

                        private function onCreated(): void {
                            $this->createdAt = new DateTimeImmutable();
                        }
                    }

                    class Foo {
                        use CreatedAt;

                        public function __construct() {
                            $this->onCreated();
                        }
                    }

                    class Bar extends Foo {}',
            ],
            'setInFinalTraitMethodByAParentConstructor' => [
                'code' => '<?php
                    trait Tr {
                        protected int $a;

                        final protected function set(): void {
                            $this->a = 5;
                        }
                    }

                    class B {
                        use Tr;

                        protected function __construct() {
                            $this->set();
                        }
                    }

                    final class Cl extends B {}',
            ],
            'setByATraitMethodCalledByItsAliasWhileTheClassOverridesTheName' => [
                'code' => '<?php
                    trait T {
                        protected int $prop;

                        protected function init(): void {
                            $this->prop = 1;
                        }
                    }

                    class A {
                        use T { init as alias; }

                        protected function init(): void {}

                        public function __construct() {
                            $this->alias();
                        }
                    }',
            ],
            'aTypedPropertyThatNoConstructorSetsIsNotNullableAfterACoalesce' => [
                'code' => '<?php
                    final class Meta {
                        public string $name;
                    }

                    function e(Meta $m): int {
                        $label = $m->name ?? "default";
                        return strlen($m->name) + strlen($label);
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor', 'MissingConstructor'],
            ],
            'aTypedPropertyThatNoConstructorSetsIsNotNullableAfterAnIssetTernary' => [
                'code' => '<?php
                    final class Meta {
                        public string $name;
                    }

                    function f(Meta $m): int {
                        $x = isset($m->name) ? 1 : 0;
                        return strlen($m->name) + $x;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor', 'MissingConstructor'],
            ],
            'aTypedPropertyThatNoConstructorSetsIsNotNullableInATruthyCoalesce' => [
                'code' => '<?php
                    abstract class Gen {}

                    final class M2 {
                        public Gen $g;

                        public function set(Gen $g): void {
                            $this->g = $g;
                        }
                    }

                    function h(M2 $a, M2 $b): void {
                        if ($b->g ?? null) {
                            $a->set($b->g);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor', 'MissingConstructor'],
            ],
            'aTypedPropertyThatNoConstructorSetsHasItsTypeAfterACoalesce' => [
                'code' => '<?php
                    final class Meta {
                        public string $name;
                    }

                    $m = new Meta();
                    $label = $m->name ?? "default";
                    $name = $m->name;',
                'assertions' => [
                    '$label===' => 'string',
                    '$name===' => 'string',
                ],
                'ignored_issues' => ['PropertyNotSetInConstructor', 'MissingConstructor'],
            ],
            'emptyOnATypedPropertyThatNoConstructorSetsAllowsAnArrayAppend' => [
                'code' => '<?php
                    final class Builder {
                        public ?array $orders;
                    }

                    function append(Builder $q): void {
                        if (empty($q->orders)) {
                            $q->orders[] = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor', 'RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'issetOnATypedPropertyDoesNotMakeAFollowingReadPossiblyUndefined' => [
                'code' => '<?php
                    final class Book {
                        public string $name;
                    }

                    function viaVariable(Book $book): string {
                        $has = isset($book->name);

                        if ($has) {
                            return $book->name;
                        }

                        return "";
                    }

                    function viaAssignment(Book $book): string {
                        $set = isset($book->name);
                        $name = $book->name;

                        return $name;
                    }

                    function viaArgument(Book $book): int {
                        $set = isset($book->name);

                        return strlen($book->name);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor', 'UnusedVariable'],
                'php_version' => '8.0',
            ],
            'issetOnATypedPropertyAsTheLeftOfAndChecksWhetherItWasSet' => [
                'code' => '<?php
                    final class Book {
                        public string $name;
                    }

                    function hasName(Book $book): bool {
                        return isset($book->name) && $book->name !== "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '8.0',
            ],
            'issetOnATypedPropertyThatNoConstructorSetsChecksWhetherItWasSet' => [
                'code' => '<?php
                    final class Book {
                        public string $name;

                        public function __construct() {
                        }
                    }

                    function title(Book $book): string {
                        return $book->name ?? "untitled";
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor'],
                'php_version' => '8.0',
            ],
            'inheritedConstructorSuppressPropertyNotSetInConstructor' => [
                'code' => '<?php
                    class A {
                        public function __construct() {}
                    }

                    class B extends A {
                        public string $name;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor'],
            ],
            'issetOnATypedPropertyOfAClassWithoutAConstructorChecksWhetherItWasSet' => [
                'code' => '<?php
                    final class Book {
                        public string $name;
                    }

                    function title(Book $book): string {
                        return $book->name ?? throw new \\Exception("Give the book a name first");
                    }

                    function hasName(Book $book): bool {
                        return isset($book->name);
                    }

                    function describe(Book $book): string {
                        if (!isset($book->name)) {
                            return "nameless";
                        }

                        return $book->name;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '8.0',
            ],
            'issetOnATypedPropertyOfAUnionOrATemplateChecksWhetherItWasSet' => [
                'code' => '<?php
                    final class Book {
                        public string $name;
                    }

                    final class Film {
                        public string $name = "";
                    }

                    function title(Book|Film $work): string {
                        return $work->name ?? "untitled";
                    }

                    /**
                     * @template T of Book
                     * @param T $book
                     */
                    function hasName(Book $book): bool {
                        return isset($book->name) ? true : false;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '8.0',
            ],
            'optionalObjectShapePropertyAssignedToAVariableIsNotPossiblyUndefined' => [
                'code' => '<?php
                    /** @param object{p?: bool} $o */
                    function f(object $o): void {
                        $x = $o->p;
                        echo $x;
                    }',
            ],
            'objectShapePropertyReadAfterAssignmentHasTheAssignedType' => [
                'code' => '<?php
                    /** @return object{p: bool, q?: bool, s: string} */
                    function make(): object {
                        return (object) ["p" => false, "s" => ""];
                    }

                    $o = make();
                    $o->p = true;
                    $p = $o->p;
                    $o->q = false;
                    $q = $o->q;
                    $o->s .= "x";
                    $s = $o->s;',
                'assertions' => [
                    '$p===' => 'true',
                    '$q===' => 'false',
                    '$s===' => 'non-falsy-string',
                ],
            ],
            'objectShapeOrStdClassPropertyReadAfterAssignmentHasTheAssignedType' => [
                'code' => '<?php
                    /** @return object{p: int}|stdClass */
                    function make(): object {
                        return new stdClass();
                    }

                    $o = make();
                    $o->p = 1;
                    $p = $o->p;',
                'assertions' => [
                    '$p===' => '1',
                ],
            ],
            'castObjectPropertyMissingFromItsShapeReadAfterAssignmentHasTheAssignedType' => [
                'code' => '<?php
                    $o = (object) ["p" => 1];
                    $o->q = "a";
                    $q = $o->q;
                    $o->f = static fn(): int => 1;
                    $f = $o->f;',
                'assertions' => [
                    '$q===' => '\'a\'',
                    '$f===' => 'Closure[pure]():1',
                ],
            ],
            'stdClassObjectShapeParamPropertyMissingFromItsShapeReadAfterAssignmentHasTheAssignedType' => [
                'code' => '<?php
                    /** @param object{p: int}&stdClass $o */
                    function f(object $o): void {
                        $o->q = "a";
                        $q = $o->q;
                        /** @psalm-check-type-exact $q = \'a\' */
                    }',
            ],
            'unsetPropertyOfACastObjectIsMarkedUnsetInItsShape' => [
                'code' => '<?php
                    function f(): void {
                        $s = (object) ["a" => "v", "b" => 1];
                        unset($s->a);
                        /** @psalm-check-type-exact $s = object{a?: never, b: 1}&stdClass */
                        $a = $s->a;
                        /** @psalm-check-type-exact $a = null */
                        unset($s->b);
                        /** @psalm-check-type-exact $s = object{a?: never, b?: never}&stdClass */
                    }',
            ],
            'unsetPropertyOfAnObjectShapeParamIsMarkedUnsetInItsShape' => [
                'code' => '<?php
                    /**
                     * @param object{a: int, b: string}|stdClass $o
                     */
                    function f(object $o): void {
                        unset($o->a);
                        /** @psalm-check-type-exact $o = object{a?: never, b: string}|stdClass */
                    }

                    /** @var stdClass&object{a: int, b: string} $p */
                    $p = new stdClass();
                    unset($p->a);
                    $p_without_a = $p;
                    unset($p->b);',
                'assertions' => [
                    '$p_without_a===' => 'stdClass&object{a?:never, b:string}',
                    '$p===' => 'stdClass&object{a?:never, b?:never}',
                ],
            ],
            'unsetPropertyNamedByALiteralIsMarkedUnsetInTheShape' => [
                'code' => '<?php
                    function f(): void {
                        $s = (object) ["a" => 1, "b" => 2, "c" => 3];
                        $name = "a";
                        unset($s->{$name});
                        unset($s->{"b"});
                        /** @psalm-check-type-exact $s = object{a?: never, b?: never, c: 3}&stdClass */
                    }',
            ],
            'propertyAssignedAgainAfterItsUnsetKeepsTheAssignedType' => [
                'code' => '<?php
                    /**
                     * @param object{a: int, b: string} $o
                     * @param object{a: int} $p
                     */
                    function f(object $o, object $p): void {
                        unset($o->a);
                        $o->a = 42;
                        /** @psalm-check-type-exact $o->a = 42 */
                        unset($p->a);
                        $p->a = 43;
                        /** @psalm-check-type-exact $p->a = 43 */
                    }',
            ],
            'objectShapeOfAPropertyAssignedAgainAfterItsUnsetHoldsTheAssignedType' => [
                'code' => '<?php
                    /** @param object{a: int, b: string} $o */
                    function f(object $o): void {
                        unset($o->a);
                        $o->a = 42;
                        /** @psalm-check-type-exact $o = object{a: 42, b: string} */
                        g($o);
                        unset($o->a);
                        /** @psalm-check-type-exact $o = object{a?: never, b: string} */
                    }

                    /** @param object{a: int, b: string} $o */
                    function g(object $o): void {}',
            ],
            'objectShapeOfAPropertyACallWritesAfterItsUnsetHoldsAnyValue' => [
                'code' => '<?php
                    final class A {}

                    /** @param object{a: int, b: string} $o */
                    function f(object $o): void {
                        unset($o->a);
                        w($o);
                        /** @psalm-check-type-exact $o = object{a: mixed, b: string} */
                    }

                    /** @param A&object{a: int, b: string} $o */
                    function g(object $o): void {
                        unset($o->a);
                        w($o);
                        /** @psalm-check-type-exact $o = A&object{a: mixed, b: string} */
                    }

                    function w(object $o): void {
                        $o->a = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedPropertyFetch'],
            ],
            'objectShapeOfAPropertyWrittenAfterAConditionalUnsetHoldsTheWrittenType' => [
                'code' => '<?php
                    /** @param object{a: int, b: string} $o */
                    function f(object $o, bool $c): void {
                        if ($c) {
                            unset($o->a);
                        }
                        $o->a = 42;
                        /** @psalm-check-type-exact $o = object{a: 42, b: string} */
                        takesShape($o);
                    }

                    /** @param object{a: int, b: string} $o */
                    function inALoop(object $o, int $n): void {
                        for ($i = 0; $i < $n; $i++) {
                            unset($o->a);
                        }
                        $o->a = 42;
                        takesShape($o);
                    }

                    /** @param object{a: int, b: string} $o */
                    function writtenInABranchFirst(object $o, bool $c): void {
                        unset($o->a);
                        if ($c) {
                            $o->a = 1;
                        }
                        $o->a = 42;
                        takesShape($o);
                    }

                    /** @param object{a?: int, b: string} $o */
                    function declaredOptional(object $o): void {
                        $o->a = 42;
                        takesShape($o);
                    }

                    /** @param object{a: int, b: string} $o */
                    function byACall(object $o, bool $c): void {
                        if ($c) {
                            unset($o->a);
                        }
                        w($o);
                        /** @psalm-check-type-exact $o = object{a?: int, b: string} */
                    }

                    function w(object $o): void {
                        $o->a = 1;
                    }

                    /** @param object{a: int, b: string} $o */
                    function takesShape(object $o): void {}',
                'assertions' => [],
                'ignored_issues' => ['UndefinedPropertyFetch'],
            ],
            'objectShapeOfAPropertyThatMayBeUnsetKeepsItsTypeAfterACallThatMayWriteIt' => [
                'code' => '<?php
                    /** @param object{a?: int, b: string} $o */
                    function takesOptional(object $o): void {
                        echo $o->b;
                    }

                    function fill(object $o): void {
                        $o->a = 5;
                    }

                    /** @param object{a?: int, b: string} $o */
                    function f(object $o): void {
                        fill($o);
                        takesOptional($o);
                    }

                    /** @param object{a?: int, b: string} $o */
                    function g(object $o): int {
                        fill($o);
                        $x = $o->a;
                        /** @psalm-check-type-exact $x = int|null */;
                        return $x ?? 0;
                    }

                    /**
                     * @param object{a?: int, b: string} $o
                     * @return object{a?: int, b: string}
                     */
                    function h(object $o): object {
                        fill($o);
                        return $o;
                    }',
            ],
            'shapeOfADeclaredPropertyAssignedAgainAfterItsUnsetHoldsTheAssignedType' => [
                'code' => '<?php
                    final class Foo {
                        public int $a = 1;
                        public ?string $b = null;
                    }

                    /** @param Foo&object{a: int, b: string} $f */
                    function g(Foo $f): void {
                        unset($f->b);
                        $f->b = "again";
                        /** @psalm-check-type-exact $f = Foo&object{a: int, b: \'again\'} */
                        takesFooShape($f);
                    }

                    /** @param Foo&object{a: int, b: string} $f */
                    function inABranch(Foo $f, bool $c): string {
                        unset($f->b);
                        if ($c) {
                            $f->b = "again";
                        }
                        $b = $f->b;
                        /** @psalm-check-type-exact $b = \'again\'|null */
                        return $b ?? "";
                    }

                    /** @param Foo&object{a: int, b: string} $f */
                    function takesFooShape(Foo $f): void {}',
            ],
            'unsetPropertyOfAnObjectShapeInABranchIsCombined' => [
                'code' => '<?php
                    /** @param object{a: int, b: string} $o */
                    function f(object $o, bool $c): void {
                        $o->b = "x";
                        if ($c) {
                            unset($o->a);
                        }
                        /** @psalm-check-type-exact $o = object{a?: int, b: string} */
                        /** @psalm-check-type-exact $o->b = \'x\' */
                    }',
            ],
            'castObjectPropertyAssignedBeforeABranchWritingAnotherOfItsPropertiesKeepsItsType' => [
                'code' => '<?php
                    function w(stdClass $o): void {
                        $o->vars = 1;
                    }

                    function f(bool $b): int {
                        $o = (object) ["p" => null, "vars" => 0];
                        $o->p = 1;
                        if ($b) {
                            w($o);
                        }
                        return $o->p;
                    }',
            ],
            'castObjectPropertyAssignedInABranchWritingAnotherOfItsPropertiesIsCombined' => [
                'code' => '<?php
                    function w(stdClass $o): void {
                        $o->vars = 1;
                    }

                    function f(bool $b): void {
                        $o = (object) ["p" => null, "vars" => 0];
                        $o->p = 1;
                        if ($b) {
                            $o->p = "a";
                            w($o);
                        }
                        $p = $o->p;
                        /** @psalm-check-type-exact $p = \'a\'|1 */
                    }',
            ],
            'propertyHoldingAClosureThatCapturesItsObjectKeepsItsTypeAfterACallItIsPassedTo' => [
                'code' => '<?php
                    function f(string $s): void {
                        $o = new stdClass();
                        $o->cb = static function (array $m) use ($o): string {
                            return (string) $m[0];
                        };
                        preg_replace_callback("#x#", $o->cb, $s);
                        $cb = $o->cb;
                        /** @psalm-check-type-exact $cb = pure-Closure(array<array-key, mixed>):string */
                    }',
            ],
            'objectShapePropertyMissingFromTheShapeReadAfterAssignmentIsMixed' => [
                'code' => '<?php
                    /** @param object{p: int} $o */
                    function f(object $o): void {
                        $o->q = "a";
                        $q = $o->q;
                        /** @psalm-check-type-exact $q = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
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
            'propertyInitialisedByAMethodCalledInAConditionInFinallyOfConstructorThatReturns' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            try {
                                return;
                            } finally {
                                if (rand(0, 1)) {
                                    $this->setUp();
                                }
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        #[Override]
                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'propertyNotInitialisedByTheMethodCalledInFinallyOfConstructorThatReturns' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            try {
                                return;
                            } finally {
                                $this->other();
                            }
                        }

                        protected function other(): void {}
                    }

                    final class Plain extends Command {
                        public string $result;

                        public function setUp(): void {
                            $this->result = "set";
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'propertyNotInitialisedThroughACallableArrayOfAnotherObject' => [
                'code' => '<?php
                    final class A {
                        private int $prop;

                        public function __construct(self $other, int $prop) {
                            call_user_func([$other, "init"], $prop);
                        }

                        private function init(int $prop): void {
                            $this->prop = $prop;
                        }

                        public function get(): int {
                            return $this->prop;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'propertyReadInTheArgumentsOfACallableArrayOfThisBeforeItsMethodInitialisesIt' => [
                'code' => '<?php
                    final class A {
                        private int $prop;

                        public function __construct() {
                            call_user_func([$this, "init"], $this->prop);
                        }

                        private function init(int $prop): void {
                            $this->prop = $prop;
                        }

                        public function get(): int {
                            return $this->prop;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'initializationCheckInAMethodCalledAfterTheConstructor' => [
                'code' => '<?php
                    final class Some {
                        private string $locale;

                        public function __construct(string $locale) {
                            $this->locale = $locale;
                        }

                        public function reset(): void {
                            if (!isset($this->locale)) {
                                $this->locale = "";
                            }
                        }
                    }',
                'error_message' => 'RedundantPropertyInitializationCheck',
            ],
            'initializationCheckOfAPropertyWithAPropertyTagInAMethodCalledAfterTheConstructor' => [
                'code' => '<?php
                    /** @property string $locale */
                    final class Some {
                        private string $locale;

                        public function __construct(string $locale) {
                            $this->locale = $locale;
                        }

                        public function reset(): void {
                            if (!isset($this->locale)) {
                                $this->locale = "";
                            }
                        }
                    }',
                'error_message' => 'RedundantPropertyInitializationCheck',
            ],
            'issetOfAStaticPropertyOnAPossiblyNullObjectIsPossiblyNull' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    function f(?K $x): void {
                        if (isset($x::$k)) {
                            echo "set";
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'issetOfAStaticPropertyOnAPossiblyNullTemplateIsPossiblyNull' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    /**
                     * @template T of ?K
                     * @param T $x
                     */
                    function f($x): void {
                        if (isset($x::$k)) {
                            echo "set";
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:35',
            ],
            'staticPropertyFetchOnAPossiblyNullObjectIsPossiblyNull' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    function f(?K $x): int {
                        return $x::$k;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Cannot get property on possibly null variable $x of type K|null',
                'error_levels' => ['MixedReturnStatement', 'MixedInferredReturnType'],
                'php_version' => '8.2',
            ],
            'staticPropertyFetchOnNullNamesTheExpression' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    function f(null $x): int {
                        return $x::$k;
                    }',
                'error_message' => 'NullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Cannot get property on null variable $x',
                'error_levels' => ['MixedReturnStatement', 'MixedInferredReturnType'],
                'php_version' => '8.2',
            ],
            'staticPropertyFetchOnMixedNamesTheVariable' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    function f(mixed $x): int {
                        return $x::$k;
                    }',
                'error_message' => 'MixedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Cannot fetch property on mixed var $x',
                'error_levels' => ['MixedReturnStatement', 'MixedInferredReturnType'],
                'php_version' => '8.2',
            ],
            'staticPropertyFetchOnAnIntNamesTheVariable' => [
                'code' => '<?php
                    final class K {
                        public static int $k = 1;
                    }

                    function f(int $x): int {
                        return $x::$k;
                    }',
                'error_message' => 'InvalidPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Cannot fetch property on non-object $x of type int',
                'error_levels' => ['MixedReturnStatement', 'MixedInferredReturnType'],
                'php_version' => '8.2',
            ],
            'daysOfDateIntervalAreNotWritable' => [
                'code' => '<?php
                    function f(DateInterval $o): void {
                        $o->days = 3;
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - DateInterval::$days is marked readonly',
            ],
            'undefinedPropertyIsNotWritableOnDateInterval' => [
                'code' => '<?php
                    function f(DateInterval $o): void {
                        $o->undefinedProperty = 1;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Instance property DateInterval::$undefinedProperty is not defined',
            ],
            'undefinedPropertyIsNotWritableOnDOMDocument' => [
                'code' => '<?php
                    function f(DOMDocument $o): void {
                        $o->undefinedProperty = 1;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Instance property DOMDocument::$undefinedProperty is not defined',
            ],
            'undefinedPropertyIsNotWritableOnDOMNode' => [
                'code' => '<?php
                    function f(DOMNode $o): void {
                        $o->undefinedProperty = 1;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Instance property DOMNode::$undefinedProperty is not defined',
            ],
            'undefinedPropertyIsNotWritableOnDOMElement' => [
                'code' => '<?php
                    function f(DOMElement $o): void {
                        $o->undefinedProperty = 1;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Instance property DOMElement::$undefinedProperty is not defined',
            ],
            'initializationCheckInAMethodNamedUnserializeOfAClassThatIsNotSerializable' => [
                'code' => '<?php
                    final class Cache {
                        private array $items;

                        public function __construct() {
                            $this->items = [];
                        }

                        public function unserialize(string $s): void {
                            if (!isset($this->items)) {
                                $this->items = [];
                            }
                        }
                    }',
                'error_message' => 'RedundantPropertyInitializationCheck',
            ],
            'initializationCheckInClone' => [
                'code' => '<?php
                    final class Some {
                        private string $locale;

                        public function __construct(string $locale) {
                            $this->locale = $locale;
                        }

                        public function __clone() {
                            if (!isset($this->locale)) {
                                $this->locale = "";
                            }
                        }
                    }',
                'error_message' => 'RedundantPropertyInitializationCheck',
            ],
            'propertyOfAnArgumentWrittenThroughACycleOfCallsResolvedFromAnotherMemberFirst' => [
                'code' => '<?php
                    final class Obj {
                        public ?int $p = null;
                    }

                    function test(): int {
                        f();
                        $o = new Obj();
                        $o->p = 5;
                        g($o);

                        return $o->p;
                    }

                    function f(?Obj $a = null): void {
                        if ($a) {
                            g($a);
                            h($a);
                        }
                    }

                    function g(Obj $a): void {
                        f($a);
                    }

                    function h(Obj $a): void {
                        $a->p = null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'propertyOfAVariableAClosureCapturesWrittenThroughACycleOfCalls' => [
                'code' => '<?php
                    final class Obj {
                        public ?int $p = null;
                    }

                    function test(): int {
                        f();
                        $o = new Obj();
                        $o->p = 5;
                        $c = function () use ($o): void {
                            g($o);
                        };
                        $c();

                        return $o->p;
                    }

                    function f(?Obj $a = null): void {
                        if ($a) {
                            g($a);
                            h($a);
                        }
                    }

                    function g(Obj $a): void {
                        f($a);
                    }

                    function h(Obj $a): void {
                        $a->p = null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'propertyOfAnArgumentWrittenThroughACycleOfCallsThatPassesItAsAnotherParam' => [
                'code' => '<?php
                    final class Obj {
                        public ?int $p = null;
                    }

                    function test(): int {
                        $o = new Obj();
                        $o->p = 5;
                        f($o, new Obj(), true);

                        return $o->p;
                    }

                    function f(Obj $a, Obj $b, bool $c): void {
                        if ($c) {
                            g($a);
                        }
                        k($b);
                    }

                    function g(Obj $x): void {
                        f(new Obj(), $x, false);
                    }

                    function k(Obj $a): void {
                        $a->p = null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'intersectionOfClassConstantsWithNoCommonValueAsAPropertyType' => [
                'code' => '<?php
                    namespace App;

                    final class Flags {
                        const A = 1;
                        const B = 2;

                        /** @var self::A&self::B */
                        public int $flag = 1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34 - No value has all the types of the intersection',
            ],
            'closureCalledInTheConstructorWritingThisDoesNotInitialiseTheOtherProperties' => [
                'code' => '<?php
                    abstract class ParentClass {
                        protected int $p;

                        protected function __construct() {
                            $this->p = 1;
                        }
                    }

                    final class ChildClass extends ParentClass {
                        private int $c;
                        private int $d;

                        public function __construct() {
                            parent::__construct();
                            $this->c = 1;
                            (function (): void {
                                $this->c = 2;
                            })();
                        }

                        public function sum(): int {
                            return $this->p + $this->c + $this->d;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:37 - Property ChildClass::$d is not defined in constructor',
            ],
            'propertyAPrivateMethodSetsReadInAnArgumentOfTheCall' => [
                'code' => '<?php
                    final class A {
                        public string $p;

                        public function __construct() {
                            $this->init($this->p);
                        }

                        private function init(string $p): void {
                            $this->p = $p;
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41',
                'error_levels' => [],
            ],
            'uninitializedPropertyReadByALiteralName' => [
                'code' => '<?php
                    final class A {
                        public string $p;

                        public function __construct() {
                            echo $this->{"p"};
                            $this->p = "";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'uninitializedPropertyWithAPropertyTagReadInConstructor' => [
                'code' => '<?php
                    /** @property-read string $p */
                    final class A {
                        public string $p;

                        public function __construct() {
                            echo $this->p;
                            $this->p = "";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'propertyAMethodSetsReadInANestedArgumentOfTheCall' => [
                'code' => '<?php
                    final class A {
                        public string $p;

                        public function __construct() {
                            $this->init(strtoupper($this->p) . "x");
                        }

                        private function init(string $p): void {
                            $this->p = $p;
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:52',
                'error_levels' => [],
            ],
            'propertyAMethodSetsReadInTheArgumentOfACallBeforeItIsCalled' => [
                'code' => '<?php
                    final class A {
                        public string $p;
                        public string $q;

                        public function __construct() {
                            $this->setP("a");
                            $this->setQ($this->q);
                        }

                        private function setP(string $p): void {
                            $this->p = $p;
                        }

                        private function setQ(string $q): void {
                            $this->q = $q;
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41',
                'error_levels' => [],
            ],
            'readOfAnUninitializedPropertyAssignedToAnotherInTheConstructorIsReported' => [
                'code' => '<?php
                    final class A {
                        private string $a;
                        private string $b;

                        public function __construct() {
                            $this->a = $this->b;
                            echo $this->a;
                            $this->b = "x";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:40 - Cannot use uninitialized property $this->b',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertySetToItsOwnValueOrANullableParamInAMethodTheConstructorCallsIsNotSet' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        private $message;

                        public function __construct(?string $message) {
                            $this->init($message);
                        }

                        private function init(?string $message): void {
                            $this->message = $message ?? $this->message;
                        }

                        public function get(): string {
                            return $this->message;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33',
            ],
            'propertySetToAPropertyNotSetYetInAMethodTheConstructorCallsIsNotSet' => [
                'code' => '<?php
                    final class B {
                        private string $a;
                        private string $b;

                        public function __construct() {
                            $this->init();
                            $this->b = "x";
                        }

                        private function init(): void {
                            $this->a = $this->b;
                        }

                        public function get(): string {
                            return $this->a . $this->b;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:40',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyOfTheParentReadInAnArgumentOfItsConstructor' => [
                'code' => '<?php
                    class A {
                        public function __construct(public string $name) {}
                    }

                    final class B extends A {
                        public function __construct() {
                            parent::__construct($this->name);
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:49',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyTheParentConstructorSetsReadInAnArgumentOfIt' => [
                'code' => '<?php
                    class A {
                        public string $title;

                        public function __construct(string $title) {
                            $this->title = $title;
                        }
                    }

                    final class B extends A {
                        public function __construct() {
                            parent::__construct($this->title);
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:49',
                'error_levels' => [],
            ],
            'methodWhoseNameStartsLikeTheDestructor' => [
                'code' => '<?php
                    class A {
                        public int $count = 0;

                        public function __destructAll(): void {
                            $this->count = "none";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'nullOfAValueDoesNotMakeItPossiblyValidForANullableTemplateProperty' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @template T of ?Bar */
                    final class Box {
                        /** @var T */
                        public $v;

                        /** @param T $v */
                        public function __construct($v) {
                            $this->v = $v;
                        }

                        public function set(?Foo $foo): void {
                            $this->v = $foo;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'parentTypeAndInvalidTypeAssignedToProperty' => [
                'code' => '<?php
                    final class Foo {}

                    final class A {
                        public ?Foo $p = null;

                        public function set(object|int $o): void {
                            $this->p = $o;
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'parentTypeAndInvalidTypeAssignedToStaticProperty' => [
                'code' => '<?php
                    final class Foo {}

                    final class A {
                        public static ?Foo $p = null;

                        public static function set(object|int $o): void {
                            self::$p = $o;
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateOfBoolMakesAValuePossiblyValidForABoolProperty' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    final class A {
                        public Bar|bool $p = false;

                        /**
                         * @template T of bool
                         * @param Foo|T $foo
                         */
                        public function set($foo): void {
                            $this->p = $foo;
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseOfAValueDoesNotMakeItPossiblyValidForABoolProperty' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    final class A {
                        public Bar|bool $p = false;

                        public function set(Foo|false $foo): void {
                            $this->p = $foo;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writingAPropertyOfAnUndefinedDocblockClassIsADocblockIssue' => [
                'code' => '<?php
                    /** @return mixed */
                    function k() {
                        return null;
                    }

                    /**
                     * @psalm-suppress UndefinedDocblockClass
                     * @var Foobar $o
                     */
                    $o = k();
                    $o->a = 1;',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21 - Cannot set properties of undefined docblock class Foobar',
            ],
            'offsetWriteToAnUninitializedReadonlyArrayProperty' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string> */
                        public readonly array $values;

                        public function __construct(string $name)
                        {
                            $this->values["name"] = $name;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'offsetWriteToAnUninitializedPropertyOfAReadonlyClass' => [
                'code' => '<?php
                    final readonly class Bag
                    {
                        /** @var array<string, string> */
                        public array $values;

                        public function __construct(string $name)
                        {
                            $this->values["name"] = $name;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'offsetWriteToAnUninitializedReadonlyPropertyOfAUnionWithArray' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var list<string>|string */
                        public readonly array|string $values;

                        public function __construct(string $name)
                        {
                            $this->values[] = $name;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'offsetWriteToAnUninitializedPropertyOfAUnionWithoutArray' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var ArrayObject<int, string>|string */
                        public ArrayObject|string $values;

                        public function __construct(string $name)
                        {
                            $this->values[] = $name;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteToAPropertyOfAUnionAssignedItsOtherTypeInABranch' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string>|int */
                        public array|int $values;

                        public function __construct(string $name, bool $count)
                        {
                            if ($count) {
                                $this->values = 0;
                            }
                            $this->values["name"] = $name;
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteToAPropertyOfAUnionAssignedItsOtherType' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string>|int */
                        public array|int $values;

                        public function __construct(string $name)
                        {
                            $this->values = 0;
                            $this->values["name"] = $name;
                        }
                    }',
                'error_message' => 'InvalidArrayAssignment',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteInAClosureOfTheConstructorToAPropertyOfAUnion' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string>|int */
                        public array|int $values;

                        public function __construct(string $name)
                        {
                            $this->values = 0;
                            $add = function () use ($name): void {
                                $this->values["name"] = $name;
                            };
                            $add();
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteOutsideTheConstructorToAPropertyOfAUnion' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string>|int */
                        public array|int $values = 0;

                        public function add(string $name): void
                        {
                            $this->values["name"] = $name;
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayAssignment',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteToAnUninitializedMixedPropertyDocumentedAsAnObject' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var ArrayObject<int, string> */
                        public mixed $values;

                        public function __construct(string $name)
                        {
                            $this->values[] = $name;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetWriteToAnUninitializedPropertyWithoutNativeTypeDocumentedAsAnObject' => [
                'code' => '<?php
                    final class A {
                        /** @var ArrayObject<int, int> */
                        public $object;

                        public function __construct() {
                            $this->object[] = 1;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'compoundWriteToAnUninitializedPropertyWithoutType' => [
                'code' => '<?php
                    final class A {
                        public $text;

                        public function __construct() {
                            $this->text .= "a";
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => ['MissingPropertyType', 'MixedOperand'],
            ],
            'readOfAnUninitializedPropertyWithoutTypeInTheKeyOfAnOffsetWriteToIt' => [
                'code' => '<?php
                    final class A {
                        public $list;

                        public function __construct() {
                            $this->list[count($this->list)] = 1;
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:47',
                'error_levels' => [
                    'MissingPropertyType',
                    'MixedArgument',
                    'MixedArrayAssignment',
                    'PossiblyNullArgument',
                ],
            ],
            'readOfAnUninitializedPropertyWithoutTypeInTheValueOfAnOffsetWrite' => [
                'code' => '<?php
                    final class A {
                        public $list;
                        public $value;

                        public function __construct() {
                            $this->list["a"] = $this->value;
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:48',
                'error_levels' => ['MissingPropertyType', 'MixedArrayAssignment', 'MixedAssignment'],
            ],
            'compoundOffsetWriteToAnUninitializedPropertyOfAUnionWithArray' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string>|ArrayAccess<string, string> */
                        private array|ArrayAccess $values;

                        public function __construct()
                        {
                            $this->values["a"] .= "x";
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'compoundOffsetWriteToAnUninitializedArrayProperty' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string> */
                        private array $values;

                        public function __construct()
                        {
                            $this->values["a"] .= "x";
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'readOfAnUninitializedArrayPropertyBeforeItsOffsetIsWritten' => [
                'code' => '<?php
                    final class Bag
                    {
                        /** @var array<string, string> */
                        private array $values;

                        public function __construct(string $name)
                        {
                            echo count($this->values);
                            $this->values["name"] = $name;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'nameOfPhpParserFiveHasNoParts' => [
                'code' => '<?php
                    namespace PhpParser\\Node {
                        class Name {
                            public string $name = "";
                        }
                    }

                    namespace {
                        function f(PhpParser\\Node\\Name $n): array {
                            return $n->parts;
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsUndefinedForOneOfThem' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                    }

                    /** @param "x"|"w" $p */
                    function get(A $o, string $p): string {
                        return (string) $o->{$p};
                    }',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'referenceBoundPropertyNamedByOneOfSeveralLiteralsIsForgottenAfterAnUnrelatedWrite' => [
                'code' => '<?php
                    final class A {
                        /** @var "x"|"y" */
                        public string $key = "x";
                        public ?string $x = "";
                        public ?string $y = null;
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    function f(A $o): void {
                        $p = &$o->key;
                        if ($o->{$p} !== null) {
                            $o->n = null;
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'referenceBoundPropertyNamedByOneOfSeveralLiteralsIsForgottenThroughAPropertyOffset' => [
                'code' => '<?php
                    final class I {
                        public int $i = 0;
                    }

                    final class A {
                        /** @var array{0: "x"|"y", "a->b": "x"|"y"} */
                        public array $keys = [0 => "x", "a->b" => "x"];
                        public ?string $x = "";
                        public ?string $y = null;

                        public function flip(): void {
                            $this->keys[0] = "y";
                            $this->keys["a->b"] = "y";
                        }

                        public function propOffset(I $i): void {
                            if (!isset($this->keys[$i->i])) {
                                return;
                            }

                            $p = &$this->keys[$i->i];
                            if ($this->{$p} !== null) {
                                $this->flip();
                                takesString($this->{$p});
                            }
                        }
                    }

                    function takesString(string $s): void {}',
                'error_message' => 'PossiblyNullArgument',
            ],
            'referenceBoundPropertyNamedByOneOfSeveralLiteralsIsForgottenThroughAQuotedOffset' => [
                'code' => '<?php
                    final class A {
                        /** @var array{0: "x"|"y", "a->b": "x"|"y"} */
                        public array $keys = [0 => "x", "a->b" => "x"];
                        public ?string $x = "";
                        public ?string $y = null;

                        public function flip(): void {
                            $this->keys[0] = "y";
                            $this->keys["a->b"] = "y";
                        }

                        public function quotedOffset(): void {
                            $p = &$this->keys["a->b"];
                            if ($this->{$p} !== null) {
                                $this->flip();
                                takesString($this->{$p});
                            }
                        }
                    }

                    function takesString(string $s): void {}',
                'error_message' => 'PossiblyNullArgument',
            ],
            'referenceBoundPropertyNamedByOneOfSeveralLiteralsIsForgottenThroughANestedTarget' => [
                'code' => '<?php
                    final class A {
                        /** @var "x"|"y" */
                        public string $key = "x";
                        public ?string $x = "";
                        public ?string $y = null;
                        public ?string $n = null;
                    }

                    final class Holder {
                        public function __construct(public A $a) {}
                    }

                    function takesString(string $s): void {}

                    /**
                     * @param "x"|"y" $new
                     */
                    function nestedChain(A $o, Holder $h, string $new): void {
                        $p = &$h->a->key;
                        if ($o->{$p} !== null) {
                            $o->key = $new;
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'referenceBoundPropertyNamedByOneOfSeveralLiteralsIsForgottenThroughAStaticTarget' => [
                'code' => '<?php
                    final class S {
                        /** @var "x"|"y" */
                        public static string $key = "x";
                        public ?string $x = "";
                        public ?string $y = null;
                        public ?string $n = null;

                        public function flip(): void {
                            $this->n = null;
                            self::$key = "y";
                        }

                        public function staticRef(): void {
                            $p = &self::$key;
                            if ($this->{$p} !== null) {
                                $this->flip();
                                takesString($this->{$p});
                            }
                        }
                    }

                    function takesString(string $s): void {}',
                'error_message' => 'PossiblyNullArgument',
            ],
            'referenceBoundPropertyNamedByOneOfSeveralLiteralsIsForgottenWhenItsTargetIsWritten' => [
                'code' => '<?php
                    final class A {
                        /** @var "x"|"y" */
                        public string $key = "x";
                        public ?string $x = "";
                        public ?string $y = null;
                    }

                    function takesString(string $s): void {}

                    /**
                     * @param "x"|"y" $new
                     */
                    function f(A $o, string $new): void {
                        $p = &$o->key;
                        if ($o->{$p} !== null) {
                            $o->key = $new;
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsForgottenWhenItsNameIsBoundByReference' => [
                'code' => '<?php
                    final class A {
                        /** @var "x"|"y" */
                        public string $key = "x";
                        public ?string $x = "";
                        public ?string $y = null;

                        public function pickY(): void {
                            $this->key = "y";
                        }
                    }

                    function takesString(string $s): void {}

                    function f(A $o): void {
                        $p = &$o->key;
                        if ($o->{$p} !== null) {
                            $o->pickY();
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsForgottenWhenTheNameChanges' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                        public ?string $m = null;
                    }

                    function takesString(string $s): void {}

                    /**
                     * @param "x"|"n" $p
                     * @param "m"|"n" $q
                     */
                    function f(A $o, string $p, string $q): void {
                        if ($o->{$p} !== null) {
                            $p = $q;
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsForgottenWhenOneOfThemIsWritten' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"n" $p */
                    function f(A $o, string $p): void {
                        if ($o->{$p} !== null) {
                            $o->n = null;
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsForgottenWhenOneOfThemIsWrittenButNotOfAnotherObject' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"n" $p */
                    function f(A $o, A $ob, string $p): void {
                        if ($o->{$p} !== null && $ob->{$p} !== null) {
                            $o->n = null;
                            takesString($ob->{$p});
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:41',
            ],
            'clauseOnAPropertyNamedByOneOfSeveralLiteralsIsForgottenWhenOneOfThemIsWritten' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"n" $p */
                    function f(A $o, string $p, ?int $y): void {
                        if ($o->{$p} === null && $y === null) {
                            return;
                        }

                        $o->n = null;

                        if ($y === null) {
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsForgottenWhenOneOfThemIsUnset' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"n" $p */
                    function f(A $o, string $p): void {
                        if ($o->{$p} !== null) {
                            unset($o->n);
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsForgottenWhenItIsWritten' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"n" $p */
                    function f(A $o, string $p): void {
                        if ($o->{$p} !== null) {
                            $o->{$p} = null;
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'writeOfAPropertyNamedByOneOfSeveralLiteralsForgetsEachOfThem' => [
                'code' => '<?php
                    final class A {
                        public ?string $m = null;
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "m"|"n" $p */
                    function f(A $o, string $p): void {
                        if ($o->n !== null) {
                            $o->{$p} = null;
                            takesString($o->n);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsForgottenWhenTheObjectIsReassigned' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"n" $p */
                    function reassigned(A $o, A $o2, string $p): void {
                        if ($o->{$p} !== null) {
                            $o = $o2;
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyWrittenByACallInTheMiddleOfAConditionMayBeNullInTheBody' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function log(bool $log): void {
                            if ($this->error !== null && $this->retry() && $log) {
                                echo strlen($this->error);
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyWrittenByACallInTheMiddleOfAConditionMayBeNullInALaterOperand' => [
                'code' => '<?php
                    final class Job {
                        public ?string $error = null;

                        private function retry(): bool {
                            $this->error = random_int(0, 1) ? "failed" : null;

                            return true;
                        }

                        public function isLong(bool $log): bool {
                            return $this->error !== null && $this->retry() && $log && strlen($this->error) > 10;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'propertyNamedByOneOfSeveralLiteralsIsForgottenAfterAMethodCall' => [
                'code' => '<?php
                    final class A {
                        public string $x = "";
                        public ?string $n = null;

                        public function reset(): void {
                            $this->n = null;
                        }
                    }

                    function takesString(string $s): void {}

                    /** @param "x"|"n" $p */
                    function called(A $o, string $p): void {
                        if ($o->{$p} !== null) {
                            $o->reset();
                            takesString($o->{$p});
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'issetOnATypedPropertyOfABuiltinClassWithADefault' => [
                'code' => '<?php
                    function f(php_user_filter $f): string {
                        if (isset($f->filtername)) {
                            return $f->filtername;
                        }
                        return "";
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'nullCoalesceOnATypedPropertyOfABuiltinClassWithoutADefault' => [
                'code' => '<?php
                    function f(PhpToken $t): string {
                        return $t->text ?? "";
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'traitMethodCalledFromTheTraitConstructorThatDoesNotSetThePropertyIsStillReported' => [
                'code' => '<?php
                    interface H {}

                    trait T4 {
                        private H $h4;

                        public function __construct(H $h) {
                            $this->setNothing($h);
                        }

                        private function setNothing(H $h): void {}
                    }

                    final class StillNotSet {
                        use T4;
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'nonFinalClassDoesNotInitialiseThePropertyThroughAPublicMethodOfItsTraitCalledFromItsTrait' => [
                'code' => '<?php
                    interface H {}

                    trait T3 {
                        private H $h3;

                        public function __construct(H $h) {
                            $this->init($h);
                        }

                        public function init(H $h): void {
                            $this->h3 = $h;
                        }
                    }

                    class NotSet {
                        use T3;
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'nonFinalClassWithoutPrivatePropertiesDoesNotFollowAPublicMethodOfItsTraitCalledFromItsTrait' => [
                'code' => '<?php
                    interface H {}

                    trait T4 {
                        public function __construct(H $h) {
                            $this->init($h);
                        }

                        public function init(H $h): void {
                            $this->h4 = $h;
                        }
                    }

                    class NotSetPublic {
                        use T4;

                        public H $h4;
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'finalClassFollowsItsOwnOverrideOfTheTraitMethod' => [
                'code' => '<?php
                    interface H {}

                    trait T {
                        private H $h;

                        public function setH(H $h): void {
                            $this->h = $h;
                        }

                        public function getH(): H {
                            return $this->h;
                        }
                    }

                    final class C {
                        use T;

                        public function setH(H $h): void {}

                        public function __construct(H $h) {
                            $this->setH($h);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'classThatIsNotFinalDoesNotInitialiseThePropertyThroughAnOverridableTraitMethod' => [
                'code' => '<?php
                    interface ViewHandler {}

                    trait ControllerTrait {
                        private ViewHandler $handler;

                        public function setHandler(ViewHandler $handler): void {
                            $this->handler = $handler;
                        }

                        public function getHandler(): ViewHandler {
                            return $this->handler;
                        }
                    }

                    class Controller {
                        use ControllerTrait;

                        public function __construct(ViewHandler $handler) {
                            $this->setHandler($handler);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'staticPropertyOfAStaticTypeInANonFinalClassIsNotTheClass' => [
                'code' => '<?php
                    class Config {
                        /** @var static|null */
                        public static $current;

                        public static function use(Config $config): void {
                            self::$current = $config;
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'nullsafeOnAnUnreadNonNullPropertyReceiverIsARedundantCondition' => [
                'code' => '<?php
                    final class Item { public bool $flag = true; }
                    final class Holder { public function __construct(public Item $item) {} }

                    /** @var Holder $h */
                    $h = null;
                    $_r = $h->item?->flag;',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:27 - Type Item for $h->item is never null',
                'error_levels' => ['TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'declaredPropertyOfAStdClassSubclassRejectsAWrongValue' => [
                'code' => '<?php
                    final class Item extends stdClass {
                        public int $count = 0;
                    }

                    $item = new Item();
                    $item->count = "three";',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'declaredPropertyOfAStdClassSubclassHasItsTypeWhenRead' => [
                'code' => '<?php
                    final class Item extends stdClass {
                        public string $label = "";
                    }

                    function takesInt(int $n): int {
                        return $n;
                    }

                    $item = new Item();
                    takesInt($item->label);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'promotedPropertyRedeclaresPropertyOfTheSameClass' => [
                'code' => '<?php
                    final class Order {
                        public int $id;

                        public function __construct(public int $id) {}
                    }',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:64 - Promoted property id clashes',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyOfATraitIsSharedWithTheSubclassesOfTheUsingClass' => [
                'code' => '<?php
                    trait Holder {
                        public static ?int $v = null;
                    }

                    class A {
                        use Holder;

                        public static function clear(): void {
                            self::$v = null;
                        }
                    }

                    final class Child extends A {
                        public static function get(): int {
                            Child::$v = 1;
                            A::clear();

                            return Child::$v;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyPassedByValueToAMethodOfAnotherObjectIsKeptAfterTheCall' => [
                'code' => '<?php
                    final class Helper {
                        /** @param list<string> $items */
                        public function count(array $items): int {
                            return count($items);
                        }
                    }

                    final class Queue {
                        /** @var list<string> */
                        public array $q = [];

                        public function __construct(private Helper $h) {}

                        private function viaProperty(): void {
                            $this->h->count($this->q);
                            (new Helper())->count($this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->viaProperty();

                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:38 - Type non-empty-list<string> for $this->q is never falsy',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticPropertyItemWrittenThenAssignedThroughAReferenceByAMethodIsForgottenAfterTheCall' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int>|null */
                        private static ?array $s = null;

                        /** @param list<int>|null $x */
                        private static function clear(?array &$x): void {
                            $x = null;
                        }

                        private static function addThenClear(): void {
                            self::$s[] = 1;
                            self::clear(self::$s);
                        }

                        /** @return list<int> */
                        public static function get(): array {
                            self::$s = [2];
                            self::addThenClear();

                            return self::$s;
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'staticPropertyAssignedAndItemWrittenByAMethodIsForgottenAfterTheCall' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @var list<int>|null */
                        private static ?array $s = null;

                        private static function reset(): void {
                            self::$s[] = 1;
                            self::$s = null;
                        }

                        /** @return list<int> */
                        public static function get(): array {
                            self::$s = [2];
                            self::reset();

                            return self::$s;
                        }
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticPropertyIsKeptAfterACallsThatDoNotAssignIt' => [
                'code' => '<?php
                    final class Widget {
                        private static bool $isSomething = false;

                        public function run(): void {
                            self::$isSomething = false;
                            $this->helper();

                            if (self::$isSomething) {
                                echo "never";
                            }
                        }

                        private function helper(): void {
                            $this->inner();
                        }

                        private function inner(): void {
                            echo "nothing";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - Operand of type false is always falsy',
            ],
            'staticPropertyRedeclaredByTheChildIsKeptAfterACallOfAnInheritedMethodThatAssignsTheParentsOne' => [
                'code' => '<?php
                    class RBase {
                        public static bool $p = false;

                        public static function mark(): void {
                            self::$p = true;
                        }
                    }

                    final class RChild extends RBase {
                        public static bool $p = false;

                        public static function go(): void {
                            self::mark();
                        }
                    }

                    function b(): void {
                        RChild::$p = false;
                        RChild::go();

                        if (RChild::$p) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:29 - Operand of type false is always falsy',
            ],
            'staticPropertyIsKeptAfterACallThatDoesNotAssignIt' => [
                'code' => '<?php
                    final class Widget {
                        private static bool $isSomething = false;

                        public function run(): void {
                            self::$isSomething = false;
                            $this->helper();

                            if (self::$isSomething) {
                                echo "never";
                            }
                        }

                        private function helper(): void {
                            echo "nothing";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - Operand of type false is always falsy',
            ],
            'propertyWhosePointerAMethodMovesKeepsItsTypeAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        private array $q = [];

                        private function change(): void {
                            end($this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->change();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:',
            ],
            'propertyWhosePointerAMethodMovesWithEachKeepsItsTypeAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var array<array-key, mixed> */
                        private array $q = [];

                        private function change(): void {
                            each($this->q);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->change();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:',
            ],
            'propertyPassedByValueByAMethodKeepsItsTypeAfterTheCall' => [
                'code' => '<?php
                    final class Queue {
                        /** @var list<string> */
                        private array $q = [];

                        /** @param list<string> $items */
                        private static function show(array $items, int &$count): void {
                            $count = count($items);
                        }

                        private function change(): void {
                            $count = 0;
                            self::show($this->q, $count);
                        }

                        public function run(): void {
                            if ($this->q !== []) {
                                $this->change();
                                if (!$this->q) {
                                    echo "empty";
                                }
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:',
            ],
            'privateTemplatedPropertyNotInitializedByAFinalParentConstructorChain' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Box {
                        /**
                         * @return Box<int>
                         */
                        public static function factory(): self {
                            /** @var Box<int> $instance */
                            $instance = new self();

                            return $instance;
                        }
                    }

                    abstract class Base {
                        final public function __construct() {
                            $this->init();
                        }

                        abstract protected function init(): void;
                    }

                    final class Child extends Base {
                        /** @var Box<int> */
                        private $box;

                        /** @var Box<int> */
                        private $other;

                        protected function init(): void {
                            $this->box = Box::factory();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:30:33 - Property Child::$other',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateTraitPropertyIsNotVisibleInASubclass' => [
                'code' => '<?php
                    trait IdTrait {
                        private int $id = 1;
                    }

                    class BaseUser {
                        use IdTrait;
                    }

                    class Admin extends BaseUser {
                        public function id(): int {
                            return $this->id;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36 - Instance property Admin::$id is not defined',
            ],
            'privatePropertyOfAnAncestorWrittenByAParentMethodIsNotDefinedInTheChild' => [
                'code' => '<?php
                    class Counter {
                        private int $count = 0;

                        protected function increment(): void {
                            $this->count++;
                        }
                    }

                    class NamedCounter extends Counter {
                        protected function incrementTwice(): void {
                            $this->increment();
                            $this->increment();
                        }
                    }

                    final class PageCounter extends NamedCounter {
                        public function hit(): int {
                            parent::incrementTwice();

                            return $this->count;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:36',
            ],
            'undeclaredPropertyWrittenByAParentMethodIsNotDefinedInTheChild' => [
                'code' => '<?php
                    class Counter {
                        protected function start(): void {
                            /** @psalm-suppress UndefinedThisPropertyAssignment */
                            $this->count = 1;
                        }
                    }

                    final class PageCounter extends Counter {
                        public function hit(): void {
                            parent::start();

                            echo $this->count;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'propertySetWhenAGetterIsNotNullAfterAParentCallInTheConstructor' => [
                'code' => '<?php
                    class Form {
                        private ?string $error = "a";

                        protected function clear(): void {
                            $this->error = null;
                        }

                        /** @psalm-mutation-free */
                        final public function getError(): ?string {
                            return $this->error;
                        }
                    }

                    final class SignupForm extends Form {
                        private int $status;

                        public function __construct() {
                            if ($this->getError() !== null) {
                                parent::clear();

                                if ($this->getError() !== null) {
                                    $this->status = 1;
                                }
                            } else {
                                $this->status = 0;
                            }
                        }

                        public function status(): int {
                            return $this->status;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'privateTraitPropertyNotInitializedIsStillReportedInTheUsingClass' => [
                'code' => '<?php
                    trait IdTrait {
                        private int $id;

                        public function id(): int {
                            return $this->id;
                        }
                    }

                    class BaseUser {
                        use IdTrait;

                        public function __construct() {}
                    }

                    class Admin extends BaseUser {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:27 - Property BaseUser::$id',
            ],
            'propertyReadThroughCoalesceAndWithoutAGuardIsNotInitialisedByAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function canary(): ?Canary {
                            return $this->canary ?? null;
                        }

                        public function close(): void {
                            $this->canary->cancel();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:40 - Property Response::$canary',
                'error_levels' => ['RedundantPropertyInitializationCheck'],
            ],
            'propertyNotInitializedByAnInterfaceStaticMethodCalledInTheConstructor' => [
                'code' => '<?php
                    interface Limits {
                        public static function minimum(): int;
                    }

                    abstract class Value implements Limits {
                        public int $value;

                        public function __construct() {
                            echo self::minimum();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'assignPrivatePropertyOfCurrentClassOnChildInstanceChecksItsType' => [
                'code' => '<?php
                    class A {
                        private int $value = 0;

                        public function handle(A $v): void {
                            if ($v instanceof B) {
                                $v->value = "x";
                            }
                        }
                    }

                    class B extends A {}',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'assignPrivatePropertyOfParentOnChildInstanceFromChildContext' => [
                'code' => '<?php
                    class A {
                        private int $value = 0;
                    }

                    class B extends A {}

                    class C extends A {
                        public function handle(B $v): void {
                            $v->value = 1;
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'protectedPropertyOfAnUnrelatedClassIsInaccessible' => [
                'code' => '<?php
                    class A
                    {
                        protected string $prop = "";
                    }

                    class B extends A
                    {
                        protected string $prop = "b";
                    }

                    class Unrelated
                    {
                        public function read(B $b): string
                        {
                            return $b->prop;
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'privatePropertyOfTheTraitOfAParentRedeclaredInASubclassIsInaccessibleFromASibling' => [
                'code' => '<?php
                    trait T
                    {
                        private string $prop = "";
                    }

                    class A
                    {
                        use T;
                    }

                    class B extends A
                    {
                        protected string $prop = "b";
                    }

                    class C extends A
                    {
                        public function read(B $b): string
                        {
                            return $b->prop;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:36 - Cannot access protected property B::$prop from context C',
            ],
            'protectedPropertyOfAClassWhoseParentIsMissingReadInAConstructor' => [
                'code' => '<?php
                    final class Comment extends Missing {
                        protected string $uri = "";
                    }

                    final class Note {
                        protected string $to;
                        public function __construct(Comment $comment) {
                            $this->to = $comment->uri;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:41',
                'error_levels' => ['UndefinedClass', 'MissingDependency', 'UnanalyzedCode'],
            ],
            'protectedPropertyOfAClassWhoseParentIsMissingWrittenInAConstructor' => [
                'code' => '<?php
                    final class Comment extends Missing {
                        protected string $uri = "";
                    }

                    final class Note {
                        protected string $to;
                        public function __construct(Comment $comment) {
                            $comment->uri = "a";
                            $this->to = "b";
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29',
                'error_levels' => ['UndefinedClass', 'MissingDependency', 'UnanalyzedCode'],
            ],
            'privatePropertyOfATraitIsInaccessibleFromAnotherClassUsingIt' => [
                'code' => '<?php
                    trait T
                    {
                        private int $prop = 1;

                        public function read(B $b): int
                        {
                            return $b->prop;
                        }
                    }

                    class A
                    {
                        use T;
                    }

                    class B
                    {
                        use T;
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'undefinedPropertyAssignment' => [
                'code' => '<?php
                    class A {
                    }

                    (new A)->foo = "cool";',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'staticPropertyFetchViaPlainString' => [
                'code' => '<?php
                    function f(string $class): mixed {
                        return $class::$p;
                    }',
                'error_message' => 'InvalidStringClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateStaticPropertyFetchViaGetClass' => [
                'code' => '<?php
                    final class A {
                        private static int $p = 1;
                    }

                    function f(A $a): int {
                        $class = get_class($a);
                        return $class::$p;
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'staticPropertyAssignmentUnderALiteralNameWithWrongType' => [
                'code' => '<?php
                    final class A {
                        public static int $foo = 1;
                    }

                    A::${"foo"} = "a";',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'undefinedStaticPropertyAssignmentUnderALiteralName' => [
                'code' => '<?php
                    final class A {}

                    A::${"foo"} = "a";',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'staticPropertyAssignmentViaClassStringWithWrongType' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    /** @param class-string<A> $class */
                    function f(string $class): void {
                        $class::$p = "x";
                    }',
                'error_message' => "A::\$p with declared type 'int' cannot be assigned type",
            ],
            'staticPropertyAssignmentViaGetClassWithWrongType' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    function f(A $a): void {
                        $class = get_class($a);
                        $class::$p = "x";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'staticPropertyAssignmentViaObjectWithWrongType' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    function f(A $a): void {
                        $a::$p = "x";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'staticPropertyAssignmentViaLiteralClassStringWithWrongType' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    $class = A::class;
                    $class::$p = "x";',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'staticPropertyAssignmentWithATypeOnlyOneOfThePossibleClassesTakes' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    final class B {
                        public static string $p = "";
                    }

                    function f(A|B $o): void {
                        $o::$p = 1;
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyAssignmentWithATypeOnlyAClassWithAMixedPropertyTakes' => [
                'code' => '<?php
                    final class A {
                        public static mixed $p = 1;
                    }

                    final class B {
                        public static string $p = "";
                    }

                    function f(A|B $o): void {
                        $o::$p = 1;
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyAssignmentWithATypeNoneOfThePossibleClassesTakes' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    final class B {
                        public static string $p = "";
                    }

                    function f(A|B $o): void {
                        $o::$p = [];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:34',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyAssignmentWithWrongTypeNextToAClassWithoutTheProperty' => [
                'code' => '<?php
                    final class A {}

                    final class B {
                        public static int $p = 0;
                    }

                    /** @param A::class|B::class $class */
                    function f(string $class): void {
                        /** @psalm-suppress UndefinedPropertyAssignment */
                        $class::$p = "x";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'staticPropertyAssignmentViaAnObjectOfATemplateTypeWithWrongType' => [
                'code' => '<?php
                    class A {
                        public static int $p = 1;
                    }

                    /**
                     * @template T of A
                     * @param T $o
                     */
                    function f($o): void {
                        $o::$p = "x";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'undefinedStaticPropertyAssignmentViaAnObjectOfATemplateType' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T of A
                     * @param T $o
                     */
                    function f($o): void {
                        $o::$p = "x";
                    }',
                'error_message' => 'Static property A::$p is not defined',
            ],
            'privateStaticPropertyAssignmentViaClassString' => [
                'code' => '<?php
                    final class A {
                        private static int $p = 1;
                    }

                    /** @param class-string<A> $class */
                    function f(string $class): void {
                        $class::$p = 2;
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'instancePropertyAssignmentViaClassString' => [
                'code' => '<?php
                    final class A {
                        public int $p = 1;
                    }

                    /** @param class-string<A> $class */
                    function f(string $class): void {
                        $class::$p = 2;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'staticPropertyArrayAppendViaClassStringNamesProperty' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public static array $stack = [];
                    }

                    /** @param class-string<A> $class */
                    function f(string $class): void {
                        $class::$stack[] = "x";
                    }',
                'error_message' => "A::\$stack with declared type 'list<int>' cannot be assigned type",
            ],
            'staticPropertyAssignmentViaPlainString' => [
                'code' => '<?php
                    function f(string $class): void {
                        $class::$p = 2;
                    }',
                'error_message' => 'InvalidStringClass',
            ],
            'undefinedStaticPropertyFetchViaStdClassObject' => [
                'code' => '<?php
                    function f(stdClass $o): void {
                        echo (string) $o::$p;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:39 - Static property stdClass::$p is not defined',
            ],
            'undefinedStaticPropertyFetchViaObjectWithMagicGetter' => [
                'code' => '<?php
                    final class A {
                        public function __get(string $name): int {
                            return 1;
                        }
                    }

                    function f(A $a): int {
                        return $a::$p;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - Static property A::$p is not defined',
            ],
            'instancePropertyFetchedStaticallyViaObject' => [
                'code' => '<?php
                    final class A {
                        public int $p = 1;
                    }

                    function f(A $a): int {
                        return $a::$p;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Static property A::$p is not defined',
            ],
            'instancePropertyAssignedStaticallyViaObject' => [
                'code' => '<?php
                    final class A {
                        public int $p = 1;
                    }

                    function f(A $a): void {
                        $a::$p = 2;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Static property A::$p is not defined',
            ],
            'undefinedStaticPropertyAssignedByReference' => [
                'code' => '<?php
                    final class A {}

                    function f(int $v): void {
                        A::$p = &$v;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - Static property A::$p is not defined',
            ],
            'undefinedStaticPropertyFetchViaUnionOfObjects' => [
                'code' => '<?php
                    final class A {
                        public static int $p = 1;
                    }

                    final class B {
                        public int $p = 1;
                    }

                    function f(A|B $o): int {
                        return $o::$p;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32 - Static property B::$p is not defined',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateStaticPropertyFetchViaObjectFromOutside' => [
                'code' => '<?php
                    final class A {
                        private static int $p = 1;
                    }

                    function f(A $a): int {
                        return $a::$p;
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Cannot access private property A::$p',
            ],
            'nullsafePropertyFetchLooselyEqualDoesNotAssertNotNull' => [
                'code' => '<?php
                    class Foo {
                        public ?string $source = null;
                    }

                    function test(?Foo $v): Foo {
                        if (0 == $v?->source) {
                            return $v;
                        }

                        return new Foo();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'undefinedPropertyFetch' => [
                'code' => '<?php
                    class A {
                    }

                    echo (new A)->foo;',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'propertyMapDoesNotAddLowercaseTwinOfCamelCaseProperty' => [
                'code' => '<?php
                    namespace MongoDB\Driver;

                    final class WriteResult {
                        /** @var mixed */
                        public $insertedCount;
                    }

                    function foo(WriteResult $r): void {
                        echo $r->insertedcount;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'propertyMapDoesNotAddLowercaseTwinOfStubbedDomProperty' => [
                'code' => '<?php
                    function foo(DOMDocumentType $d): string {
                        return $d->publicid;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'undefinedPropertyFetchOnASealedClassThatAllowsDynamicProperties' => [
                'code' => '<?php
                    /** @psalm-seal-properties */
                    #[AllowDynamicProperties]
                    final class A {}

                    echo (new A())->foo;',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'undefinedPropertyAssignmentOnAChildOfASealedClassThatAllowsDynamicProperties' => [
                'code' => '<?php
                    /** @psalm-seal-properties */
                    #[AllowDynamicProperties]
                    class A {}
                    final class B extends A {}

                    $b = new B();
                    $b->foo = 1;',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'undefinedPropertyFetchOnAClassThatAllowsDynamicPropertiesAndDocumentsThem' => [
                'code' => '<?php
                    /** @property string $bar */
                    #[AllowDynamicProperties]
                    final class A {}

                    echo (new A())->foo;',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'staticPropertyFetchedAsAnInstancePropertyOfAClassThatAllowsDynamicProperties' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class A {
                        public static string $foo = "a";
                    }

                    echo (new A())->foo;',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'undefinedStaticPropertyFetchOnAClassThatAllowsDynamicProperties' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class A {}

                    echo A::$foo;',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'propertyFetchOnAnIntOrAnObjectThatAllowsDynamicProperties' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    final class A {}

                    function f(A|int $a): void {
                        echo (string) $a->foo;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'undefinedThisPropertyAssignment' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(): void {
                            $this->foo = "cool";
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment',
            ],
            'undefinedStaticPropertyAssignment' => [
                'code' => '<?php
                    class A {
                        public static function barBar(): void
                        {
                            /** @psalm-suppress UndefinedPropertyFetch */
                            self::$foo = 5;
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'undefinedThisPropertyFetch' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(): void {
                            echo $this->foo;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'missingPropertyType' => [
                'code' => '<?php
                    class A {
                        public $foo = null;

                        public function assignToFoo(): void {
                            $this->foo = 5;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property A::$foo does not have a ' .
                    'declared type - consider int|null',
            ],
            'missingTypeOfTheSecondPropertyOfAStatement' => [
                'code' => '<?php
                    class P {
                        /** @var int */
                        public $bar = 1;
                    }
                    class A extends P {
                        public $bar = 2, $baz = "";
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:42 - Property A::$baz does not have a '
                    . 'declared type - consider string',
            ],
            'missingPropertyTypeWithConstructorInit' => [
                'code' => '<?php
                    class A {
                        public $foo;

                        public function __construct() {
                            $this->foo = 5;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property A::$foo does not have a ' .
                    'declared type - consider int',
            ],
            'missingPropertyTypeWithConstructorInitAndNull' => [
                'code' => '<?php
                    class A {
                        public $foo;

                        public function __construct() {
                            $this->foo = 5;
                        }

                        public function makeNull(): void {
                            $this->foo = null;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property A::$foo does not have a ' .
                    'declared type - consider int|null',
            ],
            'missingPropertyTypeWithConstructorInitAndNullDefault' => [
                'code' => '<?php
                    class A {
                        public $foo = null;

                        public function __construct() {
                            $this->foo = 5;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property A::$foo does not have a ' .
                    'declared type - consider int|null',
            ],
            'missingPropertyTypeWithConstructorInitConditionallySet' => [
                'code' => '<?php
                    class A {
                        public $foo;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->foo = 5;
                            }
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property A::$foo does not have a ' .
                    'declared type - consider int|null',
            ],
            'missingPropertyTypeOfALiteralDefaultAndARangeOfItsTypeIsItsType' => [
                'code' => '<?php
                    /** @return int<10, max> */
                    function big(): int {
                        return 10;
                    }

                    final class Offset {
                        private $offset = 0;

                        public function stop(): void {
                            $this->offset = big();
                        }

                        public function reset(): void {
                            $this->offset = null;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33 - Property Offset::$offset does not have a ' .
                    'declared type - consider int|null',
            ],
            'missingPropertyTypeOfANestedLiteralDefaultAndARangeOfItsTypeIsItsType' => [
                'code' => '<?php
                    /** @return int<10, max> */
                    function big(): int {
                        return 10;
                    }

                    final class Offsets {
                        private $offsets = [0];

                        public function stop(): void {
                            $this->offsets = [big()];
                        }

                        public function reset(): void {
                            $this->offsets = null;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33 - Property Offsets::$offsets does not have a ' .
                    'declared type - consider list{int}|null',
            ],
            'missingPropertyTypeOfABigNestedDefaultIsArray' => [
                'code' => '<?php
                    final class Tags {
                        private static $tags = [
                            "big" => [' . str_repeat('["v" => ["a" => 1]], ["v" => ["b" => 1]], ', 51) . '],
                            "small" => [["v" => ["c" => 1]], ["v" => ["d" => 1]]],
                            ' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => []", range(0, 100))) . ',
                        ];

                        public static function reset(): void {
                            self::$tags = null;
                        }
                    }',
                'error_message' => 'Property Tags::$tags does not have a declared type - consider array|null',
            ],
            'missingPropertyTypeOfABigListIsAListOfItsValues' => [
                'code' => '<?php
                    final class Tags {
                        private $tags = [' . implode(', ', range(1, 300)) . '];

                        public function reset(): void {
                            $this->tags = null;
                        }
                    }',
                'error_message' => 'Property Tags::$tags does not have a declared type - consider list<int>|null',
            ],
            'missingPropertyTypeOfABigListOfShapesIsAListOfTheShape' => [
                'code' => '<?php
                    final class Tags {
                        private $tags = [' . str_repeat('["a" => 1, "b" => "x"], ', 150) . '];

                        public function reset(): void {
                            $this->tags = null;
                        }
                    }',
                'error_message' => 'Property Tags::$tags does not have a declared type - consider list<array{a: int, b: string}>|null',
            ],
            'missingPropertyTypeOfAListOfTwoRowsOf60KeysIsAListOfTheRow' => [
                'code' => '<?php
                    final class Tags {
                        private $tags = [' . str_repeat('[' . implode(', ', array_map(static fn(int $i): string => "\"c$i\" => $i", range(0, 59))) . '], ', 2) . '];

                        public function reset(): void {
                            $this->tags = null;
                        }
                    }',
                'error_message' => 'Property Tags::$tags does not have a declared type - consider list<array{c0: int',
            ],
            'missingPropertyTypeOfNestedListsNamesThem' => [
                'code' => '<?php
                    final class Tags {
                        private $tags = null;

                        /** @param list<list<list<list<list<list<list<int>>>>>>> $tags */
                        public function set(array $tags): void {
                            $this->tags = $tags;
                        }
                    }',
                'error_message' => 'Property Tags::$tags does not have a declared type - consider list<list<list<list<list<list<list<int>>>>>>>|null',
            ],
            'missingPropertyTypeOfABigShapeIsAnArrayOfItsValues' => [
                'code' => '<?php
                    final class Tags {
                        private $tags = [' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => $i", range(0, 100))) . '];

                        public function reset(): void {
                            $this->tags = null;
                        }
                    }',
                'error_message' => 'Property Tags::$tags does not have a declared type - consider array<string, int>|null',
            ],
            'missingPropertyTypeOfABigArrayAbsorbsTheSmallArrayNextToIt' => [
                'code' => '<?php
                    final class Tags {
                        private $tags = [
                            ' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => $i", range(0, 100))) . ',
                        ];

                        public function reset(): void {
                            $this->tags = rand(0, 1) ? ["other" => "x"] : 5;
                        }
                    }',
                'error_message' => 'Property Tags::$tags does not have a declared type - consider array<string, int|string>|int',
            ],
            'missingPropertyTypeOfAShapeOf100KeysNamesThem' => [
                'code' => '<?php
                    final class Tags {
                        private $tags = [
                            ' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => $i", range(0, 99))) . ',
                        ];
                    }',
                'error_message' => 'Property Tags::$tags does not have a declared type - consider array{t0: int, t10: int, t11: int',
            ],
            'missingPropertyTypeOfADefaultThatIsAConstantOfAnotherClass' => [
                'code' => '<?php
                    final class Other {
                        const FOO = 5;
                    }

                    final class A {
                        public $foo = Other::FOO;
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Property A::$foo does not have a ' .
                    'declared type - consider int',
            ],
            'missingPropertyTypeOfAnEnumCaseDefaultKeepsTheDefault' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    final class Hand {
                        public $suit = Suit::Hearts;

                        public function change(): void {
                            $this->suit = Suit::Spades;
                        }

                        public function clear(): void {
                            $this->suit = null;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - Property Hand::$suit does not have a ' .
                    'declared type - consider enum(Suit::Hearts)|enum(Suit::Spades)|null',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badAssignment' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo;

                        public function barBar(): void
                        {
                            $this->foo = 5;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'isIntOnAFloatPropertyAssignedAnInt' => [
                'code' => '<?php
                    final class Invoice {
                        private float $total = 0.0;

                        public function reset(): void {
                            $this->total = 0;

                            if (is_int($this->total)) {
                                echo "never printed";
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'badStaticAssignment' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public static $foo = "a";

                        public static function barBar(): void
                        {
                            self::$foo = 5;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'typeCoercion' => [
                'code' => '<?php
                    class A {
                        /** @var B|null */
                        public $foo;

                        public function barBar(A $a): void
                        {
                            $this->foo = $a;
                        }
                    }

                    class B extends A {}',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'mixedTypeCoercion' => [
                'code' => '<?php
                    class A {
                        /** @var array<int, A> */
                        public $foo = [];

                        /** @param A[] $arr */
                        public function barBar(array $arr): void
                        {
                            $this->foo = $arr;
                        }
                    }',
                'error_message' => 'MixedPropertyTypeCoercion',
            ],
            'staticTypeCoercion' => [
                'code' => '<?php
                    class A {
                        /** @var B|null */
                        public static $foo;

                        public static function barBar(A $a): void
                        {
                            self::$foo = $a;
                        }
                    }

                    class B extends A {}',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'staticMixedTypeCoercion' => [
                'code' => '<?php
                    class A {
                        /** @var array<int, A> */
                        public static $foo = [];

                        /** @param A[] $arr */
                        public static function barBar(array $arr): void
                        {
                            self::$foo = $arr;
                        }
                    }',
                'error_message' => 'MixedPropertyTypeCoercion',
            ],
            'unsetMayEmptyANonEmptyArrayProperty' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remove(string $key): void {
                            unset($this->types[$key]);
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'unsetMayEmptyANonEmptyArrayPropertyOfAnotherObject' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];


                    }
                    function remove(Registry $registry, string $key): void {
                        unset($registry->types[$key]);
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php',
            ],
            'unsetMayEmptyANonEmptyArrayStaticProperty' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public static array $types = ["a" => 1];

                        public static function remove(string $key): void {
                            unset(self::$types[$key]);
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'unsetMayEmptyANonEmptyArrayNestedInAProperty' => [
                'code' => '<?php
                    final class Registry {
                        /** @var array{ids: non-empty-array<string, int>} */
                        public array $types = ["ids" => ["a" => 1]];

                        public function remove(string $key): void {
                            unset($this->types["ids"][$key]);
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'unsetMayEmptyANonEmptyArrayPropertyBeforeAnEarlyReturn' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remove(string $key, bool $keep_empty): void {
                            unset($this->types[$key]);
                            if ($keep_empty) {
                                return;
                            }
                            $this->types["default"] = 1;
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'unsetMayEmptyANonEmptyArrayPropertyRefilledInOneBranch' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remove(string $key, bool $refill): void {
                            unset($this->types[$key]);
                            if ($refill) {
                                $this->types["default"] = 1;
                            }
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'unsetMayEmptyANonEmptyArrayPropertyInAClosure' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remover(): Closure {
                            return function (string $key): void {
                                unset($this->types[$key]);
                            };
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:39',
            ],
            'unsetLeavesAHoleInAListProperty' => [
                'code' => '<?php
                    final class Registry {
                        /** @var list<int> */
                        public array $types = [1, 2];

                        public function remove(int $key): void {
                            unset($this->types[$key]);
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'unsetOfTheLastElementLeavesAnEarlierHoleInAListProperty' => [
                'code' => '<?php
                    final class Registry {
                        /** @var list<int> */
                        public array $types = [1, 2];

                        public function remove(int $key): void {
                            unset($this->types[$key]);
                            unset($this->types[count($this->types) - 1]);
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'unsetOfTheElementAFunctionNamedCountGivesLeavesAHoleInAListProperty' => [
                'code' => '<?php
                    namespace App;

                    /** @param list<int> $values */
                    function count(array $values): int { return \count($values) > 3 ? 2 : 1; }

                    final class Registry {
                        /** @var list<int> */
                        public array $types = [];

                        public function remove(): void {
                            if ($this->types) {
                                unset($this->types[count($this->types) - 1]);
                            }
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'unsetOfTheLastElementMayEmptyANonEmptyListProperty' => [
                'code' => '<?php
                    final class Registry {
                        /** @var non-empty-list<int> */
                        public array $types = [1];

                        public function pop(): void {
                            unset($this->types[count($this->types) - 1]);
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'unsetRemovesARequiredKeyOfAShapeProperty' => [
                'code' => '<?php
                    final class Registry {
                        /** @var array{a: int, b: int} */
                        public array $types = ["a" => 1, "b" => 2];

                        public function remove(): void {
                            unset($this->types["a"]);
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'unsetMayEmptyANonEmptyArrayPropertyOfATrait' => [
                'code' => '<?php
                    trait Types {
                        /** @var non-empty-array<string, int> */
                        public array $types = ["a" => 1];

                        public function remove(string $key): bool {
                            unset($this->types[$key]);
                            return true;
                        }
                    }

                    final class Registry {
                        use Types;
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35',
            ],
            'possiblyBadAssignment' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo;

                        public function barBar(): void
                        {
                            $this->foo = rand(0, 1) ? 5 : "hello";
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
            ],
            'possiblyBadStaticAssignment' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public static $foo = "a";

                        public function barBar(): void
                        {
                            self::$foo = rand(0, 1) ? 5 : "hello";
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
            ],
            'badAssignmentAsWell' => [
                'code' => '<?php
                    $a = "hello";
                    $a->foo = "bar";',
                'error_message' => 'InvalidPropertyAssignment',
            ],
            'propertyOfATemplateWithoutBound' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     */
                    function set($a): void {
                        $a->id = 1;
                    }',
                'error_message' => 'MixedPropertyAssignment',
            ],
            'propertyOfATemplateBoundedByATemplateWithoutBound' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U of T
                     * @param U $a
                     */
                    function set($a): void {
                        $a->id = 1;
                    }',
                'error_message' => 'MixedPropertyAssignment',
            ],
            'propertyOfATemplateWithoutBoundOrAnInt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|int $a
                     */
                    function set($a): void {
                        $a->id = 1;
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignment',
                'error_levels' => ['MixedPropertyAssignment'],
            ],
            'propertyOfATemplateWithoutBoundOrNull' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $a
                     */
                    function set($a): void {
                        $a->id = 1;
                    }',
                'error_message' => 'PossiblyNullPropertyAssignment',
                'error_levels' => ['MixedPropertyAssignment'],
            ],
            'wrongValueForAPropertyOfATemplateWithoutBoundOrAClass' => [
                'code' => '<?php
                    final class Row {
                        public int $id = 0;
                    }

                    /**
                     * @template T
                     * @param T|Row $a
                     */
                    function set($a): void {
                        $a->id = "x";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => ['MixedPropertyAssignment'],
            ],
            'badFetch' => [
                'code' => '<?php
                    $a = "hello";
                    echo $a->foo;',
                'error_message' => 'InvalidPropertyFetch',
            ],
            'propertyOfAValueThatMayNotBeAnObjectIsStillReportedOutsideIsset' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;
                    }

                    /** @param User|false $user */
                    function name(User|bool $user): ?string {
                        return $user->name;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'possiblyBadFetch' => [
                'code' => '<?php
                    $a = rand(0, 5) > 3 ? "hello" : new stdClass;
                    echo $a->foo;',
                'error_message' => 'PossiblyInvalidPropertyFetch',
            ],
            'possiblyBadStaticFetchOnAnObjectOrFalse' => [
                'code' => '<?php
                    class A { public static int $foo = 1; }

                    function f(A|false $m): void {
                        echo $m::$foo;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Cannot fetch property on possible non-object $m of type false',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'possiblyBadStaticFetchOnMixedOrAnInt' => [
                'code' => '<?php
                    class A { public static int $foo = 1; }

                    function f(mixed $m, bool $b): void {
                        if ($b) {
                            $m = 5;
                        }

                        echo $m::$foo;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:30 - Cannot fetch property on possible non-object $m of type 5',
                'error_levels' => ['MixedPropertyFetch'],
                'php_version' => '8.0',
            ],
            'possiblyNullStaticFetchOnAnObjectOrNull' => [
                'code' => '<?php
                    class A { public static int $foo = 1; }

                    function f(?A $m): void {
                        echo $m::$foo;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Cannot get property on possibly null variable $m of type A|null',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'badStaticFetchOnFalseIsStillInvalid' => [
                'code' => '<?php
                    function f(false $m): void {
                        echo $m::$foo;
                    }',
                'error_message' => 'InvalidPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:30 - Cannot fetch property on non-object $m of type false',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'possiblyBadFetchOnObjectShapeUnionUnnamedProperty' => [
                'code' => '<?php
                    /** @param array<array-key, mixed>|false|object{response: string} $cur */
                    function f($cur): void {
                        echo (string) $cur->current;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch',
            ],
            'unnamedPropertyOnObjectShapeInUnionGivesMixed' => [
                'code' => '<?php
                    /** @param array<array-key, mixed>|false|object{response: string} $cur */
                    function f($cur): string {
                        return $cur->current;
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => ['PossiblyInvalidPropertyFetch'],
            ],
            'possiblyBadFetchOnMixedOrFalse' => [
                'code' => '<?php
                    function fetch(mixed $user, bool $forbidden): void {
                        if ($forbidden) {
                            $user = false;
                        }

                        echo $user->name;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch',
                'error_levels' => ['MixedPropertyFetch'],
                'php_version' => '8.0',
            ],
            'undefinedPropertyOfAnIntersectionAfterMixed' => [
                'code' => '<?php
                    class A {
                        public int $a = 1;
                    }
                    interface I {}

                    function f(mixed $m, mixed $n, bool $b): void {
                        if ($n instanceof A && $n instanceof I) {
                            if ($b) {
                                $m = $n;
                            }

                            echo $m->nope;
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => ['MixedArgument', 'MixedAssignment', 'MixedPropertyFetch'],
                'php_version' => '8.0',
            ],
            'undefinedPropertyOfAnIntersectionAmongPossibleNames' => [
                'code' => '<?php
                    class A {
                        public int $a = 1;
                    }
                    interface I {}

                    /** @param A&I $x */
                    function f(bool $b, $x): void {
                        $name = $b ? "a" : "nope";
                        echo $x->$name;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => ['MixedArgument'],
            ],
            'possiblyBadFetchOnUnboundedTemplateOrFalse' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|false $user
                     */
                    function fetch($user): void {
                        echo $user->name;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch',
                'error_levels' => ['MixedPropertyFetch'],
            ],
            'mixedPropertyFetch' => [
                'code' => '<?php
                    class Foo {
                        /** @var string */
                        public $foo = "";
                    }

                    /** @var mixed */
                    $a = (new Foo());

                    echo $a->foo;',
                'error_message' => 'MixedPropertyFetch',
            ],
            'mixedPropertyAssignment' => [
                'code' => '<?php
                    class Foo {
                        /** @var string */
                        public $foo = "";
                    }

                    /** @var mixed */
                    $a = (new Foo());

                    $a->foo = "hello";',
                'error_message' => 'MixedPropertyAssignment',
            ],
            'possiblyNullablePropertyAssignment' => [
                'code' => '<?php
                    class Foo {
                        /** @var string */
                        public $foo = "";
                    }

                    $a = rand(0, 10) ? new Foo() : null;

                    $a->foo = "hello";',
                'error_message' => 'PossiblyNullPropertyAssignment',
            ],
            'nullablePropertyAssignment' => [
                'code' => '<?php
                    $a = null;

                    $a->foo = "hello";',
                'error_message' => 'NullPropertyAssignment',
            ],
            'possiblyNullablePropertyFetch' => [
                'code' => '<?php
                    class Foo {
                        /** @var string */
                        public $foo = "";
                    }

                    $a = rand(0, 10) ? new Foo() : null;

                    echo $a->foo;',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'nullablePropertyFetch' => [
                'code' => '<?php
                    $a = null;

                    echo $a->foo;',
                'error_message' => 'NullPropertyFetch',
            ],
            'badArrayProperty' => [
                'code' => '<?php
                    class A {}

                    class B {}

                    class C {
                        /** @var array<B> */
                        public $bb;
                    }

                    $c = new C;
                    $c->bb = [new A, new B];',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'shapePropertyAssignmentNamesEachKeyThatDoesNotFit' => [
                'code' => '<?php
                    final class C {
                        /** @var array{id: int, name: string} */
                        public array $p = ["id" => 1, "name" => "x"];
                    }

                    $c = new C;
                    $c->p = ["id" => "1"];',
                'error_message' => 'cannot be assigned type \'array{id: \'1\'}\'' . "\n"
                    . '  key \'name\' is missing' . "\n"
                    . '  offset \'id\' expects int, \'1\' provided',
            ],
            'possiblyBadArrayProperty' => [
                'code' => '<?php
                    class A {
                        /** @var int[] */
                        public $bb = [];
                    }

                    class B {
                        /** @var string[] */
                        public $bb;
                    }

                    $c = rand(0, 1) ? new A : new B;
                    $c->bb = ["hello", "world"];',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
            ],
            'notSetInEmptyConstructor' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() { }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4',
            ],
            'noConstructor' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;
                    }',
                'error_message' => 'MissingConstructor',
            ],
            'noConstructorWithPropertyNotSetInConstructorSuppressed' => [
                'code' => '<?php
                    class A {
                        public int $a;
                    }',
                'error_message' => 'MissingConstructor',
                'error_levels' => ['PropertyNotSetInConstructor'],
            ],
            'redeclaredPropertyOfABuiltInClassWithoutAConstructorIsNotInitializedByItsConstructor' => [
                'code' => '<?php
                    final class X extends \\Exception {
                        /** @var string */
                        public $message;
                    }',
                'error_message' => 'MissingConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - X has an uninitialized property X::$message',
            ],
            'abstractClassInheritsNoConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $foo;
                    }

                    class B extends A {}',
                'error_message' => 'MissingConstructor',
            ],
            'firstClassCallableOfParentConstructorDoesNotInitializePromotedProperty' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(public string $name) {}
                    }

                    final class B extends A
                    {
                        public function __construct()
                        {
                            $f = parent::__construct(...);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - Property B::$name',
                'error_levels' => ['UnusedVariable'],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAncestorConstructorDoesNotInitializePromotedProperty' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(public string $name) {}
                    }

                    final class B extends A
                    {
                        public function __construct()
                        {
                            $f = A::__construct(...);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - Property B::$name',
                'error_levels' => ['UnusedVariable'],
                'php_version' => '8.1',
            ],
            'parentConstructorDoesNotInitializePropertyShadowingAPrivatePromotedOne' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(private string $name) {}
                    }

                    final class B extends A
                    {
                        private string $name;

                        public function __construct()
                        {
                            parent::__construct("a");
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:40 - Property B::$name',
                'error_levels' => ['UnusedProperty'],
                'php_version' => '8.0',
            ],
            'ancestorConstructorDoesNotInitializePropertyShadowingAPrivatePromotedOne' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(private string $name) {}
                    }

                    final class B extends A
                    {
                        private string $name;

                        public function __construct()
                        {
                            A::__construct("a");
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:40 - Property B::$name',
                'error_levels' => ['UnusedProperty'],
                'php_version' => '8.0',
            ],
            'inheritedConstructorOfAStubbedBuiltinClass' => [
                'code' => '<?php
                    final class E extends Exception {
                        public string $foo;
                    }',
                'error_message' => 'MissingConstructor',
            ],
            'inheritedConstructorOfAStubbedBuiltinClassWithPropertyNotSetInConstructorSuppressed' => [
                'code' => '<?php
                    final class E extends Exception {
                        public string $foo;
                    }',
                'error_message' => 'MissingConstructor',
                'error_levels' => ['PropertyNotSetInConstructor'],
            ],
            'abstractClassInheritsPrivateConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $foo;

                        private function __construct() {
                            $this->foo = "hello";
                        }
                    }

                    class B extends A {}

                    $b = new B();',
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:13',
            ],
            'classInheritsPrivateConstructorWithImplementedConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $foo;

                        private function __construct() {
                            $this->foo = "hello";
                        }
                    }

                    class B extends A {
                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:11',
            ],
            'propertyCheckedWithIssetButReadUnconditionallyElsewhereIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function isCancellable(): bool {
                            return isset($this->canary);
                        }

                        public function cancel(): void {
                            $this->canary->cancel();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'propertyReadWhereANegatedIssetHoldsIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): void {
                            if (!isset($this->canary)) {
                                $this->canary->cancel();
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantPropertyInitializationCheck', 'TypeDoesNotContainType', 'MixedMethodCall'],
            ],
            'propertyReadAfterANegatedIssetThatDoesNotLeaveIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): void {
                            if (!isset($this->canary)) {
                                echo "none";
                            }

                            $this->canary->cancel();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantPropertyInitializationCheck', 'TypeDoesNotContainType'],
            ],
            'propertyReadInTheElseOfAnIssetAndAnotherConditionIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(bool $skip): void {
                            if (!isset($this->canary) && $skip) {
                                return;
                            }

                            $this->canary->cancel();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantPropertyInitializationCheck', 'TypeDoesNotContainType'],
            ],
            'propertyWrittenIntoByACoalesceAssignmentIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public ?int $count = null;

                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): bool {
                            return isset($this->canary);
                        }

                        public function b(): void {
                            $this->canary->count ??= 1;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantPropertyInitializationCheck', 'TypeDoesNotContainType'],
            ],
            'propertyReadAfterALoopThatANegatedIssetContinuesIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public ?int $count = null;

                        public function cancel(): void {}
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): void {
                            foreach ([1, 2] as $_) {
                                if (!isset($this->canary)) {
                                    continue;
                                }

                                $this->canary->cancel();
                            }

                            $this->canary->cancel();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantPropertyInitializationCheck', 'TypeDoesNotContainType'],
            ],
            'propertyReadUnconditionallyInATraitIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    trait CancelsTheCanary {
                        public function cancel(): void {
                            $this->canary->cancel();
                        }
                    }

                    final class Response {
                        use CancelsTheCanary;

                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function isCancellable(): bool {
                            return isset($this->canary);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'propertyReadUnconditionallyInATraitUsedByAnAliasIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function cancel(): void {}
                    }

                    trait CancelsTheCanary {
                        public function cancel(): void {
                            $this->canary->cancel();
                        }
                    }
                    class_alias(CancelsTheCanary::class, "CancelsTheCanaryAlias");

                    final class Response {
                        use CancelsTheCanaryAlias;

                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function isCancellable(): bool {
                            return isset($this->canary);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'propertyReadAsAnArgumentOfACoalesceOperandIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Canary {
                        public function name(): string {
                            return "canary";
                        }
                    }

                    function label(Canary $canary): string {
                        return $canary->name();
                    }

                    final class Response {
                        private Canary $canary;

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->canary = new Canary();
                        }

                        public function a(): bool {
                            return isset($this->canary);
                        }

                        public function b(): string {
                            return label($this->canary) ?? "none";
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantCondition', 'TypeDoesNotContainNull'],
            ],
            'propertyReadAsTheIndexOfAnIssetIsReportedAtAReturnOfConstructor' => [
                'code' => '<?php
                    final class Response {
                        private string $key;

                        /** @var array<string, int> */
                        private array $items = [];

                        public function __construct(bool $pushed) {
                            if ($pushed) {
                                return;
                            }

                            $this->key = "key";
                        }

                        public function a(): bool {
                            return isset($this->key);
                        }

                        public function b(): bool {
                            return isset($this->items[$this->key]);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'notSetWhenConstructorCallsAMethodThatReturns' => [
                'code' => '<?php
                    final class A {
                        private int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->log();
                        }

                        private function log(): int {
                            return print("b is false");
                        }

                        public function get(): int {
                            return $this->a;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'notSetWhenConstructorCallsAMethodOfItsTraitThatReturnsOrThrows' => [
                'code' => '<?php
                    trait Logs {
                        private function log(): void {
                            if (random_int(0, 1) === 1) {
                                return;
                            }

                            throw new Exception();
                        }
                    }

                    final class A {
                        use Logs;

                        public int $a;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->a = 1;

                                return;
                            }

                            $this->log();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'notSetBeforeAReturnOfTheTraitMethodThatConstructorCalls' => [
                'code' => '<?php
                    trait Init {
                        private function init(): void {
                            if (random_int(0, 1) === 1) {
                                return;
                            }

                            $this->a = 1;
                        }
                    }

                    final class A {
                        use Init;

                        public int $a;

                        public function __construct() {
                            $this->init();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'notSetWhenTheConditionOfAnAssignmentCallsAMethodThatReturns' => [
                'code' => '<?php
                    final class A {
                        public int $a;

                        public function __construct(int $n) {
                            if ($n > 1 || $this->isNegative($n)) {
                                $this->a = 1;
                            }
                        }

                        private function isNegative(int $n): bool {
                            return $n < 0;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'notSetBeforeAReturnOfConstructorThatAGotoLeadsTo' => [
                'code' => '<?php
                    final class A {
                        public int $a;

                        public function __construct(int $n, bool $b) {
                            if ($n > 1) {
                                $this->a = 1;

                                return;
                            }

                            if ($b) {
                                goto end;
                            }

                            throw new Exception();

                            end:

                            return;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'notSetAtTheEndOfTheMethodThatConstructorCallsThatAGotoLeadsTo' => [
                'code' => '<?php
                    final class A {
                        public int $a;

                        public function __construct(bool $b) {
                            $this->init($b);
                        }

                        private function init(bool $b): void {
                            if (random_int(0, 1) === 1) {
                                $this->a = 1;

                                return;
                            }

                            if ($b) {
                                goto end;
                            }

                            throw new Exception();

                            end:
                            echo "end";
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'notSetBeforeReturnOfConstructor' => [
                'code' => '<?php
                    final class A {
                        public string $value;

                        public function __construct(string $v) {
                            if ($v === "") {
                                return;
                            }

                            $this->value = $v;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:3',
            ],
            'returnOfClosureInConstructorDoesNotInitialise' => [
                'code' => '<?php
                    final class A {
                        public string $value;

                        public function __construct(string $v) {
                            $f = function (): void {
                                return;
                            };
                            $f();

                            if ($v !== "") {
                                $this->value = $v;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:3',
            ],
            'propertyReadOnlyWhereIssetHoldsIsReportedAtTheEndOfAConstructorWithoutReturn' => [
                'code' => '<?php
                    final class Response {
                        private string $key;

                        public function __construct(bool $pushed) {
                            if (!$pushed) {
                                $this->key = "key";
                            }
                        }

                        public function key(): ?string {
                            return isset($this->key) ? $this->key : null;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:3',
                'error_levels' => ['RedundantPropertyInitializationCheck'],
            ],
            'propertyReadOnlyWhereIssetHoldsInATraitIsReportedAtTheEndOfAConstructorWithoutReturn' => [
                'code' => '<?php
                    trait ReadsTheKey {
                        public function key(): ?string {
                            return isset($this->key) ? $this->key : null;
                        }
                    }

                    final class Response {
                        use ReadsTheKey;

                        private string $key;

                        public function __construct(bool $pushed) {
                            if (!$pushed) {
                                $this->key = "key";
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:11',
                'error_levels' => ['RedundantPropertyInitializationCheck'],
            ],
            'notSetInAllBranchesOfIf' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->a = 5;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4',
            ],
            'propertySetInProtectedMethod' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            $this->foo();
                        }

                        protected function foo(): void {
                            $this->a = 5;
                        }
                    }

                    class B extends A {
                        protected function foo() : void {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:15',
            ],
            'definedInTraitNotSetInEmptyConstructor' => [
                'code' => '<?php
                    trait A {
                        /** @var string **/
                        public $a;
                    }
                    class B {
                        use A;

                        public function __construct() {
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:6',
            ],
            'propertySetInPrivateMethodWithIf' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->foo();
                            }
                        }

                        private function foo(): void {
                            $this->a = 5;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4',
            ],
            'propertyWithAPropertyTagNotSetInConstructor' => [
                'code' => '<?php
                    /** @property-read int $a */
                    final class A {
                        public int $a;

                        public function __construct() {
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4',
            ],
            'privatePropertySameNameNotSetInConstructor' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        private $b;

                        public function __construct() {
                            $this->b = "foo";
                        }
                    }

                    class B extends A {
                        /** @var string */
                        private $b;
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:13',
            ],
            'privateMethodCalledInParentConstructor' => [
                'code' => '<?php
                    class C extends B {}

                    abstract class B extends A {
                        /** @var string */
                        private $b;

                        /** @var string */
                        protected $c;
                    }

                    class A {
                        public function __construct() {
                            $this->publicMethod();
                        }

                        public function publicMethod() : void {
                            $this->privateMethod();
                        }

                        private function privateMethod() : void {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:2',
            ],
            'privatePropertySetOnlyInAProtectedMethodNextToAnInheritedProperty' => [
                'code' => '<?php
                    class Base {
                        protected int $p;

                        public function __construct() {
                            $this->init();
                        }

                        protected function init(): void {
                            $this->p = 1;
                        }
                    }

                    class Child extends Base {
                        private int $q;

                        public function __construct() {
                            parent::__construct();
                            $this->setQ();
                        }

                        protected function setQ(): void {
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:37 - Property Child::$q is not defined in constructor of Child or in any private or final methods',
            ],
            'privatePropertySetOnlyInAPrivateMethodThatAProtectedMethodCalls' => [
                'code' => '<?php
                    class A {
                        private int $q;
                        protected int $p;

                        public function __construct() {
                            $this->init();
                        }

                        protected function init(): void {
                            $this->setQ();
                            $this->p = 1;
                        }

                        private function setQ(): void {
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:37 - Property A::$q is',
            ],
            'privatePropertyReadAfterOnlyAProtectedMethodSetIt' => [
                'code' => '<?php
                    class A {
                        private int $q;
                        protected int $p;

                        public function __construct() {
                            $this->init();
                            echo $this->q;
                        }

                        protected function init(): void {
                            $this->q = 1;
                            $this->p = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34',
            ],
            'privatePropertySetInAFinalMethodThatAProtectedMethodOfTheParentCalls' => [
                'code' => '<?php
                    abstract class Base {
                        protected int $p;

                        public function __construct() {
                            $this->init();
                        }

                        protected function init(): void {
                            $this->boot();
                            $this->p = 1;
                        }

                        protected function boot(): void {
                            $this->setQ();
                        }

                        abstract protected function setQ(): void;
                    }

                    class Child extends Base {
                        private int $q;

                        final protected function setQ(): void {
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:37 - Property Child::$q is',
            ],
            'inheritedPropertyNeverSetWhenTheChildHasAPrivateProperty' => [
                'code' => '<?php
                    /** @psalm-suppress PropertyNotSetInConstructor */
                    class Base {
                        protected int $p;

                        public function __construct() {
                            $this->init();
                        }

                        protected function init(): void {}
                    }

                    final class Child extends Base {
                        private int $q;

                        public function __construct() {
                            parent::__construct();
                            $this->q = 1;
                        }

                        public function sum(): int {
                            return $this->p + $this->q;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:33 - Property Child::$p is not defined in constructor of Child or in any methods called in the constructor',
            ],
            'privatePropertySetInParentConstructorReversedOrder' => [
                'code' => '<?php
                    class B extends A {
                        /** @var string */
                        private $b;
                    }

                    class A {
                        public function __construct() {
                            if ($this instanceof B) {
                                $this->b = "foo";
                            }
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'privatePropertySetInParentConstructor' => [
                'code' => '<?php
                    class A {
                        public function __construct() {
                            if ($this instanceof B) {
                                $this->b = "foo";
                            }
                        }
                    }

                    class B extends A {
                        /** @var string */
                        private $b;
                    }

                    ',
                'error_message' => 'InaccessibleProperty',
            ],
            'undefinedPropertyClass' => [
                'code' => '<?php
                    class A {
                        /** @var B */
                        public $foo;
                    }',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'abstractClassWithNoConstructorButChild' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $foo;
                    }

                    class B extends A {
                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:7',
            ],
            'badAssignmentToUndefinedVars' => [
                'code' => '<?php
                    $x->$y = 4;',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'echoUndefinedPropertyFetch' => [
                'code' => '<?php
                    echo $x->$y;',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'toStringPropertyAssignment' => [
                'code' => '<?php
                    class A {
                      /** @var ?string */
                      public $foo;
                    }

                    class B {
                      public function __toString() {
                        return "bar";
                      }
                    }

                    $a = new A();
                    $a->foo = new B;',
                'error_message' => 'ImplicitToStringCast',
            ],
            'noInfiniteLoop' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo;

                        public function __construct() {
                            $this->doThing();
                        }

                        private function doThing(): void {
                            if (rand(0, 1)) {
                                $this->doOtherThing();
                            }
                        }

                        private function doOtherThing(): void {
                            if (rand(0, 1)) {
                                $this->doThing();
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4',
            ],
            'invalidPropertyDefault' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $a = "hello";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'prohibitMixedAssignmentNormally' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var string
                         */
                        private $mixed;

                        /**
                         * @param mixed $value
                         */
                        public function setMixed($value): void
                        {
                            $this->mixed = $value;
                        }
                    }',
                'error_message' => 'MixedAssignment',
            ],
            'assertPropertyTypeHasImpossibleType' => [
                'code' => '<?php
                    class A {
                        /** @var ?B */
                        public $foo;
                    }
                    class B {}
                    $a = new A();
                    if (is_string($a->foo)) {}',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'impossiblePropertyCheck' => [
                'code' => '<?php
                    class Bar {}
                    class Foo {
                        /** @var Bar */
                        private $bar;

                        public function __construct() {
                            $this->bar = new Bar();
                        }

                        public function getBar(): void {
                            if (!$this->bar) {}
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'staticPropertyOfStaticTypeMethodCallWithUndefinedMethod' => [
                'code' => '<?php
                    class A {
                        /** @var static|null */
                        public $instance;

                        public function foo() : void {
                            if ($this->instance) {
                                $this->instance->bar();
                            }
                        }
                    }

                    class B extends A {
                        public function bar() : void {}
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'misnamedPropertyByVariable' => [
                'code' => '<?php
                    class B {
                        /** @var string|null */
                        public $foo;

                        public function bar(string $var_name) : ?string {
                            if ($var_name === "bar") {
                                return $this->$var_name;
                            }

                            return null;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'inheritDocPropertyTypesIncorrectAssignmentToInstanceProperty' => [
                'code' => '<?php
                    class X {
                        /**
                         * @var string|null
                         */
                        public $a;
                    }

                    class Y extends X {
                        public $a = "foo";
                    }

                    (new Y)->a = 5;
                    echo (new Y)->a;
                    Y::$b = "bar";
                    echo Y::$b;',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'inheritDocPropertyTypesIncorrectAssignmentToStaticProperty' => [
                'code' => '<?php
                    class X {
                        /**
                         * @var string|null
                         */
                        public static $b;
                    }

                    class Y extends X {
                        public static $b = "foo";
                    }

                    Y::$b = 5;',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'selfClassInAPropertyTypeIsNotTheNameOfAChildClass' => [
                'code' => '<?php
                    class Node {
                        /** @var self::class */
                        public string $name = Node::class;
                    }

                    final class ChildNode extends Node {}

                    $child = new ChildNode();
                    $child->name = ChildNode::class;',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36'
                    . ' - $child->name with declared type \'Node::class\' cannot be assigned type',
            ],
            'inheritedDocblockShapesNamingSelfRefineTheNativeArray' => [
                'code' => '<?php
                    class Node {
                        /** @var array{next: self, id: int}|array{previous: self} */
                        public array $links;

                        public function __construct() {
                            $this->links = ["previous" => $this];
                        }
                    }

                    final class ChildNode extends Node {
                        public array $links;
                    }

                    if (is_array((new ChildNode())->links)) {}',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:25',
            ],
            'inheritedDocblockListsNamingSelfRefineTheNativeArray' => [
                'code' => '<?php
                    class Node {
                        /** @var list{self}|list{int, self, string} */
                        public array $links;

                        public function __construct() {
                            $this->links = [$this];
                        }
                    }

                    final class ChildNode extends Node {
                        public array $links;
                    }

                    $child = new ChildNode();
                    if (array_is_list($child->links)) {}',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:16:25',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propertyNotInitializedWhereAMethodTheConstructorCallsSetsItOnlyConditionally' => [
                'code' => '<?php
                    final class Theme {
                        private bool $isBlock;

                        public function __construct() {
                            $this->load();
                        }

                        private function load(): void {
                            if (rand(0, 1)) {
                                $this->isBlock = true;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propertyNotInitializedWhereAMethodTheConstructorCallsOnlyChecksItIsSet' => [
                'code' => '<?php
                    final class Theme {
                        private bool $isBlock;

                        public function __construct() {
                            $this->load();
                        }

                        private function load(): void {
                            if (isset($this->isBlock)) {
                                echo "set";
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantPropertyInitializationCheck'],
                'php_version' => '8.1',
            ],
            'issetOnTheLeftOfAnAndDoesNotInitializeThePropertyAfterTheIf' => [
                'code' => '<?php
                    final class Input {
                        public string $name = "a";
                    }

                    final class ReadAfter {
                        private Input $input;

                        public function __construct(bool $debug) {
                            if (isset($this->input) && $debug) {
                                echo "x";
                            }

                            echo $this->input->name;
                            $this->input = new Input();
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => ['PossiblyNullPropertyFetch'],
                'php_version' => '8.1',
            ],
            'propertyOnlyCheckedWithAnIssetOnTheLeftOfAnAndIsNotSetInTheConstructor' => [
                'code' => '<?php
                    final class Input {
                        public string $name = "a";
                    }

                    final class NeverSet {
                        private Input $input;

                        public function __construct(bool $debug) {
                            if (isset($this->input) && $debug) {
                                echo "x";
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantPropertyInitializationCheck'],
                'php_version' => '8.1',
            ],
            'propertyNotInitializedWhereAMethodTheConstructorCallsReturnsWhenItIsNotSet' => [
                'code' => '<?php
                    final class Theme {
                        private bool $isBlock;

                        public function __construct() {
                            $this->load();
                        }

                        private function load(): void {
                            if (!isset($this->isBlock)) {
                                return;
                            }

                            echo "set";
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantPropertyInitializationCheck'],
                'php_version' => '8.1',
            ],
            'uninitializedProperty' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo;

                        public function __construct() {
                            echo strlen($this->foo);
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyWithANativeTypeComparedToNull' => [
                'code' => '<?php
                    class A {
                        public ?string $foo;

                        public function __construct() {
                            if ($this->foo === null) {
                                $this->foo = "foo";
                            }
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyReadAfterAComparisonToNullThatDoesNotSetIt' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            if ($this->foo === null) {
                                echo 1;
                            }
                            echo $this->foo;
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34',
                'error_levels' => ['NoValueGivenDocblockType'],
            ],
            'uninitializedPropertyReadWhereItIsNull' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            if (is_null($this->foo)) {
                                echo $this->foo;
                            }
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:38',
                'error_levels' => ['NoValueGivenDocblockType'],
            ],
            'propertyThatAMethodSetIsComparedToNullInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                            if ($this->foo === null) {
                                echo 1;
                            }
                        }

                        private function init(): void {
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'propertyIsComparedToNullInAClosure' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->foo = "foo";
                        }

                        public function getClosure(): Closure {
                            return function (): void {
                                if ($this->foo === null) {
                                    echo 1;
                                }
                            };
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'propertyIsComparedNotToBeNullInAClosure' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->foo = "foo";
                        }

                        public function getClosure(): Closure {
                            return function (): void {
                                if ($this->foo !== null) {
                                    echo 1;
                                }
                            };
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'propertyIsGivenToIsNullInAClosure' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->foo = "foo";
                        }

                        public function getClosure(): Closure {
                            return function (): void {
                                if (is_null($this->foo)) {
                                    echo 1;
                                }
                            };
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'propertyAGetHookGivesIsComparedToNullInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public $foo {
                            get => "foo";
                        }

                        public function __construct() {
                            if ($this->foo === null) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyIsComparedToNullAgainInTheConstructorAfterItIsSet' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct(string $foo) {
                            if ($this->foo === null) {
                                $this->foo = $foo;
                            }
                            if ($this->foo !== null) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:10:33',
            ],
            'propertyOnlyComparedToNullIsNotSetInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            if ($this->foo === null) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['NoValueGivenDocblockType'],
            ],
            'propertyOnlyComparedToNullInAMethodIsNotSetInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            if ($this->foo !== null) {
                                echo $this->foo;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'propertyWithANativeTypeOnlyComparedToNullInAMethodIsNotSetInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        protected string $foo;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            if ($this->foo !== null) {
                                echo $this->foo;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantCondition'],
            ],
            'propertyWithANativeTypeOnlyComparedToNullInATraitIsNotSetInTheConstructor' => [
                'code' => '<?php
                    trait T {
                        private function init(): void {
                            if ($this->foo === null) {
                                $this->foo = "foo";
                            }
                        }
                    }

                    abstract class A {
                        use T;

                        protected ?string $foo;

                        public function __construct() {
                            $this->init();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'propertyOnlyComparedToANullVariableInAMethodIsNotSetInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var ArrayObject<int, int> */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $null = null;
                            if ($this->foo !== $null) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'propertyOnlyAssertedNotToBeNullInAMethodIsNotSetInTheConstructor' => [
                'code' => '<?php
                    /**
                     * @param mixed $x
                     * @psalm-assert-if-true !null $x
                     */
                    function isGiven($x): bool {
                        return $x !== null;
                    }

                    abstract class A {
                        /** @var ArrayObject<int, int> */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            if (isGiven($this->foo)) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'propertyOnlyComparedToNullInALoopOfAMethodIsNotSetInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        /** @var ArrayObject<int, int> */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            foreach ([1, 2] as $_) {
                                if ($this->foo !== null) {
                                    continue;
                                }
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'propertySetByAnAbstractMethodIsOnlyReportedAsNotSetAfterAComparisonToNull' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            if ($this->foo === null) {
                                $this->load();
                            }
                            echo strlen($this->foo);
                        }

                        abstract protected function load(): void;
                    }',
                // a null of the property would be reported first
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['DocblockTypeContradiction'],
            ],
            'uninitializedPropertyMayBeNullAfterAnIssetInAMethodTheConstructorCalls' => [
                'code' => '<?php
                    abstract class A {
                        /** @var ArrayObject<int, int> */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            if (!isset($this->foo)) {
                                echo 1;
                            }
                            echo $this->foo->count();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['RedundantPropertyInitializationCheck'],
            ],
            'uninitializedPropertyMayBeNullAfterAMethodThatComparesItToNull' => [
                'code' => '<?php
                    abstract class A {
                        /** @var ArrayObject<int, int> */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                            echo $this->foo->count();
                            $this->foo = new ArrayObject([1]);
                        }

                        private function init(): void {
                            if ($this->foo === null) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['UninitializedProperty', 'DocblockTypeContradiction'],
            ],
            'uninitializedPropertyCopiedAfterAMethodThatComparesItToNull' => [
                'code' => '<?php
                    abstract class A {
                        /** @var ArrayObject<int, int> */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                            $copy = $this->foo;
                            echo $copy->count();
                        }

                        private function init(): void {
                            if ($this->foo === null) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:37',
                'error_levels' => ['DocblockTypeContradiction'],
            ],
            'uninitializedPropertyCopiedAfterAComparisonToNull' => [
                'code' => '<?php
                    abstract class A {
                        /** @var ArrayObject<int, int> */
                        protected $foo;

                        public function __construct() {
                            if ($this->foo === null) {
                                echo 1;
                            }
                            $copy = $this->foo;
                            echo $copy->count();
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:37',
            ],
            'uninitializedPropertyMayBeNullAfterAComparisonToNullAndAnIsset' => [
                'code' => '<?php
                    abstract class A {
                        /** @var ArrayObject<int, int> */
                        protected $foo;

                        public function __construct() {
                            $this->init();
                            $this->foo = new ArrayObject([1]);
                        }

                        private function init(): void {
                            if ($this->foo === null) {
                                echo 1;
                            }
                            if (!isset($this->foo)) {
                                echo 2;
                            }
                            echo $this->foo->count();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [
                    'UninitializedProperty',
                    'DocblockTypeContradiction',
                    'RedundantPropertyInitializationCheck',
                ],
            ],
            'propertyWithANativeTypeOnlyComparedToNullIsNotSetInTheConstructor' => [
                'code' => '<?php
                    abstract class A {
                        protected ?string $foo;

                        public function __construct() {
                            if ($this->foo !== null) {
                                echo $this->foo;
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['UninitializedProperty'],
            ],
            'uninitializedPropertyGivenToAnotherFunctionNamedIsNull' => [
                'code' => '<?php
                    namespace N;

                    function is_null(string $value): bool {
                        return $value === "null";
                    }

                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            if (is_null($this->foo)) {
                                echo 1;
                            }
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyComparedToNullWithAnOrder' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        protected $foo;

                        public function __construct() {
                            if ($this->foo > null) {
                                echo 1;
                            }
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyInAConstructorWrittenInAnotherCase' => [
                'code' => '<?php
                    final class A {
                        private int $a;

                        public function __Construct() {
                            echo $this->a;
                            $this->a = 5;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyWithoutType' => [
                'code' => '<?php
                    class A {
                        public $foo;

                        public function __construct() {
                            echo strlen($this->foo);
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => ['MixedArgument'],
            ],
            'uninitializedPropertyReadBeforeAnAssignmentUnderAnUnknownName' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $name;

                        public function __construct(string $key) {
                            echo $this->name;
                            $this->$key = "a";
                            $this->name = "b";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
                'error_levels' => ['DynamicPropertyAssignment'],
            ],
            'uninitializedPropertyReadAfterAnAssignmentUnderAnUnknownNameToAnotherObject' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $name;

                        public function __construct(self $other, string $key) {
                            $other->$key = "a";
                            echo $this->name;
                            $this->name = "b";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34',
                'error_levels' => ['DynamicPropertyAssignment'],
            ],
            'uninitializedPropertyReadWhereNoAssignmentUnderAnUnknownNameRan' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $name;

                        public function __construct(bool $set, string $key) {
                            if ($set) {
                                $this->$key = "a";
                            } else {
                                echo $this->name;
                            }
                            $this->name = "b";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:38',
                'error_levels' => ['DynamicPropertyAssignment'],
            ],
            'uninitializedPropertyReadAfterAnAssignmentUnderOneOfTheOtherNames' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $a = "";

                        /** @var string */
                        public $b = "";

                        /** @var string */
                        public $name;

                        /** @param "a"|"b" $key */
                        public function __construct(string $key) {
                            $this->$key = "a";
                            echo $this->name;
                            $this->name = "b";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:34',
            ],
            'uninitializedPropertyReadAfterAnAssignmentUnderOneOfManyOtherNames' => [
                'code' => '<?php
                    final class A {
                        public string $name;

                        public function __construct(stdClass $values) {
                            foreach (["a", "b", "c", "d", "e", "f", "g", "h", "i"] as $key) {
                                $this->$key = $values;
                            }

                            echo $this->name;
                            $this->name = "b";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34',
                'error_levels' => ['UndefinedThisPropertyAssignment', 'DynamicPropertyAssignment'],
            ],
            'offsetWriteToAnObjectThatAnAssignmentUnderAnUnknownNameMayHaveInitializedDoesNotSetIt' => [
                'code' => '<?php
                    final class A {
                        /** @var ArrayObject<int, int> */
                        public ArrayObject $object;

                        public function __construct(string $key) {
                            $this->$key = new ArrayObject();
                            $this->object[] = 1;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['DynamicPropertyAssignment'],
            ],
            'uninitializedPrivatePropertyReadAfterTheParentAssignedAnUnknownName' => [
                'code' => '<?php
                    abstract class Model {
                        public function __construct(string $key) {
                            $this->$key = "a";
                        }
                    }

                    final class User extends Model {
                        private string $role;

                        public function __construct(string $key) {
                            parent::__construct($key);
                            echo $this->role;
                            $this->role = "b";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:34',
                'error_levels' => ['DynamicPropertyAssignment'],
            ],
            'propertyThatAnAssignmentUnderAnUnknownNameMayHaveInitializedIsNotSet' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $name;

                        public function __construct(string $key) {
                            $this->$key = "a";
                            echo $this->name;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['DynamicPropertyAssignment'],
            ],
            'uninitializedPropertyWithANativeTypeTakenByReference' => [
                'code' => '<?php
                    final class Matcher {
                        /** @var array<array-key, string> */
                        private array $matches;

                        public function __construct() {
                            preg_match("/a/", "a", $this->matches);
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'propertyThatAReferenceLeavesNullIsNotSet' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        private $items;

                        public function __construct() {
                            $items = &$this->items;
                            echo gettype($items);
                        }

                        public function count(): int {
                            return count($this->items);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'referenceToAnUninitializedPropertyIsNull' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        private $items;

                        public function __construct() {
                            $items = &$this->items;
                            echo count($items);
                            $items = [];
                        }

                        public function count(): int {
                            return count($this->items);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'referenceToAnUninitializedPropertyWithANativeMixedTypeIsNull' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        private mixed $items;

                        public function __construct() {
                            $items = &$this->items;
                            echo count($items);
                            $items = [];
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'uninitializedPropertyReadBeforeItsReferenceIsWritten' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        private $items;

                        public function __construct() {
                            $items = &$this->items;
                            echo count($this->items);
                            $items = [];
                        }

                        public function count(): int {
                            return count($this->items);
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:40',
            ],
            'itemReferencingAnUninitializedPropertyIsNull' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        private $items;

                        public function __construct() {
                            $all = [&$this->items];
                            echo count($all[0]);
                            $this->items = [];
                        }

                        public function count(): int {
                            return count($this->items);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'referenceToAnUninitializedPropertyWithANativeType' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        private array $items;

                        public function __construct() {
                            $items = &$this->items;
                            $items = [];
                        }

                        public function count(): int {
                            return count($this->items);
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyGivenByReferenceToAParameterThatRefusesNull' => [
                'code' => '<?php
                    final class Matcher {
                        /** @var array<int, int> */
                        private $filled;

                        public function __construct() {
                            $this->fill($this->filled);
                        }

                        /** @param-out array<int, int> $x */
                        private function fill(array &$x): void {
                            $x = [1 => 1];
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyGivenByReferenceToATemplateParameterThatRefusesNull' => [
                'code' => '<?php
                    final class Runner {
                        /** @var array<int, int> */
                        private $filled;

                        public function __construct() {
                            self::fill($this->filled);
                        }

                        /**
                         * @template T as array
                         * @param T $x
                         * @param-out array<int, int> $x
                         */
                        private static function fill(&$x): void {
                            $x = [1 => 1];
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyGivenByReferenceToAParameterWhoseNativeTypeRefusesNull' => [
                'code' => '<?php
                    final class Runner {
                        /** @var array<int, int> */
                        private $filled;

                        public function __construct() {
                            self::fill($this->filled);
                        }

                        /**
                         * @param mixed $x
                         * @param-out array<int, int> $x
                         */
                        private static function fill(array &$x): void {
                            $x = [1 => 1];
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyGivenByReferenceToAClassTemplateThatIsNotNull' => [
                'code' => '<?php
                    /** @template T */
                    final class Filler {
                        /** @param T $x */
                        public function fill(&$x): void {}
                    }

                    final class Runner {
                        /** @var int */
                        private $filled;

                        /** @param Filler<int> $filler */
                        public function __construct(Filler $filler) {
                            $filler->fill($this->filled);
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyAssignmentValue',
            ],
            'uninitializedPropertyTakenByReferenceIsStillNullAfterAComparisonToNull' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        private $name;

                        public function __construct() {
                            $name = &$this->name;
                            if ($this->name === null) {
                                echo 1;
                            }
                            echo strlen($this->name);
                            $name = "a";
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:41',
                'error_levels' => ['PossiblyNullArgument'],
            ],
            'uninitializedPropertyWithANullableNativeTypeComparedToNullBeforeItsReference' => [
                'code' => '<?php
                    final class A {
                        private ?string $name;

                        public function __construct() {
                            if ($this->name === null) {
                                $name = &$this->name;
                                $name = "a";
                            }
                        }
                    }',
                'error_message' => 'UninitializedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33',
            ],
            'referenceToAnUninitializedPropertyIsNullAfterAMethodThatComparesItToNull' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        private $names;

                        public function __construct() {
                            $this->init();
                            $names = &$this->names;
                            echo count($names);
                            $names = [];
                        }

                        private function init(): void {
                            if ($this->names === null) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['DocblockTypeContradiction'],
            ],
            'uninitializedPropertyUnpackedIntoAByReferenceParameter' => [
                'code' => '<?php
                    final class A {
                        /** @var array<int, mixed> */
                        private $items;

                        public function __construct() {
                            self::fill(...$this->items);
                            $this->items = [];
                        }

                        /** @param mixed $x */
                        private static function fill(&...$x): void {
                            $x = [1];
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyOfATraitGivenByReferenceInOnlyOneOfItsClasses' => [
                'code' => '<?php
                    trait Filled {
                        /** @var list<int> */
                        private $items;

                        public function __construct() {
                            self::fill($this->items);
                            $this->items = [];
                        }
                    }

                    final class ByReference {
                        use Filled;

                        /**
                         * @param mixed $x
                         * @param-out list<int> $x
                         */
                        private static function fill(&$x): void {
                            $x = [1];
                        }
                    }

                    final class ByValue {
                        use Filled;

                        /** @param mixed $x */
                        private static function fill($x): void {
                            echo gettype($x);
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertySortedByReference' => [
                'code' => '<?php
                    final class Sorter {
                        /** @var array<int, int> */
                        private $items;

                        public function __construct() {
                            sort($this->items);
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyInANamedArgumentMayBeNull' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $foo;

                        public function __construct() {
                            echo strlen(string: $this->foo);
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['UninitializedProperty'],
                'php_version' => '8.0',
            ],
            'uninitializedPropertyInAnUnpackedListMayBeNull' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $foo;

                        public function __construct() {
                            echo strlen(...[$this->foo]);
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['UninitializedProperty'],
                'php_version' => '8.0',
            ],
            'uninitializedPropertyAsAnOffsetOfAnObjectMayBeNull' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $foo;

                        /** @param ArrayAccess<string, string> $bag */
                        public function __construct(ArrayAccess $bag) {
                            echo $bag[$this->foo];
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['UninitializedProperty'],
                'php_version' => '8.0',
            ],
            'uninitializedPropertyWrittenToAnOffsetOfAnObjectMayBeNull' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $foo;

                        /** @param ArrayAccess<string, string> $bag */
                        public function __construct(ArrayAccess $bag) {
                            $bag["x"] = $this->foo;
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['UninitializedProperty'],
                'php_version' => '8.0',
            ],
            'uninitializedObjectProperty' => [
                'code' => '<?php
                    class Foo {
                        /** @var int */
                        public $bar = 5;
                    }
                    function takesInt(int $i) : void {}
                    class A {
                        /** @var Foo */
                        public $foo;

                        public function __construct(Foo $foo) {
                            takesInt($this->foo->bar);
                            $this->foo = $foo;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'uninitializedPropertyReadWhereAnotherIsAssignedFirst' => [
                'code' => '<?php
                    final class A {
                        private int $b;
                        private string $a;

                        public function __construct(string $a) {
                            $this->b = strlen($this->a);
                            $this->a = $a;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'possiblyNullArg' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;

                        public function __construct() {
                            echo strlen($this->foo);
                            $this->foo = "foo";
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'noCrashOnMagicCall' => [
                'code' => '<?php
                    /** @method void setA() */
                    class A {
                        /** @var string */
                        private $a;

                        public function __construct() {
                            $this->setA();
                        }

                        public function __call(string $var, array $args) {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:5',
            ],
            'reportGoodLocationForPropertyError' => [
                'code' => '<?php
                    class C {
                        /** @var string */
                        public $s;

                        public function __construct() {
                            $this->setS();
                        }

                        public function setS() : void {
                            $this->s = "hello";
                        }
                    }

                    class D extends C {
                        public function setS() : void {
                            // nothing happens here
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:15',
            ],
            'noCrashWhenUnsettingPropertyWithoutDefaultInConstructor' => [
                'code' => '<?php
                    class A {
                        /** @var bool */
                        private $foo;

                        public function __construct() {
                            unset($this->foo);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'propertyOnlyAssignedInAClosureTheConstructorStores' => [
                'code' => '<?php
                    final class A {
                        private Closure $later;
                        private int $a;

                        public function __construct() {
                            $this->init();
                        }

                        private function init(): void {
                            $this->later = function (): void { $this->a = 1; };
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4',
            ],
            'propertyAssignedFirstThenUnsetInConstructor' => [
                'code' => '<?php
                    final class A {
                        private bool $foo;

                        public function __construct() {
                            $this->foo = true;
                            unset($this->foo);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'untypedPropertyAssignedFirstReadInAPrivateMethodTheConstructorCalls' => [
                'code' => '<?php
                    final class Logger {
                        public function log(string $m): void { echo $m; }
                    }

                    final class Service {
                        /** @psalm-suppress MissingPropertyType */
                        private $logger;

                        public function __construct(Logger $logger) {
                            $this->logger = $logger;
                            $this->boot();
                        }

                        private function boot(): void {
                            $this->logger->log("booted");
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:16',
                'error_levels' => ['MixedMethodCall'],
            ],
            'untypedPrivatePropertyOfTheParentReadInAFinalMethodTheConstructorCalls' => [
                'code' => '<?php
                    abstract class Base {
                        /** @psalm-suppress MissingPropertyType */
                        private $legacy;

                        public function __construct() {
                            $this->legacy = "legacy";
                        }

                        final protected function boot(): void {
                            echo $this->legacy;
                        }
                    }

                    final class Child extends Base {
                        private int $n;

                        public function __construct(int $n) {
                            $this->n = $n;
                            parent::__construct();
                            $this->boot();
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11',
                'error_levels' => ['MixedArgument'],
            ],
            'childConstructorAssignsItsPropertyFirstWithoutCallingTheParentConstructor' => [
                'code' => '<?php
                    class ParentClass {
                        protected int $p;

                        public function __construct() {
                            $this->p = 1;
                        }
                    }

                    final class ChildClass extends ParentClass {
                        private string $c;

                        public function __construct(string $c) {
                            $this->c = $c;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:10',
            ],
            'promotedPropertyNotSetInExtendedConstructor' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public string $name,
                        ) {}
                    }

                    class B extends A
                    {
                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyNotSetInExtendedConstructorDeep' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public string $name,
                        ) {}
                    }

                    class B extends A {}

                    class C extends B
                    {
                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyOverwrittenParentConstructorNotCalled' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(
                            public array $abc,
                        ) {}
                    }

                    class B extends A
                    {
                        public array $abc;

                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:38 - Property B::$abc',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variablePropertyAssignmentWithNonLiteralName' => [
                'code' => '<?php
                    class MyClass
                    {
                        protected int $num;

                        public function __construct(string $name)
                        {
                            $this->$name = 5;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['DynamicPropertyAssignment'],
            ],
            'variablePropertyAssignmentUnderAnyName' => [
                'code' => '<?php
                    final class User {
                        public int $id = 0;
                        public string $name = "";
                    }

                    function set(User $user, string $property): void {
                        $user->$property = "x";
                    }',
                'error_message' => 'DynamicPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25',
            ],
            'variablePropertyAssignmentUnderAnyNameOnNullableTemplate' => [
                'code' => '<?php
                    class User {
                        public int $id = 0;
                    }

                    /**
                     * @template T of User
                     * @param T|null $user
                     */
                    function set(?User $user, string $property): void {
                        if ($user !== null) {
                            $user->$property = 5;
                        }
                    }',
                'error_message' => 'DynamicPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29',
            ],
            'variablePropertyAssignmentUnderAnyNameOnAnInterface' => [
                'code' => '<?php
                    interface Entity {}

                    function set(Entity $entity, string $property): void {
                        $entity->$property = 5;
                    }',
                'error_message' => 'DynamicPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25',
            ],
            'variablePropertyAssignmentUnderAConcatenatedName' => [
                'code' => '<?php
                    final class User {
                        public int $user_id = 0;
                    }

                    function set(User $user, string $suffix): void {
                        $user->{"user_" . $suffix} = 5;
                    }',
                'error_message' => 'DynamicPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'variablePropertyAssignmentUnderOneOfSeveralLiteralNamesOneUndefined' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        /** @param "a"|"zz" $n */
                        public function set(string $n): void {
                            $this->$n = "x";
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Instance property A::$zz is not defined',
            ],
            'failedPropertyExistsDoesNotGuardTheAssignment' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(): void {
                            if (!property_exists($this, "zz")) {
                                $this->zz = "x";
                            }
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - Instance property A::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentAfterTheCheckedBranch' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(): void {
                            if (property_exists($this, "zz")) {
                                echo "found";
                            }

                            $this->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29 - Instance property A::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentOfAnotherProperty' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(): void {
                            if (property_exists($this, "zz")) {
                                $this->yy = "x";
                            }
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - Instance property A::$yy is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentInACatchEnteredBeforeTheCheck' => [
                'code' => '<?php
                    final class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        try {
                            if (!property_exists($b, "zz")) {
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $_) {
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29 - Instance property B::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentAfterACatchThatGoesOn' => [
                'code' => '<?php
                    final class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        try {
                            if (!property_exists($b, "zz")) {
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $_) {
                        }

                        $b->zz = "x";
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:25 - Instance property B::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentOnceThePropertyIsUnset' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        if (property_exists($b, "zz")) {
                            unset($b->zz);
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Instance property B::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheReadOfAnotherPropertyInAClassWithAMagicGetter' => [
                'code' => '<?php
                    class A {
                        private int $reads = 0;

                        /** @return mixed */
                        public function __get(string $name) {
                            $this->reads++;

                            return $name;
                        }

                        /** @return mixed */
                        public function read() {
                            return property_exists($this, "zz") ? $this->yy : null;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:67 - Instance property A::$yy is not defined',
            ],
            'propertyExistsDoesNotGuardTheReadOnceAMethodOfAClassWithAMagicGetterUnsetsTheProperty' => [
                'code' => '<?php
                    class A {
                        private int $reads = 0;

                        /** @return mixed */
                        public function __get(string $name) {
                            $this->reads++;

                            return $name;
                        }

                        public function reset(): void {
                            /** @psalm-suppress UndefinedThisPropertyFetch */
                            unset($this->zz);
                        }

                        /** @return mixed */
                        public function read() {
                            if (property_exists($this, "zz")) {
                                $this->reset();
                                return $this->zz;
                            }

                            return null;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:40 - Instance property A::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentOnceItsValueUnsetsThePropertyInAClassWithAMagicSetter' => [
                'code' => '<?php
                    class A {
                        private int $writes = 0;

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                            $this->writes++;
                        }

                        public function reset(): int {
                            /** @psalm-suppress UndefinedThisPropertyFetch */
                            unset($this->zz);

                            return 1;
                        }

                        public function set(): void {
                            if (property_exists($this, "zz")) {
                                $this->zz = $this->reset();
                            }
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:33 - Instance property A::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentOnceAPropertyNamedByAVariableIsUnset' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    /** @param "a"|"zz" $n */
                    function f(B $b, string $n): void {
                        if (property_exists($b, "zz")) {
                            /** @psalm-suppress UndefinedPropertyFetch */
                            unset($b->$n);
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - Instance property B::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentOnceAMethodThatUnsetsThePropertyIsCalled' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function reset(): void {
                            /** @psalm-suppress UndefinedThisPropertyFetch */
                            unset($this->zz);
                        }

                        public function set(): void {
                            if (property_exists($this, "zz")) {
                                $this->reset();
                                $this->zz = "x";
                            }
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:33 - Instance property A::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentOnceAParentMethodThatUnsetsThePropertyIsCalled' => [
                'code' => '<?php
                    abstract class P {
                        public string $a = "";

                        public function reset(): void {
                            /** @psalm-suppress UndefinedThisPropertyFetch */
                            unset($this->zz);
                        }
                    }

                    final class A extends P {
                        public function set(): void {
                            if (property_exists($this, "zz")) {
                                parent::reset();
                                $this->zz = "x";
                            }
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:33 - Instance property A::$zz is not defined',
            ],
            'issetDoesNotGuardTheAssignmentOnceAClosureThatUnsetsThePropertyIsCalled' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(): void {
                            if (isset($this->zz)) {
                                $reset = function (): void {
                                    unset($this->zz);
                                };
                                $reset();
                                $this->zz = "x";
                            }
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:33 - Instance property A::$zz is not defined',
            ],
            'issetDoesNotGuardTheAssignmentOnceAClosureThatPassesTheObjectToAFunctionIsCalled' => [
                'code' => '<?php
                    final class B {
                        public string $a = "";
                    }

                    function forget(B $b): void {
                        /** @psalm-suppress UndefinedPropertyFetch */
                        unset($b->zz);
                    }

                    function f(B $b): void {
                        if (isset($b->zz)) {
                            $reset = function () use ($b): void {
                                forget($b);
                            };
                            $reset();
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:29 - Instance property B::$zz is not defined',
            ],
            'issetDoesNotGuardTheAssignmentOnceTheObjectIsPassedToAFunctionThatUnsetsTheProperty' => [
                'code' => '<?php
                    final class B {
                        public string $a = "";
                    }

                    function forget(B $b): void {
                        /** @psalm-suppress UndefinedPropertyFetch */
                        unset($b->zz);
                    }

                    function f(B $b): void {
                        if (isset($b->zz)) {
                            forget($b);
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:29 - Instance property B::$zz is not defined',
            ],
            'issetDoesNotGuardTheAssignmentOnceABuiltinCallsAFunctionThatUnsetsThePropertyOfTheObject' => [
                'code' => '<?php
                    final class B {
                        public string $a = "";
                    }

                    function forget(B $b): void {
                        /** @psalm-suppress UndefinedPropertyFetch */
                        unset($b->zz);
                    }

                    function f(B $b): void {
                        if (isset($b->zz)) {
                            call_user_func("forget", $b);
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:29 - Instance property B::$zz is not defined',
            ],
            'issetDoesNotGuardTheAssignmentOnceArrayReducePassesTheObjectToAClosureThatUnsetsTheProperty' => [
                'code' => '<?php
                    final class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        if (isset($b->zz)) {
                            array_reduce(
                                [1],
                                function (B $c, int $_i): B {
                                    /** @psalm-suppress UndefinedPropertyFetch */
                                    unset($c->zz);
                                    return $c;
                                },
                                $b,
                            );
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:29 - Instance property B::$zz is not defined',
            ],
            'issetDoesNotGuardTheAssignmentOnceAPropertyOfAnyNameIsUnset' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b, string $s): void {
                        if (isset($b->zz)) {
                            unset($b->$s);
                            $b->zz = 1;
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Instance property B::$zz is not defined',
            ],
            'propertyExistsUnderSeveralLiteralNamesDoesNotGuardTheAssignmentOnceOneOfThemIsUnset' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    /** @param "a"|"zz" $n */
                    function f(B $b, string $n): void {
                        if (property_exists($b, $n)) {
                            /** @psalm-suppress UndefinedPropertyFetch */
                            unset($b->zz);
                            $b->$n = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - Instance property B::$zz is not defined',
            ],
            'issetThatAMagicMethodAnswersDoesNotGuardTheAssignment' => [
                'code' => '<?php
                    final class B {
                        /** @return mixed */
                        public function __get(string $name) {
                            return null;
                        }

                        public function __isset(string $name): bool {
                            return true;
                        }
                    }

                    function f(B $b): void {
                        if (isset($b->zz)) {
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:29 - Instance property B::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentOnceTheObjectIsReassigned' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        if (property_exists($b, "zz")) {
                            $b = new B();
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Instance property B::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheAssignmentOnceTheNameChanges' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        /** @param "a"|"zz" $n */
                        public function set(string $n): void {
                            if (property_exists($this, $n)) {
                                $n = "zz";
                                $this->$n = "x";
                            }
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - Instance property A::$zz is not defined',
            ],
            'propertyExistsDoesNotGuardTheReadOfAnotherPropertyOfAnInterface' => [
                'code' => '<?php
                    interface I {}

                    function read(I $i): void {
                        if (property_exists($i, "zz")) {
                            echo gettype($i->yy);
                        }
                    }',
                'error_message' => 'NoInterfaceProperties - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:42 - Interfaces cannot have properties',
            ],
            'propertyExistsDoesNotGuardTheReadOfAPropertyOfAnotherInterfaceObject' => [
                'code' => '<?php
                    interface I {}

                    function read(I $i, I $j): void {
                        if (property_exists($i, "zz")) {
                            echo gettype($j->zz);
                        }
                    }',
                'error_message' => 'NoInterfaceProperties - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:42 - Interfaces cannot have properties',
            ],
            'propertyExistsDoesNotGuardTheReadOfAnInterfacePropertyOutsideTheCheckedBranch' => [
                'code' => '<?php
                    interface I {}

                    function read(I $i): void {
                        if (property_exists($i, "zz")) {
                            echo 1;
                        }

                        echo gettype($i->zz);
                    }',
                'error_message' => 'NoInterfaceProperties - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:38 - Interfaces cannot have properties',
            ],
            'propertyExistsDoesNotGuardTheReadOfAPropertyOfAMixedValue' => [
                'code' => '<?php
                    /** @param mixed $address */
                    function f($address): void {
                        /** @psalm-suppress MixedArgument */
                        if (property_exists($address, "personal") && $address->personal) {
                            echo 1;
                        }
                    }',
                'error_message' => 'MixedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:70 - Cannot fetch property on mixed var $address',
            ],
            'propertyExistsDoesNotMakeADeclaredPropertyAccessible' => [
                'code' => '<?php
                    class B {
                        private string $a = "";

                        public function get(): string {
                            return $this->a;
                        }
                    }

                    class C {}

                    /**
                     * @param B|C $o
                     * @return mixed
                     */
                    function f(object $o) {
                        if (property_exists($o, "a")) {
                            return $o->a;
                        }

                        return null;
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:36 - Cannot access private property B::$a',
            ],
            'issetInATernaryDoesNotGuardTheAssignmentOfItsResult' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        $b->zz = isset($b->zz) ? 2 : 1;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Instance property B::$zz is not defined',
            ],
            'issetOfAnUndeclaredPropertyThatFailedIsRedundantWhenItFailsAgain' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b, B $c): int {
                        if (isset($b->zz) && isset($c->zz)) {
                            return 1;
                        } elseif (isset($b->zz) && !isset($c->zz)) {
                            return 2;
                        } elseif (!isset($b->zz) && isset($c->zz)) {
                            return 3;
                        }

                        return 0;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:35 - $b->zz is not isset has already been asserted',
            ],
            'issetOfAnUndeclaredPropertyThatSucceededIsRedundantWhenItSucceedsAgain' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b, B $c): int {
                        if (!isset($b->zz) && isset($c->zz)) {
                            return 1;
                        } elseif (!isset($b->zz) && !isset($c->zz)) {
                            return 2;
                        } elseif (isset($b->zz) && isset($c->zz)) {
                            return 3;
                        }

                        return 0;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:35 - $b->zz is isset has already been asserted',
            ],
            'issetOfAPropertyThatFailedIsRedundantWhenTheElseifNegatesIt' => [
                'code' => '<?php
                    class B {
                        public ?string $a = null;
                    }

                    function f(B $b): int {
                        if (isset($b->a)) {
                            return 1;
                        } elseif (!isset($b->a)) {
                            return 2;
                        }

                        return 0;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:35 - $b->a is not isset has already been asserted',
            ],
            'issetDoesNotGuardTheAssignmentOnceThePropertyIsUnsetInABranch' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b, bool $q): void {
                        if (isset($b->zz)) {
                            if ($q) {
                                unset($b->zz);
                            }
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - Instance property B::$zz is not defined',
            ],
            'issetDoesNotGuardTheAssignmentOnceTheObjectIsReassignedInATernary' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b, bool $q): void {
                        if (isset($b->zz)) {
                            $q ? $b = new B() : null;
                            $b->zz = "x";
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Instance property B::$zz is not defined',
            ],
            'undeclaredPropertyIsUndefinedWhereItIsAssignedAfterARead' => [
                'code' => '<?php
                    class B {
                        public string $a = "";
                    }

                    function f(B $b): void {
                        /** @psalm-suppress UndefinedPropertyFetch, MixedAssignment */
                        $old = $b->zz;
                        $b->zz = "x";
                        echo (string) $old;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - Instance property B::$zz is not defined',
            ],
            'variablePropertyAssignmentUnderAnIntName' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(int $i): void {
                            $this->$i = "x";
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29 - Instance property A::${int} is not defined',
            ],
            'variablePropertyAssignmentUnderAnIntLiteralName' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";

                        public function set(): void {
                            $this->{0} = "x";
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29 - Instance property A::$0 is not defined',
            ],
            'variablePropertyAssignmentOfAnotherObjectUnderSeveralLiteralNames' => [
                'code' => '<?php
                    final class B {
                        public string $p = "";
                    }

                    /** @param "p"|"q" $n */
                    function set(B $b, string $n): void {
                        $b->$n = "x";
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - Instance property B::$q is not defined',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesOfASealedMagicClass' => [
                'code' => '<?php
                    /**
                     * @property string $a
                     * @psalm-seal-properties
                     */
                    final class M {
                        public function __set(string $n, mixed $v): void {}
                    }

                    /** @param "a"|"zz" $n */
                    function set(M $m, string $n): void {
                        $m->$n = "x";
                    }',
                'error_message' => 'UndefinedMagicPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - Magic instance property M::$zz is not defined',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesThroughMagicSetter' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        public function __set(string $n, int $v): void {}
                    }

                    /** @param "a"|"b" $n */
                    function set(S $s, string $n): void {
                        $s->$n = "x";
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34 - Argument 2 of S::__set expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesOfAValueNoneOfThemTakes' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public string $b = "";

                        /** @param "a"|"b" $n */
                        public function set(string $n): void {
                            $this->$n = 1;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41 - $this->{$n} with declared type \'string\' cannot be assigned type',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesOfAnObjectWithoutAName' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public int $i = 0;
                    }

                    function getA(): A {
                        return new A();
                    }

                    /** @param "a"|"i" $n */
                    function set(string $n): void {
                        getA()->$n = [];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38 - A::$a|A::$i with declared type',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesOfAValueOnlyPartlyTaken' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public string $b = "";

                        /** @param "a"|"b" $n */
                        public function set(string $n, int|string $v): void {
                            $this->$n = $v;
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41 - $this->{$n} with declared type \'string\' cannot be assigned possibly different type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesOfANullValueNoneTakes' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public int $i = 0;

                        /** @param "a"|"i" $n */
                        public function set(string $n, int|string|null $v): void {
                            $this->$n = $v;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41 - $this->{$n} with non-nullable declared type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variablePropertyAssignmentUnderSeveralLiteralNamesOneReadonly' => [
                'code' => '<?php
                    final class A {
                        public string $a = "";
                        public readonly string $r;

                        public function __construct() {
                            $this->r = "";
                        }

                        /** @param "a"|"r" $n */
                        public function set(string $n): void {
                            $this->$n = "x";
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29 - A::$r is marked readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nullableTypedPropertyNoConstructor' => [
                'code' => '<?php
                    class A {
                        private ?bool $foo;
                    }',
                'error_message' => 'MissingConstructor',
            ],
            'nullableTypedPropertyEmptyConstructor' => [
                'code' => '<?php
                    class A {
                        private ?bool $foo;

                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'typedPropertyEmptyConstructorWithMissingConstructorSuppressed' => [
                'code' => '<?php
                    class A {
                        private ?bool $foo;

                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => ['MissingConstructor'],
            ],
            'untypedPropertyEmptyConstructorWithPropertyNotSetInConstructorSuppressed' => [
                'code' => '<?php
                    class A {
                        public $foo;

                        public function __construct() {}

                        public function fill(): void {
                            $this->foo = "a";
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32'
                    . ' - Property A::$foo does not have a declared type - consider string',
                'error_levels' => ['PropertyNotSetInConstructor'],
            ],
            'untypedPropertyInheritedConstructorWithPropertyNotSetInConstructorSuppressed' => [
                'code' => '<?php
                    class A {
                        public function __construct() {}
                    }

                    class B extends A {
                        public $foo;

                        public function fill(): void {
                            $this->foo = "a";
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32'
                    . ' - Property B::$foo does not have a declared type - consider string',
                'error_levels' => ['PropertyNotSetInConstructor'],
            ],
            'nullableTypedPropertyUseBeforeInitialised' => [
                'code' => '<?php
                    class A {
                        private ?bool $foo;

                        public function __construct() {
                            echo $this->foo;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'nullableTypedPropertyNoConstructorWithDocblock' => [
                'code' => '<?php
                    class A {
                        /** @var ?bool */
                        private ?bool $foo;
                    }',
                'error_message' => 'MissingConstructor',
            ],
            'nullableTypedPropertyEmptyConstructorWithDocblock' => [
                'code' => '<?php
                    class A {
                        /** @var ?bool */
                        private ?bool $foo;

                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'nullableTypedPropertyUseBeforeInitialisedWithDocblock' => [
                'code' => '<?php
                    class A {
                        /** @var ?bool */
                        private ?bool $foo;

                        public function __construct() {
                            echo $this->foo;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
            ],
            'badStaticPropertyDefault' => [
                'code' => '<?php
                    class TestStatic {
                        /**
                         * @var array<string, bool>
                         */
                        public static $test = ["string-key" => 1];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'addNullToMixedAfterNullablePropertyFetch' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var mixed
                         */
                        public $foo;
                    }

                    function takesString(string $s) : void {}

                    function takesA(?A $a) : void {
                        /**
                         * @psalm-suppress PossiblyNullPropertyFetch
                         * @psalm-suppress MixedArgument
                         */
                        takesString($a->foo);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'catchBadArrayStaticProperty' => [
                'code' => '<?php
                    namespace Bar;

                    class Foo {}
                    class A {
                        /** @var array<string, object> */
                        public array $map = [];

                        /**
                         * @param string $class
                         */
                        public function get(string $class) : void {
                            $this->map[$class] = 5;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'preventArrayPushOnArrayValue' => [
                'code' => '<?php
                    class MyClass {
                        /**
                         * @var int[]
                         */
                        private $prop = [];

                        /**
                         * @return void
                         */
                        public function foo() {
                            array_push($this->prop, "bad");
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'overriddenConstructorCalledMethod' => [
                'code' => '<?php
                    class ParentClass {
                        private string $prop;

                        public function __construct() {
                            $this->init();
                        }

                        public function init(): void {
                            $this->prop = "zxc";
                        }
                    }

                    class ChildClass extends ParentClass {
                        public function init(): void {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'backedPropertyWithGetHookNotSetInConstructor' => [
                'code' => '<?php
                    final class A {
                        public int $prop { get => $this->prop * 2; }

                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'abstractPropertyWithoutGetHookReadInConstructor' => [
                'code' => '<?php
                    abstract class Counter {
                        abstract public int $initial { set; }

                        public int $value;

                        public function __construct() {
                            $this->value = $this->initial;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'backedPropertyWithAnAbstractHookReadInConstructor' => [
                'code' => '<?php
                    abstract class Counter {
                        abstract public int $initial { get => $this->initial; set; }

                        public function __construct() {
                            echo $this->initial;
                            $this->initial = 1;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'backedPropertyWithGetHookReadInConstructor' => [
                'code' => '<?php
                    final class Counter {
                        public int $initial { get => $this->initial * 2; }

                        public int $value;

                        public function __construct() {
                            $this->value = $this->initial;
                            $this->initial = 1;
                        }
                    }',
                'error_message' => 'UninitializedProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'backedPropertyWithShortSetHookNotSetInConstructor' => [
                'code' => '<?php
                    final class A {
                        public int $prop { set => $value * 2; }

                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyWithSameNameUndefined' => [
                'code' => '<?php
                    class Foo {}

                    class Bar {
                        public int $id = 3;

                        public function __construct(Foo $model) {
                            echo $model->id;
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'missingPropertyTypeWithDocblock' => [
                'code' => '<?php
                    class C {
                        /**
                         * @varr int
                         */
                        public $var;
                    }',
                'error_message' => 'MissingPropertyType',
            ],
            'promotedPrivateProperty' => [
                'code' => '<?php
                    class A {
                        public function __construct(private int $foo = 5) {}
                    }

                    echo (new A)->foo;',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typedPropertyBeforePhp74' => [
                'code' => '<?php
                    final class A {
                        public int $foo = 0;
                    }',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - '
                    . 'Typed properties are only available in PHP 7.4 and later, but A::$foo uses one',
                'error_levels' => [],
                'php_version' => '7.3',
            ],
            'typedStaticPropertyInTraitBeforePhp74' => [
                'code' => '<?php
                    trait T {
                        private static ?string $name = null;
                    }',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:40 - '
                    . 'Typed properties are only available in PHP 7.4 and later, but T::$name uses one',
                'error_levels' => [],
                'php_version' => '7.3',
            ],
            'promotedPropertyBeforePhp8' => [
                'code' => '<?php
                    final class A {
                        public function __construct(private int $foo) {}
                    }',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:53 - '
                    . 'Constructor property promotion is only available in PHP 8.0 and later, but A::$foo uses it',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'promotedPropertyInTraitBeforePhp8' => [
                'code' => '<?php
                    trait T {
                        public function __construct(protected string $name) {}
                    }

                    final class A {
                        use T;
                    }',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:53 - '
                    . 'Constructor property promotion is only available in PHP 8.0 and later, but T::$name uses it',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'promotedPropertyInAnonymousClassBeforePhp8' => [
                'code' => '<?php
                    $a = new class (1) {
                        public function __construct(public int $foo) {}
                    };',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:53 - '
                    . 'Constructor property promotion is only available in PHP 8.0 and later',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'undefinedClassInDocblockOfTypedPropertyIsReportedAtTheDocblock' => [
                'code' => '<?php
                    class A {
                        /** @var class-string<Foobar> */
                        public string $s = "";
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:34 - Docblock-defined class, interface or enum named Foobar does not exist',
            ],
            'mismatchingDocblockOfTypedPropertyIsReportedAtTheDocblock' => [
                'code' => '<?php
                    class A {
                        /** @var array */
                        public string $s = [];
                    }',
                'error_message' => 'MismatchingDocblockPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:34 - Property A::$s has wrong type',
            ],
            'overwritePropertyType' => [
                'code' => '<?php
                    class A {
                        /** @var array */
                        public string $s = [];
                    }',
                'error_message' => 'MismatchingDocblockPropertyType',
            ],
            'mismatchingDocblockPropertyTypeShowsExactType' => [
                'code' => '<?php
                    class A {
                        /** @var numeric-string */
                        public int $s;
                    }',
                'error_message' => 'MismatchingDocblockPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:34'
                    . ' - Property A::$s has wrong type \'numeric-string\', should be \'int',
            ],
            'possiblyNullOnFunctionCallNotCoalesced' => [
                'code' => '<?php
                    function getC() : ?C {
                        return rand(0, 1) ? new C() : null;
                    }

                    function foo() : void {
                        echo getC()->id;
                    }

                    class C {
                        public int $id = 1;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'noCrashWhenCallingMagicSet' => [
                'code' => '<?php
                    class A {
                        public function __set(string $s, mixed $value) : void {}
                    }

                    (new A)->__set("foo");',
                'error_message' => 'TooFewArguments',
            ],
            'noCrashWhenCallingMagicGet' => [
                'code' => '<?php
                    class A {
                        public function __get(string $s) : mixed {}
                    }

                    (new A)->__get();',
                'error_message' => 'TooFewArguments',
            ],
            'staticReadOfNonStaticProperty' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $prop = 1;
                    }
                    echo A::$prop;
                ',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'undefinedStaticPropertyFetchAfterExtract' => [
                'code' => '<?php
                    final class A {}

                    /** @param array<string, mixed> $values */
                    function f(array $values): void {
                        extract($values);

                        echo A::$prop;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'staticReadOfNonStaticPropertyUnderALiteralName' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $prop = 1;
                    }
                    echo A::${"prop"};
                ',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'staticWriteToNonStaticProperty' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $prop = 1;
                    }
                    A::$prop = 42;
                ',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'nonStaticReadOfStaticProperty' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public static $prop = 1;
                    }
                    echo (new A)->prop;
                ',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'nonStaticWriteToStaticProperty' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public static $prop = 1;
                    }
                    (new A)->prop = 42;
                ',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'nativeMixedPropertyWithNoConstructor' => [
                'code' => <<< 'PHP'
                    <?php
                    class A {
                        public mixed $foo;
                    }
                PHP,
                'error_message' => 'MissingConstructor',
            ],
            'nullsafePropertyIdenticalToNullDoesNotNarrowTheReceiverInTheBranch' => [
                'code' => '<?php
                    final class B {
                        public ?string $value = null;
                        public function m(): int { return 1; }
                    }

                    final class A {
                        public ?B $b = null;
                    }

                    function t(A $a): void {
                        if ($a->b?->value === null) {
                            echo $a->b->value;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyLooselyEqualToNullDoesNotNarrowTheReceiverInTheBranch' => [
                'code' => '<?php
                    final class B {
                        public ?string $value = null;
                        public function m(): int { return 1; }
                    }

                    final class A {
                        public ?B $b = null;
                    }

                    function t(A $a): void {
                        if ($a->b?->value == null) {
                            echo $a->b->value;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyNotIssetDoesNotNarrowTheReceiverInTheBranch' => [
                'code' => '<?php
                    final class B {
                        public ?string $value = null;
                        public function m(): int { return 1; }
                    }

                    final class A {
                        public ?B $b = null;
                    }

                    function t(A $a): void {
                        if (!isset($a->b?->value)) {
                            echo $a->b->value;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'mixedObjectOfPropertyAssignmentIsNamed' => [
                'code' => '<?php
                    function f(): mixed { return 1; }
                    f()->name = "x";',
                'error_message' => 'MixedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - f() of type mixed cannot be assigned to',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAMixedValueAssignedAfterAConditionOnItIsMixed' => [
                'code' => '<?php
                    /** @param mixed $response */
                    function f($response, bool $b): void {
                        if ($response->error === false && $b) {
                            $response->error = "text";
                            echo strlen($response->error);
                        }
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41',
                'error_levels' => ['MixedPropertyFetch', 'MixedPropertyAssignment'],
            ],
            'propertyOfAMixedValueReadAfterItIsAssignedIsAFetchOnTheMixedValue' => [
                'code' => '<?php
                    /** @param mixed $response */
                    function f($response): void {
                        $response->error = "text";
                        echo $response->error;
                    }',
                'error_message' => 'MixedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30',
                'error_levels' => ['MixedPropertyAssignment'],
            ],
            'arrayOffsetObjectOfPropertyAssignmentIsNamed' => [
                'code' => '<?php
                    function f(array $metadata, int $i, string $column): void {
                        $metadata[$i]->name = $column;
                    }',
                'error_message' => 'MixedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - $metadata[$i] of type mixed cannot be assigned to',
            ],
            'closureCallObjectOfPropertyAssignmentIsNamedOnOneLine' => [
                'code' => '<?php
                    (function () {
                        return null;
                    })()->name = "x";',
                'error_message' => 'NullPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:21 - (function () { return null; })() of type null cannot be assigned to',
            ],
            'nullObjectOfPropertyAssignmentIsNamed' => [
                'code' => '<?php
                    function f(): null { return null; }
                    f()->name = "x";',
                'error_message' => 'NullPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - f() of type null cannot be assigned to',
            ],
            'nullableObjectOfPropertyAssignmentIsNamed' => [
                'code' => '<?php
                    function f(): ?stdClass { return null; }
                    f()->name = "x";',
                'error_message' => 'PossiblyNullPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - f() with possibly null type',
            ],
            'partialApplicationInTheObjectOfPropertyAssignmentIsNamed' => [
                'code' => '<?php
                    function wrap(Closure $c): ?stdClass { return rand(0, 1) ? null : new stdClass; }
                    function add(int $a, int $b): int { return $a + $b; }
                    wrap(add(1, ?))->x = 1;',
                'error_message' => 'PossiblyNullPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:21 - wrap(add(1, ?)) with possibly null type',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'nonObjectOfPropertyAssignmentIsNamed' => [
                'code' => '<?php
                    function f(): int { return 1; }
                    f()->name = "x";',
                'error_message' => 'InvalidPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - f() with non-object type',
            ],
            'possiblyNonObjectOfPropertyAssignmentIsNamed' => [
                'code' => '<?php
                    function f(): int|stdClass { return 1; }
                    f()->name = "x";',
                'error_message' => 'PossiblyInvalidPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - f() with possible non-object type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullObjectOfPropertyFetchIsNamed' => [
                'code' => '<?php
                    function f(): null { return null; }
                    echo f()->name;',
                'error_message' => 'NullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Cannot get property on null variable f',
            ],
            'possiblyNullObjectOfPropertyFetchIsNamed' => [
                'code' => '<?php
                    function f(): ?stdClass { return null; }
                    echo f()->name;',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Cannot get property on possibly null variable f() of type',
            ],
            'invalidObjectOfMethodCallIsNamed' => [
                'code' => '<?php
                    function f(): int { return 1; }
                    f()->m();',
                'error_message' => 'InvalidMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Cannot call method on int variable f',
            ],
            'possiblyInvalidObjectOfMethodCallIsNamed' => [
                'code' => '<?php
                    function f(): int|stdClass { return 1; }
                    f()->m();',
                'error_message' => 'PossiblyInvalidMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Cannot call method on possible int variable f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'notSetWhenTheChildOverridesTheMethodOfAParentClass' => [
                'code' => '<?php
                    abstract class Event {
                        protected string $uniqueId;

                        protected function generateUniqueId(): void {
                            $this->uniqueId = "test";
                        }
                    }

                    final class SomeEvent extends Event {
                        protected function generateUniqueId(): void {}

                        public function __construct() {
                            $this->generateUniqueId();
                        }
                    }',
                'error_message' => 'Property SomeEvent::$uniqueId is not defined in constructor',
            ],
            'propertyAssignedByAPrivateMethodNamedAsThePrivateOneThatAnInheritedMethodCallsIsKept' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        private function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        public function reset(): void {
                            $this->afterSale();
                        }

                        private function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAPrivateMethodNamedAsThePrivateOneThatATraitMethodCallsStillReportsTheComparison' => [
                'code' => '<?php
                    trait Sells {
                        public function finish(): void {
                            $this->afterSale();
                        }

                        private function afterSale(): void {}
                    }

                    abstract class Machine {
                        use Sells;

                        protected int $coins = 0;
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        public function reset(): void {
                            $this->afterSale();
                        }

                        private function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideIsKeptAfterACallOfTheParentMethodItOverrides' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->sellOne();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        private function sellOne(): void {
                            parent::afterSale();
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'propertyThatTheOverrideAnInheritedMethodCallsDoesNotAssignIsKept' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;

                        protected function finish(): void {
                            $this->afterSale();
                        }

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        private int $sales = 0;

                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->sales++;
                        }

                        public function getSales(): int {
                            return $this->sales;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideIsKeptAfterAnInheritedMethodCallingTheMethodOnSelf' => [
                'code' => '<?php
                    abstract class Machine {
                        protected int $coins = 0;
                        protected function finish(): void {
                            self::afterSale();
                        }
                        protected function afterSale(): void {}
                    }

                    final class C extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();
                            return $this->coins === 0 ? "a" : "b";
                        }
                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticPropertyAssignedByAnOverrideIsKeptAfterAnInheritedMethodCallingTheMethodOnSelf' => [
                'code' => '<?php
                    abstract class Machine {
                        public static int $total = 0;
                        public static function finish(): void {
                            self::afterSale();
                        }
                        protected static function afterSale(): void {}
                    }

                    final class C extends Machine {
                        #[Override]
                        protected static function afterSale(): void {
                            self::$total = 0;
                        }
                    }

                    function f(): string {
                        Machine::$total = 2;
                        C::finish();
                        return Machine::$total === 0 ? "a" : "b";
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideIsKeptAfterAnInheritedMethodCallingTheMethodOfItsOwnParent' => [
                'code' => '<?php
                    abstract class Base {
                        protected int $coins = 0; protected function afterSale(): void {}
                    }

                    abstract class Machine extends Base {
                        public function finish(): void {
                            Base::afterSale();
                        }
                    }

                    final class C extends Machine {
                        public function f(): string {
                            $this->coins = 2;
                            $this->finish();
                            return $this->coins === 0 ? "a" : "b";
                        }
                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'propertyAssignedByAnOverrideIsKeptAfterAMethodOfTheTraitOfTheParentCallingTheMethodOnSelf' => [
                'code' => '<?php
                    trait Sells {
                        protected function finish(): void {
                            self::afterSale();
                        }
                    }

                    abstract class Machine {
                        use Sells;

                        protected int $coins = 0;

                        protected function afterSale(): void {}
                    }

                    final class CoffeeMachine extends Machine {
                        public function sell(): string {
                            $this->coins = 2;
                            $this->finish();

                            return $this->coins === 0 ? "empty" : "not empty";
                        }

                        #[Override]
                        protected function afterSale(): void {
                            $this->coins = 0;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'notSetInFinalMethodOfAParentClassThatSetsAnotherProperty' => [
                'code' => '<?php
                    abstract class Event {
                        protected string $uniqueId;

                        protected string $when;

                        final protected function generateUniqueId(): void {
                            $this->uniqueId = "test";
                        }
                    }

                    final class SomeEvent extends Event {
                        public function __construct() {
                            $this->generateUniqueId();
                        }
                    }',
                'error_message' => 'Property SomeEvent::$when is not defined in constructor',
            ],
            'notSetByAParentConstructorThatTheChildDoesNotCall' => [
                'code' => '<?php
                    trait CreatedAt {
                        protected DateTimeImmutable $createdAt;

                        private function onCreated(): void {
                            $this->createdAt = new DateTimeImmutable();
                        }
                    }

                    class Foo {
                        use CreatedAt;

                        public function __construct() {
                            $this->onCreated();
                        }
                    }

                    class Bar extends Foo {
                        public function __construct() {}
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:18',
            ],
            'setByAParentConstructorOnlyForTheChildrenImplementingAnInterface' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    abstract class Command {
                        public function __construct() {
                            if ($this instanceof HasName) {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    final class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:17',
            ],
            'setByAParentConstructorOnlyForTheSubclassesOfTheClass' => [
                'code' => '<?php
                    abstract class Command {
                        public function __construct() {
                            if (is_subclass_of($this, Plain::class)) {
                                $this->setUp();
                            }
                        }

                        abstract protected function setUp(): void;
                    }

                    class Plain extends Command {
                        public string $result;

                        protected function setUp(): void {
                            $this->result = "set";
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:13',
            ],
            'notSetByATraitMethodCalledByItsAliasWhileTheClassOverridesTheName' => [
                'code' => '<?php
                    trait T {
                        protected function init(): void {}
                    }

                    class A {
                        use T { init as alias; }

                        protected int $prop;

                        protected function init(): void {
                            $this->prop = 1;
                        }

                        public function __construct() {
                            $this->alias();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'notSetByAnInheritedTraitMethodCalledByItsAliasWhileTheParentOverridesTheName' => [
                'code' => '<?php
                    trait T {
                        protected function init(): void {}
                    }

                    class P {
                        use T { init as alias; }

                        protected int $prop;

                        public function __construct() {
                            $this->init();
                        }

                        protected function init(): void {
                            $this->prop = 1;
                        }
                    }

                    class B extends P {
                        public function __construct() {
                            $this->alias();
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:27 - Property B::$prop is not defined in constructor of B',
            ],
            'propertyMapWrongCasePropertyIsUndefined' => [
                'code' => '<?php
                    function foo(DOMDocumentType $t): string {
                        return $t->publicid;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'issetOnATypedPropertyThatAParentConstructorSetsIsRedundantInTheChild' => [
                'code' => '<?php
                    class Base {
                        public string $name;

                        public function __construct() {
                            $this->name = "x";
                        }
                    }

                    final class Child extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }

                    function hasName(Child $child): bool {
                        if (isset($child->name)) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullCoalescingOnATypedPropertyThatNoConstructorSetsKeepsTheNullableConcatenation' => [
                'code' => '<?php
                    final class Box {
                        public ?string $tag;

                        public function __construct() {
                        }
                    }

                    function tag(Box $box): void {
                        $t = $box->tag ?? null;
                        $box->tag .= "x";
                    }',
                'error_message' => 'PossiblyNullOperand',
                'error_levels' => ['MissingConstructor', 'PropertyNotSetInConstructor'],
                'php_version' => '8.0',
            ],
            'issetOnADocblockTypedPropertyIsRedundant' => [
                'code' => '<?php
                    final class Book {
                        /** @var string */
                        public $name = "x";
                    }

                    function hasName(Book $book): bool {
                        if (isset($book->name)) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOnATypedPropertyWithADefaultIsRedundant' => [
                'code' => '<?php
                    final class Book {
                        public string $name = "x";
                    }

                    function hasName(Book $book): bool {
                        if (isset($book->name)) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOnAPromotedPropertyIsRedundant' => [
                'code' => '<?php
                    final class Book {
                        public function __construct(public string $name) {
                        }
                    }

                    function hasName(Book $book): bool {
                        if (isset($book->name)) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOnATypedPropertyThatAConstructorSetsIsRedundant' => [
                'code' => '<?php
                    final class Book {
                        public string $name;

                        public function __construct() {
                            $this->name = "x";
                        }
                    }

                    function hasName(Book $book): bool {
                        if (isset($book->name)) {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - Type string for $book->name is always isset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullAssignedToAStaticProperty' => [
                'code' => '<?php
                    final class A {
                        public static int $i = 0;
                    }

                    A::$i = null;',
                'error_message' => 'PossiblyNullPropertyAssignmentValue',
            ],
            'possiblyNullAssignedToAStaticProperty' => [
                'code' => '<?php
                    final class A {
                        public static int $i = 0;

                        public static function set(?int $i): void {
                            self::$i = $i;
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyAssignmentValue',
            ],
            'possiblyFalseAssignedToAStaticProperty' => [
                'code' => '<?php
                    final class A {
                        public static int $i = 0;

                        public static function set(int|false $i): void {
                            self::$i = $i;
                        }
                    }',
                'error_message' => 'PossiblyFalsePropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullOfAValueDoesNotMakeItPossiblyValidForANullableStaticProperty' => [
                'code' => '<?php
                    final class A {
                        public static ?int $i = null;

                        public static function set(?string $s): void {
                            self::$i = $s;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'boolAssignedToAPropertyOfTrue' => [
                'code' => '<?php
                    final class A {
                        /** @var true */
                        public bool $p = true;
                    }

                    function f(A $a, bool $b): void {
                        $a->p = $b;
                    }',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'possiblyFalseAssignedToAPropertyOfTrueOrInt' => [
                'code' => '<?php
                    final class A {
                        public true|int $p = 1;

                        public function set(int|false $i): void {
                            $this->p = $i;
                        }
                    }',
                'error_message' => 'PossiblyFalsePropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'possiblyFalseAssignedToAStaticPropertyOfTrueOrInt' => [
                'code' => '<?php
                    final class A {
                        public static true|int $p = 1;

                        public static function set(int|false $i): void {
                            self::$p = $i;
                        }
                    }',
                'error_message' => 'PossiblyFalsePropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'stringableAssignedToAStringPropertyUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    final class A {
                        public string $s = "";

                        public function set(S $s): void {
                            $this->s = $s;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'stringableAssignedToAStaticStringPropertyUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    final class A {
                        public static string $s = "";

                        public static function set(S $s): void {
                            self::$s = $s;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'stringableAssignedToANonEmptyStringPropertyUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    final class A {
                        /** @var non-empty-string */
                        public string $s = "a";

                        public function set(S $s): void {
                            $this->s = $s;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'stringableAssignedToANonEmptyStringStaticPropertyUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    final class A {
                        /** @var non-empty-string */
                        public static string $s = "a";

                        public static function set(S $s): void {
                            self::$s = $s;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'stringableAssignedToADocblockStringPropertyUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    final class A {
                        /** @var string */
                        public $s = "";

                        public function set(S $s): void {
                            $this->s = $s;
                        }
                    }',
                'error_message' => 'ImplicitToStringCast',
            ],
            'optionalObjectShapePropertyReadsAsNullableNotAsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param object{p?: bool} $o */
                    function f(object $o): bool {
                        return $o->p;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
        ];
    }
}
