<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * @internal
 */
final class FromDocblockSetter extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly bool $from_docblock,
        /** @var ?class-string<Atomic> the only atomics to set, with the rest left as they are */
        private readonly ?string $only_atomic_class = null,
    ) {
    }

    /**
     * Marks the `resource` atomics of a template bound or default as written in a docblock, the only place they are
     * valid, leaving the rest as it is
     */
    public static function markResources(Union $type): Union
    {
        (new self(true, TResource::class))->traverse($type);

        return $type;
    }

    /**
     * @template T as TypeNode
     * @param T $node
     * @param-out T $node
     */
    #[Override]
    public function traverse(TypeNode &$node): bool
    {
        // enterNode() is not called for a recursive union
        if ($node instanceof RecursiveUnion && $this->only_atomic_class === null) {
            $parts = [];

            // the aliases are not traversed, and a union built from them again is from a docblock if one of them is
            foreach ($node->getRecursiveParts() as $part) {
                $parts[] = $part instanceof TTypeAlias ? $part->setFromDocblock($this->from_docblock) : $part;
            }

            $node = $node->setProperties(['from_docblock' => $this->from_docblock])->setRecursiveParts($parts);
        }

        return parent::traverse($node);
    }

    /**
     * @return self::STOP_TRAVERSAL|self::DONT_TRAVERSE_CHILDREN|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Atomic && !$type instanceof Union) {
            return null;
        }
        if ($this->only_atomic_class !== null && !$type instanceof $this->only_atomic_class) {
            return null;
        }
        if ($type->from_docblock === $this->from_docblock) {
            return null;
        }
        if ($type instanceof Union) {
            $type = $type->setProperties(['from_docblock' => $this->from_docblock]);
        } else {
            $type = $type->setFromDocblock($this->from_docblock);
        }

        if ($type instanceof TTemplateParam
            && $type->as->isMixed()
        ) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        return null;
    }
}
