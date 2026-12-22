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
use function preg_replace;
use function preg_replace_callback;
use function str_replace;
use function strlen;
use function strrev;
use function strrpos;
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
 * @psalm-type GeneratedNames = array<string, true>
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

    /**
     * 'it\'s' and "a\n". Double quotes without an escape hold a name, and 'App\Foo' is no literal: that would have its
     * backslash escaped.
     */
    private const LITERAL = '(?<literal>\'[^\'\\\\]*+(?:\\\\[\'\\\\][^\'\\\\]*+)*+\''
        . '|"[^"\\\\]*+(?:\\\\(?:[nrtvf"\\\\]|[0-7]{3})[^"\\\\]*+)++")';

    /** What stands for the values in a compared message, by pattern, in the order they are applied */
    private const VALUES = [
        // the keys of these messages, which they quote as they are: only the words around them tell where they end
        '~(?<=using offset value of |^Key )\'.*?\'(?=, expecting |(?: already exists on array)?\z)~s' => "'#'",
        '~ offset(?: value of \'#\')?, expecting \K\'.*\'\z~s' => "'#'",
        // two quoted types with nothing between them but a comma: the words tell the second one, too
        '~(?(DEFINE)' . self::LITERAL . ')'
            . ' expects (?:string|\'(?:(?<![\w$\\\\>}\])*\x80-\xff])(?&literal)(?!\w|\'(?!, \'))|[^\'"\n])*+\')\K, '
            . '(?=\'[^\n]*\' provided with a __toString method)~' => ', inferred type ',
        // a constant or a static variable: the message quotes neither type, after words others have before a quoted one
        '~^([^\s\'"$:]++::[^\s\'"$:]++(?= with declared)|\$[^\s\'"]++ of)(?: with declared)? type (.*?)'
            . ' cannot be assigned type ~' => '$1 $2 ',
        // The quote of the message after a literal goes with it. 'App\\Foo'::class is a class, and the string(a) is the
        // one of a condition.
        // A quote after the words Psalm's messages put before a quoted type is one of the message. Any other starts a
        // literal, so a message that quotes a type after other words, as one of a plugin may, loses that type too.
        // No message may print a type without quotes after these words.
        '~(?(DEFINE)' . self::LITERAL . ')'
            . '(?:(?:inferred|declared|expected|offset|nullable|false|null|object|wrong|specific) type'
            . '|(?:declared|inferred|inherited|incorrect|but|to|with) return type|implemented return type for \S++'
            . '|templated classname|array offset|nullable, but|not allow false, but|incorrect, got'
            . '|the function returns|,  ?parent type'
            . '|(?<=\') cannot be assigned type|assigned possibly different type|, should be|annotation(?:, expecting)?'
            . '|inherited method \S++ declares|The type(?= \'[^\n]*\' is more general )'
            . '|expecting(?= \'[^\n]*\' as defined by )'
            . '|expects(?= \'[^\n]*\',  ?(?:parent|inferred) type )) \'(*SKIP)(*F)'
            . '|(?<![\w$\\\\>}\])*\x80-\xff])(?&literal)\'?+(?!\w|::class)'
            . '|(?<!\w)string\([^)]*+\)~s' => "'#'",
        // literals, bounds, offsets, lines and counts, but not the position of an argument
        '~(?<![\w$\\\\#])(?<!rgument )(?<!arameter )-?\d+(?:\.\d+)?(?:E[+-]?\d+)?(?!\w)~' => '#',
        '~(?<![\w$\\\\])(?<!::|->)(?:true|false)(?!\w)~' => 'bool',
        '~(?<![\w\\\\])(\'#\'|float\(#\)|#|bool)(?:\|\1)++(?!\w)~' => '$1',
    ];

    /**
     * The introduced issues, with the severity the baseline leaves them. The baseline is used up by the issues
     * that were there before first, so that only an entry no such issue takes can cover an introduced one.
     *
     * @param list<IssueArray> $base
     * @param list<IssueArray> $overlay
     * @param array<string, array{string, string}> $contents path of an overlaid file => [contents, overlay]
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     * @param Config $config the types it lets the baseline cover
     * @param array<array-key, true> $recorded the issues of the whole project without the overlays, see
     *      ReferenceIndex::getIssueKey()
     * @return list<IssueArray>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getNewIssues(
        array $base,
        array $overlay,
        array $contents,
        array $baseline,
        Config $config,
        array $recorded = [],
    ): array {
        $file_paths = array_keys($contents);
        foreach ([...$base, ...$overlay] as $issue) {
            $file_paths[] = $issue['file_path'];
        }
        $generated = self::getGeneratedNames(array_unique($file_paths));

        $kept = [];
        foreach ($overlay as $issue) {
            if (!isset(self::NEVER_INTRODUCED[$issue['type']])) {
                $kept[] = $issue;
            }
        }
        $overlay = $kept;

        // Both lists are of some files only. An issue that is new among them is not new to the project if a file that
        // is not analysed reports it too: in a trait it uses, a file it includes, or for a call like its own
        $known = [];
        $overlay_by_identity = [];
        foreach ($overlay as $i => $issue) {
            $key = self::getRecordedKey($issue, $contents, $recorded, true);
            if ($key !== null) {
                $known[$key] = true;
            } else {
                $overlay_by_identity[self::getIdentity($issue, $generated)][] = $i;
            }
        }

        $base_by_identity = [];
        foreach ($base as $issue) {
            $key = self::getRecordedKey($issue, $contents, $recorded, false);
            if (!isset(self::NEVER_INTRODUCED[$issue['type']]) && ($key === null || !isset($known[$key]))) {
                $base_by_identity[self::getIdentity($issue, $generated)][] = $issue;
            }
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

            $old = [];
            foreach ($base_occurrences as $issue) {
                $message = self::normalizeGeneratedNames($issue['message'], $generated);
                // null where the edit rewrote the code
                $offset = self::mapOffset($issue['from'], $windows[$issue['file_path']] ?? null);
                $old[] = [$issue['selected_text'], $message, $offset];
            }

            $unmatched = [];
            foreach ($indexes as $i) {
                $message = self::normalizeGeneratedNames($overlay[$i]['message'], $generated);
                $unmatched[$i] = [$overlay[$i]['selected_text'], $message, $overlay[$i]['from']];
            }

            // an occurrence is matched to the old one it has most in common with: its code (4), its message with the
            // literals (2), its place (1)
            for ($common = 7; $old && $common >= 0; $common--) {
                $expected = [];
                foreach ($old as $k => $occurrence) {
                    if ($occurrence[2] !== null || ($common & 1) === 0) {
                        $expected[self::getKey($common, $occurrence)][] = $k;
                    }
                }

                foreach ($unmatched as $i => $occurrence) {
                    $key = self::getKey($common, $occurrence);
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
                unset($issue['group']);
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
     * What the names Psalm gives the anonymous classes of these files start with: they continue with the position of
     * the class
     *
     * @param array<string> $file_paths
     * @return GeneratedNames
     * @psalm-pure
     */
    public static function getGeneratedNames(array $file_paths): array
    {
        $anonymous_classes = [];
        foreach ($file_paths as $file_path) {
            // <file, with _ for every other character>_<line>_<offset>, in the case a message may give it
            $anonymous_classes[strtolower((string) preg_replace('/[^A-Za-z0-9]/', '_', $file_path))] = true;
        }

        return $anonymous_classes;
    }

    /**
     * The value without the positions and counters in the names Psalm generates: anonymous classes of the files,
     * closures, the variables that hold the subject of a switch or an item of array_filter(), type variables
     *
     * @param GeneratedNames $generated
     * @psalm-pure
     */
    public static function normalizeGeneratedNames(string $value, array $generated): string
    {
        if ($generated && preg_match('/_\d+_\d+/', $value)) {
            $value = preg_replace_callback(
                '/(?<![A-Za-z0-9_])([A-Za-z0-9_]+)_\d+_\d+(?![A-Za-z0-9_])/',
                static function (array $match) use ($generated): string {
                    $name = $match[1] ?? '';

                    return isset($generated[strtolower($name)]) ? $name . '_#_#' : ($match[0] ?? '');
                },
                $value,
            ) ?? $value;
        }

        // <file>:12:345:-:closure, and $__tmp_switch__172, $__fake_205_array_var__, `_1
        return preg_replace(
            ['~:\d+:\d+(?=:-:closure)~', '~(\$__(?:tmp|fake)_\w*?|`_)\d+~'],
            [':#:#', '$1#'],
            $value,
        ) ?? $value;
    }

    /**
     * @param IssueArray $issue
     * @param array<string, array{string, string}> $contents
     * @param array<array-key, true> $recorded
     * @return ?string null for an issue the recording did not have, or of an overlaid file, which both passes analyse
     * @psalm-pure
     */
    private static function getRecordedKey(
        array $issue,
        array $contents,
        array $recorded,
        bool $with_overlay,
    ): ?string {
        /** @var ?string $group the place of the declaration, see Pass::analyze() */
        $group = $issue['group'] ?? null;
        if (!$recorded || ($group === null && isset($contents[$issue['file_path']]))) {
            return null;
        }

        $place = $group ?? $issue['file_path'] . ':' . $issue['from'];
        $path_length = (int) strrpos($place, ':');
        $content = $contents[substr($place, 0, $path_length)] ?? null;
        if ($with_overlay && $content !== null) {
            // back to where it was
            $offset = self::mapOffset(
                (int) substr($place, $path_length + 1),
                self::getEditWindow($content[1], $content[0]),
            );
            if ($offset === null) {
                return null;
            }
            $place = substr($place, 0, $path_length + 1) . $offset;
        }

        $key = ReferenceIndex::getIssueKey($issue['type'], $issue['message'], $place);

        return isset($recorded[$key]) ? $key : null;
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
     * @param int $common the parts that count
     * @param array{string, string, ?int} $occurrence code, message and offset
     * @psalm-pure
     */
    private static function getKey(int $common, array $occurrence): string
    {
        return (($common & 4) !== 0 ? $occurrence[0] : '')
            . "\0" . (($common & 2) !== 0 ? $occurrence[1] : '')
            . "\0" . (($common & 1) !== 0 ? (string) $occurrence[2] : '');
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
