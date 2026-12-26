<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use function bin2hex;
use function hash;
use function intdiv;
use function mb_check_encoding;
use function mb_strcut;
use function ord;
use function preg_replace_callback;
use function str_replace;
use function strlen;
use function strtoupper;
use function substr;

use const DIRECTORY_SEPARATOR;

/**
 * Text as the type report has it: short, and valid UTF-8, without two texts becoming the same
 *
 * @internal
 * @psalm-pure
 */
final class Text
{
    /**
     * The text, or its start and its end with a hash of all of it if it is longer or isn't valid UTF-8
     *
     * @psalm-pure
     */
    public static function shorten(string $text, int $max_length): string
    {
        $escaped = self::escape($text);

        if ($escaped === $text && strlen($text) <= $max_length) {
            return $text;
        }

        $hash = ' ~' . hash('xxh32', $text);
        $max_length -= strlen($hash);

        if (strlen($escaped) > $max_length) {
            $part_length = intdiv($max_length - strlen(' … '), 2);
            $end = strlen($escaped) - $part_length;

            // mb_strcut() would start at the character this is in the middle of, and exceed the length
            while ((ord($escaped[$end]) & 0xC0) === 0x80) {
                ++$end;
            }

            $escaped = mb_strcut($escaped, 0, $part_length, 'UTF-8') . ' … ' . substr($escaped, $end);
        }

        return $escaped . $hash;
    }

    /**
     * The path with `/` between its directories, as on the other platforms if that of the platform is `\`
     *
     * @psalm-pure
     */
    public static function withSlashes(string $path, string $separator = DIRECTORY_SEPARATOR): string
    {
        return $separator === '\\' ? str_replace('\\', '/', $path) : $path;
    }

    /**
     * Writes the bytes of a text that isn't valid UTF-8 as in a URL
     *
     * @psalm-pure
     */
    public static function escape(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8')
            ? $text
            : (string) preg_replace_callback(
                '/[\x80-\xFF]/',
                static fn(array $match): string => '%' . strtoupper(bin2hex($match[0] ?? '')),
                $text,
            );
    }
}
