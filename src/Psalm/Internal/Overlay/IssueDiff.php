<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Psalm\Config;
use Psalm\Internal\BaselineMatcher;

use function array_keys;
use function array_pop;
use function array_unique;
use function count;
use function explode;
use function min;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function str_contains;
use function str_replace;
use function strlen;
use function strrev;
use function strspn;
use function strtolower;
use function substr;
use function usort;

/**
 * Which issues of an analysis with overlays the overlays introduce, given the issues of the same analysis without
 * them. Both lists are issues as the JSON report has them, after issueHandlers and `@psalm-suppress`, before the
 * baseline.
 *
 * An issue is identified by its file, its type and its message with the positions it quotes left out. An identity
 * that the analysis with the overlays has N more times introduces N issues: a line shift, or an edit inside code
 * that already had the issue, introduces nothing. Positions only choose which occurrences are the introduced ones.
 *
 * @psalm-type IssueArray = array{
 *     severity: string,
 *     type: string,
 *     message: string,
 *     file_name: string,
 *     file_path: string,
 *     selected_text: string,
 *     from: int,
 *     line_from: int,
 *     ...
 * }
 * @psalm-type GeneratedNames = array{array<string, true>, list<string>}
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class IssueDiff
{
    /** They report that an issue went away */
    public const NEVER_INTRODUCED = [
        'UnusedPsalmSuppress' => true,
        'UnusedBaselineEntry' => true,
        'UnusedIssueHandlerSuppression' => true,
    ];

    /** What stands for the values in a compared message, by pattern, in the order they are applied */
    private const VALUES = [
        // 'it\'s', "a\n" (double quotes without an escape hold a name) and the string(a) of a condition. The quote of
        // the message after a literal goes with it. 'App\\Foo'::class is a class.
        // The words listed first come before a type the message quotes itself: that quote and the one of a literal the
        // type starts with would read as an empty literal. A type quoted after other words, which is a declared one or
        // an object, is read as a string literal.
        '~(?:(?:return|inferred|declared|expected|offset|nullable|false|null|object) type|The type|array offset'
            . '|nullable, but|not allow false, but|incorrect, got|the function returns|,  ?parent type'
            . '|\' cannot be assigned type|assigned possibly different type) \'(*SKIP)(*F)'
            . '|(?<![\w$\\\\>}\])])'
            . '(?:\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\'|"[^"\\\\]*+(?:\\\\(?:[nrtvf"\\\\]|[0-7]{3})[^"\\\\]*+)++")'
            . '\'?+(?!\w|::class)'
            . '|(?<!\w)string\([^)]*+\)~s' => "'#'",
        // literals, bounds, offsets, lines and counts, but not the position of an argument
        '~(?<![\w$\\\\#])(?<!rgument )(?<!arameter )-?\d+(?:\.\d+)?(?:E[+-]?\d+)?(?!\w)~' => '#',
        '~(?<![\w$\\\\])(?<!::|->)(?:true|false)(?!\w)~' => 'bool',
        '~(?<![\w\\\\])(\'#\'|float\(#\)|#|bool)(?:\|\1)++(?!\w)~' => '$1',
    ];

    /**
     * What an occurrence with the overlays has in common with one that was there before, [message, offset], the surest
     * match first. The last ones are those the edit rewrote: they take the first occurrences that are left.
     */
    private const MATCHES = [[true, true], [true, false], [false, true], [false, false]];

    /**
     * The introduced issues, with the severity the baseline leaves them. The baseline is used up by the issues
     * that were there before first, so that only an entry no such issue takes can cover an introduced one.
     *
     * @param list<IssueArray> $base
     * @param list<IssueArray> $overlay
     * @param array<string, array{string, string}> $contents path of an overlaid file => [contents, overlay]
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     * @param Config $config the types it lets the baseline cover
     * @return list<IssueArray>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getNewIssues(
        array $base,
        array $overlay,
        array $contents,
        array $baseline,
        Config $config,
    ): array {
        $file_paths = array_keys($contents);
        foreach ([...$base, ...$overlay] as $issue) {
            $file_paths[] = $issue['file_path'];
        }
        $generated = self::getGeneratedNames(array_unique($file_paths));

        $base_by_identity = [];
        foreach ($base as $issue) {
            if (!isset(self::NEVER_INTRODUCED[$issue['type']])) {
                $base_by_identity[self::getIdentity($issue, $generated)][] = $issue;
            }
        }

        $kept = [];
        foreach ($overlay as $issue) {
            if (!isset(self::NEVER_INTRODUCED[$issue['type']])) {
                $kept[] = $issue;
            }
        }
        $overlay = $kept;

        $overlay_by_identity = [];
        foreach ($overlay as $i => $issue) {
            $overlay_by_identity[self::getIdentity($issue, $generated)][] = $i;
        }

        $windows = [];
        foreach ($contents as $file_path => [$old, $new]) {
            $windows[$file_path] = self::getEditWindow($old, $new);
        }

        $introduced = [];
        foreach ($overlay_by_identity as $identity => $indexes) {
            $base_occurrences = $base_by_identity[$identity] ?? [];

            if (count($indexes) <= count($base_occurrences)) {
                continue;
            }

            // the message with its literals, and where the occurrence is with the overlays: null where the edit
            // rewrote its code
            $old = [];
            foreach ($base_occurrences as $issue) {
                $old[] = [
                    self::normalizeGeneratedNames($issue['message'], $generated),
                    self::mapOffset($issue['from'], $windows[$issue['file_path']] ?? null),
                ];
            }
            // the last one of a key is taken first: one the edit rewrote, before one that still has its place
            usort($old, static fn(array $a, array $b): int => ($a[1] === null) <=> ($b[1] === null));

            $unmatched = [];
            foreach ($indexes as $i) {
                $unmatched[$i] = [
                    self::normalizeGeneratedNames($overlay[$i]['message'], $generated),
                    $overlay[$i]['from'],
                ];
            }

            foreach (self::MATCHES as [$by_message, $by_offset]) {
                $expected = [];
                foreach ($old as $k => [$message, $offset]) {
                    if (!$by_offset || $offset !== null) {
                        $expected[($by_message ? $message : '') . "\0" . ($by_offset ? (string) $offset : '')][] = $k;
                    }
                }

                foreach ($unmatched as $i => [$message, $offset]) {
                    $key = ($by_message ? $message : '') . "\0" . ($by_offset ? (string) $offset : '');
                    if (isset($expected[$key]) && $expected[$key]) {
                        unset($old[array_pop($expected[$key])], $unmatched[$i]);
                    }
                }
            }

            $introduced += $unmatched;
        }

        $order = array_keys($overlay);
        usort(
            $order,
            static fn(int $a, int $b): int => [
                isset($introduced[$a]),
                $overlay[$a]['file_path'],
                $overlay[$a]['from'],
                $a,
            ] <=> [
                isset($introduced[$b]),
                $overlay[$b]['file_path'],
                $overlay[$b]['from'],
                $b,
            ],
        );

        $new_issues = [];
        foreach ($order as $i) {
            $issue = $overlay[$i];
            $type = $issue['type'];

            if (BaselineMatcher::consume($config, $baseline, $issue['file_name'], $type, $issue['selected_text'])) {
                $issue['severity'] = 'info';
            }

            if (isset($introduced[$i])) {
                $new_issues[] = $issue;
            }
        }

        return $new_issues;
    }

    /**
     * The message without the literal values and the positions it quotes: an edit that changes one of them leaves the
     * issue the same. Another type is another issue, so what is left keeps strings, numbers and booleans apart.
     *
     * Only the first line: the next ones explain a mismatch, and group the keys of a shape by the value they have.
     *
     * @param GeneratedNames $generated see getGeneratedNames()
     * @psalm-pure
     */
    public static function normalizeMessage(string $message, array $generated): string
    {
        $message = self::normalizeGeneratedNames($message, $generated);

        $message = preg_replace(array_keys(self::VALUES), self::VALUES, $message) ?? $message;

        // the value of a condition may hold a line break: it is gone here
        return explode("\n", $message, 2)[0];
    }

    /**
     * What the names Psalm gives the closures and anonymous classes of these files start with: they continue with
     * the position of what they name
     *
     * @param array<string> $file_paths
     * @return GeneratedNames
     * @psalm-pure
     */
    public static function getGeneratedNames(array $file_paths): array
    {
        $anonymous_classes = [];
        $closures = [];
        foreach ($file_paths as $file_path) {
            // <file, with _ for every other character>_<line>_<offset>, in the case a message may give it
            $anonymous_classes[strtolower((string) preg_replace('/[^A-Za-z0-9]/', '_', $file_path))] = true;
            // <lowercase file>:<line>:<offset>:-:closure
            $closures[strtolower($file_path)] = true;
        }

        return [$anonymous_classes, array_keys($closures)];
    }

    /**
     * The value without the positions and counters in the names Psalm generates: closures and anonymous classes of
     * the files, the variables that hold the subject of a switch or an item of array_filter(), type variables
     *
     * @param GeneratedNames $generated
     * @psalm-pure
     */
    public static function normalizeGeneratedNames(string $value, array $generated): string
    {
        [$anonymous_classes, $closures] = $generated;

        if ($anonymous_classes && preg_match('/_\d+_\d+/', $value)) {
            $value = preg_replace_callback(
                '/(?<![A-Za-z0-9_])([A-Za-z0-9_]+)_\d+_\d+(?![A-Za-z0-9_])/',
                static function (array $match) use ($anonymous_classes): string {
                    $name = $match[1] ?? '';

                    return isset($anonymous_classes[strtolower($name)]) ? $name . '_#_#' : ($match[0] ?? '');
                },
                $value,
            ) ?? $value;
        }

        if (str_contains($value, ':-:closure')) {
            foreach ($closures as $closure) {
                if (str_contains($value, $closure)) {
                    $value = preg_replace(
                        '/' . preg_quote($closure, '/') . ':\d+:\d+:-:closure/',
                        $closure . ':#:#:-:closure',
                        $value,
                    ) ?? $value;
                }
            }
        }

        // $__tmp_switch__172, $__fake_205_array_var__, `_1
        return preg_replace('~(\$__(?:tmp|fake)_\w*?|`_)\d+~', '$1#', $value) ?? $value;
    }

    /**
     * @param IssueArray $issue
     * @param GeneratedNames $generated
     * @psalm-pure
     */
    private static function getIdentity(array $issue, array $generated): string
    {
        return str_replace('\\', '/', $issue['file_name'])
            . "\0" . $issue['type']
            . "\0" . self::normalizeMessage($issue['message'], $generated);
    }

    /**
     * The offset with the overlay of an offset without it, null inside the edited part. A file that is not
     * overlaid keeps its offsets.
     *
     * @param array{int, int, int}|null $window see getEditWindow()
     * @psalm-pure
     */
    private static function mapOffset(int $offset, ?array $window): ?int
    {
        if ($window === null) {
            return $offset;
        }

        [$prefix, $suffix_start, $shift] = $window;

        if ($offset < $prefix) {
            return $offset;
        }

        if ($offset >= $suffix_start) {
            return $offset + $shift;
        }

        return null;
    }

    /**
     * The edited part is everything between the common prefix and the common suffix
     *
     * @return array{int, int, int} the length of the common prefix, the offset of the common suffix without the
     *      overlay, and how far the overlay shifts the suffix
     * @psalm-pure
     */
    private static function getEditWindow(string $old, string $new): array
    {
        $old_length = strlen($old);
        $new_length = strlen($new);
        $max = min($old_length, $new_length);

        $prefix = strspn(substr($old, 0, $max) ^ substr($new, 0, $max), "\0");
        $tail = $max - $prefix;
        $suffix = $tail > 0
            ? strspn(strrev(substr($old, $old_length - $tail)) ^ strrev(substr($new, $new_length - $tail)), "\0")
            : 0;

        return [$prefix, $old_length - $suffix, $new_length - $old_length];
    }
}
