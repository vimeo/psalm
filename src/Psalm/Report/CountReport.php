<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Report;

use function array_column;
use function array_count_values;
use function asort;
use function ksort;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class CountReport extends Report
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function create(): string
    {
        $issue_type_counts = array_count_values(array_column($this->issues_data, 'type'));
        // by count, then by type: asort() is stable
        ksort($issue_type_counts);
        asort($issue_type_counts);

        $output = '';
        foreach ($issue_type_counts as $issue_type => $count) {
            $output .= "{$issue_type}: {$count}\n";
        }
        return $output;
    }
}
