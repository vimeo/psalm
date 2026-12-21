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
     * What the variables hold before each statement of the body that may throw, which a catch can see even if the body
     * assigns them again later
     *
     * @var array<string, Union>
     */
    public array $thrown_types = [];

    /**
     * The last type of each variable a statement that may throw added to the catches and the finally: adding it again
     * before the next statements would not change what they see
     *
     * @var array<string, Union>
     */
    public array $last_added_types = [];

    /** an exception thrown in the body or a catch goes through the finally, which may assign the variables */
    public bool $has_finally = false;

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
     * @param array<string, int> $parent_remove_vars
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    public function addChanges(array $parent_remove_vars): void
    {
        foreach ($parent_remove_vars as $var_id => $stamp) {
            $this->parent_remove_vars[$var_id] = max($stamp, $this->parent_remove_vars[$var_id] ?? 0);
        }

        $this->outer?->addChanges($parent_remove_vars);
    }

    /**
     * The nodes a variable had before a write in this try: an exception could be thrown at any point, so the catches
     * and the finally of this try and of the ones around it use them too
     *
     * @param array<string, DataFlowNode> $parent_nodes
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    public function addOverwrittenNodes(string $var_id, array $parent_nodes): void
    {
        for ($try_scope = $this; $try_scope !== null; $try_scope = $try_scope->outer) {
            foreach ($parent_nodes as $node_id => $node) {
                $try_scope->overwritten_parent_nodes[$var_id][$node_id] = $node;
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
