<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Internal\Analyzer\DataFlowNodeData;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Report;
use Spatie\ArrayToXml\ArrayToXml;

use function array_map;
use function get_object_vars;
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
                    static function (IssueData $issue_data): array {
                        $issue_data = get_object_vars($issue_data);
                        unset(
                            $issue_data['dupe_key'],
                            $issue_data['group_key'],
                            $issue_data['is_fixable'],
                            $issue_data['headline'],
                            $issue_data['headline_outline'],
                        );

                        if (null !== $issue_data['taint_trace']) {
                            $issue_data['taint_trace'] = array_map(
                                static fn($trace): array => (array) $trace,
                                $issue_data['taint_trace'],
                            );
                        }

                        // replace null values, as XML serializers tend to have problems with them
                        $issue_data['taint_trace'] ??= '';

                        $issue_data['is_security'] = $issue_data['is_security'] ? 'true' : 'false';

                        $issue_data['cwe_ids'] = implode(',', $issue_data['cwe_ids']);

                        if (null !== $issue_data['other_references']) {
                            $issue_data['other_references'] = array_map(
                                static fn(DataFlowNodeData $reference): array => (array) $reference,
                                $issue_data['other_references'],
                            );
                        }

                        // replace null values, as XML serializers tend to have problems with them
                        $issue_data['other_references'] ??= '';

                        return $issue_data;
                    },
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
