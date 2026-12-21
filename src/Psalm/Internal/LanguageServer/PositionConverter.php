<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

use LanguageServerProtocol\Position;
use LanguageServerProtocol\Range;

use function mb_convert_encoding;
use function mb_strcut;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function substr_count;

/**
 * Converts between Psalm's byte offsets and the positions of the protocol, whose characters are UTF-16 code units:
 * the only encoding every client supports, and the one that applies unless the server announces another.
 *
 * @internal
 * @psalm-immutable
 */
final class PositionConverter
{
    /**
     * The byte offset of a position. One after the end of its line is at the end of the line, as the protocol says.
     *
     * @psalm-capabilities read-props
     */
    public static function toOffset(Position $position, string $contents): int
    {
        $line_start = 0;
        for ($line = 0; $line < $position->line; ++$line) {
            $newline = strpos($contents, "\n", $line_start);
            if ($newline === false) {
                return strlen($contents);
            }
            $line_start = $newline + 1;
        }

        $line_end = strpos($contents, "\n", $line_start);
        if ($line_end === false) {
            $line_end = strlen($contents);
        } elseif ($line_end > $line_start && $contents[$line_end - 1] === "\r") {
            --$line_end;
        }

        $line_text = substr($contents, $line_start, $line_end - $line_start);
        $line_utf16 = (string) mb_convert_encoding($line_text, 'UTF-16LE', 'UTF-8');
        // mb_strcut() doesn't cut inside a surrogate pair
        $before = mb_strcut($line_utf16, 0, $position->character * 2, 'UTF-16LE');

        return $line_start + strlen((string) mb_convert_encoding($before, 'UTF-8', 'UTF-16LE'));
    }

    /**
     * The position of a byte offset. One after the end of the text, which may be shorter than when it was analyzed, is
     * at its end.
     *
     * @psalm-pure
     */
    public static function fromOffset(int $offset, string $contents): Position
    {
        $before = substr($contents, 0, $offset);

        return new Position(substr_count($before, "\n"), self::getCharacter($before));
    }

    /**
     * The range of a selection, from the snippet around it, which starts at the start of a line
     *
     * @param int $line_from 1-based, as $line_to
     * @param int $start the offset of the selection in the snippet, as $end
     * @psalm-pure
     */
    public static function getSelectionRange(
        int $line_from,
        int $line_to,
        string $snippet,
        int $start,
        int $end,
    ): Range {
        return new Range(
            new Position($line_from - 1, self::getCharacter(substr($snippet, 0, $start))),
            new Position($line_to - 1, self::getCharacter(substr($snippet, 0, $end))),
        );
    }

    /**
     * The number of UTF-16 code units after the last newline
     *
     * @psalm-pure
     */
    private static function getCharacter(string $before): int
    {
        $newline = strrpos($before, "\n");
        $line = $newline === false ? $before : substr($before, $newline + 1);

        return strlen((string) mb_convert_encoding($line, 'UTF-16LE', 'UTF-8')) >> 1;
    }
}
