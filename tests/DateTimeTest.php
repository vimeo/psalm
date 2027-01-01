<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

final class DateTimeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testModifyWithInvalidConstant(): void
    {
        $context = new Context();

        $this->addFile(
            'somefile.php',
            '<?php

                /**
                 * @psalm-mutation-free
                 * @return "foo"|"bar"
                 */
                function getString(): string
                {
                    return "foo";
                }

                $datetime = new DateTime();
                $dateTimeImmutable = new DateTimeImmutable();
                $a = $datetime->modify(getString());
                $b = $dateTimeImmutable->modify(getString());',
        );

        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('false', $context->vars_in_scope['$a']->getId(true));
        $this->assertSame('false', $context->vars_in_scope['$b']->getId(true));
    }

    public function testModifyWithBothConstant(): void
    {
        $context = new Context();

        $this->addFile(
            'somefile.php',
            '<?php

                /**
                 * @psalm-mutation-free
                 * @return "+1 day"|"bar"
                 */
                function getString(): string
                {
                    return "+1 day";
                }

                $datetime = new DateTime();
                $dateTimeImmutable = new DateTimeImmutable();
                $a = $datetime->modify(getString());
                $b = $dateTimeImmutable->modify(getString());',
        );

        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('DateTime|false', $context->vars_in_scope['$a']->getId(false));
        $this->assertSame('DateTimeImmutable|false', $context->vars_in_scope['$b']->getId(false));
    }

    public function testFalseOfDateFormatIsReportedUnlessIgnored(): void
    {
        $config = Config::getInstance();
        $config->throw_exception = false;
        $config->ignore_internal_falsable_issues = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function takesString(string $s): void {}

                takesString(date_format(new DateTime(), "a"));
                takesString(date_format(new DateTime(), "Y-m"));',
        );

        $this->project_analyzer->setPhpVersion('7.4', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            ['4: PossiblyFalseArgument', '5: PossiblyFalseArgument'],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->type,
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
            'getTimezoneOfAnImmutableDateTimeMayBeFalse' => [
                'code' => '<?php
                    $mutable = new DateTime("now");
                    $immutable = new DateTimeImmutable("now");
                    $interface = rand(0, 1) ? $mutable : $immutable;

                    $a = $mutable->getTimezone();
                    $b = $immutable->getTimezone();
                    $c = $interface->getTimezone();',
                'assertions' => [
                    '$a===' => 'DateTimeZone|false',
                    '$b===' => 'DateTimeZone|false',
                    '$c===' => 'DateTimeZone|false',
                ],
            ],
            'modify' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     */
                    function getString(): string
                    {
                        return "";
                    }

                    $datetime = new DateTime();
                    $dateTimeImmutable = new DateTimeImmutable();
                    $a = $datetime->modify(getString());
                    $b = $dateTimeImmutable->modify(getString());
                    ',
                'assertions' => [
                    '$a' => 'DateTime|false',
                    '$b' => 'DateTimeImmutable|false',
                ],
            ],
            'modifyWithEmptyConstant' => [
                'code' => '<?php
                    $datetime = new DateTime();
                    $dateTimeImmutable = new DateTimeImmutable();
                    $a = $datetime->modify("");
                    $b = $dateTimeImmutable->modify("garbage");
                    ',
                'assertions' => [
                    '$a===' => 'false',
                    '$b===' => 'false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'modifyNeverReturnsFalseFromPhp83' => [
                'code' => '<?php
                    class Subclass extends DateTime {}

                    function getString(): string {
                        return "";
                    }

                    /** @return "+1 day"|"garbage" */
                    function getLiteral(): string {
                        return "+1 day";
                    }

                    $a = (new DateTime())->modify(getString());
                    $b = (new DateTimeImmutable())->modify(getString());
                    $c = (new Subclass())->modify(getString());
                    $d = (new DateTime())->modify(getLiteral());
                    $e = (new DateTimeImmutable())->modify(getLiteral());
                    $f = date_modify(new DateTime(), getString());
                    ',
                'assertions' => [
                    '$a' => 'DateTime',
                    '$b' => 'DateTimeImmutable',
                    '$c' => 'Subclass',
                    '$d' => 'DateTime',
                    '$e' => 'DateTimeImmutable',
                    '$f' => 'DateTime|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'modifyMayReturnFalseBeforePhp83' => [
                'code' => '<?php
                    function a(DateTime $d, string $s): bool {
                        return $d->modify($s) === false;
                    }

                    function b(DateTimeImmutable $d, string $s): bool {
                        return $d->modify($s) === false;
                    }
                    ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'modifyOfAnInvalidConstantThrowsFromPhp83' => [
                'code' => '<?php
                    function a(DateTimeImmutable $d): string {
                        try {
                            $d->modify("garbage");
                        } catch (DateMalformedStringException $e) {
                            return $e->getMessage();
                        }
                    }
                    ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'literalDateAndIntervalStringsTheConstructorsCanParse' => [
                'code' => '<?php
                    final class Local extends DateTimeImmutable {
                        public function __construct(string $datetime) {
                            parent::__construct("@" . strtotime($datetime));
                        }
                    }

                    function f(bool $b, string $s): void {
                        $a = new DateTime("2024-01-01 10:00", new DateTimeZone("UTC"));
                        $c = new DateTimeImmutable($b ? "now" : "tomorrow");
                        $d = new DateTimeImmutable();
                        $e = new DateTimeImmutable($s);
                        $g = new DateInterval("P1D");
                        $h = new Local("garbage");
                        $i = new DateInterval(/** @psalm-suppress InvalidArgument */ "1D");
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'modifyWithValidConstant' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     * @return "+1 day"|"+2 day"
                     */
                    function getString(): string
                    {
                        return "+1 day";
                    }

                    $datetime = new DateTime();
                    $dateTimeImmutable = new DateTimeImmutable();
                    $a = $datetime->modify(getString());
                    $b = $dateTimeImmutable->modify(getString());
                    ',
                'assertions' => [
                    '$a' => 'DateTime',
                    '$b' => 'DateTimeImmutable',
                ],
            ],
            'otherMethodAfterModify' => [
                'code' => '<?php
                    $datetime = new DateTime();
                    $dateTimeImmutable = new DateTimeImmutable();
                    $a = $datetime->modify("+1 day")->setTime(0, 0);
                    $b = $dateTimeImmutable->modify("+1 day")->setTime(0, 0);
                    ',
                'assertions' => [
                    '$a' => 'DateTime',
                    '$b' => 'DateTimeImmutable',
                ],
            ],
            'modifyStaticReturn' => [
                'code' => '<?php

                    class Subclass extends DateTimeImmutable
                    {
                    }

                    $foo = new Subclass("2023-01-01 12:12:13");
                    $mod = $foo->modify("+7 days");
                    ',
                'assertions' => [
                    '$mod' => 'Subclass',
                ],
            ],
            'otherMethodAfterModifyStaticReturn' => [
                'code' => '<?php

                    class Subclass extends DateTimeImmutable
                    {
                    }

                    $datetime = new Subclass();
                    $mod = $datetime->modify("+1 day")->setTime(0, 0);
                    ',
                'assertions' => [
                    '$mod' => 'Subclass',
                ],
            ],
            'modifyOfThisReturnsStatic' => [
                'code' => '<?php
                    class Date extends DateTimeImmutable
                    {
                        public function tomorrow(): static { return $this->modify("+1 day"); }

                        public function yesterday(): static { return parent::modify("-1 day"); }

                        public static function after(Date $date): self
                        {
                            $after = $date->modify("+1 day");
                            /** @psalm-check-type-exact $after = Date */;

                            return $after;
                        }
                    }',
            ],
            'parentFormatInASubclass' => [
                'code' => '<?php
                    final class Date extends DateTimeImmutable
                    {
                        /** @return numeric-string */
                        public function year(): string { return parent::format("Y"); }
                    }',
            ],
            'formatAfterModify' => [
                'code' => '<?php
                    $datetime = new DateTime();
                    $dateTimeImmutable = new DateTimeImmutable();
                    $a = $datetime->modify("+1 day")->format("Y-m-d");
                    $b = $dateTimeImmutable->modify("+1 day")->format("Y-m-d");
                    ',
                'assertions' => [
                    '$a' => 'false|string',
                    '$b' => 'string',
                ],
            ],
            'formatAfterModifyStaticReturn' => [
                'code' => '<?php

                    class Subclass extends DateTimeImmutable
                    {
                    }

                    $datetime = new Subclass();
                    $format = $datetime->modify("+1 day")->format("Y-m-d");
                    ',
                'assertions' => [
                    '$format' => 'string',
                ],
            ],
            'formatOfANumericFormatIsANumericString' => [
                'code' => '<?php
                    final class Subclass extends DateTimeImmutable {}

                    function makeDate(): DateTimeInterface {
                        return new DateTime();
                    }

                    /** @var "U"|"Ymd" */
                    $either = "U";

                    $timestamp = (new DateTime())->format("U");
                    $year = (new DateTimeImmutable())->format("Y");
                    $day = makeDate()->format("Ymd");
                    $offset = (new DateTimeImmutable())->format("O");
                    $of_subclass = (new Subclass())->format("His");
                    $procedural = date_format(new DateTime(), "U");
                    $of_either = (new DateTime())->format($either);
                    ',
                'assertions' => [
                    '$timestamp===' => 'numeric-string',
                    '$year===' => 'numeric-string',
                    '$day===' => 'numeric-string',
                    '$offset===' => 'numeric-string',
                    '$of_subclass===' => 'numeric-string',
                    '$procedural===' => 'numeric-string',
                    '$of_either===' => 'numeric-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'formatThatGivesOneOfAFewValuesIsALiteral' => [
                'code' => '<?php
                    /** @return "Mon"|"Tue"|"Wed"|"Thu"|"Fri"|"Sat"|"Sun" */
                    function day(DateTimeImmutable $date): string
                    {
                        return $date->format("D");
                    }

                    /** @return "Monday"|"Tuesday"|"Wednesday"|"Thursday"|"Friday"|"Saturday"|"Sunday" */
                    function longDay(DateTimeInterface $date): string
                    {
                        return $date->format("l");
                    }

                    /** @return "Jan"|"Feb"|"Mar"|"Apr"|"May"|"Jun"|"Jul"|"Aug"|"Sep"|"Oct"|"Nov"|"Dec" */
                    function month(): string
                    {
                        return gmdate("M");
                    }

                    $half = date("a");
                    $upper_half = date_format(new DateTime(), "A");
                    $iso_day = (new DateTime())->format("N");
                    $week_day = date("w");
                    $leap = date("L");
                    $summer = date("I");
                    $empty = (new DateTimeImmutable())->format("");
                    ',
                'assertions' => [
                    '$half===' => "'am'|'pm'",
                    '$upper_half===' => "'AM'|'PM'",
                    '$iso_day===' => "'1'|'2'|'3'|'4'|'5'|'6'|'7'",
                    '$week_day===' => "'0'|'1'|'2'|'3'|'4'|'5'|'6'",
                    '$leap===' => "'0'|'1'",
                    '$summer===' => "'0'|'1'",
                    '$empty===' => "''",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'eachOfSeveralLiteralFormatsGivesItsOwnType' => [
                'code' => '<?php
                    /** @var "a"|"A" */
                    $half = "a";
                    /** @var "N"|"Y" */
                    $day_or_year = "N";
                    /** @var "a"|"Y-m" */
                    $half_or_month = "a";
                    /** @var ""|"Y-m" */
                    $maybe_empty = "";

                    $half = date($half);
                    $day_or_year = date($day_or_year);
                    $half_or_month = date($half_or_month);
                    $maybe_empty = date($maybe_empty);
                    ',
                'assertions' => [
                    '$half===' => "'AM'|'PM'|'am'|'pm'",
                    '$day_or_year===' => 'numeric-string',
                    '$half_or_month===' => 'non-empty-string',
                    '$maybe_empty===' => 'string',
                ],
            ],
            'dateOfALiteralFormatIsNotEmpty' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function today(): string
                    {
                        return date("l j F");
                    }

                    $escaped_day = gmdate("\\\\D");
                    $two_days = (new DateTime())->format("DD");
                    ',
                'assertions' => [
                    '$escaped_day===' => 'non-empty-string',
                    '$two_days===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dateThatGivesOneOfAFewValuesIsAnArrayKey' => [
                'code' => '<?php
                    $days = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
                    $day = $days[date("w")];
                    $number = (int) date("N");

                    $count = [];
                    $count[date("a")] = 1;

                    $late = date("N") > 5;
                    $same = date("L") == 1;
                    $is_leap = date("L") ? "yes" : "no";
                    ',
                'assertions' => [
                    '$day===' => "'Fri'|'Mon'|'Sat'|'Sun'|'Thu'|'Tue'|'Wed'",
                    '$number===' => '1|2|3|4|5|6|7',
                    '$is_leap===' => "'no'|'yes'",
                ],
            ],
            'dateOfTheXFormatIsNumericOnlyWhereItExists' => [
                'code' => '<?php
                    $before = date("x");
                    $before_gm = gmdate("x");
                    $escaped = date("\\\\x");
                    $year = date("Y");
                    $timestamp = gmdate("U");',
                'assertions' => [
                    '$before===' => 'non-empty-string',
                    '$before_gm===' => 'non-empty-string',
                    '$escaped===' => 'non-empty-string',
                    '$year===' => 'numeric-string',
                    '$timestamp===' => 'numeric-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'dateOfTheXFormatIsNumericFromPhp82' => [
                'code' => '<?php
                    $format = date("x");
                    $format_gm = gmdate("x");',
                'assertions' => [
                    '$format===' => 'numeric-string',
                    '$format_gm===' => 'numeric-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'formatOfANumericFormatMayFailBeforePhp8WhereItsDeclaredTypeSaysSo' => [
                'code' => '<?php
                    $timestamp = (new DateTime())->format("U");
                    $procedural = date_format(new DateTime(), "U");
                    $immutable = (new DateTimeImmutable())->format("U");
                    ',
                'assertions' => [
                    '$timestamp===' => 'false|numeric-string',
                    '$procedural===' => 'false|numeric-string',
                    '$immutable===' => 'numeric-string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'formatThatGivesOneOfAFewValuesMayFailBeforePhp8WhereItsDeclaredTypeSaysSo' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    $half = (new DateTime())->format("a");
                    $procedural = date_format(new DateTime(), "Y-m");
                    $immutable = (new DateTimeImmutable())->format("a");

                    // reported only without ignoreInternalFunctionFalseReturn
                    takesString($half);
                    takesString($procedural);
                    takesString(date_format(new DateTime(), "U"));
                    ',
                'assertions' => [
                    '$half===' => "'am'|'pm'|false",
                    '$procedural===' => 'false|non-empty-string',
                    '$immutable===' => "'am'|'pm'",
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'formatOfANumericFormatBeforePhp8IsTakenAsAStringLikeItsDeclaredType' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    takesString((new DateTime())->format("U"));
                    ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'formatsTheAnalysedPhpVersionDoesNotPrintAsNumbersAreStrings' => [
                'code' => '<?php
                    // PHP < 8.2 prints `x` as it is
                    $year = (new DateTimeImmutable())->format("x");
                    ',
                'assertions' => [
                    '$year===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'formatWithATrailingSpaceBeforePhp8IsAString' => [
                'code' => '<?php
                    $timestamp = (new DateTimeImmutable())->format("U ");
                    ',
                'assertions' => [
                    '$timestamp===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'formatThatIsNotNumericForEveryDateIsAString' => [
                'code' => '<?php
                    function makeFormat(): string {
                        return "U";
                    }

                    /** @var "U"|"Y-m" */
                    $either = "U";

                    // a year before 1 is negative: "12-0055"
                    $month_and_year = (new DateTime())->format("mY");
                    $year_and_offset = (new DateTimeImmutable())->format("YO");
                    $procedural = date_format(new DateTime(), "Y-m-d");
                    $of_either = (new DateTime())->format($either);
                    $unknown = (new DateTime())->format(makeFormat());
                    ',
                'assertions' => [
                    '$month_and_year===' => 'non-empty-string',
                    '$year_and_offset===' => 'non-empty-string',
                    '$procedural===' => 'non-empty-string',
                    '$of_either===' => 'non-empty-string',
                    '$unknown===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'formatOfASubclassThatOverridesItIsWhatTheOverrideReturns' => [
                'code' => '<?php
                    final class Subclass extends DateTime {
                        #[\Override]
                        public function format(string $format): string {
                            return "now";
                        }
                    }

                    $timestamp = (new Subclass())->format("U");
                    ',
                'assertions' => [
                    '$timestamp===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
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
            'modifyComparedWithFalseFromPhp83' => [
                'code' => '<?php
                    function f(DateTime $d, string $s): bool {
                        return $d->modify($s) === false;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'modifyOfAnImmutableDateTimeComparedWithFalseFromPhp83' => [
                'code' => '<?php
                    function f(DateTimeImmutable $d, string $s): bool {
                        return $d->modify($s) === false;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'dateTimeImmutableOfALiteralItCannotParse' => [
                'code' => '<?php
                    function f(): DateTimeImmutable {
                        return new DateTimeImmutable("not a date");
                    }',
                'error_message' => 'Argument 1 of DateTimeImmutable::__construct throws for \'not a date',
            ],
            'dateIntervalOfALiteralItCannotParse' => [
                'code' => '<?php
                    function f(): DateInterval {
                        return new DateInterval("1D");
                    }',
                'error_message' => 'Argument 1 of DateInterval::__construct throws for \'1D',
            ],
            'namedArgumentOfADateTimeThatItCannotParse' => [
                'code' => '<?php
                    function f(): DateTime {
                        return new DateTime(timezone: null, datetime: "tomorrow-ish");
                    }',
                'error_message' => 'Argument 1 of DateTime::__construct throws for \'tomorrow-ish',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'literalThatASubclassInheritingTheConstructorCannotParse' => [
                'code' => '<?php
                    final class Day extends DateTimeImmutable {}

                    function f(): Day {
                        return new Day("garbage");
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'oneOfTheLiteralsADateTimeCannotParse' => [
                'code' => '<?php
                    function f(bool $b): DateTime {
                        return new DateTime($b ? "now" : "garbage");
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'literalThatTheParentConstructorCannotParse' => [
                'code' => '<?php
                    final class Day extends DateTimeImmutable {
                        public function __construct() {
                            parent::__construct("garbage");
                        }
                    }',
                'error_message' => 'Argument 1 of DateTimeImmutable::__construct throws for \'garbage',
            ],
            'literalThatTheInheritedConstructorCalledThroughSelfCannotParse' => [
                'code' => '<?php
                    final class Day extends DateTimeImmutable {
                        public function reset(): void {
                            /** @psalm-suppress DirectConstructorCall */
                            self::__construct("garbage");
                        }
                    }',
                'error_message' => 'Argument 1 of DateTimeImmutable::__construct throws for \'garbage',
            ],
            'resultOfModifyWithAnInvalidConstantFromPhp83' => [
                'code' => '<?php
                    function f(DateTime $d): void {
                        $result = $d->modify("garbage");
                    }',
                'error_message' => 'NoValue',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
        ];
    }
}
