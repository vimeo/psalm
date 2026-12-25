<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class LiteralCallEvaluatorTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'literalArgumentsGiveLiteralResult' => [
            'code' => '<?php
                $name = "php";
                $sprintf = sprintf("%s-%s", $name, "doc");
                $repeat = str_repeat($name, 2);
                $reverse = strrev($name);
                $ceil = ceil(1.5);
                $newer = version_compare("8.3.0", "8.2.0", ">=");
                $order = version_compare("8.3.0", "8.2.0");',
            'assertions' => [
                '$sprintf===' => "'php-doc'",
                '$repeat===' => "'phpphp'",
                '$reverse===' => "'php'",
                '$ceil===' => 'float(2)',
                '$newer===' => 'true',
                '$order===' => '1',
            ],
        ];

        yield 'otherFunctionsOfLiterals' => [
            'code' => '<?php
                $abs = abs(-5);
                $abs_float = abs(-1.5);
                $bin = decbin(5);
                $hex = dechex(255);
                $oct = decoct(8);
                $bytes = bin2hex("ab");
                $floor = floor(-1.5);
                $div = intdiv(7, 2);
                $root = sqrt(9);
                $lower = lcfirst("ABC");
                $upper = ucfirst("abc");
                $words = ucwords("a-b c", "-");
                $left = str_pad("7", 3, "0", STR_PAD_LEFT);',
            'assertions' => [
                '$abs===' => '5',
                '$abs_float===' => 'float(1.5)',
                '$bin===' => "'101'",
                '$hex===' => "'ff'",
                '$oct===' => "'10'",
                '$bytes===' => "'6162'",
                '$floor===' => 'float(-2)',
                '$div===' => '3',
                '$root===' => 'float(3)',
                '$lower===' => "'aBC'",
                '$upper===' => "'Abc'",
                '$words===' => "'A-B c'",
                '$left===' => "'007'",
            ],
        ];

        yield 'invalidArgumentsAreNotEvaluated' => [
            'code' => '<?php
                $div = intdiv(PHP_INT_MIN, -1);
                $root = sqrt(-1);
                $zero = ceil(-0.5);
                $negative = str_repeat("a", -1);',
            'assertions' => [
                '$div===' => 'int',
                '$root===' => 'float',
                '$zero===' => 'float',
                '$negative===' => 'string',
            ],
        ];

        yield 'notAllArgumentsAreLiterals' => [
            'code' => '<?php
                $string = (string) getenv("A");
                $sprintf = sprintf("%s-%s", "a", $string);
                $union = strrev(rand(0, 1) ? "ab" : "cd");
                $list = explode(",", "ab,cd");
                $unpacked = strrev(...$list);
                $named = str_pad(string: "7", length: 3, pad_type: STR_PAD_LEFT);',
            'assertions' => [
                '$sprintf===' => 'non-empty-string',
                '$union===' => 'non-falsy-string',
                '$unpacked===' => 'string',
                '$named===' => 'non-empty-string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'longStringIsNotEvaluated' => [
            'code' => '<?php
                $repeat = str_repeat("a", 1000000000000);
                $pad = str_pad("a", 1000000000000);
                $width = sprintf("%1000000d", 1);
                $custom = sprintf("%\'x1000000d", 1);
                $argument = sprintf("%*d", 1000000, 1);',
            'assertions' => [
                '$repeat===' => 'non-empty-string',
                '$pad===' => 'non-empty-string',
                '$width===' => 'non-empty-string',
                '$custom===' => 'non-empty-string',
                '$argument===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'sprintfOfFloatDependsOnLocaleOrPrecision' => [
            'code' => '<?php
                $float = sprintf("%s", 1.5);
                $format = sprintf("%f", 1);
                $padded = sprintf("%\'x5.1f", 1);
                $int = sprintf("%05d%%", 12);',
            'assertions' => [
                '$float===' => 'non-empty-string',
                '$format===' => 'non-empty-string',
                '$padded===' => 'non-empty-string',
                '$int===' => "'00012%'",
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'negativeIntWrittenAsUnsignedDependsOnPlatform' => [
            'code' => '<?php
                $bin = decbin(-1);
                $hex = dechex(-1);
                $oct = decoct(-1);
                $unsigned = sprintf("%u", -1);
                $signed = sprintf("%d %s", -1, -2);
                $positive = sprintf("%04x", 255);',
            'assertions' => [
                '$bin===' => 'non-empty-string',
                '$hex===' => 'non-empty-string',
                '$oct===' => 'non-empty-string',
                '$unsigned===' => 'non-empty-string',
                '$signed===' => "'-1 -2'",
                '$positive===' => "'00ff'",
            ],
        ];

        yield 'substrBeforePhp8CanReturnFalse' => [
            'code' => '<?php
                $start = substr("abc", 0, 1);
                $after = substr("abc", 3);',
            'assertions' => [
                '$start===' => 'false|string',
                '$after===' => 'false|string',
            ],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'substrSincePhp8' => [
            'code' => '<?php
                $start = substr("abc", 0, 1);
                $after = substr("abc", 3);
                $to_end = substr("abc", 1, null);',
            'assertions' => [
                '$to_end===' => "'bc'",
                '$start===' => "'a'",
                '$after===' => "''",
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'caseOfNonAsciiDependsOnLocaleBeforePhp82' => [
            'code' => '<?php
                $ascii = ucfirst("abc");
                $other = ucfirst("\xe9abc");',
            'assertions' => [
                '$ascii===' => "'Abc'",
                '$other===' => 'non-falsy-string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];

        yield 'versionConstantCanHaveAnotherValue' => [
            'code' => '<?php
                final class Kernel {
                    const VERSION = "5.4.0";
                }

                function isSupported(): bool {
                    if (version_compare(Kernel::VERSION, "5.0.0", "<")) {
                        return false;
                    }

                    $version = Kernel::VERSION;
                    if (version_compare($version, "5.0.0", ">=")) {
                        return true;
                    }

                    return version_compare(PHP_VERSION, "7.4.0", ">=");
                }

                $older = version_compare(Kernel::VERSION, "5.0.0", "<");',
            'assertions' => [
                '$older===' => 'bool',
            ],
        ];

        yield 'resultOfDocblockLiteralIsFromDocblock' => [
            'code' => '<?php
                /** @param "ab" $s */
                function f(string $s): void {
                    if (strrev($s) === "cd") {
                        echo "other";
                    }
                }

                /** @param "12" $s */
                function g(string $s): void {
                    if (+$s === 13 || -$s === 13) {
                        echo "other";
                    }
                }',
            'assertions' => [],
            'ignored_issues' => ['DocblockTypeContradiction'],
        ];

        yield 'literalChangedInLoop' => [
            'code' => '<?php
                $reversed = "ab";
                $repeated = "ab";
                $n = 100;

                while (rand(0, 1)) {
                    $reversed = strrev($reversed);
                    $repeated = str_repeat($repeated, 2);
                    $n = intdiv($n, 10);

                    if ($reversed === "ab" || $n === 0 || $repeated === "abab") {
                        echo "found";
                    }
                }',
            'assertions' => [
                '$reversed===' => 'non-falsy-string',
                '$repeated===' => 'non-empty-string',
                '$n===' => 'int',
            ],
        ];

        yield 'literalsShiftedInLoopAreNotAllSeen' => [
            'code' => '<?php
                $a = "abcde";
                $b = 5;
                $previous = "x";
                $order = 0;

                for ($i = 0; $i < 5; $i++) {
                    if ($previous === "cde" || $order === -1) {
                        echo "found";
                    }

                    $previous = $a;
                    $a = substr($a, 1);
                    $order = $b <=> 3;
                    $b = $b === 5 ? 4 : ($b === 4 ? 3 : 2);
                    $unchanged = strrev("ab");
                    /** @psalm-check-type-exact $unchanged = "ba" */
                }',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
    }
}
