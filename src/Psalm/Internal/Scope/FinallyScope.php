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
     * @param ?FinallyScope $outer the finally an exception goes through after this one
     * @psalm-mutation-free
     */
    public function __construct(
        public array $vars_in_scope,
        public readonly ?FinallyScope $outer = null,
    ) {
    }
}
