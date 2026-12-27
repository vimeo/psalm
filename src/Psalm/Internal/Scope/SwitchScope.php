<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use PhpParser;
use Psalm\Context;
use Psalm\Internal\Clause;
use Psalm\Node\Stmt\VirtualIf;
use Psalm\Type\Union;

use function array_intersect_key;
use function array_merge_recursive;

/**
 * @internal
 */
final class SwitchScope
{
    /**
     * @var array<string, Union>|null
     */
    public ?array $new_vars_in_scope = null;

    /**
     * Offsets some cases reaching the end know to be set and others not (e.g. by `isset()`): the type of the
     * array tells as much
     *
     * @var array<string, true>
     */
    public array $unknown_offsets = [];

    /**
     * @var array<string, bool>
     */
    public array $new_vars_possibly_in_scope = [];

    /**
     * The types of the variables some cases define, possibly undefined after the switch
     *
     * @var array<string, Union>
     */
    public array $partial_new_vars = [];

    /**
     * @var array<string, Union>|null
     */
    public ?array $redefined_vars = null;

    /**
     * @var array<string, Union>
     */
    public array $possibly_redefined_vars = [];

    /**
     * The last type added to each of $possibly_redefined_vars, where adding it changed nothing: the cases that leave
     * a variable alone all add the type it had before the switch
     *
     * @var array<string, Union>
     */
    public array $settled_types = [];

    /**
     * The statements of the cases that fall through to the case being analysed, under the conditions they run in
     */
    public ?VirtualIf $fall_through_if = null;

    public ?PhpParser\Node\Expr $leftover_case_equality_expr = null;

    /**
     * The literal labels of the cases that fall through to the case being analysed, by type id
     *
     * @var array<string, true>
     */
    public array $fall_through_labels = [];

    /**
     * @var list<Clause>
     */
    public array $negated_clauses = [];

    /**
     * The negations of the earlier labels that only test the switch variable, one per label, by their assertion.
     * They are kept out of $negated_clauses: a case applies each to the type of the variable once, and only adds the
     * ones that simplify one of its clauses to them
     *
     * @var array<string, Clause>
     */
    public array $switch_var_negations = [];

    /**
     * The variables and references before the switch, narrowed by the first $narrowed_switch_var_negation_count
     * of $switch_var_negations
     *
     * @var array{array<string, Union>, array<string, string>}|null
     */
    public ?array $narrowed_by_switch_var_negations = null;

    public int $narrowed_switch_var_negation_count = 0;

    /**
     * The negations of the conditions of cases that fall through: they hold where a later condition is compared, but
     * not in the body it shares with them
     *
     * @var list<Clause>
     */
    public array $fall_through_negated_clauses = [];

    /**
     * Variables assigned in earlier case conditions, which have already run before later conditions, default,
     * or exiting the switch when no case matches
     *
     * @var array<string, Union>
     */
    public array $cond_vars_in_scope = [];

    /**
     * The types, where the condition of the last case analysed is false, of the variables it may assign. They only
     * narrow $cond_vars_in_scope for what runs next, as the statements of the case run where the condition is true
     *
     * @var array<string, Union>
     */
    public array $cond_types_where_false = [];

    /**
     * @var array<string, bool>
     */
    public array $cond_vars_possibly_in_scope = [];

    /**
     * @var array<string, int>
     */
    public array $cond_assigned_var_ids = [];

    /**
     * The variables that the analysis of the case conditions changed, those written out of sight included: through a
     * reference, or a global by a call
     *
     * @var array<string, true>
     */
    public array $vars_changed_by_conditions = [];

    /**
     * Whether a case condition reads a variable once a condition changed it: what it says of the others may then relate
     * them to the value the variable had before
     */
    public bool $has_condition_reading_a_changed_var = false;

    /**
     * The offsets and properties known before the switch that a way out of a case to the code after it forgot (e.g.
     * a case assigned the variable they are keyed by)
     *
     * @var array<string, true>
     */
    public array $forgotten_vars = [];

    /**
     * The offsets of nullable arrays read on every way out of the cases so far, null before there is one
     *
     * @var array<string, true>|null
     */
    public ?array $null_array_offsets_read = null;

    /**
     * The assignments leaving a variable mixed on a way out of a case to the code after the switch
     *
     * @var array<string, list<int>>
     */
    public array $mixed_assignment_offsets = [];

    /**
     * The references released on every way out of the cases so far, those to the loops around the switch included,
     * null before there is one
     *
     * @var array<string, array{string, string}>|null
     */
    public ?array $released_references = null;

    /**
     * @param Context $entry_context what the next case starts from: the context before the switch, without what the
     *     conditions analysed so far made stale
     * @psalm-mutation-free
     */
    public function __construct(public readonly Context $entry_context)
    {
    }

    /**
     * @param array<string, true> $null_array_offsets_read
     * @param array<string, list<int>> $mixed_assignment_offsets
     * @psalm-external-mutation-free
     */
    public function addWayOut(array $null_array_offsets_read, array $mixed_assignment_offsets): void
    {
        $this->mixed_assignment_offsets = array_merge_recursive(
            $this->mixed_assignment_offsets,
            $mixed_assignment_offsets,
        );
        $this->null_array_offsets_read = $this->null_array_offsets_read === null
            ? $null_array_offsets_read
            : array_intersect_key($this->null_array_offsets_read, $null_array_offsets_read);
    }

    /**
     * @param array<string, array{string, string}> $released_references
     * @psalm-external-mutation-free
     */
    public function keepReleasedReferences(array $released_references): void
    {
        $this->released_references = $this->released_references === null
            ? $released_references
            : array_intersect_key($this->released_references, $released_references);
    }
}
