<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Internal\Json\Json;
use Psalm\Report;

use function array_column;
use function array_count_values;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class JsonSummaryReport extends Report
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function create(): string
    {
        $options = $this->pretty ? Json::PRETTY : Json::DEFAULT;

        return Json::encode([
            'issue_counts' => array_count_values(array_column($this->issues_data, 'type')),
            'mixed_expression_count' => $this->mixed_expression_count,
            'total_expression_count' => $this->total_expression_count,
        ], $options) . "\n";
    }
}
