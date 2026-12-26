<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser\Comment\Doc;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\IncorrectDocblockException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Storage\TemplateVariance;

use function asort;
use function count;
use function min;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const PREG_OFFSET_CAPTURE;

/**
 * Parses the `@template`, `@template-covariant` and `@template-contravariant` tags of a docblock, with their
 * `@psalm-` and `@phpstan-` forms: `T`, `T of Upper`, `T super Lower`, both in either order, each with an optional
 * `= Default` (`as` may stand for `of`), and followed by an optional description.
 *
 * @internal
 * @psalm-immutable
 */
final class TemplateTagParser
{
    /** The whitespace between the parts of a tag, with the margin of the docblock lines it goes on in */
    private const GAP = '(?:[ \t\r]|\n[ \t]*+(?:\*(?!\/))?)';

    /**
     * The templates of the docblock in order of first declaration in any form, each from its preferred form
     * (`@psalm-`, then `@phpstan-`, then the plain tag), as `[name, modifier, upper bound, variance, offset of the
     * first declaration in the docblock]`, their defaults and their lower bounds. An invalid bound comes with what
     * follows it, for the scanner to report.
     *
     * @param array<string, TemplateVariance> $tags the tags to read, and the variance of their templates
     * @param array<string, array<string, array{string, ?string, ?string, TemplateVariance, int}>> $templates
     *     the purity templates already read, by name and form
     * @return array{
     *     list<array{string, ?string, ?string, TemplateVariance, int}>,
     *     array<string, array{type: string, line_number: int}>,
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
        // the lower bound, the default and the offset of the tag of each declaration, by name and form
        $clauses = [];

        foreach ($tags as $tag => $variance) {
            foreach ($parsed_docblock->combined_tags[$tag] ?? [] as $offset => $template_line) {
                [$name, $bound, $lower_bound, $default] = self::parse($template_line, $tag);

                $source_prefix = 'none';
                if (isset($parsed_docblock->tags['psalm-' . $tag][$offset])) {
                    $source_prefix = 'psalm';
                } elseif (isset($parsed_docblock->tags['phpstan-' . $tag][$offset])) {
                    $source_prefix = 'phpstan';
                }

                $docblock_offset = $offset - $comment->getStartFilePos();
                $templates[$name][$source_prefix]
                    = [$name, $bound === null ? null : 'of', $bound, $variance, $docblock_offset];
                $clauses[$name][$source_prefix] = [$lower_bound, $default, $offset];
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
        $chosen_lower_bounds = [];

        foreach ($declared_at as $name => $offset) {
            foreach (['psalm', 'phpstan', 'none'] as $source_prefix) {
                if (isset($templates[$name][$source_prefix])) {
                    [$template_name, $modifier, $bound, $variance] = $templates[$name][$source_prefix];
                    $chosen_templates[] = [$template_name, $modifier, $bound, $variance, $offset];

                    [$lower_bound, $default, $tag_offset] = $clauses[$name][$source_prefix] ?? [null, null, 0];

                    if ($lower_bound !== null || $default !== null) {
                        $line_number = DocblockParser::getTagLineNumber($comment, $tag_offset);

                        if ($lower_bound !== null) {
                            $chosen_lower_bounds[$name] = ['type' => $lower_bound, 'line_number' => $line_number];
                        }

                        if ($default !== null) {
                            $chosen_defaults[$name] = ['type' => $default, 'line_number' => $line_number];
                        }
                    }

                    break;
                }
            }
        }

        return [$chosen_templates, $chosen_defaults, $chosen_lower_bounds];
    }

    /**
     * @return array{non-empty-string, ?string, ?string, ?string} the name, upper bound, lower bound and default: an
     *     empty string for `of`, `super` or `=` with nothing after it, which the scanner reports for that template only
     * @throws IncorrectDocblockException
     * @psalm-pure
     */
    private static function parse(string $line, string $tag): array
    {
        $declaration = CommentAnalyzer::sanitizeDocblockType($line);

        if (!preg_match('/^\S+/', $declaration, $matches)) {
            throw new IncorrectDocblockException('Empty @' . $tag . ' tag');
        }

        $clauses = self::splitClauses($declaration);
        $default = $clauses['default'][1] ?? null;

        if ($default !== null && $default !== '') {
            try {
                $default = CommentAnalyzer::splitDocLine($default)[0];
            } catch (DocblockParseException) {
                // left whole, for the scanner to report as an invalid type
            }
        }

        return [$matches[0], $clauses['of'][1] ?? null, $clauses['super'][1] ?? null, $default];
    }

    /**
     * The upper bound, the lower bound and the default a declaration gives its template, as written (`'a  b'`), each
     * with its offset in the declaration. The default comes with the description after it, and an invalid bound with
     * all that follows it. After a bound, only a lowercase keyword starts another one: `T of Animal Super class` has a
     * description.
     *
     * @return array{of?: array{int, string}, super?: array{int, string}, default?: array{int, string}}
     * @throws IncorrectDocblockException
     * @psalm-pure
     */
    private static function splitClauses(string $declaration): array
    {
        $clauses = [];
        $offset = strcspn($declaration, " \t\r\n");
        $offset += self::getGapLength($declaration, $offset);

        while (preg_match(
            '/\G(as|of|super)(?:' . self::GAP . '++|$)/' . ($clauses === [] ? 'i' : ''),
            $declaration,
            $matches,
            0,
            $offset,
        ) === 1 && isset($matches[0], $matches[1])) {
            $keyword = strtolower($matches[1]) === 'super' ? 'super' : 'of';

            if (isset($clauses[$keyword])) {
                if ($keyword === 'super') {
                    throw new IncorrectDocblockException('Repeated super clause in the template ' . $declaration);
                }

                break;
            }

            $offset += strlen($matches[0]);
            $rest = substr($declaration, $offset);
            $equals = self::findDefaultSeparator($rest);

            if ($equals !== null) {
                $clauses[$keyword] = [$offset, rtrim(substr($rest, 0, $equals))];
                $offset += $equals;

                break;
            }

            $type = self::getFirstType($rest);
            $clauses[$keyword] = [$offset, $type];
            $offset += strlen($type);
            $offset += self::getGapLength($declaration, $offset);
        }

        if (($declaration[$offset] ?? '') === '=') {
            $offset++;
            $offset += self::getGapLength($declaration, $offset);
            $clauses['default'] = [$offset, substr($declaration, $offset)];
        }

        return $clauses;
    }

    /**
     * @psalm-pure
     */
    private static function getGapLength(string $declaration, int $offset): int
    {
        preg_match('/\G' . self::GAP . '*+/', $declaration, $matches, 0, $offset);

        return strlen($matches[0] ?? '');
    }

    /**
     * The type a bound starts with, as written, or all of it if it is invalid
     *
     * @psalm-pure
     */
    private static function getFirstType(string $rest): string
    {
        if ($rest === '') {
            return '';
        }

        try {
            $type = CommentAnalyzer::splitDocLine($rest)[0];

            // it gives tabs as spaces, and drops `//` comments
            if (!str_starts_with(str_replace("\t", ' ', $rest), $type)) {
                return $rest;
            }

            $length = strlen($type);

            // what looks like a description after the type (`int []`) is part of it when another bound follows
            $next_bound = '/' . self::GAP . '++(?:as|of|super)' . self::GAP . '/';

            if (preg_match($next_bound, $rest, $matches, PREG_OFFSET_CAPTURE)
                && isset($matches[0])
                && $matches[0][1] > $length
                && count(CommentAnalyzer::splitDocLine(substr($rest, 0, $matches[0][1]))) === 1
            ) {
                $length = $matches[0][1];
            }
        } catch (DocblockParseException) {
            return $rest;
        }

        return substr($rest, 0, $length);
    }

    /**
     * The bounds and the default of the template a tag declares, as written, by their offset in the declaration
     *
     * @param string $declaration what follows the tag, up to the end of the docblock
     * @return array<int, string>
     * @throws DocblockParseException if a type has an invalid string
     * @psalm-pure
     */
    public static function getWrittenTypes(string $declaration): array
    {
        $types = [];

        foreach (self::splitClauses($declaration) as [$offset, $type]) {
            $types[$offset] = self::getFirstWrittenType($type);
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
        $equals = TypeTokenizer::findTopLevelOperator($rest, '=');

        if ($equals === null) {
            return null;
        }

        $bound = trim(substr($rest, 0, $equals));

        try {
            return $bound !== '' && count(CommentAnalyzer::splitDocLine($bound)) === 1 ? $equals : null;
        } catch (DocblockParseException) {
            return null;
        }
    }
}
