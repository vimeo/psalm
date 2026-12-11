<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Json\Json;
use Psalm\Report;

use function array_map;
use function array_values;

/**
 * @psalm-external-mutation-free
 * @api
 */
final class JsonReport extends Report
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function create(): string
    {
        $options = $this->pretty ? Json::PRETTY : Json::DEFAULT;

        $issues_data = array_map(
            static function (IssueData $issue_data): array {
                $issue_data = (array) $issue_data;
                unset(
                    $issue_data['dupe_key'],
                    $issue_data['group_key'],
                    $issue_data['is_fixable'],
                    $issue_data['headline'],
                    $issue_data['headline_outline'],
                );
                return $issue_data;
            },
            $this->issues_data,
        );

        return Json::encode(array_values($issues_data), $options) . "\n";
    }
}
