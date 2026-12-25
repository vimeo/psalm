<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\ReferenceConstraint;
use Psalm\Type;
use Psalm\Type\Union;

use function array_shift;
use function array_unique;
use function array_values;
use function count;
use function strpbrk;

/**
 * The variables of a call with several possible targets (`$a_or_b->m()`, `$a_or_b_class::m()`, the members of an
 * intersection receiver): each target is analysed from the variables the call starts with, so the arguments are
 * evaluated once, and the variables after the call are made of what each target leaves in them
 *
 * The variables are copied with Context::copyVarsInScope(): those bound by reference to each other stay bound, but not
 * to the variables of another target.
 *
 * @internal
 */
final class CallTargetsVars
{
    /** @var list<array<string, Union>> */
    private array $targets_vars = [];

    /**
     * What the first target leaves, for a call no target of which returns: the arguments are evaluated once
     *
     * @var array<string, Union>|null
     */
    private ?array $first_target_vars = null;

    /**
     * What the target that analysed the arguments leaves, for the targets that skip them: the variables the arguments
     * assigned are theirs too
     *
     * @var array<string, Union>|null
     */
    private ?array $arguments_target_vars = null;

    /** @var array<string, ReferenceConstraint>|null */
    private ?array $arguments_target_byref_constraints = null;

    private int $target_count = 0;

    /** @var list<array<string, ReferenceConstraint>> */
    private array $targets_byref_constraints = [];

    /** @var array<string, ReferenceConstraint>|null */
    private ?array $first_target_byref_constraints = null;

    /**
     * @param array<string, Union> $call_vars
     * @param array<string, ReferenceConstraint> $call_byref_constraints
     */
    private function __construct(
        private readonly array $call_vars,
        private readonly array $call_byref_constraints,
        private readonly bool $intersection,
    ) {
    }

    /**
     * @param bool $intersection whether the targets are the members of an intersection, which all run: a variable
     *      then holds what every one of them says of it, instead of what any of them may leave in it
     * @param bool $static whether the targets are static calls, which initialize no property of `$this`
     */
    public static function startCall(
        Context $context,
        int $target_count,
        bool $intersection = false,
        bool $static = false,
    ): ?self {
        // what a constructor's callees initialize is collected from any target, as the callee is analysed once
        if ($target_count < 2 || ($context->collect_initializations && !$static)) {
            return null;
        }

        return new self(
            Context::copyVarsInScope($context->vars_in_scope),
            $context->byref_constraints,
            $intersection,
        );
    }

    /**
     * @param bool $arguments_analyzed whether an earlier target analysed the arguments, which this one skips
     */
    public function startTarget(Context $context, bool $arguments_analyzed = false): void
    {
        if ($this->target_count++ > 0) {
            if ($arguments_analyzed && $this->arguments_target_vars !== null) {
                $context->vars_in_scope = Context::copyVarsInScope($this->arguments_target_vars);
                $context->byref_constraints = $this->arguments_target_byref_constraints
                    ?? $this->call_byref_constraints;

                return;
            }

            $context->vars_in_scope = Context::copyVarsInScope($this->call_vars);
            $context->byref_constraints = $this->call_byref_constraints;
        }
    }

    /**
     * @param bool $returns whether the call of the target can return: what a target that can't leaves doesn't count
     * @param bool $analyzed_arguments whether the target is the one that analysed the arguments
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function endTarget(Context $context, bool $returns = true, bool $analyzed_arguments = false): void
    {
        if ($analyzed_arguments && $this->arguments_target_vars === null) {
            $this->arguments_target_vars = $context->vars_in_scope;
            $this->arguments_target_byref_constraints = $context->byref_constraints;
        }

        // a member of an intersection that leaves the variables as they were says nothing of them
        if ($returns && (!$this->intersection || $context->vars_in_scope !== $this->call_vars)) {
            $this->targets_vars[] = $context->vars_in_scope;
        }

        if ($returns) {
            $this->targets_byref_constraints[] = $context->byref_constraints;
        }

        $this->first_target_vars ??= $context->vars_in_scope;
        $this->first_target_byref_constraints ??= $context->byref_constraints;
    }

    public function endCall(Context $context, Codebase $codebase): void
    {
        if ($this->targets_vars) {
            $context->vars_in_scope = $this->intersection
                ? self::intersect($this->targets_vars, $codebase)
                : self::combine($this->targets_vars, $codebase);
        } elseif (!$this->intersection) {
            $vars = $this->arguments_target_vars ?? $this->first_target_vars;

            if ($vars !== null) {
                $context->vars_in_scope = $vars;
            }
        }

        if ($this->targets_byref_constraints) {
            $context->byref_constraints = self::combineByRefConstraints($this->targets_byref_constraints, $codebase);
        } else {
            $byref_constraints = $this->arguments_target_byref_constraints ?? $this->first_target_byref_constraints;

            if ($byref_constraints !== null) {
                $context->byref_constraints = $byref_constraints;
            }
        }
    }

    /**
     * A variable the targets pass by reference is limited to what any of their constraints allows
     *
     * @param non-empty-list<array<string, ReferenceConstraint>> $targets_constraints
     * @return array<string, ReferenceConstraint>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combineByRefConstraints(array $targets_constraints, Codebase $codebase): array
    {
        $constraints = array_shift($targets_constraints);
        $unconstrained_var_ids = [];

        foreach ($targets_constraints as $target_constraints) {
            foreach ($target_constraints as $var_id => $target_constraint) {
                $constraint = $constraints[$var_id] ?? null;

                if (isset($unconstrained_var_ids[$var_id])) {
                    continue;
                }

                if ($constraint === null) {
                    $constraints[$var_id] = $target_constraint;
                } elseif ($constraint !== $target_constraint) {
                    if ($constraint->type === null || $target_constraint->type === null) {
                        unset($constraints[$var_id]);
                        $unconstrained_var_ids[$var_id] = true;
                        continue;
                    }

                    $constraints[$var_id] = new ReferenceConstraint(
                        Type::combineUnionTypes($constraint->type, $target_constraint->type, $codebase),
                        false,
                        // a reference to a property, or to one of them, only if it is one in every target
                        $constraint->referenced_properties && $target_constraint->referenced_properties
                            ? array_values(array_unique([
                                ...$constraint->referenced_properties,
                                ...$target_constraint->referenced_properties,
                            ]))
                            : [],
                    );
                }
            }
        }

        return $constraints;
    }

    /**
     * What any target leaves in a variable, possibly undefined when only some of them have it
     *
     * @param non-empty-list<array<string, Union>> $targets_vars
     * @return array<string, Union>
     */
    private static function combine(array $targets_vars, Codebase $codebase): array
    {
        $target_counts = [];

        foreach ($targets_vars as $target_vars) {
            foreach ($target_vars as $var_id => $_) {
                $target_counts[$var_id] = ($target_counts[$var_id] ?? 0) + 1;
            }
        }

        $target_count = count($targets_vars);
        $vars = Context::copyVarsInScope(array_shift($targets_vars));

        foreach ($targets_vars as $target_vars) {
            foreach ($target_vars as $var_id => $type) {
                if (!isset($vars[$var_id])) {
                    $vars[$var_id] = $type;
                } elseif ($vars[$var_id] !== $type) {
                    $vars[$var_id] = Type::combineUnionTypes($vars[$var_id], $type, $codebase);
                }
            }
        }

        foreach ($target_counts as $var_id => $var_target_count) {
            if ($var_target_count < $target_count) {
                $type = $vars[$var_id];

                // no longer bound to the variables it is bound to in the targets that have it
                unset($vars[$var_id]);

                // a property or an offset some target forgot is unknown after the call, not missing
                if (strpbrk($var_id, '[-:') === false) {
                    $vars[$var_id] = $type->setPossiblyUndefined(true);
                }
            }
        }

        return $vars;
    }

    /**
     * What every member of an intersection says of a variable
     *
     * @param non-empty-list<array<string, Union>> $members_vars
     * @return array<string, Union>
     */
    private static function intersect(array $members_vars, Codebase $codebase): array
    {
        $vars = Context::copyVarsInScope(array_shift($members_vars));

        foreach ($members_vars as $member_vars) {
            foreach ($member_vars as $var_id => $type) {
                if (!isset($vars[$var_id])) {
                    $vars[$var_id] = $type;
                } elseif ($vars[$var_id] !== $type) {
                    $vars[$var_id] = Type::intersectUnionTypes($vars[$var_id], $type, $codebase) ?? $vars[$var_id];
                }
            }
        }

        return $vars;
    }
}
