<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Context;
use Psalm\Internal\Clause;
use Psalm\Type\Union;

/**
 * @internal
 * @psalm-immutable
 */
final class IfConditionalScope
{
    /**
     * @param array<string, bool>   $cond_referenced_var_ids
     * @param array<string, int>   $assigned_in_conditional_var_ids
     * @param list<Clause> $entry_clauses
     * @param array<string, Union> $pre_condition_vars_in_scope
     * @param bool $if_context_follows_cond false when $if_context was taken before the condition was analysed: it has
     *                                      none of the clauses the condition added
     * @param array<string, Union> $types_where_false the variables that the condition may assign, where it is false
     * @psalm-mutation-free
     */
    public function __construct(
        public Context $if_context,
        public Context $post_if_context,
        public array $cond_referenced_var_ids,
        public array $assigned_in_conditional_var_ids,
        public array $entry_clauses,
        public array $pre_condition_vars_in_scope,
        public bool $if_context_follows_cond,
        public array $types_where_false,
    ) {
    }
}
