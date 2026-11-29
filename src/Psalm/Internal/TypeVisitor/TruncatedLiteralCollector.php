<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * The literal strings of a type that its id shortens, in full
 *
 * @internal
 */
final class TruncatedLiteralCollector extends TypeVisitor
{
    private string $literals = '';

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TLiteralString && !$type instanceof TLiteralClassString) {
            $literal = $type->toNamespacedString(null, [], null, false);

            if ($literal !== $type->getId()) {
                $this->literals .= '#' . $literal;
            }
        }

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    public function getLiterals(): string
    {
        return $this->literals;
    }
}
