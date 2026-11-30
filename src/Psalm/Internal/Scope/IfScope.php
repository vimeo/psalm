<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Context;
use Psalm\Internal\Clause;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Storage\Assertion;
use Psalm\Type\Union;

use function array_intersect_key;

/**
 * @internal
 */
final class IfScope
{
    /**
     * @var array<string, Union>|null
     */
    public ?array $new_vars = null;

    /**
     * Offsets some branches reaching the end know to be set and others not (e.g. by `isset()`): the type of the
     * array tells as much
     *
     * @var array<string, true>
     */
    public array $unknown_offsets = [];

    /**
     * Variables a branch rebinds: their constraints are merged by mergeConstraintsOfReferencesReboundIn(), not by the
     * merge of the constraints the branches add
     *
     * @var array<string, true>
     */
    public array $references_rebound_in_blocks = [];

    /**
     * Types of the variables some branches define but not all, combined over the branches that define them
     *
     * @var array<string, Union>
     */
    public array $partial_new_vars = [];

    /**
     * Variables a branch reaching the end possibly defines without a type (e.g. in a loop left by a break, or in a
     * catch): the type the other branches give them is not all of it. Each maps to its assignments in those branches
     *
     * @var array<string, array<string, DataFlowNode>>
     */
    public array $untyped_new_vars = [];

    /**
     * @var array<string, bool>
     */
    public array $new_vars_possibly_in_scope = [];

    /**
     * @var array<string, Union>|null
     */
    public ?array $redefined_vars = null;

    /**
     * The redefined variables a branch gave only another data flow, not another type (e.g. the negation of an
     * `isset()` removing an offset from the taints of an array)
     *
     * @var array<string, true>
     */
    public array $data_flow_only_redefined_vars = [];

    /**
     * @var array<string, int>|null
     */
    public ?array $assigned_var_ids = null;

    /**
     * @var array<string, bool>
     */
    public array $possibly_assigned_var_ids = [];

    /**
     * The variables the conditions of the elseifs assigned, which the else runs after
     *
     * @var array<string, int>
     */
    public array $elseif_cond_assigned_var_ids = [];

    /**
     * @var array<string, Union>
     */
    public array $possibly_redefined_vars = [];

    /**
     * @var array<string, bool>
     */
    public array $updated_vars = [];

    /**
     * @var array<string, list<array<int, Assertion>>>
     */
    public array $negated_types = [];

    /**
     * Of the negated types, by offset, those the negation of the condition itself asserts, not the clauses that
     * held before it
     *
     * @var array<string, array<int, array<int, Assertion>>>
     */
    public array $active_negated_types = [];

    /**
     * @var array<string, bool>
     */
    public array $if_cond_changed_var_ids = [];

    /**
     * @var array<string, string>|null
     */
    public ?array $negatable_if_types = null;

    /**
     * @var list<Clause>
     */
    public array $negated_clauses = [];

    /**
     * These are the set of clauses that could be applied after the `if`
     * statement, if the `if` statement contains branches with leaving statements,
     * and the else leaves too
     *
     * @var list<Clause>
     */
    public array $reasonable_clauses = [];

    /**
     * @var string[]
     */
    public array $if_actions = [];

    /**
     * @var string[]
     */
    public array $final_actions = [];

    /**
     * The classes known to exist at the end of each block of the if and its elseifs that falls through: when the
     * else leaves, the code after the if is only reached through those blocks
     *
     * @var list<array<lowercase-string, true>>
     */
    public array $phantom_classes_of_blocks = [];

    /**
     * Whether there is no else and the conditions matched every value of a variable
     */
    public bool $implicit_else_is_impossible = false;

    public ?Context $post_leaving_if_context = null;

    /**
     * The offsets of nullable arrays read on every branch that reaches the end of the if so far, null before one does
     *
     * @var array<string, true>|null
     */
    public ?array $null_array_offsets_read = null;

    /**
     * The contexts of the branches that reach the end of the if
     *
     * @var list<Context>
     */
    public array $end_contexts = [];

    /**
     * @psalm-external-mutation-free
     */
    public function addBranchReachingTheEnd(Context $branch_context): void
    {
        $this->end_contexts[] = $branch_context;
        $this->null_array_offsets_read = $this->null_array_offsets_read === null
            ? $branch_context->null_array_offsets_read
            : array_intersect_key($this->null_array_offsets_read, $branch_context->null_array_offsets_read);
    }
}
