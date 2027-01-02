<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Config;

use function array_search;
use function array_splice;
use function count;
use function htmlspecialchars;
use function htmlspecialchars_decode;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

use const ENT_DISALLOWED;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

/**
 * How a baseline covers issues, one at a time: whatever an issue takes from the baseline is not there for the next
 *
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class BaselineMatcher
{
    /**
     * The types that were reported as another one before they existed: a baseline written then still covers them
     */
    public const FORMER_TYPES = [
        'PossiblyInvalidReturnStatement' => 'InvalidReturnStatement',
        'PossiblyInvalidReturnType' => 'InvalidReturnType',
    ];

    /**
     * Whether the baseline covers an issue of a type the configuration lets a baseline suppress; the entry it
     * takes is used up
     *
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $issue_baseline
     * @param string $file_name relative to the project root, with either separator
     * @psalm-capabilities read-props|write-refs
     */
    public static function consume(
        Config $config,
        array &$issue_baseline,
        string $file_name,
        string $type,
        string $selected_text,
    ): bool {
        if (!$config->isBaselinable($type)) {
            return false;
        }

        return self::consumeEntry($issue_baseline, $file_name, $type, $selected_text)
            || (isset(self::FORMER_TYPES[$type])
                && self::consume($config, $issue_baseline, $file_name, self::FORMER_TYPES[$type], $selected_text));
    }

    /**
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $issue_baseline
     * @psalm-capabilities read-props|write-refs
     */
    private static function consumeEntry(
        array &$issue_baseline,
        string $file_name,
        string $type,
        string $selected_text,
    ): bool {
        $file = str_replace('\\', '/', $file_name);

        if (!isset($issue_baseline[$file][$type]) || $issue_baseline[$file][$type]['o'] <= 0) {
            return false;
        }

        if ($issue_baseline[$file][$type]['o'] === count($issue_baseline[$file][$type]['s'])) {
            $position = array_search(
                self::normalizeSelectedText(trim($selected_text)),
                $issue_baseline[$file][$type]['s'],
                true,
            );

            if ($position === false) {
                return false;
            }

            array_splice($issue_baseline[$file][$type]['s'], $position, 1);
            $issue_baseline[$file][$type]['o']--;

            return true;
        }

        $issue_baseline[$file][$type]['s'] = [];
        $issue_baseline[$file][$type]['o']--;

        return true;
    }

    /**
     * The selected text of an issue as the baseline holds it: characters XML 1.0 forbids, even inside a CDATA
     * section, and invalid UTF-8 become U+FFFD, and CRLF and lone CR line endings become LF. The text written to the
     * baseline and the text of an issue are compared in this form.
     *
     * @psalm-pure
     */
    public static function normalizeSelectedText(string $selected_text): string
    {
        return htmlspecialchars_decode(
            htmlspecialchars(
                str_replace(["\r\n", "\r"], "\n", $selected_text),
                ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED,
            ),
            ENT_XML1 | ENT_QUOTES,
        );
    }

    /**
     * The entries of a baseline for the files a run of some files and directories checks
     *
     * @template TFileEntries
     * @param array<string, TFileEntries> $issue_baseline
     * @param list<string> $paths absolute
     * @return array<string, TFileEntries>
     * @psalm-pure
     */
    public static function getEntriesOfPaths(array $issue_baseline, string $base_dir, array $paths): array
    {
        // the baseline names its files relative to the base directory, with forward slashes
        $base_dir = rtrim(str_replace('\\', '/', $base_dir), '/') . '/';
        $entries = [];

        foreach ($paths as $path) {
            $path = rtrim(str_replace('\\', '/', $path), '/') . '/';

            if (!str_starts_with($path, $base_dir)) {
                continue;
            }

            $relative_path = substr($path, strlen($base_dir));

            foreach ($issue_baseline as $file_name => $file_entries) {
                // a file, or a directory and the files under it
                if ($relative_path === '' || str_starts_with($file_name . '/', $relative_path)) {
                    $entries[$file_name] = $file_entries;
                }
            }
        }

        return $entries;
    }
}
