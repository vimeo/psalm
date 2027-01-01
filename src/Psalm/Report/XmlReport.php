<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Internal\Analyzer\DataFlowNodeData;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Report;
use Spatie\ArrayToXml\ArrayToXml;

use function array_map;
use function array_replace;
use function implode;

/**
 * @api
 */
final class XmlReport extends Report
{
    #[Override]
    public function create(): string
    {
        $xml = ArrayToXml::convert(
            [
                'item' => array_map(
                    // XML serializers tend to have problems with null and boolean values
                    static fn(IssueData $issue_data): array => array_replace($issue_data->toReportArray(), [
                        'taint_trace' => $issue_data->taint_trace === null ? '' : array_map(
                            static fn(DataFlowNodeData|array $trace): array => (array) $trace,
                            $issue_data->taint_trace,
                        ),
                        'other_references' => $issue_data->other_references === null ? '' : array_map(
                            static fn(DataFlowNodeData $reference): array => (array) $reference,
                            $issue_data->other_references,
                        ),
                        'is_security' => $issue_data->is_security ? 'true' : 'false',
                        'cwe_ids' => implode(',', $issue_data->cwe_ids),
                    ]),
                    $this->issues_data,
                ),
            ],
            'report',
            true,
            'UTF-8',
            '1.0',
            ['preserveWhiteSpace' => false, 'formatOutput' => true],
        );

        return $xml;
    }
}
