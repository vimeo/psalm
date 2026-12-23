<?php

declare(strict_types=1);

namespace Psalm\Tests\ReturnTypeProvider;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class SprintfTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'sprintfDNonEmpty' => [
            'code' => '<?php
                $val = sprintf("%d", implode("", array()));
            ',
            'assertions' => [
                '$val===' => 'non-empty-string',
            ],
        ];

        yield 'sprintfFormatNonEmpty' => [
            'code' => '<?php
                $val = sprintf("%s %s", "", "");
            ',
            'assertions' => [
                '$val===' => "' '",
            ],
        ];

        yield 'sprintfArgnumFormatNonEmpty' => [
            'code' => '<?php
                $val = sprintf("%2\$s %1\$s", "", "");
            ',
            'assertions' => [
                '$val===' => "' '",
            ],
        ];

        yield 'sprintfLiteralFormatNonEmpty' => [
            'code' => '<?php
                $val = sprintf("%s hello", "");
            ',
            'assertions' => [
                '$val===' => "' hello'",
            ],
        ];

        yield 'sprintfStringPlaceholderLiteralIntParamFormatNonEmpty' => [
            'code' => '<?php
                $val = sprintf("%s", 15);
            ',
            'assertions' => [
                '$val===' => "'15'",
            ],
        ];

        yield 'sprintfStringPlaceholderIntParamFormatNonEmpty' => [
            'code' => '<?php
                $val = sprintf("%s", crc32(uniqid()));
            ',
            'assertions' => [
                '$val===' => 'non-empty-string',
            ],
        ];

        yield 'sprintfStringPlaceholderFloatParamFormatNonEmpty' => [
            'code' => '<?php
                $val = sprintf("%s", microtime(true));
            ',
            'assertions' => [
                '$val===' => 'non-empty-string',
            ],
        ];

        yield 'sprintfStringPlaceholderIntStringParamFormatNonEmpty' => [
            'code' => '<?php
                $tmp = rand(0, 10) > 5 ? time() : implode("", array()) . "hello";
                $val = sprintf("%s", $tmp);
            ',
            'assertions' => [
                '$val===' => 'non-empty-string',
            ],
        ];

        yield 'sprintfStringPlaceholderLiteralStringParamFormat' => [
            'code' => '<?php
                $val = sprintf("%s", "");
            ',
            'assertions' => [
                '$val===' => "''",
            ],
        ];

        yield 'sprintfStringPlaceholderStringParamFormat' => [
            'code' => '<?php
                $val = sprintf("%s", implode("", array()));
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
        ];

        yield 'sprintfStringArgnumPlaceholderStringParamsFormat' => [
            'code' => '<?php
                $val = sprintf("%2\$s%1\$s", "", implode("", array()));
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
        ];

        yield 'sprintfStringPlaceholderIntStringParamFormat' => [
            'code' => '<?php
                $tmp = rand(0, 10) > 5 ? time() : implode("", array());
                $val = sprintf("%s", $tmp);
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
        ];

        yield 'sprintfWidthIsNeverEmpty' => [
            'code' => '<?php
                function f(int $hours, int $minutes, string $name): void {
                    $time = sprintf("%02d:%02d", $hours, $minutes);
                    /** @psalm-check-type-exact $time = non-empty-string */
                    $id = sprintf("%05d", $hours);
                    /** @psalm-check-type-exact $id = non-empty-string */
                    $padded = sprintf("%-10s", $name);
                    /** @psalm-check-type-exact $padded = non-empty-string */
                }
            ',
        ];

        yield 'sprintfTypesNeverCastToAnEmptyString' => [
            'code' => '<?php
                /**
                 * @param class-string $class
                 * @param trait-string $trait
                 * @param numeric $numeric
                 * @param int|non-empty-string|true $union
                 */
                function f(string $class, string $trait, $numeric, $union): void {
                    $from_class = sprintf("%s", $class);
                    /** @psalm-check-type-exact $from_class = non-empty-string */
                    $from_trait = sprintf("%s", $trait);
                    /** @psalm-check-type-exact $from_trait = non-empty-string */
                    $from_numeric = sprintf("%s", $numeric);
                    /** @psalm-check-type-exact $from_numeric = non-empty-string */
                    $from_union = sprintf("%s", $union);
                    /** @psalm-check-type-exact $from_union = non-empty-string */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['PossiblyInvalidArgument'],
        ];

        yield 'sprintfDroppedValueDoesNotMakeItNonEmpty' => [
            'code' => '<?php
                /** @param non-empty-string $non_empty */
                function f(string $non_empty, string $string): void {
                    $dropped_first = sprintf("%.0s%s", $non_empty, $string);
                    /** @psalm-check-type-exact $dropped_first = string */
                    $dropped_last = sprintf("%.0s%s", $string, $non_empty);
                    /** @psalm-check-type-exact $dropped_last = non-empty-string */
                    $not_used = sprintf("%2\$s", $non_empty, $string);
                    /** @psalm-check-type-exact $not_used = string */
                }
            ',
        ];

        yield 'printfAlwaysEmpty' => [
            'code' => '<?php
                function f(string $string): void {
                    $length = printf("%.0s", $string);
                    /** @psalm-check-type-exact $length = 0 */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['InvalidArgument'],
        ];

        yield 'sprintfUnknownFormat' => [
            'code' => '<?php
                /** @param non-empty-string $non_empty */
                function f(string $format, string $non_empty, string $string): void {
                    $from_non_empty = sprintf($format, $string, $non_empty);
                    /** @psalm-check-type-exact $from_non_empty = non-empty-string */
                    $from_string = sprintf($format, $string);
                    /** @psalm-check-type-exact $from_string = string */
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfZeroFlagWithoutWidthKeepsTheValue' => [
            'code' => '<?php
                function f(string $name): void {
                    $val = sprintf("%0s", $name);
                    /** @psalm-check-type-exact $val = string */
                    printf("%-0s", $name);
                }
            ',
        ];

        yield 'sprintfWidthGivenAsArgumentAfterFlags' => [
            'code' => '<?php
                function f(int $width, int $number): void {
                    $zero = sprintf("%0*d", $width, $number);
                    /** @psalm-check-type-exact $zero = string */
                    echo $zero, sprintf("%\'x*d", $width, $number), sprintf("%-+*d", $width, $number);
                    printf("% *d %.*lf", $width, $number, $width, $number);
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'printfSimple' => [
            'code' => '<?php
                $val = printf("%s", "hello");
            ',
            'assertions' => [
                '$val===' => 'int<0, max>',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfEmptyStringFormat' => [
            'code' => '<?php
                $val = sprintf("", "abc");
            ',
            'assertions' => [
                '$val===' => '\'\'',
            ],
            'ignored_issues' => [
                'RedundantFunctionCall',
            ],
        ];

        yield 'sprintfPaddedEmptyStringFormat' => [
            'code' => '<?php
                $val = sprintf("%0.0s", "abc");
            ',
            'assertions' => [
                '$val===' => '\'\'',
            ],
            'ignored_issues' => [
                'InvalidArgument',
            ],
        ];

        yield 'sprintfComplexPlaceholderNotYetSupported1' => [
            'code' => '<?php
                $val = sprintf(\'%*.0s\', 0, "abc");
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfComplexPlaceholderNotYetSupported2' => [
            'code' => '<?php
                $val = sprintf(\'%0.*s\', 0, "abc");
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfComplexPlaceholderNotYetSupported3' => [
            'code' => '<?php
                $val = sprintf(\'%*.*s\', 0, 0, "abc");
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfComplexPlaceholderNotYetSupported4' => [
            'code' => '<?php
                $precision = 1;
                $flt = 1.234;
                $val = sprintf("%.*f", $precision, $flt);
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'printfComplexPlaceholderNotYetSupported4' => [
            'code' => '<?php
                $precision = 1;
                $flt = 1.234;
                $val = printf("%.*f", $precision, $flt);
            ',
            'assertions' => [
                '$val===' => 'int<0, max>',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfComplexPlaceholderNotYetSupported5' => [
            'code' => '<?php
                $flt = 1.234;
                $precision = 1;
                $val = sprintf("%1\$.*2\$f", $flt, $precision);
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfComplexPlaceholderNotYetSupported6' => [
            'code' => '<?php
                $precision = 1;
                $flt = 1.234;
                $val = sprintf("%2\$.*1\$f", $precision, $flt);
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfComplexPlaceholderNotYetSupported7' => [
            'code' => '<?php
                $flt = 1.234;
                $precision = 1;
                $val = sprintf("%10.*2\$f", $flt, $precision);
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfComplexPlaceholderNotYetSupported8' => [
            'code' => '<?php
                $precision = 1;
                $width = 10;
                $flt = 1.234;
                $val = sprintf("%3\$*2\$.*1\$f", $precision, $width, $flt);
            ',
            'assertions' => [
                '$val===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfSplatUnpackingArray' => [
            'code' => '<?php
                $a = ["a", "b", "c"];
                $val = sprintf("%s%s%s", ...$a);
            ',
            'assertions' => [
                '$val===' => "'abc'",
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfSplatUnpackingArrayNonEmpty' => [
            'code' => '<?php
                $a = ["a", "b", "c"];
                $val = sprintf("%s %s %s", ...$a);
            ',
            'assertions' => [
                '$val===' => "'a b c'",
            ],
        ];

        yield 'sprintfSplatUnpackingArraySingleArg' => [
            'code' => '<?php
                $a = ["Hello %s", "Sam"];
                $val = sprintf(...$a);
            ',
            'assertions' => [
                '$val===' => "'Hello Sam'",
            ],
            'ignored_issues' => [
                'RedundantFunctionCall',
            ],
            'php_version' => '8.0',
        ];

        yield 'sprintfSplatUnpackingTraversable' => [
            'code' => '<?php
                /**
                 * @param iterable<int, string> $iterable
                 * @param Traversable<int, string> $traversable
                 * @param list<string>|ArrayIterator<int, string> $union
                 */
                function f(iterable $iterable, Traversable $traversable, $union): void {
                    echo sprintf("%s %s", ...$iterable);
                    printf("%s %s", ...$traversable);
                    printf("%s %s", ...$union);
                    echo sprintf(...$traversable);
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];

        yield 'sprintfMultiplePlaceholdersNoErrorsIssue9941PHP7' => [
            'code' => '<?php
                $val = sprintf("Handling product %d => %d (%d)", 123, 456, 789);
            ',
            'assertions' => [
                '$val===' => "'Handling product 123 => 456 (789)'",
            ],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'sprintfMultiplePlaceholdersNoErrorsIssue9941PHP8' => [
            'code' => '<?php
                $val = sprintf("Handling product %d => %d (%d)", 123, 456, 789);
            ',
            'assertions' => [
                '$val===' => "'Handling product 123 => 456 (789)'",
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'sprintfOnlyFormatWithoutPlaceholders' => [
                'code' => '<?php
                    $x = sprintf("hello");
                ',
                'error_message' => 'RedundantFunctionCall',
            ],
            'printfOnlyFormatWithoutPlaceholders' => [
                'code' => '<?php
                    $x = sprintf("hello");
                ',
                'error_message' => 'RedundantFunctionCall',
            ],
            'sprintfTooFewArguments' => [
                'code' => '<?php
                    $x = sprintf("%s hello %d", "a");
                ',
                'error_message' => 'TooFewArguments',
            ],
            'sprintfTooManyArguments' => [
                'code' => '<?php
                    $x = sprintf("%s hello", "a", "b");
                ',
                'error_message' => 'TooManyArguments',
            ],
            'sprintfInvalidFormat' => [
                'code' => '<?php
                    $x = sprintf(\'"%" hello\', "a");
                ',
                'error_message' => 'InvalidArgument',
            ],
            'printfTooFewArguments' => [
                'code' => '<?php
                    printf("%s hello %d", "a");
                ',
                'error_message' => 'TooFewArguments',
            ],
            'printfTooManyArguments' => [
                'code' => '<?php
                    printf("%s hello", "a", "b");
                ',
                'error_message' => 'TooManyArguments',
            ],
            'printfInvalidFormat' => [
                'code' => '<?php
                    printf(\'"%" hello\', "a");
                ',
                'error_message' => 'InvalidArgument',
            ],
            'sprintfEmptyFormat' => [
                'code' => '<?php
                    $x = sprintf("", "abc");
                ',
                'error_message' => 'RedundantFunctionCall',
            ],
            'sprintfFormatWithoutPlaceholders' => [
                'code' => '<?php
                    $x = sprintf("hello", "abc");
                ',
                'error_message' => 'TooManyArguments',
            ],
            'sprintfPaddedComplexEmptyStringFormat' => [
                'code' => '<?php
                    $x = sprintf("%1$+0.0s", "abc");
                ',
                'error_message' => 'InvalidArgument',
            ],
            'sprintfAlwaysEmptyWithoutFlag' => [
                'code' => '<?php
                    function f(string $a, string $b): string {
                        return sprintf("%.0s%.0s", $a, $b);
                    }
                ',
                'error_message' => 'InvalidArgument',
            ],
            'sprintfAlwaysEmptyTooManyArguments' => [
                'code' => '<?php
                    function f(string $a, string $b): string {
                        return sprintf("%0.0s", $a, $b);
                    }
                ',
                'error_message' => 'TooManyArguments',
            ],
            'sprintfSplatOfAnArrayIsRedundant' => [
                'code' => '<?php
                    /** @param list<string> $args */
                    function f(array $args): string {
                        return sprintf(...$args);
                    }
                ',
                'error_message' => 'RedundantFunctionCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:32 - Using the splat operator',
            ],
            'sprintfWidthGivenAsArgumentAfterFlagTooFewArguments' => [
                'code' => '<?php
                    $x = sprintf("%0*d", 5);
                ',
                'error_message' => 'TooFewArguments',
            ],
            'sprintfInvalidSpecifierSeenWithOneValueLess' => [
                'code' => '<?php
                    $x = sprintf("%2\$*3\$%1\$q", 1, 2, 3);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'sprintfEscapedPercentLiteralStillReportsTooManyArguments' => [
                'code' => '<?php
                    $x = sprintf("%%.*f", "a", "b");
                ',
                'error_message' => 'TooManyArguments',
            ],
            'sprintfEscapedPercentThenPrecisionStarStillReportsTooFewArguments' => [
                'code' => '<?php
                    $x = sprintf("%%%.*f", 1);
                ',
                'error_message' => 'TooFewArguments',
            ],
            'sprintfPositionalEscapedPercentThenPrecisionStarStillReportsTooFewArguments' => [
                'code' => '<?php
                    $x = sprintf("%1$%%.*f", 1);
                ',
                'error_message' => 'TooFewArguments',
            ],
            'sprintfPrecisionStarTooFewArguments' => [
                'code' => '<?php
                    $x = sprintf("%.*f", 1);
                ',
                'error_message' => 'TooFewArguments',
            ],
            'sprintfPrecisionStarTooManyArguments' => [
                'code' => '<?php
                    $x = sprintf("%.*f", 1, 1.23, 99);
                ',
                'error_message' => 'TooManyArguments',
            ],
            'sprintfPositionalPrecisionStarTooFewArguments' => [
                'code' => '<?php
                    $x = sprintf("%1\$.*2\$f", 1.23);
                ',
                'error_message' => 'TooFewArguments',
            ],
            'sprintfPositionalPrecisionStarTooManyArguments' => [
                'code' => '<?php
                    $x = sprintf("%1\$.*2\$f", 1.23, 1, 99);
                ',
                'error_message' => 'TooManyArguments',
            ],
            'sprintfWidthAndPositionalPrecisionStarTooFewArguments' => [
                'code' => '<?php
                    $x = sprintf("%10.*2\$f", 1.23);
                ',
                'error_message' => 'TooFewArguments',
            ],
            'sprintfWidthAndPositionalPrecisionStarTooManyArguments' => [
                'code' => '<?php
                    $x = sprintf("%10.*2\$f", 1.23, 1, 99);
                ',
                'error_message' => 'TooManyArguments',
            ],
            'sprintfPositionalWidthAndPrecisionStarTooFewArguments' => [
                'code' => '<?php
                    $x = sprintf("%3\$*2\$.*1\$f", 1, 10);
                ',
                'error_message' => 'TooFewArguments',
            ],
            'sprintfPositionalWidthAndPrecisionStarTooManyArguments' => [
                'code' => '<?php
                    $x = sprintf("%3\$*2\$.*1\$f", 1, 10, 1.23, 99);
                ',
                'error_message' => 'TooManyArguments',
            ],
            'printfVariableFormat' => [
                'code' => '<?php
                    /** @var string $bar */
                    printf($bar);
                ',
                'error_message' => 'RedundantFunctionCall',
            ],
        ];
    }
}
