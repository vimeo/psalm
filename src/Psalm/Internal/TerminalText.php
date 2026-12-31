<?php

declare(strict_types=1);

namespace Psalm\Internal;

use function assert;
use function mb_ord;
use function mb_scrub;
use function ord;
use function preg_replace;
use function preg_replace_callback;
use function sprintf;
use function strlen;
use function trim;

/**
 * Text that Psalm did not write, for a terminal
 *
 * @internal
 * @psalm-pure
 */
final class TerminalText
{
    /**
     * C0 controls (but LF, TAB and a CR followed by LF), DEL, C1 controls and bidi formatting characters become a
     * visible `\u{NNNN}`, so what a person sees is what a program reads
     *
     * @psalm-pure
     */
    public static function escapeControlCharacters(string $text): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\r(?!\n)|\xC2[\x80-\x9F]|\xD8\x9C'
                . '|\xE2\x80[\x8E\x8F\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/',
            static function (array $match): string {
                $matched = $match[0];

                $code_point = strlen($matched) === 1 ? ord($matched) : mb_ord($matched, 'UTF-8');

                // the pattern only matches complete UTF-8 sequences
                assert($code_point !== false);

                return sprintf('\u{%04X}', $code_point);
            },
            $text,
        );
    }

    /**
     * The same on one line
     *
     * @psalm-pure
     */
    public static function toLine(string $text): string
    {
        return self::escapeControlCharacters(
            trim((string) preg_replace('/[ \t\r\n\f\x0B\x{2028}\x{2029}]+/u', ' ', mb_scrub($text, 'UTF-8'))),
        );
    }
}
