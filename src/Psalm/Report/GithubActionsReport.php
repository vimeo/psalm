<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Internal\Analyzer\DataFlowNodeData;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Report;

use function sprintf;
use function strtr;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class GithubActionsReport extends Report
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function create(): string
    {
        $output = '';
        foreach ($this->issues_data as $issue_data) {
            $issue_reference = $issue_data->link ? ' (see ' . $issue_data->link . ')' : '';
            $properties = sprintf(
                'file=%1$s,line=%2$d,col=%3$d,title=%4$s',
                $this->escapeProperty($this->escapeControlCharacters($issue_data->file_name)),
                $this->escapeProperty($issue_data->line_from),
                $this->escapeProperty($issue_data->column_from),
                $this->escapeProperty($issue_data->type),
            );

            $data = $this->escapeData(sprintf(
                '%1$s:%2$d:%3$d: %4$s: %5$s',
                $this->escapeControlCharacters($issue_data->file_name),
                $issue_data->line_from,
                $issue_data->column_from,
                $issue_data->type,
                $this->escapeControlCharacters(self::getMessageWithCwe($issue_data)) . $issue_reference
                    . $this->getTaintTrace($issue_data),
            ));

            $output .= sprintf(
                '::%1$s %2$s::%3$s',
                ($issue_data->severity === IssueData::SEVERITY_ERROR ? 'error' : 'warning'),
                $properties,
                $data,
            ) . "\n";
        }

        return $output;
    }

    /**
     * The path from the taint source to the sink, one step per line, as the console report prints it
     *
     * @psalm-mutation-free
     */
    private function getTaintTrace(IssueData $issue_data): string
    {
        $trace = '';

        foreach ($issue_data->taint_trace ?? [] as $node_data) {
            $trace .= "\n  " . ($node_data instanceof DataFlowNodeData
                ? $this->escapeControlCharacters($node_data->label) . ' - '
                    . $this->escapeControlCharacters($node_data->file_name)
                    . ':' . $node_data->line_from . ':' . $node_data->column_from
                : $this->escapeControlCharacters($node_data['label']) . ' - <no known location>');
        }

        return $trace;
    }

    /**
     * @psalm-pure
     */
    private function escapeData(string $data): string
    {
        return strtr(
            $data,
            [
                '%' => '%25',
                "\r" => '%0D',
                "\n" => '%0A',
            ],
        );
    }

    /**
     * @psalm-pure
     */
    private function escapeProperty(mixed $value): string
    {
        return strtr(
            (string) $value,
            [
                '%' => '%25',
                "\r" => '%0D',
                "\n" => '%0A',
                ':' => '%3A',
                ',' => '%2C',
            ],
        );
    }
}
