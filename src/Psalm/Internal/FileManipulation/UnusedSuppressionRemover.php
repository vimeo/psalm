<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use Psalm\DocComment;
use Psalm\FileManipulation;

use function array_key_first;
use function array_key_last;
use function array_keys;
use function count;
use function implode;
use function krsort;
use function ltrim;
use function max;
use function min;
use function preg_match_all;
use function preg_replace;
use function rtrim;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function substr_replace;
use function trim;

use const PREG_OFFSET_CAPTURE;

/**
 * Removes from the docblocks of a file the issues they suppress in vain, a `@psalm-suppress` tag left with none, and a
 * docblock left empty
 *
 * @internal
 * @psalm-immutable
 */
final class UnusedSuppressionRemover
{
    /**
     * @param array<int, int> $unused_suppressions the offset of each issue name suppressed in vain => that of its last
     *                                             character
     * @return list<FileManipulation>
     * @psalm-pure
     */
    public static function getManipulations(string $file_contents, array $unused_suppressions): array
    {
        $unused_by_docblock = [];
        $docblock_ends = [];

        foreach (array_keys($unused_suppressions) as $offset) {
            $docblock_start = strrpos($file_contents, '/**', $offset - strlen($file_contents));
            $docblock_end = strpos($file_contents, '*/', $offset);

            if ($docblock_start === false || $docblock_end === false) {
                continue;
            }

            $unused_by_docblock[$docblock_start][$offset - $docblock_start] = true;
            $docblock_ends[$docblock_start] = $docblock_end + 2;
        }

        $manipulations = [];

        foreach ($unused_by_docblock as $docblock_start => $unused_offsets) {
            $docblock_end = $docblock_ends[$docblock_start];

            $docblock = self::removeFromDocblock(
                substr($file_contents, $docblock_start, $docblock_end - $docblock_start),
                $unused_offsets,
            );

            if ($docblock === null) {
                continue;
            }

            if (trim((string) preg_replace('/[\/*\s]+/', '', $docblock)) !== '') {
                $manipulations[] = new FileManipulation($docblock_start, $docblock_end, $docblock);
            } elseif (($file_contents[$docblock_end] ?? '') === ' ') {
                // the docblock shares its line with code: the space after it goes too
                $manipulations[] = new FileManipulation($docblock_start, $docblock_end + 1, '');
            } else {
                // the docblock goes with its line
                $manipulations[] = new FileManipulation($docblock_start, $docblock_end, '', false, true);
            }
        }

        return $manipulations;
    }

    /**
     * @param array<int, true> $unused_offsets the offsets in the docblock of the issue names suppressed in vain
     * @return string|null the docblock without them, null if none is in a `@psalm-suppress` tag
     * @psalm-pure
     */
    private static function removeFromDocblock(string $docblock, array $unused_offsets): ?string
    {
        preg_match_all('/@psalm-suppress[ \t]+/', $docblock, $tags, PREG_OFFSET_CAPTURE);

        $edits = [];

        foreach ($tags[0] ?? [] as [$tag, $tag_start]) {
            $entry_start = $tag_start + strlen($tag);
            $line_end = strpos($docblock, "\n", $entry_start);
            $entry_end = min($line_end === false ? strlen($docblock) : $line_end, (int) strrpos($docblock, '*/'));
            $entry_end = max($entry_start, $entry_end);

            $names = DocComment::parseSuppressList(substr($docblock, $entry_start, $entry_end - $entry_start));
            $kept_names = [];

            foreach ($names as $name_offset => $name) {
                if (!isset($unused_offsets[$entry_start + $name_offset])) {
                    $kept_names[] = $name;
                }
            }

            if (count($kept_names) === count($names)) {
                continue;
            }

            if ($kept_names !== []) {
                // the names left keep the description that follows them
                $first_offset = (int) array_key_first($names);
                $last_offset = (int) array_key_last($names);
                $edits[$entry_start + $first_offset] = [
                    $entry_start + $last_offset + strlen($names[$last_offset]),
                    implode(', ', $kept_names),
                ];

                continue;
            }

            $line_start = (int) strrpos($docblock, "\n", $tag_start - strlen($docblock) - 1);
            $before_tag = substr($docblock, $line_start, $tag_start - $line_start);

            if ($line_end !== false && $line_start !== 0 && ltrim($before_tag, "\n\t *") === '') {
                // the tag has lines of its own: the first, and those its description goes on in
                while (($next_line_end = strpos($docblock, "\n", $line_end + 1)) !== false
                    && ($next_line = ltrim(substr($docblock, $line_end + 1, $next_line_end - $line_end - 1), "\t *"))
                        !== ''
                    && $next_line[0] !== '@'
                ) {
                    $line_end = $next_line_end;
                }

                $edits[$line_start] = [$line_end, ''];
            } else {
                $tag_start -= strlen($before_tag) - strlen(rtrim($before_tag));
                $edits[$tag_start] = [$entry_end, $line_end === false ? ' ' : ''];
            }
        }

        if ($edits === []) {
            return null;
        }

        krsort($edits);

        foreach ($edits as $start => [$end, $replacement]) {
            $docblock = substr_replace($docblock, $replacement, $start, $end - $start);
        }

        // an empty line that separated the tag from the text above it
        return (string) preg_replace('/\n[ \t]*\*[ \t]*(?=\n[ \t]*\*\/$)/', '', $docblock);
    }
}
