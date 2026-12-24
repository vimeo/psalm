<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\StatementsSource;

/**
 * @psalm-immutable
 * @api
 */
final readonly class AddRemoveTaintsEvent
{
    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private ArrayItem|Expr $expr,
        private Context $context,
        private StatementsSource $statements_source,
        private Codebase $codebase,
    ) {
    }

    public function getExpr(): ArrayItem|Expr
    {
        return $this->expr;
    }

    public function getContext(): Context
    {
        return $this->context;
    }

    public function getStatementsSource(): StatementsSource
    {
        return $this->statements_source;
    }

    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }
}
