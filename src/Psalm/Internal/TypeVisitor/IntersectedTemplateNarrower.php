<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_any;

/**
 * Where its templates aren't replaced, gives each template intersected with an array, such as the `T&array{id: int}`
 * of `list<T&array{id: int}>`, as TypeParser::getIntersectedTemplate() does, and reads each offset access of the
 * templates at their bounds
 *
 * @internal
 */
final class IntersectedTemplateNarrower extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Union) {
            return null;
        }

        $atomic_types = [];
        $changed = false;
        $read_offset = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            // an intersection is deferred with an offset access until the access is read
            if ($atomic_type instanceof TIndexedAccess
                || ($atomic_type instanceof TIntersection
                    && array_any($atomic_type->types, TypeParser::hasIndexedAccess(...)))
            ) {
                $values = TypeExpander::expandAtomic($this->codebase, $atomic_type, null, null, null, true, true);

                foreach ($values as $value) {
                    $atomic_types[] = $value;
                }

                $changed = $read_offset = true;

                continue;
            }

            if ($atomic_type instanceof TIntersection
                && ($template = TypeParser::getIntersectedTemplate($atomic_type, $this->codebase))
            ) {
                $atomic_type = $template;
                $changed = true;
            }

            $atomic_types[] = $atomic_type;
        }

        if ($changed) {
            $type = $type->getBuilder()->setTypes(
                $read_offset ? TypeCombiner::combine($atomic_types, $this->codebase)->getAtomicTypes() : $atomic_types,
            )->freeze();
        }

        return null;
    }
}
