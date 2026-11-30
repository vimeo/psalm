<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\ParseTree;

use Psalm\Internal\Type\ParseTree;

/**
 * A template declared by a callable type: `T`, `T of Bound`, `T super Bound` or `T = Default` in
 * `callable<T>(T): T`
 *
 * @internal
 * @psalm-immutable
 */
final class CallableTemplateTree
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public string $name,
        public ?ParseTree $as = null,
        public ?ParseTree $super = null,
        public ?ParseTree $default = null,
    ) {
    }
}
