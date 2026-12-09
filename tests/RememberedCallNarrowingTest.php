<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class RememberedCallNarrowingTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'rememberedCallIsNarrowedAfterAnEarlyReturnOnFalse' => [
                'code' => '<?php
                    function single(string $haystack, string $needle): int {
                        if (strpos($haystack, $needle) === false) {
                            return 0;
                        }

                        return strpos($haystack, $needle) - 1;
                    }',
            ],
            'rememberedCallIsNarrowedAfterAnEarlyReturnOnFalseWithTheOperandsSwapped' => [
                'code' => '<?php
                    function single(string $haystack, string $needle): int {
                        if (false === strpos($haystack, $needle)) {
                            return 0;
                        }

                        return strpos($haystack, $needle) - 1;
                    }',
            ],
            'rememberedCallIsNarrowedAfterAnEarlyReturnOnFalseWithAnotherFunction' => [
                'code' => '<?php
                    function single(string $haystack, string $needle): string {
                        if (stristr($haystack, $needle) === false) {
                            return "";
                        }

                        return stristr($haystack, $needle);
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
            'rememberedCallIsNotNarrowedByTheBranchOfAnEarlyReturnOnFalse' => [
                'code' => '<?php
                    function single(string $haystack, string $needle): int {
                        if (strpos($haystack, $needle) === false) {
                            return strpos($haystack, $needle) - 1;
                        }

                        return 0;
                    }',
                'error_message' => 'FalseOperand',
            ],
            'rememberedCallIsNotNarrowedAfterAnEarlyReturnOnFalseWithAnotherNeedle' => [
                'code' => '<?php
                    function single(string $haystack, string $needle, string $other): int {
                        if (strpos($haystack, $needle) === false) {
                            return 0;
                        }

                        return strpos($haystack, $other) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
        ];
    }
}
