<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use JsonException;

use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * The answer of psalm_trace: the steps of each taint issue, from the source to the sink
 *
 * @internal
 * @psalm-pure
 */
final class TaintReport
{
    /**
     * @param string $json the issues, as `psalm --report=report.json` writes them
     * @param string|null $file_path only the issues in this file
     * @param int|null $line only the issues on this line
     * @param list<string> $types only these issue types, all of them if empty
     * @psalm-pure
     */
    public static function create(string $json, ?string $file_path, ?int $line, array $types): string
    {
        try {
            /** @var mixed $report */
            $report = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ToolError('Psalm wrote an invalid report: ' . $e->getMessage(), 0, $e);
        }

        $output = '';
        $shown = 0;
        $total = 0;

        /** @var mixed $issue */
        foreach (is_array($report) ? $report : [] as $issue) {
            if (!is_array($issue)
                || !isset($issue['taint_trace'])
                || !is_array($issue['taint_trace'])
                || ($file_path !== null && ($issue['file_path'] ?? null) !== $file_path)
                || ($line !== null && ($issue['line_from'] ?? null) !== $line)
                || ($types !== [] && !in_array($issue['type'] ?? null, $types, true))
            ) {
                continue;
            }

            $total++;
            $text = self::format($issue, $issue['taint_trace']);

            if ($output === '' || strlen($output) + strlen($text) <= CheckReport::MAX_LENGTH) {
                $output .= $text . "\n";
                $shown++;
            }
        }

        if ($total === 0) {
            return 'No taint issue found there.';
        }

        return $output . ($shown < $total
            ? "\nShowing $shown of $total taint issues: give `file`, `line` or `types` to see others."
            : "\n" . $total . ' taint issue' . ($total === 1 ? '.' : 's.'));
    }

    /**
     * @param array<array-key, mixed> $issue
     * @param array<array-key, mixed> $trace
     * @psalm-pure
     */
    private static function format(array $issue, array $trace): string
    {
        $output = self::string($issue, 'type') . ' - ' . self::formatLocation($issue) . ' - '
            . self::string($issue, 'message') . "\n";
        $number = 0;

        /** @var mixed $step */
        foreach ($trace as $step) {
            if (!is_array($step)) {
                continue;
            }

            $number++;
            $location = self::formatLocation($step);
            $snippet = trim(self::string($step, 'snippet'));
            $output .= '  ' . $number . '. ' . self::string($step, 'label')
                . ($location === '' ? '' : ' at ' . $location)
                . ($snippet === '' ? '' : "\n     " . $snippet) . "\n";
        }

        return $output;
    }

    /**
     * @param array<array-key, mixed> $data
     * @psalm-pure
     */
    private static function formatLocation(array $data): string
    {
        $file = self::string($data, 'file_name');

        return $file === ''
            ? ''
            : $file . ':' . self::int($data, 'line_from') . ':' . self::int($data, 'column_from');
    }

    /**
     * @param array<array-key, mixed> $data
     * @psalm-pure
     */
    private static function string(array $data, string $key): string
    {
        return isset($data[$key]) && is_string($data[$key]) ? $data[$key] : '';
    }

    /**
     * @param array<array-key, mixed> $data
     * @psalm-pure
     */
    private static function int(array $data, string $key): int
    {
        return isset($data[$key]) && is_int($data[$key]) ? $data[$key] : 0;
    }
}
