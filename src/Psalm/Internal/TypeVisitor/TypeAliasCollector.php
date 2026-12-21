<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Collects the imported type aliases of a type
 *
 * @internal
 */
final class TypeAliasCollector extends TypeVisitor
{
    /** @var list<TTypeAlias> */
    private array $type_aliases = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TTypeAlias) {
            $this->type_aliases[] = $type;
        }

        return null;
    }

    /**
     * @return list<TTypeAlias>
     * @psalm-mutation-free
     */
    public function getTypeAliases(): array
    {
        return $this->type_aliases;
    }
}
