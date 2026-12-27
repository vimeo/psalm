<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TypeNode;

use function strtolower;

/**
 * Tells whether a type holds a closure or a callable, also in the properties of its objects
 *
 * @internal
 */
final class ContainsCallableVisitor extends TypeFinder
{
    /** @var array<lowercase-string, true> */
    private array $visited_classes = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly ClassLikes $classlikes)
    {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TClosure || $type instanceof TCallable) {
            return self::STOP_TRAVERSAL;
        }

        return $type instanceof TNamedObject && $this->hasCallableProperty($type->value)
            ? self::STOP_TRAVERSAL
            : null;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function hasCallableProperty(string $fq_class_name): bool
    {
        $fq_class_name_lc = strtolower($fq_class_name);

        if (isset($this->visited_classes[$fq_class_name_lc])) {
            return false;
        }

        $this->visited_classes[$fq_class_name_lc] = true;

        $declaring_property_ids = $this->classlikes->getStorageFor($fq_class_name)->declaring_property_ids ?? [];

        foreach ($declaring_property_ids as $property_name => $declaring_class) {
            $property_type = $this->classlikes->getStorageFor($declaring_class)
                ?->properties[$property_name]->type ?? null;

            if ($property_type !== null && $this->isIn($property_type)) {
                return true;
            }
        }

        return false;
    }
}
