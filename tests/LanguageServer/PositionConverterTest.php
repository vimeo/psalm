<?php

declare(strict_types=1);

namespace Psalm\Tests\LanguageServer;

use LanguageServerProtocol\Position;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\LanguageServer\PositionConverter;

use function strlen;
use function substr;

final class PositionConverterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, int, string}> contents, line, character, contents before the position
     * @psalm-pure
     */
    public static function providerPositions(): iterable
    {
        yield 'start' => ['<?php', 0, 0, ''];
        yield 'empty file' => ['', 0, 0, ''];
        yield 'first line' => ['<?php foo();', 0, 6, '<?php '];
        yield 'second line' => ["<?php\nfoo();", 1, 3, "<?php\nfoo"];
        yield 'empty line' => ["<?php\n\nfoo();", 1, 0, "<?php\n"];
        yield 'end of the last line' => ["<?php\n", 1, 0, "<?php\n"];
        yield 'after a two-byte character' => ["\né;", 1, 1, "\né"];
        yield 'after a three-byte character' => ["\n€;", 1, 1, "\n€"];
        yield 'after a surrogate pair' => ["\n😀;", 1, 2, "\n😀"];
        yield 'after a combining character' => ["\ne\u{301};", 1, 2, "\ne\u{301}"];
        yield 'after characters of another line' => ["é😀\né;a", 1, 2, "é😀\né;"];
        yield 'CRLF' => ["é\r\né;\r\n", 1, 2, "é\r\né;"];
        yield 'not UTF-8' => ["\nPr\xE9pare;", 1, 6, "\nPr\xE9par"];
    }

    #[DataProvider('providerPositions')]
    public function testAPositionAndItsOffset(string $contents, int $line, int $character, string $before): void
    {
        $position = new Position($line, $character);

        $this->assertSame($before, substr($contents, 0, PositionConverter::toOffset($position, $contents)));
        $this->assertEquals($position, PositionConverter::fromOffset(strlen($before), $contents));
    }

    /**
     * @return iterable<string, array{string, int, int, string}> contents, line, character, contents before the offset
     * @psalm-pure
     */
    public static function providerPositionsOutsideTheText(): iterable
    {
        yield 'after the end of the line' => ["é😀\nfoo", 0, 50, 'é😀'];
        yield 'after the end of a CRLF line' => ["é😀\r\nfoo", 0, 50, 'é😀'];
        yield 'between CR and LF' => ["é\r\nfoo", 0, 2, 'é'];
        yield 'after the end of an empty CRLF line' => ["a\r\n\r\nfoo", 1, 1, "a\r\n"];
        yield 'after the end of the last line' => ["\né😀", 1, 50, "\né😀"];
        yield 'after the last line' => ["\né😀", 7, 1, "\né😀"];
        yield 'inside a surrogate pair' => ["é😀a", 0, 2, 'é'];
    }

    #[DataProvider('providerPositionsOutsideTheText')]
    public function testThePositionIsMovedIntoTheText(string $contents, int $line, int $character, string $before): void
    {
        $offset = PositionConverter::toOffset(new Position($line, $character), $contents);

        $this->assertSame($before, substr($contents, 0, $offset));
    }

    public function testAnOffsetAfterTheEndOfTheTextIsAtItsEnd(): void
    {
        $this->assertEquals(new Position(1, 3), PositionConverter::fromOffset(50, "\né😀"));
    }
}
