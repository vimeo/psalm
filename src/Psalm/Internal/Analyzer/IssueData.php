<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

use function str_pad;

use const STR_PAD_LEFT;

/**
 * An issue as reports and the plugins of `AfterAnalysisInterface` receive it.
 *
 * @api
 */
final class IssueData
{
    use UnserializeMemoryUsageSuppressionTrait;

    public const SEVERITY_INFO = 'info';
    public const SEVERITY_ERROR = 'error';

    public readonly string $link;

    /**
     * The message without the lines that follow it to explain a type mismatch, when it has them
     *
     * @internal
     */
    public ?string $headline = null;

    /**
     * The headline with the entries of the value's array shape left out, when those lines name each one that fails
     *
     * @internal
     */
    public ?string $headline_outline = null;

    /**
     * Whether only findUnusedCode reports the issue, for a type that is also reported without it
     *
     * @internal
     */
    public bool $only_unused_code = false;

    /**
     * @internal
     * @param self::SEVERITY_* $severity
     * @param ?list<DataFlowNodeData|array{label: string, entry_path_type: string}> $taint_trace
     * @param ?list<DataFlowNodeData> $other_references
     * @param list<positive-int> $cwe_ids
     * @psalm-mutation-free
     */
    public function __construct(
        public string $severity,
        public int $line_from,
        public int $line_to,
        public readonly string $type,
        public readonly string $message,
        public readonly string $file_name,
        public readonly string $file_path,
        public readonly string $snippet,
        public readonly string $selected_text,
        public int $from,
        public int $to,
        public int $snippet_from,
        public int $snippet_to,
        public readonly int $column_from,
        public readonly int $column_to,
        public readonly int $shortcode = 0,
        public int $error_level = -1,
        public ?array $taint_trace = null,
        public ?array $other_references = null,
        public readonly ?string $dupe_key = null,
        ?string $documentation_url = null,
        /** Whether the issue is a {@see \Psalm\Issue\SecurityIssue} */
        public readonly bool $is_security = false,
        /** The issues of one group are reported once, see {@see \Psalm\IssueBuffer::setIssueGroup()} */
        public readonly ?string $group_key = null,
        /** The ids of the CWE weaknesses the issue flags, the most specific first */
        public readonly array $cwe_ids = [],
        /** Whether `--alter` can fix the issue */
        public bool $is_fixable = false,
    ) {
        $this->link = match (true) {
            $documentation_url !== null => $documentation_url,
            $shortcode > 0 => 'https://psalm.dev/' . str_pad((string) $shortcode, 3, "0", STR_PAD_LEFT),
            default => '',
        };
    }

    /**
     * The fields the JSON and XML reports show
     *
     * @internal
     * @return array<array-key, mixed>
     * @psalm-mutation-free
     */
    public function toReportArray(): array
    {
        // get_object_vars() would leave a copy of the properties in memory for each issue
        $fields = (array) $this;
        unset(
            $fields['dupe_key'],
            $fields['group_key'],
            $fields['is_fixable'],
            $fields['headline'],
            $fields['headline_outline'],
            $fields['only_unused_code'],
        );

        return $fields;
    }
}
