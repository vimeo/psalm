<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Collects what the id of a type doesn't show, nested types too: the known sizes of its arrays and whether its mixed
 * values are known to be numbers
 *
 * @internal
 */
final class DetailsMissingFromIdCollector extends TypeVisitor
{
    /**
     * @var list<array{int|null, int|null}|bool> the exact and the minimum number of items of each array, and whether
     *     each mixed value is a number
     */
    private array $details = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TNonEmptyArray) {
            $this->details[] = [$type->count, $type->min_count];
        } elseif ($type instanceof TMixed) {
            $this->details[] = $type->is_number;
        }

        return null;
    }

    /**
     * @return list<array{int|null, int|null}|bool>
     * @psalm-mutation-free
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
