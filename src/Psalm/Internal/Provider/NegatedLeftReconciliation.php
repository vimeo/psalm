<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Type\Union;

/**
 * What the negation of the left side of an `||` made of the variables it only excludes literals from
 *
 * @internal
 * @psalm-immutable
 */
final class NegatedLeftReconciliation
{
    /**
     * @param array<string, array{
     *     Union,
     *     list<IsNotIdentical>,
     *     array<int, true>,
     *     bool,
     *     Union,
     *     bool,
     * }> $vars for each variable: its type before, the assertions reconciled, the offsets of those that could
     *     report an issue, whether it was referenced, its type after and whether it changed
     */
    public function __construct(
        public readonly bool $inside_loop,
        public readonly bool $negated,
        public readonly array $vars,
    ) {
    }
}
