<?php

declare(strict_types=1);

namespace Psalm\Tests\ReturnTypeProvider;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

final class UnpackTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testFalseIsReportedUnlessTheConfigIgnoresIt(): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->ignore_internal_falsable_issues = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function length(string $data): int {
                    return unpack("N", $data)[1];
                }

                /** @return list<int> */
                function bytes(string $data): array {
                    $bytes = [];
                    foreach (unpack("C*", $data) as $byte) {
                        $bytes[] = $byte;
                    }
                    return $bytes;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['3: PossiblyInvalidArrayAccess'],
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
        $formats = [
            'oneValue' => ['V', 'array{1: int<0, 4294967295>}|false'],
            'repeatedCode' => ['V2', 'array{1: int<0, 4294967295>, 2: int<0, 4294967295>}|false'],
            'names' => ['Cversion/nlength', 'array{length: int<0, 65535>, version: int<0, 255>}|false'],
            'repeatedName' => ['C2flag', 'array{flag1: int<0, 255>, flag2: int<0, 255>}|false'],
            'repeatedOnceKeepsTheName' => ['C1flag', 'array{flag: int<0, 255>}|false'],
            'signedCodes' => ['cbyte/sshort/llong/qquad', 'array{byte: int<-128, 127>, long: int<-2147483648, 2147483647>, quad: int, short: int<-32768, 32767>}|false'],
            'starGivesAnyNumberOfValues' => ['V*', 'array<int, int<0, 4294967295>>'],
            'namedStar' => ['V*id', 'array<string, int<0, 4294967295>>'],
            'starAfterOtherValues' => ['Cversion/V*', 'array{version: int<0, 255>, ...<int, int<0, 4294967295>>}|false'],
            'starMayReplaceEarlierValues' => ['a2/C*', 'array{1: int<0, 255>|string, ...<int, int<0, 255>>}|false'],
            'onlyStarsAndMovesNeverFail' => ['a*/X2/C*/x0', 'array{1: int<0, 255>|string, ...<int, int<0, 255>>}'],
            'numericNamePastTheLargestInteger' => ['C*922337203685477580', 'array<array-key, int<0, 255>>'],
            'lengthOfAString' => ['a4magic/H*', 'array{1: string, magic: string}|false'],
            'floats' => ['d/fx/E2y', 'array{1: float, x: float, y1: float, y2: float}|false'],
            'laterValueReplacesTheSameKey' => ['C2/a3', 'array{1: string, 2: int<0, 255>}|false'],
            'movesGiveNoValue' => ['x4/Ca/X/@2/nb', 'array{a: int<0, 255>, b: int<0, 65535>}|false'],
            'onlyMoves' => ['x4', 'array<never, never>|false'],
            'repeaterPastTheLargestIntegerFails' => ['X99999999999', 'array<never, never>|false'],
            'noRepetition' => ['C0a/Cb', 'array{b: int<0, 255>}|false'],
            'integerLikeName' => ['C-1', 'array{-1: int<0, 255>}|false'],
            'trailingSlash' => ['C/', 'array{1: int<0, 255>}|false'],
            'moreValuesThanAShapeHolds' => ['C101', 'array<int, int<0, 255>>|false'],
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
            'assertions' => ['$values===' => 'array{a: float|int<0, 255>}|false'],
        ];

        yield 'namedArguments' => [
            'code' => '<?php
                $values = unpack(string: "a", format: "C");',
            'assertions' => ['$values===' => 'array{1: int<0, 255>}|false'],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'offsetOutsideTheDataBeforePhp8' => [
            'code' => '<?php
                $values = unpack("C*", "ab", 3);',
            'assertions' => ['$values===' => 'array<int, int<0, 255>>|false'],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'offsetOutsideTheDataThrowsSincePhp8' => [
            'code' => '<?php
                $values = unpack("C*", "ab", offset: 3);',
            'assertions' => ['$values===' => 'array<int, int<0, 255>>'],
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

        yield 'boundedValues' => [
            'code' => '<?php
                /** @return int<-32768, 32767> */
                function decode(string $data): int {
                    $value = unpack("n", $data)[1];
                    return $value >= 0x8000 ? $value - 0x10000 : $value;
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
