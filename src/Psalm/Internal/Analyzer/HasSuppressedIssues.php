<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Override;

use function array_combine;
use function array_diff_key;

/**
 * The issues suppressed in a file or a function-like, for the statements analysed in it
 *
 * @psalm-mutable
 * @internal
 */
trait HasSuppressedIssues
{
    /**
     * @var array<string>
     */
    protected array $suppressed_issues = [];

    /**
     * @psalm-mutation-free
     * @return array<string>
     */
    #[Override]
    public function getSuppressedIssues(): array
    {
        return $this->suppressed_issues;
    }

    /**
     * @param array<array-key, string> $new_issues
     * @psalm-external-mutation-free
     */
    #[Override]
    public function addSuppressedIssues(array $new_issues): void
    {
        if (isset($new_issues[0])) {
            $new_issues = array_combine($new_issues, $new_issues);
        }

        $this->suppressed_issues = $new_issues + $this->suppressed_issues;
    }

    /**
     * @param array<array-key, string> $new_issues
     * @psalm-external-mutation-free
     */
    #[Override]
    public function removeSuppressedIssues(array $new_issues): void
    {
        if (isset($new_issues[0])) {
            $new_issues = array_combine($new_issues, $new_issues);
        }

        $this->suppressed_issues = array_diff_key($this->suppressed_issues, $new_issues);
    }
}
