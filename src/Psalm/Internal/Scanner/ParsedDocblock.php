<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use function array_key_first;
use function explode;
use function pathinfo;
use function preg_match;
use function trim;

use const PATHINFO_EXTENSION;

/**
 * @internal
 */
final class ParsedDocblock
{
    /** @var array<string, array<int, string>> */
    public array $combined_tags = [];

    private static bool $shouldAddNewLineBetweenAnnotations = true;

    /**
     * @param array<string, array<int, string>> $tags
     * @psalm-mutation-free
     */
    public function __construct(public string $description, public array $tags, public string $first_line_padding = '')
    {
    }

    /**
     * Parse a PHP-version `@since` tag from a stub docblock.
     *
     * Only major.minor is read: `@since 8.0.3` applies from PHP 8.0. Repeated declarations of one
     * symbol must be listed in ascending `@since` order, since the last applicable one wins.
     *
     * @psalm-capabilities read-props
     */
    public function parseSincePhpVersionId(string $file_path): ?int
    {
        $since_tags = $this->tags['since'] ?? [];
        if ($since_tags === [] || pathinfo($file_path, PATHINFO_EXTENSION) !== 'phpstub') {
            return null;
        }

        $since = trim($since_tags[array_key_first($since_tags)]);

        if (preg_match('/^([4578])\.(\d)(\.\d+)?(\s+PHP)?$/i', $since, $matches)
            && isset($matches[1], $matches[2])
        ) {
            return (int) $matches[1] * 10_000 + (int) $matches[2] * 100;
        }

        return null;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function render(string $left_padding): string
    {
        $doc_comment_text = '/**' . "\n";

        $trimmed_description = trim($this->description);

        if ($trimmed_description !== '') {
            $description_lines = explode("\n", $this->description);

            foreach ($description_lines as $line) {
                $doc_comment_text .= $left_padding . ' *' . (trim($line) ? ' ' . $line : '') . "\n";
            }
        }

        if ($this->tags) {
            if ($trimmed_description !== '') {
                $doc_comment_text .= $left_padding . ' *' . "\n";
            }

            $last_type = null;

            foreach ($this->tags as $type => $lines) {
                if ($last_type !== null
                    && $last_type !== 'psalm-return'
                    && static::shouldAddNewLineBetweenAnnotations()
                ) {
                    $doc_comment_text .= $left_padding . ' *' . "\n";
                }

                foreach ($lines as $line) {
                    $doc_comment_text .= $left_padding . ' * @' . $type . ($line !== '' ? ' ' . $line : '') . "\n";
                }

                $last_type = $type;
            }
        }

        $doc_comment_text .= $left_padding . ' */' . "\n" . $left_padding;

        return $doc_comment_text;
    }

    /**
     * @psalm-external-mutation-free
     */
    private static function shouldAddNewLineBetweenAnnotations(): bool
    {
        return self::$shouldAddNewLineBetweenAnnotations;
    }

    /**
     * Sets whether a new line should be added between the annotations or not.
     *
     * @psalm-external-mutation-free
     */
    public static function addNewLineBetweenAnnotations(bool $should = true): void
    {
        self::$shouldAddNewLineBetweenAnnotations = $should;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function resetNewlineBetweenAnnotations(): void
    {
        self::$shouldAddNewLineBetweenAnnotations = true;
    }
}
