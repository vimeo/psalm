<?php

declare(strict_types=1);

namespace Psalm\Report;

use Override;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Json\Json;
use Psalm\Report;

use function implode;
use function iterator_to_array;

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
        return implode('', iterator_to_array($this->createParts(), false));
    }

    /**
     * One issue at a time: the report of a large project takes tens of MB as one string
     *
     * @return iterable<string>
     * @psalm-mutation-free
     */
    #[Override]
    public function createParts(): iterable
    {
        $options = $this->pretty ? Json::PRETTY : Json::DEFAULT;
        $separator = '[';

        foreach ($this->issues_data as $issue_data) {
            yield $separator . Json::encodeListItem(self::toArray($issue_data), $options);
            $separator = ',';
        }

        yield ($separator === '[' ? '[]' : Json::endList($options)) . "\n";
    }

    /**
     * @return array<array-key, mixed>
     * @internal overlay analysis reports issues in this shape too
     * @psalm-pure
     */
    public static function toArray(IssueData $issue_data): array
    {
        $issue_data = (array) $issue_data;
        unset(
            $issue_data['dupe_key'],
            $issue_data['group_key'],
            $issue_data['is_fixable'],
            $issue_data['headline'],
            $issue_data['headline_outline'],
        );

        return $issue_data;
    }
}
