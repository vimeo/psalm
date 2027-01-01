<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Issue\LooseEqualityComparison;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\BeforeAddIssueInterface;
use Psalm\Plugin\EventHandler\Event\BeforeAddIssueEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function getcwd;

use const DIRECTORY_SEPARATOR;

final class LooseEqualityComparisonTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    #[Override]
    protected function makeConfig(): Config
    {
        $config = parent::makeConfig();
        $config->setCustomErrorLevel('LooseEqualityComparison', Config::REPORT_ERROR);
        $config->addClassComparedByValue('Money');
        $config->addClassComparedByValue('\Amount');
        $config->addClassComparedByValue('Vendor\MONEY');

        return $config;
    }

    /**
     * @param list<string> $expected each `line:column message` reported, in order
     */
    #[DataProvider('providerReportedOnce')]
    public function testReportedOnce(string $code, array $expected, string $php_version = '8.1'): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion($php_version, 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            $expected,
            array_map(
                static fn(IssueData $issue): string => $issue->type === 'LooseEqualityComparison'
                    ? $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message
                    : $issue->type . ' ' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testBeforeAddIssueReceivesLooseEqualityFromNonReportableFile(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->full_run = true;

        $generated_file = (string) getcwd() . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'view.php';
        $codebase = $this->project_analyzer->getCodebase();
        self::assertFalse($codebase->config->reportIssueInFile('LooseEqualityComparison', $generated_file));

        $event_handler = new class implements BeforeAddIssueInterface
        {
            /** @var list<bool> */
            public static array $fixable = [];

            #[Override]
            public static function beforeAddIssue(BeforeAddIssueEvent $event): ?bool
            {
                if ($event->getIssue() instanceof LooseEqualityComparison) {
                    self::$fixable[] = $event->isFixable();
                }

                return null;
            }
        };
        (new PluginRegistrationSocket($codebase->config, $codebase))
            ->registerHooksFromClass($event_handler::class);

        $this->addFile(
            $generated_file,
            '<?php
                $a = random_int(0, 1);
                /** @var string $b */
                $b = (string) random_int(0, 1);
                $strict = $a == 1;
                $loose = $a == $b;
                $compared_by_value = new DateTimeImmutable() == new DateTimeImmutable();',
        );
        $this->analyzeFile($generated_file, new Context());
        self::assertFalse($codebase->config->reportIssueInFile('LooseEqualityComparison', $generated_file));

        self::assertSame([true, false], $event_handler::$fixable);
        self::assertSame([], IssueBuffer::getIssuesDataForFile($generated_file));
    }

    /**
     * @return iterable<string, array{code: string, expected: list<string>, php_version?: string}>
     * @psalm-pure
     */
    public static function providerReportedOnce(): iterable
    {
        return [
            'loopBodyAndConditionAnalysedSeveralTimes' => [
                'code' => '<?php
                    function f(int $n): int {
                        $a = 0;
                        $s = "";
                        for ($i = 0; $i != $n; $i++) {
                            if ($a == 1) {
                                $s .= "x";
                            }
                            while ($s <> "xxx") {
                                $s .= "x";
                            }
                            $a = $a + 1;
                        }
                        return $a;
                    }',
                'expected' => [
                    '5:38 != uses loose comparison; use !== for strict comparison',
                    '6:33 == uses loose comparison; use === for strict comparison',
                    '9:36 <> uses loose comparison; use !== for strict comparison',
                ],
            ],
            'nestedConditionsAssertTernaryAndClosures' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f(int $a, string $b, $m, float $e): bool {
                        assert($e == 1.5);
                        $t = $b == "x" ?: null;
                        $c = static fn(int $x): bool => $x == $a;
                        $d = function (string $y) use ($b): bool { return $y != $b; };
                        if (($a == 2 && $b == "y") || !($m == 3)) {
                            return $c(1) || $d("z") || $t;
                        } elseif ($m == $a) {
                            return true;
                        }
                        return $a == 5 ? true : ($b == "q");
                    }',
                'expected' => [
                    '4:32 == uses loose comparison; use === for strict comparison',
                    '5:30 == uses loose comparison; use === for strict comparison',
                    '6:57 == uses loose comparison; use === for strict comparison',
                    '7:75 != uses loose comparison; use !== for strict comparison',
                    '8:30 == uses loose comparison; use === for strict comparison',
                    '8:41 == uses loose comparison; use === for strict comparison',
                    '8:57 == uses loose comparison; use === for strict comparison',
                    '10:35 == uses loose comparison; use === for strict comparison',
                    '13:32 == uses loose comparison; use === for strict comparison',
                    '13:50 == uses loose comparison; use === for strict comparison',
                ],
            ],
            'assignmentInConditionAndMatchArm' => [
                'code' => '<?php
                    /** @param list<int|string> $xs */
                    function f(array $xs, int $n): int {
                        foreach ($xs as $v) {
                            if (($y = $v) == 1) {} elseif ($y == 2) {}
                        }
                        return match (true) { $n == 3 => 1, default => 2 };
                    }',
                'expected' => [
                    '5:33 == uses loose comparison; use === for strict comparison',
                    '5:60 == uses loose comparison; use === for strict comparison',
                    '7:47 == uses loose comparison; use === for strict comparison',
                ],
            ],
            'switchIsNotReportedButAComparisonWrittenInACaseIs' => [
                'code' => '<?php
                    function f(int $a, string $b): int {
                        switch ($a) {
                            case 1:
                            case 2:
                                return 1;
                            default:
                                break;
                        }
                        switch (true) {
                            case $b == "x":
                                return 2;
                            case $a === 3:
                                return 3;
                        }
                        return match ($a) {
                            4 => 4,
                            default => 0,
                        };
                    }',
                'expected' => [
                    '11:34 == uses loose comparison; use === for strict comparison',
                ],
            ],
            'traitMethodAnalysedForEachClass' => [
                'code' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                    }
                    final class B {
                        use T;
                        public string $v = "";
                    }',
                'expected' => [
                    '4:36 == uses loose comparison; use === for strict comparison',
                ],
            ],
            'objectsInATraitOneClassComparesAndIntsInAnother' => [
                'code' => '<?php
                    trait T {
                        public function same(): bool {
                            return $this->a == $this->b;
                        }
                    }
                    final class A {
                        use T;
                        public function __construct(public stdClass $a, public stdClass $b) {}
                    }
                    final class B {
                        use T;
                        public int $a = 0;
                        public int $b = 0;
                    }',
                'expected' => [
                    '4:36 == uses loose comparison; use === for strict comparison',
                ],
            ],
            'classConstantPropertyDefaultAndParamDefault' => [
                'code' => '<?php
                    const ONE = 1;
                    final class A {
                        public const IS_ONE = ONE == 1;
                        public bool $p = self::IS_ONE != false;
                        public function f(bool $q = ONE == 2): bool {
                            return $q;
                        }
                    }',
                'expected' => [
                    '6:53 == uses loose comparison; use === for strict comparison',
                    'TypeDoesNotContainType 6',
                    '4:47 == uses loose comparison; use === for strict comparison',
                    '5:42 != uses loose comparison; use !== for strict comparison',
                ],
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'strictComparison' => [
                'code' => '<?php
                    function f(int $a, string $b): bool {
                        return $a === 1 || $b !== "x";
                    }',
            ],
            'switch' => [
                'code' => '<?php
                    function f(int $a): int {
                        switch ($a) {
                            case 1:
                                return 1;
                            case 2:
                            case 3:
                                return 2;
                        }
                        return 0;
                    }',
            ],
            'nativeObjectsComparedByValue' => [
                'code' => '<?php
                    function f(
                        DateTimeImmutable $a,
                        DateTime $b,
                        DateTimeInterface $c,
                        DateTimeZone $z,
                        GMP $g
                    ): bool {
                        return $a == $b || $b != $c || $z == $z || $g == $g || $a <> $c;
                    }',
            ],
            'bcMathNumber' => [
                'code' => '<?php
                    function f(BcMath\Number $a, BcMath\Number $b): bool {
                        return $a == $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'comparedByValueUnionsNullablesSubclassesAndStatic' => [
                'code' => '<?php
                    class MyDate extends DateTimeImmutable {
                        public function same(self $other): bool {
                            return $this == $other;
                        }
                        /** @return static */
                        public function me() {
                            return $this;
                        }
                    }
                    interface Timestamp extends DateTimeInterface {}
                    /**
                     * @param DateTime|DateTimeImmutable $a
                     */
                    function f($a, ?MyDate $b, ?DateTimeInterface $c, Timestamp $t, MyDate $m): bool {
                        return $a == $b || $b == $c || $t != $m || $m->me() == $m;
                    }',
            ],
            'comparedByValueTemplateAndIntersection' => [
                'code' => '<?php
                    interface Tagged {}
                    /**
                     * @template T of DateTimeInterface
                     * @param T $a
                     * @param T $b
                     * @param DateTimeInterface&Tagged $c
                     * @param Tagged&DateTimeImmutable $d
                     */
                    function f($a, $b, $c, $d): array {
                        return [$a == $b, $c == $a, $d == $c];
                    }',
            ],
            'configuredClassComparedByValueAndInterface' => [
                'code' => '<?php
                    class Money {
                        public int $amount = 0;
                    }
                    final class Price extends Money {}
                    interface Amount {}
                    final class Total implements Amount {}
                    function f(Money $a, Price $b, Amount $c, Total $d): bool {
                        return $a == $b && $c != $d;
                    }',
            ],
            'configuredClassPsalmDoesNotKnow' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedDocblockClass
                     * @param Vendor\Money $a
                     * @param ?Vendor\Money $b
                     */
                    function f($a, $b): bool {
                        return $a == $b;
                    }',
            ],
            'enumCasesOfAConfiguredInterface' => [
                'code' => '<?php
                    interface Amount {}
                    enum Answer implements Amount {
                        case Yes;
                        case No;
                    }
                    function f(Answer $a, Answer $b): bool {
                        return $a == $b || $a == Answer::Yes;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'suppressedByDocblock' => [
                'code' => '<?php
                    function f(int $a, string $b): bool {
                        /** @psalm-suppress LooseEqualityComparison */
                        return $a == $b;
                    }',
            ],
            'suppressedByIssueHandler' => [
                'code' => '<?php
                    function f(int $a, string $b): bool {
                        return $a == $b;
                    }',
                'assertions' => [],
                'ignored_issues' => ['LooseEqualityComparison'],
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
            'equal' => [
                'code' => '<?php
                    function f(int $a, string $b): bool {
                        return $a == $b;
                    }',
                'error_message' => 'LooseEqualityComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32'
                    . ' - == uses loose comparison; use === for strict comparison',
            ],
            'notEqual' => [
                'code' => '<?php
                    function f(int $a, int $b): bool {
                        return $a != $b;
                    }',
                'error_message' => 'LooseEqualityComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32'
                    . ' - != uses loose comparison; use !== for strict comparison',
            ],
            'notEqualSpelledWithAngleBrackets' => [
                'code' => '<?php
                    function f(int $a, int $b): bool {
                        return $a /* != */ <> $b;
                    }',
                'error_message' => 'LooseEqualityComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32'
                    . ' - <> uses loose comparison; use !== for strict comparison',
            ],
            'switchSubject' => [
                'code' => '<?php
                    function f(int $a, int $b): void {
                        switch ($a == $b) {
                            case true:
                                break;
                        }
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'objectsComparedByTheirProperties' => [
                'code' => '<?php
                    final class Point {
                        public int $x = 0;
                    }
                    function f(Point $a, ?Point $b): bool {
                        return $a <> $b;
                    }',
                'error_message' => 'LooseEqualityComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32'
                    . ' - <> compares the properties of the objects: use !==, or list their class in'
                    . ' <classesComparedByValue',
            ],
            'objectComparedByValueAndNull' => [
                'code' => '<?php
                    function f(?DateTimeImmutable $a): bool {
                        return $a == null;
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'objectComparedByValueAndString' => [
                'code' => '<?php
                    function f(DateTimeImmutable $a): bool {
                        return $a == "2020-01-01";
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'objectComparedByValueAndMixed' => [
                'code' => '<?php
                    /** @param mixed $b */
                    function f(DateTimeImmutable $a, $b): bool {
                        return $a == $b;
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'objectComparedByValueAndOtherObject' => [
                'code' => '<?php
                    function f(DateTimeImmutable $a, stdClass $b): bool {
                        return $a == $b;
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'objectComparedByValueAndUnionWithOtherObject' => [
                'code' => '<?php
                    /** @param DateTimeImmutable|stdClass $b */
                    function f(DateTimeImmutable $a, $b): bool {
                        return $a == $b;
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'bothNull' => [
                'code' => '<?php
                    function f(?DateTimeImmutable $a): bool {
                        return $a === null && $a == null;
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'unknownClass' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedDocblockClass
                     * @param NoSuchDate $a
                     * @param NoSuchDate $b
                     */
                    function f($a, $b): bool {
                        return $a == $b;
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'classNotConfiguredAsComparedByValue' => [
                'code' => '<?php
                    final class Point {
                        public int $x = 0;
                    }
                    function f(Point $a, Point $b): bool {
                        return $a == $b;
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
            'templateNotBoundToAClassComparedByValue' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $a
                     */
                    function f($a, DateTimeImmutable $b): bool {
                        return $a == $b;
                    }',
                'error_message' => 'LooseEqualityComparison',
            ],
        ];
    }
}
