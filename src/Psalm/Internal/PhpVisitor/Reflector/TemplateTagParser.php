<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser\Comment\Doc;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\IncorrectDocblockException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Storage\TemplateVariance;

use function array_shift;
use function asort;
use function count;
use function implode;
use function in_array;
use function ltrim;
use function min;
use function preg_match;
use function preg_replace;
use function preg_split;
use function rtrim;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * Parses the `@template`, `@template-covariant` and `@template-contravariant` tags of a docblock, with their
 * `@psalm-` and `@phpstan-` forms: `T`, `T of Bound`, `T = Default` or `T of Bound = Default` (`as` and `super`
 * may stand for `of`), each followed by an optional description.
 *
 * @internal
 * @psalm-immutable
 */
final class TemplateTagParser
{
    /**
     * The templates of the docblock in order of first declaration in any form, each from its preferred form
     * (`@psalm-`, then `@phpstan-`, then the plain tag), as `[name, modifier, bound, variance, offset of the
     * first declaration in the docblock]`, and their defaults. The bound comes with what follows it, as the
     * scanner cuts the description off.
     *
     * @param array<string, TemplateVariance> $tags the tags to read, and the variance of their templates
     * @param array<string, array<string, array{string, ?string, ?string, TemplateVariance, int}>> $templates
     *     the purity templates already read, by name and form
     * @return array{
     *     list<array{string, ?string, ?string, TemplateVariance, int}>,
     *     array<string, array{type: string, line_number: int}>
     * }
     * @throws IncorrectDocblockException
     * @psalm-capabilities read-props
     */
    public static function parseTags(
        ParsedDocblock $parsed_docblock,
        Doc $comment,
        array $tags,
        array $templates,
    ): array {
        $defaults = [];

        foreach ($tags as $tag => $variance) {
            foreach ($parsed_docblock->combined_tags[$tag] ?? [] as $offset => $template_line) {
                [$name, $modifier, $bound, $default] = self::parse($template_line, $tag);

                $source_prefix = 'none';
                if (isset($parsed_docblock->tags['psalm-' . $tag][$offset])) {
                    $source_prefix = 'psalm';
                } elseif (isset($parsed_docblock->tags['phpstan-' . $tag][$offset])) {
                    $source_prefix = 'phpstan';
                }

                $docblock_offset = $offset - $comment->getStartFilePos();
                $templates[$name][$source_prefix] = [$name, $modifier, $bound, $variance, $docblock_offset];

                if ($default !== null) {
                    $defaults[$name][$source_prefix] = [
                        'type' => $default,
                        'line_number' => DocblockParser::getTagLineNumber($comment, $offset),
                    ];
                }
            }
        }

        $declared_at = [];

        foreach ($templates as $name => $entries) {
            foreach ($entries as $entry) {
                $declared_at[$name] = min($declared_at[$name] ?? $entry[4], $entry[4]);
            }
        }

        // a bound may use the templates declared before it, in whichever tag form they are written
        asort($declared_at);

        $chosen_templates = [];
        $chosen_defaults = [];

        foreach ($declared_at as $name => $offset) {
            foreach (['psalm', 'phpstan', 'none'] as $source_prefix) {
                if (isset($templates[$name][$source_prefix])) {
                    [$template_name, $modifier, $bound, $variance] = $templates[$name][$source_prefix];
                    $chosen_templates[] = [$template_name, $modifier, $bound, $variance, $offset];

                    if (isset($defaults[$name][$source_prefix])) {
                        $chosen_defaults[$name] = $defaults[$name][$source_prefix];
                    }

                    break;
                }
            }
        }

        return [$chosen_templates, $chosen_defaults];
    }

    /**
     * @return array{non-empty-string, ?string, ?string, ?string} the name, modifier, bound and default: an empty
     *     string for a modifier or `=` with nothing after it, which the scanner reports for that template only
     * @throws IncorrectDocblockException
     * @psalm-pure
     */
    private static function parse(string $line, string $tag): array
    {
        // the bound and the default are kept as written: `'a  b'`
        $parts = preg_split('/\s+/', CommentAnalyzer::sanitizeDocblockType($line), 3) ?: [];
        $name = array_shift($parts);

        if ($name === null || $name === '') {
            throw new IncorrectDocblockException('Empty @' . $tag . ' tag');
        }

        $modifier = null;

        if ($parts !== [] && in_array(strtolower($parts[0]), ['as', 'super', 'of'], true)) {
            $modifier = strtolower(array_shift($parts));
        }

        $rest = implode(' ', $parts);
        $default = null;

        $equals = $modifier === null
            ? (str_starts_with($rest, '=') ? 0 : null)
            : self::findDefaultSeparator($rest);

        if ($equals !== null) {
            $default = ltrim(substr($rest, $equals + 1));

            if ($default !== '') {
                try {
                    $default = CommentAnalyzer::splitDocLine($default)[0];
                } catch (DocblockParseException) {
                    // left whole, for the scanner to report as an invalid type
                }
            }

            $rest = rtrim(substr($rest, 0, $equals));
        }

        return [$name, $modifier, $modifier === null ? null : $rest, $default];
    }

    /**
     * The bound and the default of the template a tag declares, as written, by their offset in the declaration
     *
     * @param string $declaration what follows the tag, up to the end of the docblock
     * @return array<int, string>
     * @throws DocblockParseException if a type has an invalid string
     * @psalm-pure
     */
    public static function getWrittenTypes(string $declaration): array
    {
        if (!preg_match('/^\S+\s+((?:as|super|of)\s+)?/i', $declaration, $matches)) {
            return [];
        }

        $start = strlen($matches[0]);
        $rest = substr($declaration, $start);
        $types = [];

        if (isset($matches[1])) {
            $equals = self::findDefaultSeparator($rest);
            $bound = $equals === null ? $rest : rtrim(substr($rest, 0, $equals));
            $types[$start] = self::getFirstWrittenType($bound);
        } else {
            $equals = str_starts_with($rest, '=') ? 0 : null;
        }

        if ($equals !== null) {
            $default = ltrim(substr($rest, $equals + 1));
            $types[strlen($declaration) - strlen($default)] = self::getFirstWrittenType($default);
        }

        return $types;
    }

    /**
     * @throws DocblockParseException
     * @psalm-pure
     */
    private static function getFirstWrittenType(string $line): string
    {
        // the last type of a docblock is followed by its margin
        return (string) preg_replace('/\s*(?:\n[ \t]*\*?[ \t]*)*$/', '', CommentAnalyzer::splitDocLine($line)[0]);
    }

    /**
     * The offset of the `=` that follows the bound type, if any: one outside brackets and quotes
     * (`callable(int=): void` and `'a=b'` are types, and `\'` and `\\` are escaped in quotes as in
     * {@see CommentAnalyzer::splitDocLine()}), with nothing but the bound type before it.
     *
     * @psalm-pure
     */
    private static function findDefaultSeparator(string $rest): ?int
    {
        $depth = 0;
        $quote = null;
        $escaped = false;

        for ($i = 0, $l = strlen($rest); $i < $l; $i++) {
            $char = $rest[$i];

            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === $quote) {
                    $quote = null;
                } elseif ($char === '\\' && in_array($rest[$i + 1] ?? '', [$quote, '\\'], true)) {
                    $escaped = true;
                }
            } elseif ($char === '\'' || $char === '"') {
                $quote = $char;
            } elseif ($char === '(' || $char === '<' || $char === '{' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === '>' || $char === '}' || $char === ']') {
                $depth--;
            } elseif ($char === '=' && $depth === 0) {
                $bound = trim(substr($rest, 0, $i));

                try {
                    return $bound !== '' && count(CommentAnalyzer::splitDocLine($bound)) === 1 ? $i : null;
                } catch (DocblockParseException) {
                    return null;
                }
            }
        }

        return null;
    }
}
