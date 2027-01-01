<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use Psalm\Codebase;
use Psalm\Issue\CodeIssue;

/**
 * @psalm-immutable
 * @api
 */
final readonly class BeforeAddIssueEvent
{
    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private CodeIssue $issue,
        private bool $fixable,
        private Codebase $codebase,
    ) {
    }

    public function getIssue(): CodeIssue
    {
        return $this->issue;
    }

    public function isFixable(): bool
    {
        return $this->fixable;
    }

    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }
}
