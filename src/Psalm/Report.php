<?php

declare(strict_types=1);

namespace Psalm;

use Psalm\Internal\Analyzer\IssueData;
use Psalm\Report\ReportOptions;

use function array_filter;
use function assert;
use function explode;
use function fwrite;
use function htmlspecialchars;
use function implode;
use function ltrim;
use function mb_ord;
use function ord;
use function preg_replace_callback;
use function sprintf;
use function str_replace;
use function strlen;
use function strtoupper;

use const ENT_DISALLOWED;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

/**
 * @psalm-external-mutation-free
 * @api
 */
abstract class Report
{
    final public const TYPE_COMPACT = 'compact';
    final public const TYPE_CONSOLE = 'console';
    final public const TYPE_PYLINT = 'pylint';
    final public const TYPE_JSON = 'json';
    final public const TYPE_JSON_SUMMARY = 'json-summary';
    final public const TYPE_SONARQUBE = 'sonarqube';
    final public const TYPE_EMACS = 'emacs';
    final public const TYPE_XML = 'xml';
    final public const TYPE_JUNIT = 'junit';
    final public const TYPE_CHECKSTYLE = 'checkstyle';
    final public const TYPE_TABLE = 'table';
    final public const TYPE_TEXT = 'text';
    final public const TYPE_GITHUB_ACTIONS = 'github';
    final public const TYPE_PHP_STORM = 'phpstorm';
    final public const TYPE_SARIF = 'sarif';
    final public const TYPE_CODECLIMATE = 'codeclimate';
    final public const TYPE_COUNT = 'count';
    final public const TYPE_BY_ISSUE_LEVEL = 'by-issue-level';

    /**
     * @var array<int, IssueData>
     */
    protected array $issues_data;

    protected bool $use_color;

    protected bool $show_snippet;

    protected bool $show_info;

    protected bool $pretty;

    protected bool $in_ci;

    protected bool $agent_output;

    protected bool $show_suggestions;

    /**
     * @param array<int, IssueData> $issues_data
     * @param array<string, int> $fixable_issue_counts
     * @psalm-mutation-free
     */
    public function __construct(
        array $issues_data,
        protected array $fixable_issue_counts,
        ReportOptions $report_options,
        protected int $mixed_expression_count = 1,
        protected int $total_expression_count = 1,
    ) {
        if (!$report_options->show_info) {
            $this->issues_data = array_filter(
                $issues_data,
                static fn(IssueData $issue_data): bool => $issue_data->severity !== IssueData::SEVERITY_INFO,
            );
        } else {
            $this->issues_data = $issues_data;
        }

        $this->use_color = $report_options->use_color;
        $this->show_snippet = $report_options->show_snippet;
        $this->show_info = $report_options->show_info;
        $this->pretty = $report_options->pretty;
        $this->in_ci = $report_options->in_ci;
        $this->agent_output = $report_options->agent_output;
        $this->show_suggestions = $report_options->show_suggestions;
    }

    /**
     * The severity shown at the start of an issue in human-readable reports:
     * SECURITY for security issues, ERROR for other errors, and INFO otherwise.
     *
     * @psalm-mutation-free
     */
    protected function getSeverityLabel(IssueData $issue_data): string
    {
        if ($issue_data->severity !== IssueData::SEVERITY_ERROR) {
            return strtoupper($issue_data->severity);
        }

        $label = $issue_data->is_security ? 'SECURITY' : 'ERROR';

        return $this->use_color ? "\e[0;31m" . $label . "\e[0m" : $label;
    }

    /**
     * The marker after the issue type of an issue that `--alter` can fix, in the agent output
     *
     * @psalm-mutation-free
     */
    protected function getFixableMarker(IssueData $issue_data): string
    {
        return $this->agent_output && $this->show_suggestions && $issue_data->is_fixable ? ' [*]' : '';
    }

    /**
     * Makes text taken from the analyzed code (or from a plugin) safe to print on a terminal: C0 controls (but LF,
     * TAB and a CR followed by LF), DEL, C1 controls and bidi formatting characters become a visible `\u{NNNN}`, so
     * what a person sees is what a program reads. Use it on what a human-readable report prints, before Psalm adds
     * its own escape sequences.
     *
     * @psalm-pure
     */
    protected function escapeControlCharacters(string $text): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\r(?!\n)|\xC2[\x80-\x9F]|\xD8\x9C'
                . '|\xE2\x80[\x8E\x8F\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/',
            static function (array $match): string {
                $matched = $match[0] ?? '';

                $code_point = strlen($matched) === 1 ? ord($matched) : mb_ord($matched, 'UTF-8');

                // the pattern only matches complete UTF-8 sequences
                assert($code_point !== false);

                return sprintf('\u{%04X}', $code_point);
            },
            $text,
        );
    }

    /**
     * The message of an issue, followed by the CWE weaknesses it flags: `Detected tainted SQL (CWE-89)`
     *
     * @psalm-capabilities read-props
     */
    protected static function getMessageWithCwe(IssueData $issue_data): string
    {
        if (!$issue_data->cwe_ids) {
            return $issue_data->message;
        }

        return $issue_data->message . ' (CWE-' . implode(', CWE-', $issue_data->cwe_ids) . ')';
    }

    /**
     * The message of an issue with its CWE weaknesses on one line, for formats read line by line: each line after
     * the first, indented by two spaces (such as a reason of a type mismatch), follows a `; `
     *
     * @psalm-capabilities read-props
     */
    protected static function getOneLineMessageWithCwe(IssueData $issue_data): string
    {
        return str_replace("\n  ", '; ', self::getMessageWithCwe($issue_data));
    }

    /**
     * The message of an issue with its CWE weaknesses on a single line, for formats that allow no other: each line
     * break, with the spaces and tabs after it, becomes a `; `
     *
     * @psalm-capabilities read-props
     */
    protected static function getSingleLineMessageWithCwe(IssueData $issue_data): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", self::getMessageWithCwe($issue_data)));

        foreach ($lines as $i => $line) {
            if ($i > 0) {
                $lines[$i] = ltrim($line, " \t");
            }
        }

        return implode('; ', $lines);
    }

    /**
     * Characters XML 1.0 forbids, even as character references, and invalid UTF-8 become U+FFFD.
     *
     * @psalm-pure
     */
    protected function xmlEncode(string $data): string
    {
        return htmlspecialchars($data, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }

    abstract public function create(): string;

    /**
     * Writes the report to the stream. A report can write it in parts rather than build it as one string first.
     *
     * @param resource $stream
     * @psalm-capabilities read-props|io
     */
    public function write($stream): void
    {
        fwrite($stream, $this->create());
    }

    /**
     * @return array<string, self::TYPE_*>
     * @psalm-pure
     */
    public static function getMapping(): array
    {
        return [
            'checkstyle.xml' => self::TYPE_CHECKSTYLE,
            'sonarqube.json' => self::TYPE_SONARQUBE,
            'codeclimate.json' => self::TYPE_CODECLIMATE,
            'summary.json' => self::TYPE_JSON_SUMMARY,
            'junit.xml' => self::TYPE_JUNIT,
            '.xml' => self::TYPE_XML,
            '.sarif.json' => self::TYPE_SARIF,
            '.json' => self::TYPE_JSON,
            '.txt' => self::TYPE_TEXT,
            '.emacs' => self::TYPE_EMACS,
            '.pylint' => self::TYPE_PYLINT,
            '.console' => self::TYPE_CONSOLE,
            '.sarif' => self::TYPE_SARIF,
            'count.txt' => self::TYPE_COUNT,
        ];
    }
}
