<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner\UnresolvedConstant;

use PhpParser\Node\Expr\BinaryOp;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;

/**
 * @internal
 * @psalm-immutable
 */
final class UnresolvedComparison extends UnresolvedBinaryOp
{
    /**
     * @param class-string<BinaryOp> $operator
     * @psalm-mutation-free
     */
    public function __construct(
        UnresolvedConstantComponent $left,
        UnresolvedConstantComponent $right,
        public readonly string $operator,
    ) {
        parent::__construct($left, $right);
    }
}
