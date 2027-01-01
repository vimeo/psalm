<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Config;
use Psalm\Internal\Json\Json;
use Psalm\Report;

use function max;

/**
 * JSON report format suitable for import into SonarQube or SonarCloud as
 * generic (external) issue data via `sonar.externalIssuesReportPaths`.
 *
 * https://docs.sonarqube.org/latest/analysis/generic-issue/
 *
 * @psalm-external-mutation-free
 * @api
 */
final class SonarqubeReport extends Report
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function create(): string
    {
        $report = ['issues' => []];

        foreach ($this->issues_data as $issue_data) {
            $primary_location = [
                'message' => self::getSingleLineMessageWithCwe($issue_data),
                'filePath' => $issue_data->file_name,
            ];

            // an UnusedBaselineEntry has no line, and SonarQube stops reading the report at a line 0
            if ($issue_data->line_from > 0) {
                $primary_location['textRange'] = [
                    'startLine' => $issue_data->line_from,
                    'endLine' => $issue_data->line_to,
                    // Columns in external issue reports are indexed from 0
                    'startColumn' => max(0, $issue_data->column_from - 1),
                    'endColumn' => max(0, $issue_data->column_to - 1),
                ];
            }

            $report['issues'][] = [
                'engineId' => 'Psalm',
                'ruleId' => $issue_data->type,
                'primaryLocation' => $primary_location,
                'type' => 'CODE_SMELL',
                'severity' => $issue_data->severity === Config::REPORT_ERROR ? 'CRITICAL' : 'MINOR',
            ];
        }

        $options = $this->pretty ? Json::PRETTY : Json::DEFAULT;

        return Json::encode($report, $options) . "\n";
    }
}
