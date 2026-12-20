<?php

declare(strict_types=1);

namespace Psalm\Tests\ReturnTypeProvider;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class UnpackTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        $formats = [
            'oneValue' => ['V', 'array{1: int}|false'],
            'repeatedCode' => ['V2', 'array{1: int, 2: int}|false'],
            'names' => ['Cversion/nlength', 'array{length: int, version: int}|false'],
            'repeatedName' => ['C2flag', 'array{flag1: int, flag2: int}|false'],
            'repeatedOnceKeepsTheName' => ['C1flag', 'array{flag: int}|false'],
            'starGivesAnyNumberOfValues' => ['V*', 'array<int, int>|false'],
            'namedStar' => ['V*id', 'array<string, int>|false'],
            'starAfterOtherValues' => ['Cversion/V*', 'array{version: int, ...<int, int>}|false'],
            'starMayReplaceEarlierValues' => ['a2/C*', 'array{1: int|string, ...<int, int>}|false'],
            'lengthOfAString' => ['a4magic/H*', 'array{1: string, magic: string}|false'],
            'floats' => ['d/fx/E2y', 'array{1: float, x: float, y1: float, y2: float}|false'],
            'laterValueReplacesTheSameKey' => ['C2/a3', 'array{1: string, 2: int}|false'],
            'movesGiveNoValue' => ['x4/Ca/X/@2/nb', 'array{a: int, b: int}|false'],
            'onlyMoves' => ['x4', 'array<never, never>|false'],
            'noRepetition' => ['C0a/Cb', 'array{b: int}|false'],
            'integerLikeName' => ['C-1', 'array{-1: int}|false'],
            'trailingSlash' => ['C/', 'array{1: int}|false'],
            'moreValuesThanAShapeHolds' => ['C101', 'array<int, int>|false'],
            'invalidCode' => ['C/y', 'array<array-key, mixed>|false'],
            'byteOrder' => ['s<', 'array<array-key, mixed>|false'],
        ];

        foreach ($formats as $name => [$format, $type]) {
            yield $name => [
                'code' => '<?php
                    $values = unpack("' . $format . '", (string) file_get_contents("a"));',
                'assertions' => ['$values===' => $type],
            ];
        }

        yield 'unknownFormat' => [
            'code' => '<?php
                $values = unpack((string) getenv("format"), "a");',
            'assertions' => ['$values===' => 'array<array-key, mixed>|false'],
        ];

        yield 'oneOfSeveralFormats' => [
            'code' => '<?php
                $values = unpack(rand(0, 1) ? "Ca" : "da", "12345678");',
            'assertions' => ['$values===' => 'array{a: float|int}|false'],
        ];

        yield 'namedArguments' => [
            'code' => '<?php
                $values = unpack(string: "a", format: "C");',
            'assertions' => ['$values===' => 'array{1: int}|false'],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'spreadArguments' => [
            'code' => '<?php
                /** @var array{string, string} $arguments */
                $values = unpack(...$arguments);',
            'assertions' => ['$values===' => 'array<array-key, mixed>|false'],
        ];

        yield 'readWithoutCheckingForFalse' => [
            'code' => '<?php
                /** @return array{int, string, int} */
                function read(string $data): array {
                    [1 => $length] = unpack("N", $data);
                    ["name" => $name] = unpack("a4name", $data, 4);
                    return [$length, $name, unpack("C", $data)[1]];
                }',
        ];

        yield 'failureIsStillPossible' => [
            'code' => '<?php
                function read(string $data): int {
                    $values = unpack("N", $data);
                    if ($values === false) {
                        return 0;
                    }
                    $others = unpack("n", $data);
                    if (!$others) {
                        return 1;
                    }
                    return $values[1] + $others[1] + (unpack("C", $data)[1] ?? 0);
                }',
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        yield 'keysStartAtOne' => [
            'code' => '<?php
                function read(string $data): int {
                    return unpack("N", $data)[0];
                }',
            'error_message' => 'InvalidArrayOffset',
        ];

        yield 'valueIsNotAString' => [
            'code' => '<?php
                function read(string $data): string {
                    return unpack("Nlength", $data)["length"];
                }',
            'error_message' => 'InvalidReturnStatement',
        ];
    }
}
