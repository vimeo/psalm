<?php

declare(strict_types=1);

namespace Psalm\Internal\Json;

use JsonSerializable;
use RuntimeException;

use function array_combine;
use function array_keys;
use function array_map;
use function bin2hex;
use function get_object_vars;
use function is_array;
use function is_object;
use function is_string;
use function json_encode;
use function json_last_error_msg;
use function preg_replace_callback;
use function str_replace;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Provides ability of pretty printed JSON output.
 *
 * @internal
 */
final class Json
{
    public const PRETTY = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    // skips the well-formed sequences (RFC 3629) and matches each other byte
    private const INVALID_UTF_REGEXP = <<<'EOF'
    /(?:
        [\x00-\x7F]
        | [\xC2-\xDF][\x80-\xBF]
        | \xE0[\xA0-\xBF][\x80-\xBF]
        | [\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}
        | \xED[\x80-\x9F][\x80-\xBF]
        | \xF0[\x90-\xBF][\x80-\xBF]{2}
        | [\xF1-\xF3][\x80-\xBF]{3}
        | \xF4[\x80-\x8F][\x80-\xBF]{2}
    )++(*SKIP)(*FAIL) | ./xs
    EOF;

    /**
     * @var int
     */
    public const DEFAULT = 0;

    /**
     * @param array<array-key, mixed> $data
     * @psalm-pure
     */
    public static function encode(array $data, ?int $options = null): string
    {
        if ($options === null) {
            $options = self::DEFAULT;
        }

        $result = json_encode($data, $options);

        if ($result === false) {
            $result = json_encode(self::scrub($data), $options);
        }

        if ($result === false) {
            /** @psalm-suppress ImpureFunctionCall */
            throw new RuntimeException('Cannot create JSON string: '.json_last_error_msg());
        }

        return $result;
    }

    /**
     * An item of a list as encode() writes it in the list, for a list too long to encode as one string: the list is
     * '[' . implode(',', its items) . endList(), or '[]' without items
     *
     * @param array<array-key, mixed> $item
     * @psalm-pure
     */
    public static function encodeListItem(array $item, int $options): string
    {
        $json = self::encode($item, $options);

        return ($options & JSON_PRETTY_PRINT) === 0 ? $json : "\n    " . str_replace("\n", "\n    ", $json);
    }

    /**
     * @psalm-pure
     */
    public static function endList(int $options): string
    {
        return ($options & JSON_PRETTY_PRINT) === 0 ? ']' : "\n]";
    }

    /**
     * Replaces the invalid UTF-8 in the strings and the keys of $data, in the properties of its objects too (a taint
     * trace is a list of them), which json_encode() encodes
     *
     * @psalm-pure
     */
    private static function scrub(mixed $data): mixed
    {
        if (is_string($data)) {
            return self::scrubString($data);
        }

        if (is_array($data)) {
            return array_combine(
                array_map(
                    static fn(int|string $key): int|string => is_string($key) ? self::scrubString($key) : $key,
                    array_keys($data),
                ),
                array_map(self::scrub(...), $data),
            );
        }

        if (is_object($data) && !$data instanceof JsonSerializable) {
            return (object) array_map(self::scrub(...), get_object_vars($data));
        }

        return $data;
    }

    /**
     * @psalm-pure
     */
    private static function scrubString(string $string): string
    {
        return (string) preg_replace_callback(
            self::INVALID_UTF_REGEXP,
            static fn(array $matches): string => '<Invalid UTF-8: 0x' . bin2hex($matches[0] ?? '') . '>',
            $string,
        );
    }
}
