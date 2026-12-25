<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

use function hash;

/**
 * Replaces the values of literal strings by their hashes. The id of a long literal string is abbreviated, while types
 * that differ by a literal string have different ids once their literal strings are hashed.
 *
 * @internal
 */
final class LiteralStringHasher extends MutableTypeVisitor
{
    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TLiteralString) {
            $type = $type->setValue(hash('xxh128', $type->value));
        }

        return null;
    }
}
