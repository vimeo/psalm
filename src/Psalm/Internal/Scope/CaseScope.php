<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Type;
use Psalm\Type\Union;

use function array_intersect_key;
use function array_merge_recursive;
use function max;

/**
 * @internal
 */
final class CaseScope
{
    /**
     * @var array<string, Union>|null
     */
    public ?array $break_vars = null;

    /**
     * The references where a break leaves the switch: one that a break rebound is not bound as before after it
     *
     * @var list<array<string, string>>
     */
    public array $references_in_scope_at_breaks = [];

    /**
     * The offsets of nullable arrays read on every `break` out of the switch in the case, null before there is one
     *
     * @var array<string, true>|null
     */
    public ?array $null_array_offsets_read_at_breaks = null;

    /**
     * The references released on every `break` out of the switch in the case, null before there is one
     *
     * @var array<string, array{string, string}>|null
     */
    public ?array $released_references_at_breaks = null;

    /**
     * @var array<string, bool>
     */
    public array $vars_possibly_in_scope_at_breaks = [];

    /**
     * The assignments leaving a variable mixed at a `break` out of the switch in the case
     *
     * @var array<string, list<int>>
     */
    public array $mixed_assignment_offsets_at_breaks = [];

    /**
     * The latest stamps (see Context::$parent_remove_vars) of the variables changed before a `break` out of the switch
     *
     * @var array<string, int>
     */
    public array $parent_remove_vars_at_breaks = [];

    /**
     * Whether the case reaches a nested switch every case of which leaves it, so that only its breaks leave the switch
     */
    public bool $has_nested_switch_leaving_it = false;

    /**
     * @psalm-external-mutation-free
     */
    public function addBreak(Context $context): void
    {
        $this->break_vars = LoopScope::addVarsAtJump($this->break_vars, $context->vars_in_scope);
        $this->references_in_scope_at_breaks[] = $context->references_in_scope;
        $this->vars_possibly_in_scope_at_breaks += $context->vars_possibly_in_scope;
        $this->mixed_assignment_offsets_at_breaks = array_merge_recursive(
            $this->mixed_assignment_offsets_at_breaks,
            StatementsAnalyzer::getMixedAssignmentOffsets($context),
        );

        foreach ($context->parent_remove_vars as $var_id => $stamp) {
            $this->parent_remove_vars_at_breaks[$var_id] = max(
                $stamp,
                $this->parent_remove_vars_at_breaks[$var_id] ?? 0,
            );
        }
        $this->null_array_offsets_read_at_breaks = $this->null_array_offsets_read_at_breaks === null
            ? $context->null_array_offsets_read
            : array_intersect_key($this->null_array_offsets_read_at_breaks, $context->null_array_offsets_read);
        // the finally may bind them back
        $released_references = $context->finally_scope === $this->finally_scope
            ? $context->released_references
            : [];
        $this->released_references_at_breaks = $this->released_references_at_breaks === null
            ? $released_references
            : array_intersect_key($this->released_references_at_breaks, $released_references);
    }

    /**
     * Gives the breaks recorded in a try what its finally, which runs before they leave the switch, assigns
     */
    public function applyFinallyToBreaks(Context $finally_context, Codebase $codebase): void
    {
        if ($this->break_vars === null) {
            return;
        }

        $assigned_var_ids = $finally_context->assigned_var_ids + $finally_context->possibly_assigned_var_ids;

        foreach ($assigned_var_ids as $var_id => $_) {
            $type = $finally_context->vars_in_scope[$var_id] ?? null;

            if ($type === null) {
                continue;
            }

            $this->vars_possibly_in_scope_at_breaks[$var_id] = true;

            if (isset($finally_context->assigned_var_ids[$var_id])) {
                $this->break_vars[$var_id] = $type;
            } elseif (isset($this->break_vars[$var_id])) {
                $this->break_vars[$var_id] = Type::combineUnionTypes($this->break_vars[$var_id], $type, $codebase);
            } else {
                $this->break_vars[$var_id] = $type->setPossiblyUndefined(true);
            }
        }
    }

    /**
     * @param array<string, Union>|null $break_vars what the breaks recorded before the ones held now have
     * @psalm-external-mutation-free
     */
    public function addEarlierBreakVars(?array $break_vars): void
    {
        if ($break_vars !== null) {
            $this->break_vars = $this->break_vars === null
                ? $break_vars
                : LoopScope::addVarsAtJump($break_vars, $this->break_vars);
        }
    }

    /**
     * @param ?FinallyScope $finally_scope the finally the whole switch is in
     * @param ?CaseScope $outer_case_scope the case of the enclosing switch, which `break 2` or more can leave
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly ?FinallyScope $finally_scope,
        public readonly ?CaseScope $outer_case_scope,
    ) {
    }
}
