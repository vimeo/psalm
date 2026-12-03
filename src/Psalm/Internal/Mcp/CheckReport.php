<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use JsonException;

use function array_filter;
use function array_slice;
use function array_values;
use function arsort;
use function basename;
use function count;
use function dirname;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_int;
use function is_string;
use function json_decode;
use function mkdir;
use function preg_match;
use function rtrim;
use function strlen;
use function sys_get_temp_dir;
use function usort;

use const JSON_THROW_ON_ERROR;

/**
 * The answer of psalm_check: what Psalm printed, or if that is too long for an agent's context, the counts and the
 * most important issues, with the path of the JSON report that has all of them
 *
 * @internal
 */
final class CheckReport
{
    /** Below the 50,000 characters from which Claude Code puts a result in a file */
    public const MAX_LENGTH = 40_000;

    private const MAX_COUNTS = 20;

    /**
     * Whether the path is one that psalm-mcp gives to a report
     */
    public static function isReportPath(string $report_path): bool
    {
        $directory = dirname($report_path);

        return dirname($directory) === sys_get_temp_dir()
            && preg_match('/^psalm-mcp-[0-9a-f]{16}$/D', basename($directory)) === 1
            && preg_match('/^check-\d+\.json$/D', basename($report_path)) === 1;
    }

    /**
     * Creates the directory of a report, which only this user can read
     */
    public static function createDirectory(string $report_path): void
    {
        $dir = dirname($report_path);

        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new ToolError('Could not create ' . $dir);
        }
    }

    /**
     * @param string $output what Psalm printed
     * @param string $json the same issues, as `psalm --report=report.json` writes them
     * @param list<string> $types only these issue types, all of them if empty
     * @psalm-pure
     */
    public static function create(string $output, string $json, array $types, string $report_path): string
    {
        if ($types === [] && strlen($output) <= self::MAX_LENGTH) {
            return $output;
        }

        $issues = self::getIssues($json);

        if ($types !== []) {
            $issues = array_values(array_filter(
                $issues,
                static fn(array $issue): bool => in_array($issue['type'], $types, true),
            ));
        }

        usort($issues, static fn(array $a, array $b): int =>
            [$a['rank'], $a['file'], $a['line']] <=> [$b['rank'], $b['file'], $b['line']]);

        $total = count($issues);
        $header = self::countIssues($total) . ($types === [] ? '' : ' of type ' . implode(', ', $types)) . "\n";

        $footer = 'All the issues, with their taint traces: ' . $report_path;

        if ($total === 0) {
            return $header . $footer;
        }

        $by_type = [];
        $by_file = [];
        foreach ($issues as $issue) {
            $by_type[$issue['type']] = ($by_type[$issue['type']] ?? 0) + 1;
            $by_file[$issue['file']] = ($by_file[$issue['file']] ?? 0) + 1;
        }

        $header .= 'By type: ' . self::formatCounts($by_type) . "\n" . 'By file: ' . self::formatCounts($by_file)
            . "\n\n";

        $shown = '';
        $shown_count = 0;
        foreach ($issues as $issue) {
            if (strlen($header) + strlen($shown) + strlen($issue['text']) > self::MAX_LENGTH) {
                break;
            }
            $shown .= $issue['text'] . "\n\n";
            $shown_count++;
        }

        return $header . $shown . ($shown_count < $total
            ? 'Showing ' . $shown_count . ' of ' . $total . ': ' . self::countIssues($total - $shown_count)
                . ' NOT shown. Call psalm_check with `types` or narrower `paths` to see others.' . "\n"
            : '')
            . $footer;
    }

    /**
     * The INFO issues of a report, 0 if it is invalid
     *
     * @param string $json the issues, as `psalm --report=report.json` writes them
     * @psalm-pure
     */
    public static function countInfo(string $json): int
    {
        /** @var mixed $report */
        $report = json_decode($json, true);
        $count = 0;

        /** @var mixed $issue */
        foreach (is_array($report) ? $report : [] as $issue) {
            if (is_array($issue) && ($issue['severity'] ?? null) === 'info') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return list<array{rank: int, type: string, file: string, line: int, text: string}>
     * @psalm-pure
     */
    private static function getIssues(string $json): array
    {
        try {
            /** @var mixed $report */
            $report = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ToolError('Psalm wrote an invalid report: ' . $e->getMessage());
        }

        $issues = [];

        /** @var mixed $issue */
        foreach (is_array($report) ? $report : [] as $issue) {
            if (!is_array($issue)) {
                continue;
            }

            $severity = self::string($issue, 'severity');
            $type = self::string($issue, 'type');
            $file = self::string($issue, 'file_name');
            $line = self::int($issue, 'line_from');
            $is_security = ($issue['is_security'] ?? false) === true;
            $snippet = rtrim(self::string($issue, 'snippet'));

            $issues[] = [
                'rank' => $severity === 'info' ? 2 : ($is_security ? 0 : 1),
                'type' => $type,
                'file' => $file,
                'line' => $line,
                'text' => ($severity === 'info' ? 'INFO' : ($is_security ? 'SECURITY' : 'ERROR')) . ': ' . $type . ' - '
                    . $file . ':' . $line . ':' . self::int($issue, 'column_from') . ' - '
                    . self::string($issue, 'message') . ($snippet === '' ? '' : "\n" . $snippet),
            ];
        }

        return $issues;
    }

    /**
     * @param array<array-key, mixed> $issue
     * @psalm-pure
     */
    private static function string(array $issue, string $key): string
    {
        return isset($issue[$key]) && is_string($issue[$key]) ? $issue[$key] : '';
    }

    /**
     * @param array<array-key, mixed> $issue
     * @psalm-pure
     */
    private static function int(array $issue, string $key): int
    {
        return isset($issue[$key]) && is_int($issue[$key]) ? $issue[$key] : 0;
    }

    /**
     * @param array<array-key, int> $counts
     * @psalm-pure
     */
    private static function formatCounts(array $counts): string
    {
        arsort($counts);

        $output = [];
        foreach (array_slice($counts, 0, self::MAX_COUNTS, true) as $name => $count) {
            $output[] = $name . ' ' . $count;
        }

        $others = count($counts) - count($output);

        return implode(', ', $output) . ($others > 0 ? ', and ' . $others . ' more' : '');
    }

    /** @psalm-pure */
    private static function countIssues(int $count): string
    {
        return $count . ' issue' . ($count === 1 ? '' : 's');
    }
}
