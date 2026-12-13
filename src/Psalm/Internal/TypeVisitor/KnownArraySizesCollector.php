<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Collects the known sizes of the arrays in a type, nested ones too: its id doesn't show them
 *
 * @internal
 */
final class KnownArraySizesCollector extends TypeVisitor
{
    /** @var list<array{int|null, int|null}> the exact and the minimum number of items of each */
    private array $sizes = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TNonEmptyArray) {
            $this->sizes[] = [$type->count, $type->min_count];
        }

        return null;
    }

    /**
     * @return list<array{int|null, int|null}>
     * @psalm-mutation-free
     */
    public function getSizes(): array
    {
        return $this->sizes;
    }
}
