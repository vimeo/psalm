<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use Psalm\Internal\Analyzer\DataFlowNodeData;
use Psalm\Internal\Json\Json;
use Psalm\Tests\TestCase;

use function json_decode;

use const JSON_THROW_ON_ERROR;

final class JsonTest extends TestCase
{
    public function testConvertsInvalidUtf(): void
    {
        $invalidUtf = "\xd1"; // incomplete sequence like "ы"[0]
        $this->assertSame('{"data":"<Invalid UTF-8: 0xd1>"}', Json::encode(["data" => $invalidUtf]));
    }

    /** @dataProvider provideInvalidUtf */
    public function testConvertsOnlyInvalidUtf(string $string, string $expected): void
    {
        $this->assertSame([$expected], json_decode(Json::encode([$string]), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidUtf(): iterable
    {
        yield 'between valid characters of each length' => [
            "aé\xe9€\xe9😀",
            'aé<Invalid UTF-8: 0xe9>€<Invalid UTF-8: 0xe9>😀',
        ];
        yield 'surrogate, a GB2312 character' => [
            "\xed\xa3\xb0",
            '<Invalid UTF-8: 0xed><Invalid UTF-8: 0xa3><Invalid UTF-8: 0xb0>',
        ];
        yield 'above the last code point' => [
            "\xf4\xa1\xb0\xa1",
            '<Invalid UTF-8: 0xf4><Invalid UTF-8: 0xa1><Invalid UTF-8: 0xb0><Invalid UTF-8: 0xa1>',
        ];
        yield 'overlong' => [
            "\xe0\x80\x80",
            '<Invalid UTF-8: 0xe0><Invalid UTF-8: 0x80><Invalid UTF-8: 0x80>',
        ];
    }

    public function testConvertsInvalidUtfInTheTraceOfAnIssue(): void
    {
        $node = new DataFlowNodeData('$x', 1, 1, 'f.php', 'f.php', "echo \"\xd1\";", 0, 9, 0, 6, 9);
        $this->assertSame(
            '[{"label":"$x","line_from":1,"line_to":1,"file_name":"f.php","file_path":"f.php",'
                . '"snippet":"echo \\"<Invalid UTF-8: 0xd1>\\";","from":0,"to":9,"snippet_from":0,"column_from":6,'
                . '"column_to":9}]',
            Json::encode([$node]),
        );
    }
}
