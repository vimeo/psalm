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
