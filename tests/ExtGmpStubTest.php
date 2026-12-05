<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class ExtGmpStubTest extends TestCase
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
            'the constructor is public from PHP 8.2' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string $s): GMP {
                        return new GMP($s);
                    }
                    function g(): GMP {
                        return new GMP(255, 16);
                    }
                    function h(): GMP {
                        return new GMP();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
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
            'the constructor is private before PHP 8.2' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): GMP {
                        return new GMP();
                    }
                    PHP,
                'error_message' => 'InaccessibleMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'the constructor checks its arguments from PHP 8.2' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $a): GMP {
                        return new GMP($a);
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
        ];
    }
}
