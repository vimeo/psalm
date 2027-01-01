<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Context;
use Psalm\Storage\Assertion;
use Psalm\Type;
use Psalm\Type\Union;

use function array_intersect_key;
use function max;
use function str_contains;
use function str_ends_with;

/**
 * @internal
 * @psalm-type KnownFirstPass = array{
 *     types_left: array<string, Union>,
 *     forgotten_var_ids: array<string, true>,
 *     changed_var_ids: array<string, true>,
 *     list_key_bound_lists: array<string, true>,
 *     references_in_scope: array<string, string>,
 *     references_to_external_scope: array<string, bool>,
 *     mixed_var_ids: list<string>,
 * } what a pass over the body of a loop left in the variables it changed, the variables it forgot or unset, those
 *   whose clauses no longer hold (see Context::$parent_remove_vars), the lists it took keys from, the references it
 *   started and ended with, and the variables it changed that were mixed before the loop
 */
final class LoopScope
{
    /**
     * Set on the loop that the calls of a closure capturing variables by reference are analysed as, to the ids of
     * those variables (array<string, true>): a call that returns or throws ends an iteration, and the next call
     * starts from there
     */
    public const CLOSURE_CALLS_ATTRIBUTE = 'psalmClosureCalls';

    public int $iteration_count = 0;

    /**
     * Whether the iterations are the calls of a closure (see CLOSURE_CALLS_ATTRIBUTE)
     */
    public bool $iterations_are_closure_calls = false;

    /**
     * Whether there is only one iteration (`do { ... } while (false)`)
     */
    public bool $runs_once = false;

    /**
     * The variables the closure whose calls are the iterations captures by reference
     *
     * @var array<string, true>
     */
    public array $closure_by_ref_var_ids = [];

    /**
     * Where the code that runs before every run of the statements of the loop starts
     */
    public ?int $body_start = null;

    /**
     * The variables a foreach assigns before each iteration
     *
     * @var array<string, true>
     */
    public array $iteration_var_ids = [];

    /**
     * The array and key variable of a foreach, with the stamps for losing array keys and changing the variable.
     *
     * @var array{string, string, int|null, int|null}|null
     */
    public ?array $iterated_array_key = null;

    /**
     * The latest stamps (see Context::$parent_remove_vars) of the variables changed before a `break` or `continue`
     *
     * @var array<string, int>
     */
    public array $parent_remove_vars_at_jumps = [];

    /**
     * What the condition being false says of the variables, when the loop has no break
     *
     * @var array<string, list<list<Assertion>>>
     */
    public array $exit_truths = [];

    /**
     * The variables evaluating the condition writes, with what they hold once it is evaluated
     *
     * @var array<string, Union>
     */
    public array $condition_written_vars = [];

    /**
     * The variables evaluating the condition always writes, whichever way it is left
     *
     * @var array<string, true>
     */
    public array $condition_always_written_var_ids = [];

    /**
     * The variables evaluating the condition changes or forgets
     *
     * @var array<string, true>
     */
    public array $vars_changed_by_condition = [];

    /**
     * The variables the loop (and the loops around it) may assign, written to, or pass to a call, as the root of
     * what is changed: `$a` for `$a['x']++` and `$a->p = 1`
     *
     * @var array<string, bool>
     */
    public array $assigned_root_var_ids = [];

    /**
     * The variables the loop (and the loops around it) assigns or defines a value to, not counting unset() or calls it
     * gives them to
     *
     * @var array<string, true>
     */
    public array $written_root_var_ids = [];

    /**
     * The variables assigned, in the pass being analysed, a value that the loop doesn't change, with the type they
     * were given: a variable still holding it has the value of that assignment, not one of an earlier iteration
     *
     * @var array<string, Union>
     */
    public array $pass_assigned_types = [];

    /**
     * @var array<string, Union>
     */
    public array $possibly_redefined_loop_vars = [];

    /**
     * What the variables the loop defines, which weren't defined before it, hold where an iteration continues
     *
     * @var array<string, Union>
     */
    public array $possibly_defined_loop_vars = [];

    /**
     * @var array<string, Union>
     */
    public array $possibly_redefined_loop_parent_vars = [];

    /**
     * The references where a break or the end of a pass over the body leaves the loop: one rebound there is not bound
     * as before after the loop
     *
     * @var list<array<string, string>>
     */
    public array $references_in_scope_at_exits = [];

    /**
     * The references at every `continue` and end of a pass over the body, which the next iteration starts with
     *
     * @var list<array<string, string>>
     */
    public array $references_in_scope_at_iteration_ends = [];

    /**
     * @var array<string, Union>
     */
    public array $possibly_defined_loop_parent_vars = [];

    /**
     * Offsets some breaks know to be set and others not (e.g. by `isset()`): the type of the array tells as much
     *
     * @var array<string, true>
     */
    public array $unknown_offsets = [];

    /**
     * What the variables hold where the latest pass over the body breaks out of the loop, null before a break.
     * A variable missing at one of the breaks is possibly undefined.
     *
     * @var array<string, Union>|null
     */
    public ?array $vars_at_breaks = null;

    /**
     * What the variables hold where a `break 2`, a `continue 2` or more passes through the loop to one around it. It
     * says nothing of the code after this loop, but a foreach by reference has written it to the item
     *
     * @var array<string, Union>|null
     */
    public ?array $vars_at_passing_jumps = null;

    /**
     * The properties and offsets known before the loop that a break out of it no longer knows (their object or array
     * was assigned): they aren't known after the loop either
     *
     * @var array<string, true>
     */
    public array $forgotten_at_breaks = [];

    /**
     * Whether a break leaves a `try` of the loop body that has a `finally`, which changes the variables after the break
     */
    public bool $breaks_through_finally = false;

    /**
     * What the variables hold where the latest pass over the body continues, null before a continue.
     * A variable missing at one of the continues is possibly undefined.
     *
     * @var array<string, Union>|null
     */
    public ?array $vars_at_continues = null;

    /**
     * Whether a continue leaves a `try` of the loop body that has a `finally`
     */
    public bool $continues_through_finally = false;

    /**
     * The number of break statements seen in the first iteration
     */
    private int $break_count = 0;

    /**
     * @var array<string, bool>
     */
    public array $vars_possibly_in_scope = [];

    /**
     * @var array<string, bool|int>
     */
    public array $protected_var_ids = [];

    /**
     * @var string[]
     */
    public array $final_actions = [];

    /**
     * The offsets of nullable arrays read on every `break` and `continue` path so far, null before there is one
     *
     * @var array<string, true>|null
     */
    public ?array $null_array_offsets_read_at_jumps = null;

    /**
     * The references released at every `break`, `continue` and end of the body so far, null before there is one
     *
     * @var array<string, array{string, string}>|null
     */
    public ?array $released_references = null;

    /**
     * Kept by the outermost loop while it is analysed: what the variables each inner loop (by the id of its first
     * node) defines held where its last pass started, and the ones only possibly defined there
     *
     * @var array<int, array{array<string, Union>, array<string, true>}>
     */
    public array $inner_loop_start_vars = [];

    /**
     * Kept by the outermost loop while it is analysed, by the id of the first node of each inner loop: what a pass
     * over its body leaves. The next analysis of the loop starts from there.
     *
     * @var array<int, KnownFirstPass|null>
     */
    public array $inner_loop_first_passes = [];

    /**
     * Whether what is analysed is the draft of the body: the first pass over a body with loops, always followed by
     * another one starting with the types it leaves. The loops in it are analysed once: the next pass finds what
     * their other iterations change. A function analysed from there is not in the draft, as what its analysis finds
     * may be remembered.
     */
    public bool $is_draft;

    /**
     * Whether a break or continue ran where an `extract()` or an include may have defined variables, which the code
     * after the loop may read
     */
    public bool $jumps_skip_variable_checks = false;

    /**
     * @psalm-external-mutation-free
     */
    private function addJump(Context $context): void
    {
        $this->jumps_skip_variable_checks = $this->jumps_skip_variable_checks || !$context->check_variables;
        $this->vars_possibly_in_scope += $context->vars_possibly_in_scope;
        $this->null_array_offsets_read_at_jumps = $this->null_array_offsets_read_at_jumps === null
            ? $context->null_array_offsets_read
            : array_intersect_key($this->null_array_offsets_read_at_jumps, $context->null_array_offsets_read);
        $this->keepReleasedReferences(
            // the finally may bind them back
            $context->finally_scope === $this->loop_parent_context->finally_scope ? $context->released_references : [],
        );
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addReferencesAtPassEnd(Context $context): void
    {
        $this->keepReleasedReferences($context->released_references);
        $this->references_in_scope_at_exits[] = $context->references_in_scope;
        $this->references_in_scope_at_iteration_ends[] = $context->references_in_scope;
    }

    /**
     * @param array<string, array{string, string}> $released_references
     * @psalm-external-mutation-free
     */
    private function keepReleasedReferences(array $released_references): void
    {
        $this->released_references = $this->released_references === null
            ? $released_references
            : array_intersect_key($this->released_references, $released_references);
    }

    /**
     * A `break` that lands after this loop: one that only passes through it (`break 2`) is not recorded here
     *
     * @psalm-external-mutation-free
     */
    public function addBreak(Context $context): void
    {
        $this->addJump($context);
        $this->references_in_scope_at_exits[] = $context->references_in_scope;

        if ($context->finally_scope !== $this->loop_parent_context->finally_scope) {
            $this->breaks_through_finally = true;
        }

        $this->addParentRemoveVarsAtJump($context);
        $this->vars_at_breaks = self::addVarsAtJump($this->vars_at_breaks, $context->vars_in_scope);

        foreach ($this->loop_parent_context->vars_in_scope as $var_id => $_) {
            if (!isset($context->vars_in_scope[$var_id])
                && (str_contains($var_id, '->') || str_contains($var_id, '['))
            ) {
                $this->forgotten_at_breaks[$var_id] = true;
            }
        }

        foreach ($context->getRedefinedVars($this->loop_parent_context->vars_in_scope) as $var_id => $type) {
            $this->possibly_redefined_loop_parent_vars[$var_id] = Type::combineUnionTypes(
                $type,
                $this->possibly_redefined_loop_parent_vars[$var_id] ?? null,
            );
        }

        if ($this->iteration_count === 0) {
            $this->addVarsDefinedAtBreak($context);
            ++$this->break_count;
        }
    }

    /**
     * @param int $loops_left how many loops the jump leaves before the one it targets, from this one outwards
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addPassingJump(Context $context, int $loops_left): void
    {
        for ($scope = $this; $scope && $loops_left > 0; --$loops_left) {
            $scope->vars_at_passing_jumps = self::addVarsAtJump($scope->vars_at_passing_jumps, $context->vars_in_scope);
            $scope = $scope->loop_parent_context->loop_scope;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function addVarsDefinedAtBreak(Context $context): void
    {
        // a variable a break out of the loop leaves undefined is only possibly defined after the loop
        foreach ($this->possibly_defined_loop_parent_vars as $var_id => $type) {
            if (!isset($context->vars_in_scope[$var_id])) {
                $this->possibly_defined_loop_parent_vars[$var_id] = $type->setPossiblyUndefined(true);

                if (str_ends_with($var_id, ']')) {
                    $this->unknown_offsets[$var_id] = true;
                }
            }
        }

        foreach ($context->vars_in_scope as $var_id => $type) {
            // an enclosing loop's variable is possibly undefined where its next iteration starts, but
            // defined after this loop if every way out of it defines it (see LoopAnalyzer::setLoopVars)
            if (!$this->isPossiblyUndefinedBeforeLoop($var_id)) {
                continue;
            }

            $previous_type = $this->possibly_defined_loop_parent_vars[$var_id] ?? null;
            $is_missing_at_earlier_breaks = $previous_type === null && $this->break_count > 0;

            if (str_ends_with($var_id, ']')
                && ($is_missing_at_earlier_breaks
                    || ($previous_type && $previous_type->possibly_undefined !== $type->possibly_undefined))
            ) {
                $this->unknown_offsets[$var_id] = true;
            }

            $this->possibly_defined_loop_parent_vars[$var_id] = Type::combineUnionTypes(
                $is_missing_at_earlier_breaks ? $type->setPossiblyUndefined(true) : $type,
                $previous_type,
            );
        }
    }

    /**
     * What a finally that a `continue` to this loop runs assigns, which the next iteration may start with
     *
     * @param array<string, Union> $types
     * @psalm-capabilities read-props|write-this-props
     */
    public function addTypesAssignedAfterContinue(array $types): void
    {
        foreach ($types as $var_id => $type) {
            if ($this->isPossiblyUndefinedBeforeLoop($var_id)) {
                $this->possibly_defined_loop_vars[$var_id] = Type::combineUnionTypes(
                    $type,
                    $this->possibly_defined_loop_vars[$var_id] ?? null,
                );
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    private function isPossiblyUndefinedBeforeLoop(string $var_id): bool
    {
        $type = $this->loop_parent_context->vars_in_scope[$var_id] ?? null;

        return $type === null || $type->possibly_undefined;
    }

    /**
     * What a variable holds where the loop is left by a break, when every break leaves it defined and none runs
     * a finally on its way out
     *
     * @psalm-mutation-free
     */
    public function getTypeAtBreaks(string $var_id): ?Union
    {
        $type = $this->vars_at_breaks[$var_id] ?? null;

        return $type === null || $this->breaks_through_finally || $type->isNever() || $type->possibly_undefined
            ? null
            : $type;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addContinue(Context $context): void
    {
        $this->addJump($context);
        $this->references_in_scope_at_iteration_ends[] = $context->references_in_scope;

        if ($context->finally_scope !== $this->loop_parent_context->finally_scope) {
            $this->continues_through_finally = true;
        }

        $this->addParentRemoveVarsAtJump($context);
        $this->vars_at_continues = self::addVarsAtJump($this->vars_at_continues, $context->vars_in_scope);

        foreach ($context->getRedefinedVars($this->loop_parent_context->vars_in_scope) as $var_id => $type) {
            $this->possibly_redefined_loop_vars[$var_id] = Type::combineUnionTypes(
                $type,
                $this->possibly_redefined_loop_vars[$var_id] ?? null,
            );
        }

        // what the next iteration may start with in the variables the loop defines (see LoopAnalyzer)
        foreach ($context->vars_in_scope as $var_id => $type) {
            if ($this->isPossiblyUndefinedBeforeLoop($var_id)) {
                $this->possibly_defined_loop_vars[$var_id] = Type::combineUnionTypes(
                    $type,
                    $this->possibly_defined_loop_vars[$var_id] ?? null,
                );
            }
        }
    }

    /**
     * The continues that lead to the next iteration, as Context::releaseKeysReleasedOn() takes them
     *
     * @return list<array{array<string, int>, array<string, Union>}>
     * @psalm-mutation-free
     */
    public function getPathsToNextIteration(): array
    {
        return $this->vars_at_continues === null
            ? []
            : [[$this->parent_remove_vars_at_jumps, $this->vars_at_continues]];
    }

    /**
     * The jumps and the end of the body that lead out of the loop, as Context::releaseKeysReleasedOn() takes them
     *
     * @return list<array{array<string, int>, array<string, Union>}>
     * @psalm-mutation-free
     */
    public function getPathsOut(Context $continue_context): array
    {
        $paths = $this->getPathsToNextIteration();
        $paths[] = [$continue_context->parent_remove_vars, $continue_context->vars_in_scope];

        if ($this->vars_at_breaks !== null) {
            $paths[] = [$this->parent_remove_vars_at_jumps, $this->vars_at_breaks];
        }

        return $paths;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function addParentRemoveVarsAtJump(Context $context): void
    {
        foreach ($context->parent_remove_vars as $var_id => $stamp) {
            $this->parent_remove_vars_at_jumps[$var_id] = max(
                $stamp,
                $this->parent_remove_vars_at_jumps[$var_id] ?? 0,
            );
        }
    }

    /**
     * What the variables hold at one of the jumps: one missing at a jump is possibly undefined
     *
     * @param array<string, Union>|null $vars_at_jumps null before the first jump
     * @param array<string, Union> $vars_in_scope
     * @return array<string, Union>
     * @psalm-external-mutation-free
     */
    public static function addVarsAtJump(?array $vars_at_jumps, array $vars_in_scope): array
    {
        if ($vars_at_jumps === null) {
            return $vars_in_scope;
        }

        // the variables of a context may be PHP references to each other: a new array is not written through them
        $merged_vars = [];

        foreach ($vars_at_jumps as $var_id => $type) {
            $merged_vars[$var_id] = isset($vars_in_scope[$var_id])
                ? Type::combineUnionTypes($type, $vars_in_scope[$var_id])
                : $type->setPossiblyUndefined(true);
        }

        foreach ($vars_in_scope as $var_id => $type) {
            $merged_vars[$var_id] ??= $type->setPossiblyUndefined(true);
        }

        return $merged_vars;
    }

    /**
     * @psalm-mutation-free
     */
    public function __construct(public Context $loop_context, public Context $loop_parent_context)
    {
        $this->is_draft = $loop_parent_context->loop_scope->is_draft ?? false;
    }
}
