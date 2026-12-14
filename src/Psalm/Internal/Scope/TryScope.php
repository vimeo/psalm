<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Union;

use function in_array;
use function max;
use function strcspn;
use function substr;

/**
 * Collects what a try body assigned to variables, also inside branches that leave the body by throwing: what a
 * catch can see, and what is seen after the try.
 *
 * @internal
 */
final class TryScope
{
    /**
     * What the variables changed since the start of the body hold at each throw in it, with the type of the exception:
     * a catch sees only the throws it can take
     *
     * @var list<array{
     *     type: ?Union,
     *     vars_in_scope: array<string, Union>,
     *     references_in_scope: array<string, string>,
     *     left_try_scopes: list<TryScope>,
     * }> left_try_scopes are the nested tries the exception leaves before it reaches this one
     */
    public array $throws = [];

    /**
     * The nodes of the values the variables had before an assignment in the body: an exception can be thrown between
     * any two statements, so a catch and the finally still see them, but the code of the body after the assignment
     * does not
     *
     * @var array<string, array<string, DataFlowNode>>
     */
    public array $overwritten_parent_nodes = [];

    /**
     * When the catches take every exception, what the variables hold where the body may throw: only a catch that does
     * not assign them leaves it to a finally
     *
     * @var array<string, Union>
     */
    public array $caught_types = [];

    /**
     * The classes the catches of the try name, in lowercase: none while a catch is analysed, as what it throws leaves
     * the try
     *
     * @var list<string>
     */
    public array $catch_classes = [];

    /**
     * The classes each catch names, in lowercase
     *
     * @var array<int, list<string>>
     */
    public array $catch_classes_by_catch = [];

    /**
     * The latest stamps (see Context::$parent_remove_vars) of the variables changed where the try may be left
     *
     * @var array<string, int>
     */
    public array $parent_remove_vars = [];

    /**
     * What Context::getItemWrites() returns everywhere the try may be left
     *
     * @var list<array{array<string, array{Union, string}>, array<string, Union>}>
     */
    public array $item_writes = [];

    /**
     * The try the body of this one is in
     */
    public ?TryScope $outer = null;

    /**
     * The variables the catch being analysed may see changed by the body
     *
     * @var array<string, mixed>
     */
    public array $var_ids_changed_before_catch = [];

    /**
     * What the finally assigns on every path, or null when it always leaves: no exception gets out of the try then
     *
     * @var array<string, Union>|null
     */
    public ?array $types_assigned_by_finally = [];

    /**
     * @param Context $context_before the state the body starts from
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly Context $context_before,
    ) {
    }

    /**
     * What changed where an exception or a return leaves the try, and maybe the ones around it
     *
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    public function addChanges(Context $context): void
    {
        $item_writes = $context->getItemWrites();

        for ($try_scope = $this; $try_scope !== null; $try_scope = $try_scope->outer) {
            $try_scope->item_writes[] = $item_writes;

            foreach ($context->parent_remove_vars as $var_id => $stamp) {
                $try_scope->parent_remove_vars[$var_id] = max($stamp, $try_scope->parent_remove_vars[$var_id] ?? 0);
            }
        }
    }

    /**
     * What the variables hold after the finally blocks that run between the throw and the catch, or null when one of
     * them stops the exception
     *
     * @param array<string, Union> $vars_in_scope
     * @param list<TryScope> $left_try_scopes
     * @return array<string, Union>|null
     * @psalm-mutation-free
     */
    public static function getVarsAfterFinallyBlocks(array $vars_in_scope, array $left_try_scopes): ?array
    {
        foreach ($left_try_scopes as $try_scope) {
            $assigned_types = $try_scope->types_assigned_by_finally;

            if ($assigned_types === null) {
                return null;
            }

            foreach ($vars_in_scope as $var_id => $_) {
                // `$a['b']` and `$a->b` go with `$a`
                if (isset($assigned_types[substr($var_id, 0, strcspn($var_id, '[-'))])) {
                    unset($vars_in_scope[$var_id]);
                }
            }

            $vars_in_scope = [...$vars_in_scope, ...$assigned_types];
        }

        return $vars_in_scope;
    }

    /**
     * @param list<string> $catch_classes
     * @psalm-pure
     */
    public static function areCatchingEveryException(array $catch_classes): bool
    {
        return in_array('throwable', $catch_classes, true)
            || (in_array('exception', $catch_classes, true) && in_array('error', $catch_classes, true));
    }
}
