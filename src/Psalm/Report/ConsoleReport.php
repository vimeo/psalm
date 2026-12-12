<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Internal\Report\ConsoleIssueFormatter;
use Psalm\Report;

use function fwrite;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class ConsoleReport extends Report
{
    use ConsoleIssueFormatter;

    #[Override]
    public function create(): string
    {
        $output = '';
        foreach ($this->issues_data as $issue_data) {
            $output .= $this->formatIssue($issue_data) . "\n" . "\n";
        }

        return $output;
    }

    /**
     * One issue at a time: the report of a large project takes tens of MB as one string
     *
     * @param resource $stream
     * @psalm-capabilities read-props|io
     */
    #[Override]
    public function write($stream): void
    {
        foreach ($this->issues_data as $issue_data) {
            fwrite($stream, $this->formatIssue($issue_data) . "\n" . "\n");
        }
    }
}
