<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Clause;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Storage\Assertion;
use Psalm\Type\Union;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_values;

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
     * Array items a branch reaching the end assigns, directly or through what holds them or part of them
     *
     * @var array<string, true>
     */
    public array $new_vars_with_assignments = [];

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
     * The variables the conditions of the elseifs assigned that nothing defined before the if, nor its condition: each
     * branch from there on has all that its paths give them
     *
     * @var array<string, true>
     */
    public array $vars_defined_by_elseif_conds = [];

    /**
     * The variables the conditions of the elseifs changed without assigning them (a property a call writes, an
     * argument that may be passed by reference): the else starts with the type the condition left
     *
     * @var array<string, true>
     */
    public array $vars_changed_by_elseif_conds = [];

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
     * @var list<Clause>
     */
    public array $negated_clauses = [];

    /**
     * The hashes of the clauses from before the condition that name a variable it assigns
     *
     * @var array<string, true>
     */
    public array $clause_hashes_staled_by_condition = [];

    /**
     * The last clauses the negated clauses were added to, and the simplified result
     *
     * @var array{list<Clause>, list<Clause>}|null
     */
    private ?array $clauses_with_negated_clauses = null;

    /**
     * The negated types reconciled into the context after the condition, before the if is analysed: those types, the
     * variables, references, inside_loop and check_variables of that context, then the reconciled variables,
     * references and changed var ids
     *
     * @var array{
     *     array<string, list<array<int, Assertion>>>,
     *     array<string, Union>,
     *     array<string, string>,
     *     bool,
     *     bool,
     *     array<string, Union>,
     *     array<string, string>,
     *     array<string, bool>,
     * }|null
     */
    public ?array $negated_types_reconciliation = null;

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
     * The references released in every branch so far, null before there is one. Those of a branch that breaks,
     * continues or may be caught count too: the context after the if keeps what it binds for where it goes on
     *
     * @var array<string, array{string, string}>|null
     */
    public ?array $released_references = null;

    /**
     * The contexts of the branches that reach the end of the if
     *
     * @var list<Context>
     */
    public array $end_contexts = [];

    /**
     * The asserted offsets of mixed arrays that branches kept (see IfAnalyzer::forgetWhatDependsOnReconciledVars()),
     * with the types they kept by the object id of the branch's context: past the if, one a branch reaching the end
     * kept is only known where every branch reaching the end still has it
     *
     * @var array<string, array<int, Union>>
     */
    public array $kept_offsets_of_mixed_arrays = [];

    /**
     * The clauses with the negated clauses, simplified: the condition and the else of an if usually ask it of the
     * same clauses
     *
     * @param list<Clause> $clauses
     * @return list<Clause>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addNegatedClauses(array $clauses): array
    {
        $input = [...$clauses, ...$this->negated_clauses];

        if ($this->clauses_with_negated_clauses === null || $this->clauses_with_negated_clauses[0] !== $input) {
            $this->clauses_with_negated_clauses = [$input, Algebra::simplifyCNF($input)];
        }

        return $this->clauses_with_negated_clauses[1];
    }

    /**
     * What the clauses from before the condition said of a variable it assigned is about the value it had before;
     * the clauses the condition made about the new value stay
     *
     * @param list<Clause> $clauses
     * @return list<Clause>
     * @psalm-capabilities read-props
     */
    public function withoutClausesStaledByTheCondition(array $clauses): array
    {
        if ($this->clause_hashes_staled_by_condition === []) {
            return $clauses;
        }

        $stale_hashes = $this->clause_hashes_staled_by_condition;

        return array_values(array_filter(
            $clauses,
            static fn(Clause $clause): bool => !isset($stale_hashes[$clause->hash]),
        ));
    }

    /**
     * What a branch possibly defines is possibly defined after the if when the branch reaches its end, and after the
     * loop when it leaves for there
     */
    public function recordVarsPossiblyInScope(
        Context $branch_context,
        Context $outer_context,
        bool $has_leaving_statements,
    ): void {
        $vars_possibly_in_scope = array_diff_key(
            $branch_context->vars_possibly_in_scope,
            $outer_context->vars_possibly_in_scope,
        );

        if (!$has_leaving_statements) {
            $this->new_vars_possibly_in_scope += $vars_possibly_in_scope;
        } elseif ($branch_context->loop_scope) {
            $branch_context->loop_scope->vars_possibly_in_scope += $vars_possibly_in_scope;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addBranchReachingTheEnd(Context $branch_context): void
    {
        $this->end_contexts[] = $branch_context;
        $this->null_array_offsets_read = $this->null_array_offsets_read === null
            ? $branch_context->null_array_offsets_read
            : array_intersect_key($this->null_array_offsets_read, $branch_context->null_array_offsets_read);
        $this->keepReferencesReleasedIn($branch_context);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function keepReferencesReleasedIn(Context $branch_context): void
    {
        $this->released_references = $this->released_references === null
            ? $branch_context->released_references
            : array_intersect_key($this->released_references, $branch_context->released_references);
    }
}
