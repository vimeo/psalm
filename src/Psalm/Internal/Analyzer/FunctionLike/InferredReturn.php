<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\FunctionLike;

use Psalm\Type\Union;

/**
 * What the body of a function returns, see ReturnTypeAnalyzer::inferReturnType()
 *
 * @internal
 * @psalm-immutable
 */
final class InferredReturn
{
    /**
     * @param list<Union> $parts the types $type combines, the void of an implicit return included
     * @param bool $has_return whether there is a return statement, or a statement that never ends
     * @param bool $returns_implicitly whether the end of the body is reached
     * @param bool $always_exits whether the function always throws, exits or loops
     * @param bool $may_exit whether some path does
     * @param bool $may_not_return whether some path does, or calls something that may
     */
    public function __construct(
        public readonly Union $type,
        public readonly array $parts,
        public readonly bool $has_return,
        public readonly bool $returns_implicitly,
        public readonly bool $always_exits,
        public readonly bool $may_exit,
        public readonly bool $may_not_return,
    ) {
    }
}
