<?php

declare(strict_types=1);

namespace Psalm\Tests\ReturnTypeProvider;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class BasenameTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        $input = 'a' . DIRECTORY_SEPARATOR . 'b' . DIRECTORY_SEPARATOR . 'c';

        yield 'basenameOfLiteralStringPathReturnsLiteralString' => [
            'code' => '<?php
                $base = basename("' . $input . '");
            ',
            'assertions' => [
                '$file===' => "'somefile'",
                '$base===' => "'c'",
            ],
        ];

        yield 'basenameRemovesALiteralSuffix' => [
            'code' => '<?php
                $file = basename(__FILE__, ".php");
                $base = basename("' . $input . '.log", ".log");
                $named = basename(suffix: ".log", path: "' . $input . '.log");
                $whole = basename("' . $input . '.log", "c.log");
                $zero = basename("0x", "x");
            ',
            'assertions' => [
                '$file===' => "'somefile'",
                '$base===' => "'c'",
                '$named===' => "'c'",
                '$whole===' => "'c.log'",
                '$zero===' => "'0'",
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'basenameWithAnUnknownSuffixIsNotALiteral' => [
            'code' => '<?php
                /** @var string $suffix */
                $suffix = ".log";
                $foo = rand(0, 1) ? "hello" : "world";
                $literal = basename("' . $input . '.log", $suffix);
                $nonFalsy = basename($foo, ".log");
                $noSuffix = basename($foo, "");
            ',
            'assertions' => [
                '$literal===' => 'non-empty-string',
                '$nonFalsy===' => 'non-empty-string',
                '$noSuffix===' => 'non-falsy-string',
            ],
        ];

        yield 'basenameOfStringPathReturnsString' => [
            'code' => '<?php
                $base = basename(implode("", range("a", "c")));
            ',
            'assertions' => [
                '$base===' => 'string',
            ],
        ];

        yield 'basenameOfStringPathReturnsNonEmptyString' => [
            'code' => '<?php
                $foo = rand(0, 1) ? "0" : "world";
                $base = basename($foo);
            ',
            'assertions' => [
                '$base===' => 'non-empty-string',
            ],
        ];

        yield 'basenameOfStringPathReturnsNonFalsyString' => [
            'code' => '<?php
                $foo = rand(0, 1) ? "hello" : "world";
                $base = basename($foo);
            ',
            'assertions' => [
                '$base===' => 'non-falsy-string',
            ],
        ];
    }
}
