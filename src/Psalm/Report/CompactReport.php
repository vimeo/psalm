<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Report;

use function strlen;
use function substr;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class CompactReport extends Report
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function create(): string
    {
        $output = '';

        foreach ($this->issues_data as $issue_data) {
            $severity = $this->getSeverityLabel($issue_data);
            $message = self::getOneLineMessageWithCwe($issue_data);

            // the reasons name each key of the provided shape that does not fit: its entries would only repeat them
            if ($issue_data->headline !== null && $issue_data->headline_outline !== null) {
                $message = $issue_data->headline_outline . substr($message, strlen($issue_data->headline));
            }

            $output .= $severity . ' ' . $this->escapeControlCharacters($issue_data->file_name)
                . ':' . $issue_data->line_from . ':' . $issue_data->column_from . ' ' . $issue_data->type
                . $this->getFixableMarker($issue_data) . ': '
                . $this->escapeControlCharacters($message) . "\n";
        }

        return $output;
    }
}
