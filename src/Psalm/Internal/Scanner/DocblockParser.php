<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use Closure;
use PhpParser\Comment\Doc;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Storage\NamedArguments;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function ltrim;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function substr;
use function substr_count;
use function trim;

use const PREG_OFFSET_CAPTURE;

/**
 * This class will parse Docblocks in order to extract known tags from them
 *
 * @internal
 */
final class DocblockParser
{
    /**
     * The tags each combined tag is read from, the later ones winning
     */
    private const COMBINED_TAGS = [
        'template' => ['template', 'phpstan-template', 'psalm-template'],
        'template-covariant' => ['template-covariant', 'phpstan-template-covariant', 'psalm-template-covariant'],
        'template-contravariant' => [
            'template-contravariant',
            'phpstan-template-contravariant',
            'psalm-template-contravariant',
        ],
        'extends' => ['template-extends', 'inherits', 'extends', 'phpstan-extends', 'psalm-extends'],
        'implements' => ['template-implements', 'implements', 'phpstan-implements', 'psalm-implements'],
        'use' => ['template-use', 'use', 'phpstan-use', 'psalm-use'],
        'method' => ['method', 'psalm-method'],
        'return' => ['return', 'phpstan-return', 'psalm-return'],
        'param' => ['param', 'phpstan-param', 'psalm-param'],
        'var' => ['var', 'phpstan-var', 'psalm-var'],
        'param-out' => ['param-out', 'phpstan-param-out', 'psalm-param-out'],
        'param-closure-this' => ['param-closure-this', 'phpstan-param-closure-this', 'psalm-param-closure-this'],
        'param-immediately-invoked-callable' => [
            'param-immediately-invoked-callable',
            'phpstan-param-immediately-invoked-callable',
            'psalm-param-immediately-invoked-callable',
        ],
        'param-later-invoked-callable' => [
            'param-later-invoked-callable',
            'phpstan-param-later-invoked-callable',
            'psalm-param-later-invoked-callable',
        ],
    ];

    private const NAMED_ARGUMENTS_TAGS = [
        'no-named-arguments' => NamedArguments::NOT_ALLOWED,
        'arguments-by-name' => NamedArguments::REQUIRED,
        'optional-arguments-by-name' => NamedArguments::REQUIRED_FOR_OPTIONAL,
        'stable-parameter-names' => NamedArguments::STABLE,
    ];

    /**
     * $offsetStart is the absolute position of the docblock in the file. It'll be used to add to the position of some
     * special tags (like `psalm-suppress`) for future uses
     */
    public static function parse(string $docblock, int $offsetStart): ParsedDocblock
    {
        // Strip off comments.
        $docblock = trim($docblock);

        if (str_starts_with($docblock, '/**')) {
            $docblock = substr($docblock, 3);
        }

        if (str_ends_with($docblock, '*/')) {
            $docblock = substr($docblock, 0, -2);

            if (str_ends_with($docblock, '*')) {
                $docblock = substr($docblock, 0, -1);
            }
        }

        // Normalize multi-line @specials.
        $lines = explode("\n", str_replace("\t", ' ', $docblock));
        $has_r = str_contains($docblock, "\r");

        $special = [];

        $first_line_padding = null;

        $last = false;
        foreach ($lines as $k => $line) {
            if (str_contains($line, '@') && preg_match('/^ *\*?\s*@\w/', $line)) {
                $last = $k;
            } elseif (trim($line) === '') {
                $last = false;
            } elseif ($last !== false) {
                $lines[$last] .= "\n" . $line;

                unset($lines[$k]);
            }
        }

        $line_offset = 0;

        foreach ($lines as $k => $line) {
            $original_line_length = strlen($line);
            if ($has_r) {
                $line = str_replace("\r", '', $line);
            }

            if ($first_line_padding === null) {
                $asterisk_pos = strpos($line, '*');

                if ($asterisk_pos === 0 || $asterisk_pos === 1) {
                    $first_line_padding = '';
                } elseif ($asterisk_pos > 1) {
                    $first_line_padding = substr($line, 0, $asterisk_pos - 1);
                }
            }

            if (str_contains($line, '@')
                && preg_match('/^ *\*?\s*@([\w\-\\\:]+) *(.*)$/sm', $line, $matches, PREG_OFFSET_CAPTURE)
            ) {
                /** @var array<int, array{string, int}> $matches */
                [, $type_info, $data_info] = $matches;

                [$type] = $type_info;
                [$data, $data_offset] = $data_info;

                if (str_contains($data, '*')) {
                    $data = rtrim((string) preg_replace('/^ *\*\s*$/m', '', $data));
                }

                // the space before the closing `*/` of a single-line docblock is not part of the tag
                $data = rtrim($data, " \t");

                $data_offset += $line_offset;

                $special[$type][$data_offset + 3 + $offsetStart] = $data;

                unset($lines[$k]);
            } else {
                // Strip the leading *, if present.
                // technically only need to preg_replace('/^ *\*/', '', $lines[$k], 1)
                // however it's slower and removing all spaces and * is fine
                $lines[$k] = ltrim($line, ' *');
            }

            $line_offset += $original_line_length + 1;
        }

        // the lines have no indentation left, only the empty ones around the description are to remove
        $docblock = rtrim(ltrim(implode("\n", $lines), "\n"));

        $parsed = new ParsedDocblock($docblock, $special, $first_line_padding ?: '');

        if ($special !== []) {
            self::resolveTags($parsed);
        }

        return $parsed;
    }

    private static function resolveTags(ParsedDocblock $docblock): void
    {
        $ignore_var = isset($docblock->tags['ignore-var']) || isset($docblock->tags['psalm-ignore-var']);

        foreach (self::COMBINED_TAGS as $combined_name => $tag_names) {
            if ($combined_name === 'var' && $ignore_var) {
                continue;
            }

            $combined = null;

            foreach ($tag_names as $tag_name) {
                if (isset($docblock->tags[$tag_name])) {
                    // a return type is taken from the last tag of the list instead of merging them
                    $combined = $combined_name === 'return'
                        ? $docblock->tags[$tag_name]
                        : ($combined ?? []) + $docblock->tags[$tag_name];
                }
            }

            if ($combined !== null) {
                $docblock->combined_tags[$combined_name] = $combined;
            }
        }

        $inheritors = $docblock->tags['psalm-inheritors'] ?? $docblock->tags['phpstan-sealed'] ?? null;

        if ($inheritors !== null) {
            $docblock->combined_tags['psalm-inheritors'] = $inheritors;
        }
    }

    /**
     * What $read makes of each of the $tags. One it can't read goes to $report, and the others still count.
     *
     * @template T
     * @param array<int, string> $tags
     * @param Closure[_](string, int): ?T $read
     * @param Closure[_](DocblockParseException): void $report
     * @return list<T>
     * @psalm-pure
     */
    public static function readTags(array $tags, Closure $read, Closure $report): array
    {
        $read_tags = [];

        foreach ($tags as $offset => $tag) {
            try {
                $read_tag = $read($tag, $offset);
            } catch (DocblockParseException $e) {
                $report($e);

                continue;
            }

            if ($read_tag !== null) {
                $read_tags[] = $read_tag;
            }
        }

        return $read_tags;
    }

    /**
     * The line of the file the text at $offset (a position in the file, like the keys of ParsedDocblock::$tags) is on
     *
     * @psalm-pure
     */
    public static function getTagLineNumber(Doc $comment, int $offset): int
    {
        return $comment->getStartLine() + substr_count(
            $comment->getText(),
            "\n",
            0,
            $offset - $comment->getStartFilePos(),
        );
    }

    /**
     * The first word of the text of a tag, which the lines of the docblock after the tag may follow
     *
     * @psalm-pure
     */
    public static function getFirstWord(string $text): string
    {
        $text = trim($text);

        return substr($text, 0, strcspn($text, " \t\r\n"));
    }

    /**
     * The issues the `@psalm-suppress` tags of a docblock name, by their position in the file
     *
     * @param array<int, string> $suppress_entries the `psalm-suppress` tags of ParsedDocblock::$tags
     * @return array<int, string>
     * @psalm-pure
     */
    public static function getSuppressedIssues(array $suppress_entries): array
    {
        $suppressed_issues = [];

        foreach ($suppress_entries as $offset => $suppress_entry) {
            foreach (DocComment::parseSuppressList($suppress_entry) as $issue_offset => $suppressed_issue) {
                $suppressed_issues[$issue_offset + $offset] = $suppressed_issue;
            }
        }

        return $suppressed_issues;
    }

    /**
     * @return list<non-empty-string>
     * @throws DocblockParseException when a @psalm-internal tag doesn't include a namespace
     * @psalm-mutation-free
     */
    public static function handlePsalmInternal(ParsedDocblock $parsed_docblock): array
    {
        if (isset($parsed_docblock->tags['psalm-internal'])) {
            $psalm_internal = array_map(self::getFirstWord(...), $parsed_docblock->tags['psalm-internal']);

            if ($psalm_internal !== array_filter($psalm_internal)) {
                throw new DocblockParseException('psalm-internal annotation used without specifying namespace');
            }

            return array_values($psalm_internal);
        }

        return [];
    }

    /**
     * Returns how arguments can be passed (by name, by position or both), per the tag that says it
     *
     * @throws DocblockParseException when more than one of these tags is used
     * @psalm-mutation-free
     */
    public static function getNamedArguments(ParsedDocblock $parsed_docblock): ?NamedArguments
    {
        $tags = [];
        $named_arguments = null;

        foreach (self::NAMED_ARGUMENTS_TAGS as $tag => $tag_named_arguments) {
            if (isset($parsed_docblock->tags[$tag])) {
                $tags[] = $tag;
                $named_arguments = $tag_named_arguments;
            }
        }

        if (count($tags) > 1) {
            throw new DocblockParseException('@' . implode(' and @', $tags) . ' cannot be used together');
        }

        return $named_arguments;
    }
}
