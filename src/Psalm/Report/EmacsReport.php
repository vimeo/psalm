<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Report;

use function sprintf;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class EmacsReport extends Report
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function create(): string
    {
        $output = '';
        foreach ($this->issues_data as $issue_data) {
            $output .= sprintf(
                '%s:%s:%s:%s - %s: %s (see %s)',
                $this->escapeControlCharacters($issue_data->file_path),
                $issue_data->line_from,
                $issue_data->column_from,
                ($issue_data->severity === IssueData::SEVERITY_ERROR ? 'error' : 'warning'),
                $issue_data->type,
                $this->escapeControlCharacters(self::getOneLineMessageWithCwe($issue_data)),
                $issue_data->link,
            ) . "\n";
        }

        return $output;
    }
}
