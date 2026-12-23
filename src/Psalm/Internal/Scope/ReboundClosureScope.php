<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Type\Atomic\TNamedObject;

/**
 * The class scope and the `$this` that `Closure::bind()`, `bindTo()` or `call()` give the closure written in the call
 *
 * @internal
 * @psalm-immutable
 */
final class ReboundClosureScope
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $scope,
        public readonly ?TNamedObject $this_type,
        /** whether the new `$this` is the `$this` of the scope the closure is written in */
        public readonly bool $is_enclosing_this = false,
    ) {
    }
}
