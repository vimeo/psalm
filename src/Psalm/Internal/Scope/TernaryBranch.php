<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use PhpParser;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Block\BranchWrites;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Node\Stmt\VirtualExpression;
use Psalm\Type\Union;

/**
 * A branch that reaches the end of a ternary
 *
 * @internal
 */
final class TernaryBranch
{
    /** @var list<PhpParser\Node\Expr> none for the omitted branch of `$a ?: $b` */
    public readonly array $nodes;

    public readonly BranchWrites $writes;

    /**
     * @param array<string, Union> $start_vars the variables once the condition is applied
     * @param array<string, int> $start_assigned_var_ids
     * @param array<string, int> $cond_assigned_var_ids the variables the condition assigned
     */
    public function __construct(
        public readonly Context $context,
        ?PhpParser\Node\Expr $expr,
        public readonly array $start_vars,
        public readonly array $start_assigned_var_ids,
        public readonly array $cond_assigned_var_ids,
        StatementsAnalyzer $statements_analyzer,
    ) {
        $this->nodes = $expr ? [$expr] : [];
        $this->writes = new BranchWrites($expr ? [new VirtualExpression($expr)] : [], $statements_analyzer);
    }

    /**
     * Whether the variable still is what the condition made of it at the end of the branch, which may have read it
     *
     * @psalm-capabilities read-props
     */
    public function leavesUntouched(string $var_id): bool
    {
        return isset($this->start_vars[$var_id], $this->context->vars_in_scope[$var_id])
            && ($this->context->assigned_var_ids[$var_id] ?? null)
                === ($this->start_assigned_var_ids[$var_id] ?? null)
            && $this->context->vars_in_scope[$var_id]->equals($this->start_vars[$var_id], true, false);
    }
}
