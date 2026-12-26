<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_slice;
use function spl_object_id;

/**
 * Replaces type variables, however deeply nested, with the type they were
 * inferred to be at their construction site: the bounds the constructor
 * arguments implied, or the declared constraint when nothing bound them.
 *
 * Used where a comparison needs a concrete structural shape and recording a
 * bound for later reconciliation would not be meaningful — bounds recorded by
 * later (possibly conflicting) uses already reconcile on their own.
 *
 * @internal
 */
final class TypeVariableResolver extends MutableTypeVisitor
{
    public bool $resolved_a_variable = false;

    /**
     * The variables whose bounds the traversal is inside of, by the id of their bounds
     *
     * @var array<int, true>
     */
    private array $unrolling = [];

    /**
     * @param bool $construction_site_only resolve through the construction-site bounds only; without it every value
     *      that flowed into the variable since counts too
     */
    public function __construct(
        private readonly ?Codebase $codebase,
        private readonly bool $construction_site_only = true,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Union) {
            return null;
        }

        if (!$this->construction_site_only) {
            $type = $this->resolveAllBounds($type);

            return self::DONT_TRAVERSE_CHILDREN;
        }

        $resolved_types = [];
        $changed = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $resolved = null;

            if ($atomic_type instanceof TTypeVariable && $atomic_type->bounds) {
                $initial_lower_bounds = array_slice(
                    $atomic_type->bounds->lower_bounds,
                    0,
                    $atomic_type->bounds->initial_lower_bound_count,
                );

                if ($initial_lower_bounds) {
                    $resolved = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                        $initial_lower_bounds,
                        $this->codebase,
                    );
                } elseif ($atomic_type->bounds->upper_bounds) {
                    $resolved = $atomic_type->bounds->upper_bounds[0]->type;
                }
            }

            if ($resolved) {
                $changed = true;

                foreach ($resolved->getAtomicTypes() as $resolved_atomic_type) {
                    $resolved_types[] = $resolved_atomic_type;
                }
            } else {
                $resolved_types[] = $atomic_type;
            }
        }

        if ($changed) {
            $this->resolved_a_variable = true;
            $type = new Union($resolved_types);
        }

        return null;
    }

    private function resolveAllBounds(Union $type): Union
    {
        $atomic_types = [];
        $changed = false;
        $has_variable = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTypeVariable) {
                $has_variable = true;

                foreach ($this->resolveVariable($atomic_type)->getAtomicTypes() as $resolved_atomic_type) {
                    $atomic_types[] = $resolved_atomic_type;
                }
            } else {
                $original_atomic_type = $atomic_type;
                $this->traverse($atomic_type);
                $changed = $changed || $atomic_type !== $original_atomic_type;
                $atomic_types[] = $atomic_type;
            }
        }

        // setTypes() keeps the properties of the union: the element of a `list<T>` is a possibly undefined `T`
        if ($has_variable) {
            $this->resolved_a_variable = true;

            return $type->setTypes(TypeCombiner::combine($atomic_types, $this->codebase)->getAtomicTypes());
        }

        return $changed ? $type->setTypes($atomic_types) : $type;
    }

    private function resolveVariable(TTypeVariable $variable): Union
    {
        $bounds = $variable->bounds;

        // `$queue->enqueue([$queue])` gives a variable a bound that holds the variable
        if ($bounds === null || isset($this->unrolling[spl_object_id($bounds)])) {
            return Type::getMixed();
        }

        $resolved = $bounds->lower_bounds
            ? TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($bounds->lower_bounds, $this->codebase)
            : $bounds->upper_bounds[0]->type ?? Type::getMixed();

        $this->unrolling[spl_object_id($bounds)] = true;
        $this->traverse($resolved);
        unset($this->unrolling[spl_object_id($bounds)]);

        return $resolved;
    }
}
