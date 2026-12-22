<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TPropertiesOf;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Collects the type aliases of a type
 *
 * @internal
 */
final class TypeAliasCollector extends TypeVisitor
{
    /** @var list<TTypeAlias> */
    private array $type_aliases = [];

    /**
     * The aliases in the types that are computed from others, like `key-of<A>` and `A['x']`
     *
     * @var list<TTypeAlias>
     */
    private array $computed_from = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TTypeAlias) {
            $this->type_aliases[] = $type;
        } elseif ($type instanceof TKeyOf
            || $type instanceof TValueOf
            || $type instanceof TPropertiesOf
            || $type instanceof TIndexedAccess
            || $type instanceof TConditional
        ) {
            $collector = new self();

            if ($type->visit($collector)) {
                $this->computed_from = [...$this->computed_from, ...$collector->type_aliases];
            }
        }

        return null;
    }

    /**
     * @param non-empty-array<Atomic> $types
     * @return list<TTypeAlias>
     * @psalm-pure
     */
    public static function collect(array $types): array
    {
        $collector = new self();
        $collector->traverseArray($types);

        return $collector->type_aliases;
    }

    /**
     * The aliases to unfold to know the types themselves, not only what is inside them
     *
     * @param non-empty-array<Atomic> $types
     * @return list<TTypeAlias>
     * @psalm-pure
     */
    public static function getUnguardedTypeAliases(array $types): array
    {
        $collector = new self();
        $collector->traverseArray($types);
        $type_aliases = $collector->computed_from;

        foreach ($types as $type) {
            if ($type instanceof TTypeAlias) {
                $type_aliases[] = $type;
            }
        }

        return $type_aliases;
    }
}
