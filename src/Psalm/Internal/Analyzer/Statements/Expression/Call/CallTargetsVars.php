<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Codebase;
use Psalm\Context;
use Psalm\Type;
use Psalm\Type\Union;

use function array_shift;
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

    private int $target_count = 0;

    /**
     * @param array<string, Union> $call_vars
     */
    private function __construct(
        private readonly array $call_vars,
        private readonly bool $intersection,
    ) {
    }

    /**
     * @param bool $intersection whether the targets are the members of an intersection, which all run: a variable
     *      then holds what every one of them says of it, instead of what any of them may leave in it
     */
    public static function startCall(Context $context, int $target_count, bool $intersection = false): ?self
    {
        // what a constructor's callees initialize is collected from any target, as the callee is analysed once
        if ($target_count < 2 || $context->collect_initializations) {
            return null;
        }

        return new self(Context::copyVarsInScope($context->vars_in_scope), $intersection);
    }

    public function startTarget(Context $context): void
    {
        if ($this->target_count++ > 0) {
            $context->vars_in_scope = Context::copyVarsInScope($this->call_vars);
        }
    }

    /**
     * @param bool $returns whether the call of the target can return: what a target that can't leaves doesn't count
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function endTarget(Context $context, bool $returns = true): void
    {
        // a member of an intersection that leaves the variables as they were says nothing of them
        if ($returns && (!$this->intersection || $context->vars_in_scope !== $this->call_vars)) {
            $this->targets_vars[] = $context->vars_in_scope;
        }

        $this->first_target_vars ??= $context->vars_in_scope;
    }

    public function endCall(Context $context, Codebase $codebase): void
    {
        if ($this->targets_vars) {
            $context->vars_in_scope = $this->intersection
                ? self::intersect($this->targets_vars, $codebase)
                : self::combine($this->targets_vars, $codebase);
        } elseif ($this->first_target_vars !== null && !$this->intersection) {
            $context->vars_in_scope = $this->first_target_vars;
        }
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
