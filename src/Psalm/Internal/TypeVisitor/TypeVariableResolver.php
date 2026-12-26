<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_key_first;
use function array_slice;
use function array_values;
use function count;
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
     * The variables resolved by the unions the traversal is inside of, by getUnrollingKey(): a bound that holds
     * the variable (`$box->add($box)` gives `_0 the bound `Box<`_0>`) keeps it there, or the traversal never ends
     *
     * @var array<string, true>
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
            $this->resolveAllBounds($type);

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

    private function resolveAllBounds(Union &$type): void
    {
        // the members are traversed here: only what a variable resolves to is traversed with that variable kept,
        // so `T|array<int, T>` still resolves the `T` of its array. A type several variables share as their bound
        // is traversed once, or bounds shared along a chain of variables are expanded exponentially often; it is
        // the same object, as types equal by id (`non-empty-array`s of different counts) are combined below
        $atomic_types = [];
        $changed = false;
        /** @var array<int, Atomic> by object id */
        $replacements = [];
        /** @var array<int, array<string, true>> the variables each of them replaces */
        $replaced_variables = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $resolved_atomics = $atomic_type instanceof TTypeVariable
                ? self::resolveAtomics([$atomic_type], $this->codebase, $this->unrolling)
                : null;

            if ($resolved_atomics === null) {
                $original_atomic_type = $atomic_type;

                if ($atomic_type instanceof TTypeVariable) {
                    // a union keeps its id, which may render the bounds that the variable had before
                    $atomic_type = new TTypeVariable(
                        $atomic_type->name,
                        $atomic_type->bounds,
                        $atomic_type->from_docblock,
                    );
                } else {
                    $atomic_type = $this->resolveInside($atomic_type);
                }

                $changed = $changed || $atomic_type !== $original_atomic_type;
                $atomic_types[] = $atomic_type;

                continue;
            }

            /** @var TTypeVariable $atomic_type */
            $this->resolved_a_variable = true;
            $changed = true;

            foreach ($resolved_atomics as $resolved_atomic) {
                $id = spl_object_id($resolved_atomic);
                $replacements[$id] = $resolved_atomic;
                $replaced_variables[$id][self::getUnrollingKey($atomic_type)] = true;
            }
        }

        $outer_unrolling = $this->unrolling;

        foreach ($replacements as $id => $resolved_atomic) {
            $this->unrolling = $outer_unrolling + ($replaced_variables[$id] ?? []);
            $atomic_types[] = $this->resolveInside($resolved_atomic);
        }

        $this->unrolling = $outer_unrolling;

        if ($changed && $atomic_types !== []) {
            // rebuild through the builder so the union's own properties survive:
            // a `list<T>` is a keyed array whose first entry is a *possibly
            // undefined* `T`, and constructing a bare `new Union` here would drop
            // that flag and silently turn the list into a non-empty-list
            $type = $type->setTypes(self::keyAtomics($atomic_types, $this->codebase));
        }
    }

    private function resolveInside(Atomic $atomic_type): Atomic
    {
        $this->traverse($atomic_type);

        // a list whose element variable resolved to `never` is the empty
        // array, the same shape template replacement gives `list<never>`
        // (TKeyedArray::make); the analysis of emptiness relies on it
        if ($atomic_type instanceof TKeyedArray
            && count($atomic_type->properties) === 1
            && $atomic_type->properties[array_key_first($atomic_type->properties)]->isNever()
            && ($atomic_type->fallback_params === null || $atomic_type->fallback_params[1]->isNever())
        ) {
            $never = Type::getNever();

            return new TArray([$never, $never], $atomic_type->from_docblock);
        }

        return $atomic_type;
    }

    /**
     * Replaces every type variable among the given atomics with the atomics it
     * resolves to. A variable bound at its construction site by a value that
     * was itself carried as a type variable (e.g. `new Outer(new Inner($xs))`,
     * whose template is bound to Inner's variable) resolves to that inner
     * variable, so the replacement is repeated until no resolvable variable is
     * left. A variable met again while unrolling its own bounds is kept as is,
     * so a cycle in the bounds cannot loop forever.
     *
     * Returns null when nothing was resolved.
     *
     * @param array<Atomic> $atomic_types
     * @param array<string, true> $unrolling the variables being unrolled further up the stack
     * @return list<Atomic>|null
     */
    private static function resolveAtomics(array $atomic_types, ?Codebase $codebase, array $unrolling): ?array
    {
        $resolved_types = [];
        $changed = false;

        foreach ($atomic_types as $atomic_type) {
            if (!$atomic_type instanceof TTypeVariable
                || isset($unrolling[self::getUnrollingKey($atomic_type)])
                || ($resolved = self::getResolvedType($atomic_type, $codebase)) === null
            ) {
                $resolved_types[] = $atomic_type;
                continue;
            }

            $changed = true;

            $nested_unrolling = $unrolling;
            $nested_unrolling[self::getUnrollingKey($atomic_type)] = true;

            $resolved_atomics = self::resolveAtomics($resolved->getAtomicTypes(), $codebase, $nested_unrolling)
                ?? array_values($resolved->getAtomicTypes());

            foreach ($resolved_atomics as $resolved_atomic) {
                $resolved_types[] = $resolved_atomic;
            }
        }

        return $changed ? $resolved_types : null;
    }

    /**
     * The most specific of the lower bounds recorded so far, or the first upper bound when nothing bound the variable
     * from below; null when it was minted with no bounds at all
     */
    private static function getResolvedType(TTypeVariable $variable, ?Codebase $codebase): ?Union
    {
        $constraint = $variable->bounds->upper_bounds[0]->type ?? null;

        if ($variable->bounds === null || $variable->bounds->lower_bounds === []) {
            return $constraint;
        }

        foreach ($variable->bounds->lower_bounds as $i => $lower_bound) {
            // Psalm 7 mints no variable for a template that the constructor arguments bind to `mixed`
            if ($i < $variable->bounds->initial_lower_bound_count && $lower_bound->type->hasMixed()) {
                return $lower_bound->type;
            }
        }

        $resolved = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
            $variable->bounds->lower_bounds,
            $codebase,
        );

        // a later `mixed` tells nothing about the shape the variable stands for: the declared constraint is the best
        // knowledge available, as for a template inferred as `mixed` (TemplateInferredTypeReplacer)
        return $resolved->isMixed() && $constraint !== null && !$constraint->isMixed() ? $constraint : $resolved;
    }

    /**
     * A variable is its bounds, which every occurrence shares: two variables of the same name can come from
     * different trackers (one per namespace block of a file)
     */
    private static function getUnrollingKey(TTypeVariable $variable): string
    {
        return $variable->bounds !== null ? '#' . spl_object_id($variable->bounds) : $variable->name;
    }

    /**
     * Atomics of the same key (`array<int, int>` resolved next to `array<int, string>`) are combined, not overwritten
     *
     * @param non-empty-list<Atomic> $atomic_types
     * @return non-empty-array<string, Atomic>
     */
    private static function keyAtomics(array $atomic_types, ?Codebase $codebase): array
    {
        $keyed_types = [];

        foreach ($atomic_types as $atomic_type) {
            $key = $atomic_type->getKey();

            if (isset($keyed_types[$key])) {
                return TypeCombiner::combine($atomic_types, $codebase)->getAtomicTypes();
            }

            $keyed_types[$key] = $atomic_type;
        }

        return $keyed_types;
    }
}
