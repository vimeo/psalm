<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_any;
use function str_contains;

/**
 * Reads the offset accesses of a type with their templates at their bounds, as they are in the function or the class
 * declaring the templates
 *
 * @internal
 */
final class IndexedAccessBoundReader extends MutableTypeVisitor
{
    private function __construct(
        private readonly Codebase $codebase,
        private readonly ?string $self_class,
    ) {
    }

    public static function read(Codebase $codebase, Union $type, ?string $self_class): Union
    {
        // the id of an offset access has brackets, unlike that of most types, which are not traversed then
        if (str_contains($type->getId(), ']')) {
            (new self($codebase, $self_class))->traverse($type);
        }

        return $type;
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Union
            || !array_any($type->getAtomicTypes(), static fn(Atomic $atomic): bool => $atomic instanceof TIndexedAccess)
        ) {
            return null;
        }

        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TIndexedAccess) {
                $atomic_types[] = $atomic_type;
                continue;
            }

            foreach (TypeExpander::expandAtomic(
                $this->codebase,
                $atomic_type,
                $this->self_class,
                $this->self_class,
                null,
                true,
                true,
            ) as $expanded_type) {
                $atomic_types[] = $expanded_type;
            }
        }

        $type = $type->getBuilder()
            ->setTypes(TypeCombiner::combine($atomic_types, $this->codebase)->getAtomicTypes())
            ->freeze();

        return null;
    }
}
