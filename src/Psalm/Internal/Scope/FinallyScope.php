<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Codebase;
use Psalm\Type;
use Psalm\Type\Union;

use function strpbrk;

/**
 * @internal
 */
final class FinallyScope
{
    /**
     * The variables at the `return` statements that run this finally before they leave the function-like, to be
     * recorded once the finally has run
     *
     * @var list<PendingReturn>
     */
    public array $returns = [];

    /**
     * The loops that the `break` and `continue` statements running this finally land in, which get the variables the
     * finally assigns once it has run, each with whether a `continue` goes on to its next iteration
     *
     * @var list<array{LoopScope, bool}>
     */
    public array $jump_targets = [];

    /**
     * The cases a break may leave through this finally, each with what its breaks before the try hold and how many
     * break reference snapshots were already recorded
     *
     * @var list<array{CaseScope, ?array<string, Union>, int}>
     */
    public array $case_scopes = [];

    /**
     * @var array<string, Union>
     */
    public readonly array $vars_before_try;

    /**
     * @param array<string, Union> $vars_in_scope the variables before the try
     * @param ?TryScope $outer_try_scope the try the one of this finally is in
     * @psalm-mutation-free
     */
    public function __construct(
        public array $vars_in_scope,
        public readonly ?TryScope $outer_try_scope = null,
    ) {
        $this->vars_before_try = $vars_in_scope;
    }

    /**
     * What an item or a property held before the try is not known, so what a path to the finally block gives it is not
     * all it may hold: the type of what it belongs to tells.
     *
     * @psalm-pure
     */
    public static function isUnknownBeforeTry(string $var_id): bool
    {
        return strpbrk($var_id, '[>:') !== false;
    }

    /**
     * Adds the variables of a context that goes on to the finally block (return, throw, break, continue, catch)
     *
     * @param array<string, Union> $vars_in_scope
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addVarsAtExit(array $vars_in_scope, Codebase $codebase): void
    {
        foreach ($vars_in_scope as $var_id => $type) {
            if (isset($this->vars_in_scope[$var_id])) {
                if ($this->vars_in_scope[$var_id] !== $type) {
                    $this->vars_in_scope[$var_id] = Type::combineUnionTypes(
                        $this->vars_in_scope[$var_id],
                        $type,
                        $codebase,
                    );
                }
            } elseif (!self::isUnknownBeforeTry($var_id)) {
                $this->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true, true);
            }
        }
    }
}
