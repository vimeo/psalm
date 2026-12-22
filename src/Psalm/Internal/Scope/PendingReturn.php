<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Internal\Analyzer\ConstructorExits;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Type\Union;

use function str_starts_with;

/**
 * A `return` that runs a finally block before it leaves the function-like: the variables it records are those after
 * the block has run
 *
 * @internal
 */
final class PendingReturn
{
    /**
     * @param FunctionLikeAnalyzer<*>|null $source
     * @param array<string, Union> $vars_in_scope
     * @param array<string, bool> $vars_possibly_in_scope
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly ?FunctionLikeAnalyzer $source,
        public readonly ?ConstructorExits $constructor_exits,
        public readonly array $vars_in_scope,
        public readonly array $vars_possibly_in_scope,
    ) {
    }

    /**
     * @param array<string, Union> $finally_vars_in_scope the variables at the end of the finally block
     * @param array<string, int> $finally_assigned_var_ids
     * @psalm-capabilities read-props
     */
    public function afterFinally(array $finally_vars_in_scope, array $finally_assigned_var_ids): self
    {
        $vars_in_scope = $this->vars_in_scope;

        foreach ($finally_assigned_var_ids as $var_id => $_) {
            if (str_starts_with($var_id, '$this->') && isset($finally_vars_in_scope[$var_id])) {
                $vars_in_scope[$var_id] = $finally_vars_in_scope[$var_id];
            }
        }

        return new self($this->source, $this->constructor_exits, $vars_in_scope, $this->vars_possibly_in_scope);
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    public function record(): void
    {
        $this->source?->addReturnVars($this->vars_in_scope, $this->vars_possibly_in_scope);
        $this->constructor_exits?->add($this->vars_in_scope);
    }
}
