<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class DateTimeTest extends TestCase
{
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
            'dateOfTheXFormatIsNumericOnlyWhereItExists' => [
                'code' => '<?php
                    $before = date("x");
                    $before_gm = gmdate("x");
                    $escaped = date("\\\\x");
                    $year = date("Y");
                    $timestamp = gmdate("U");',
                'assertions' => [
                    '$before===' => 'string',
                    '$before_gm===' => 'string',
                    '$escaped===' => 'string',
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
                    '$month_and_year===' => 'string',
                    '$year_and_offset===' => 'non-empty-string',
                    '$procedural===' => 'string',
                    '$of_either===' => 'string',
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
}
