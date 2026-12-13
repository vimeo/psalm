<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Type\Union;

/**
 * @internal
 */
final class FinallyScope
{
    /**
     * The variables assigned so far in the try and its catches
     *
     * @var array<string, true>
     */
    public array $assigned_var_ids = [];

    /**
     * @param array<string, Union> $vars_in_scope
     * @param ?TryScope $outer_try_scope the try the one of this finally is in
     * @psalm-mutation-free
     */
    public function __construct(
        public array $vars_in_scope,
        public readonly ?TryScope $outer_try_scope = null,
    ) {
    }
}
