<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Json\Json;
use Psalm\Report;

use function array_map;
use function array_values;
use function hash;

/**
 * CodeClimate format
 * This is the format used by Gitlab for CodeQuality
 *
 * @see https://docs.gitlab.com/ee/user/project/merge_requests/code_quality.html
 * @see https://github.com/codeclimate/platform/blob/master/spec/analyzers/SPEC.md#data-types
 * @author Olivier Doucet <webmaster@ajeux.com>
 * @psalm-external-mutation-free
 * @api
 */
final class CodeClimateReport extends Report
{
    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function create(): string
    {
        $options = $this->pretty ? Json::PRETTY : Json::DEFAULT;

        $issues_data = array_map(
            $this->mapToNewStructure(...),
            $this->issues_data,
        );

        return Json::encode(array_values($issues_data), $options) . "\n";
    }

    /**
     * convert our own severity to CodeClimate format
     * Values can be : info, minor, major, critical, or blocker
     *
     * @psalm-pure
     */
    private function convertSeverity(string $input): string
    {
        if (Config::REPORT_INFO === $input) {
            return 'info';
        }
        if (Config::REPORT_ERROR === $input) {
            return 'critical';
        }
        if (Config::REPORT_SUPPRESS === $input) {
            return 'minor';
        }

        // unknown cases ? fallback
        return 'critical';
    }

    /**
     * calculate a unique fingerprint for a given issue, without the lines that explain a type mismatch: they change
     * with the wording of a reason, not with the issue
     *
     * @psalm-mutation-free
     */
    private function calculateFingerprint(IssueData $issue): string
    {
        $message = $issue->headline ?? $issue->message;

        return hash('xxh3', $issue->type.$message.$issue->file_name.$issue->from.$issue->to);
    }

    /**
     * map fields to new structure.
     * Expected fields:
     * - type
     * - check_name
     * - description*
     * - content
     * - categories[]
     * - severity
     * - fingerprint*
     * - location.path*
     * - location.lines.begin*
     *
     * Fields with * are the one used by Gitlab for Code Quality
     *
     * @psalm-mutation-free
     */
    private function mapToNewStructure(IssueData $issue): array
    {
        $message = self::getMessageWithCwe($issue);
        // the description is one line: the whole message, the lines that explain a type mismatch included, is the body
        $description = self::getOneLineMessageWithCwe($issue);

        return [
            'type' => 'issue',
            'check_name' => $issue->type,
            'description' => $description,
            ...($description !== $message ? ['content' => ['body' => $message]] : []),
            'categories' => [$issue->type],
            'severity' => $this->convertSeverity($issue->severity),
            'fingerprint' => $this->calculateFingerprint($issue),
            'location' => [
                'path' => $issue->file_name,
                'lines' => [
                    'begin' => $issue->line_from,
                    'end' => $issue->line_to,
                ],
            ],
        ];
    }
}
