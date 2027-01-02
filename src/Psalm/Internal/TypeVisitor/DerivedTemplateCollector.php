<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

/**
 * Collects the `key-of<T>` and `value-of<T>` of a type, which name T with the bound it was given
 *
 * @internal
 */
final class DerivedTemplateCollector extends TypeVisitor
{
    /**
     * @var list<TTemplateKeyOf|TTemplateValueOf>
     */
    private array $derived_types = [];

    /**
     * @return list<TTemplateKeyOf|TTemplateValueOf>
     * @psalm-pure
     */
    public static function collect(Union $type): array
    {
        $collector = new self();
        $collector->traverse($type);

        return $collector->derived_types;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TTemplateKeyOf || $type instanceof TTemplateValueOf) {
            $this->derived_types[] = $type;
        }

        return null;
    }
}
