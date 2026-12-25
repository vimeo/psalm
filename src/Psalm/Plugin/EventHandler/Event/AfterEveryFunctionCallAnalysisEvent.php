<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use PhpParser\Node\Expr\FuncCall;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\StatementsSource;

/**
 * @psalm-immutable
 * @api
 */
final readonly class AfterEveryFunctionCallAnalysisEvent
{
    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private FuncCall $expr,
        private string $function_id,
        private Context $context,
        private StatementsSource $statements_source,
        private Codebase $codebase,
    ) {
    }

    public function getExpr(): FuncCall
    {
        return $this->expr;
    }

    public function getFunctionId(): string
    {
        return $this->function_id;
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
