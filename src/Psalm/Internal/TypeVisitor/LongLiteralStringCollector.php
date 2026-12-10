<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

use function mb_strlen;

/**
 * Collects, in the order of the type, the keys of the literal strings that an id shortens
 *
 * @internal
 */
final class LongLiteralStringCollector extends TypeVisitor
{
    /**
     * @var list<string>
     */
    private array $keys = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        // see TLiteralString::getId()
        if ($type instanceof TLiteralString && mb_strlen($type->value) > 80) {
            $this->keys[] = $type->getKey();
        }

        return null;
    }

    /**
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getKeys(): array
    {
        return $this->keys;
    }
}
