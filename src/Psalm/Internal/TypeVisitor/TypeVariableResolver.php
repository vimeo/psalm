<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\IntMask;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_key_first;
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
     * A variable minted for an empty construction (e.g. `new Collection()`)
     * stands for `never`; the two flags select how such variables are treated
     * relative to every other variable:
     *
     * @param bool $only_never_bound resolve only those, leaving every other
     *      variable live
     * @param bool $keep_never_bound leave those live, resolving every other
     *      variable
     * @param bool $construction_site_only resolve through the construction-site
     *      bounds only; a read of the values the variable stands for (e.g. the
     *      elements a callback receives) must count every value that flowed in
     * @param ?bool $from_call resolve only the variables of the results of calls, or with false only the others
     * @param bool $only_in_arrays resolve what arrays hold, leaving what objects hold live
     * @param bool $cycles_as_mixed replace a variable met again in its own bounds with `mixed`, rather than keep it
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ?Codebase $codebase,
        private readonly bool $only_never_bound = false,
        private readonly bool $keep_never_bound = false,
        private readonly bool $construction_site_only = true,
        private readonly ?bool $from_call = null,
        private readonly bool $only_in_arrays = false,
        private readonly bool $cycles_as_mixed = false,
    ) {
    }

    /**
     * Resolves only the top-level type variables of a union — the shape a value
     * that is itself a bare type variable stands for, including every value
     * that flowed into it since its construction — while leaving variables
     * nested inside other atomics (e.g. `Box<`_0>`) untouched, so those can
     * still accumulate bounds. Returns the union unchanged when it has no
     * top-level variable to resolve.
     *
     * Used where a value is read out of a construction (an item of its
     * `list<`_0>`, the return of a call), since most uses of a value only know
     * concrete types. The value keeps no link to the variable: what its uses
     * require doesn't constrain a later widening of the construction, and a
     * foreach item doesn't see what the loop body adds (the `knownLimit` cases
     * of TypeVariableTest).
     *
     * @param ?bool $from_call resolve only the variables of the results of calls, or with false only the others
     * @psalm-external-mutation-free
     */
    public static function resolveTopLevel(Union $type, ?Codebase $codebase, ?bool $from_call = null): Union
    {
        $resolved_types = self::resolveAtomics(
            $type->getAtomicTypes(),
            $codebase,
            false,
            false,
            false,
            from_call: $from_call,
        );

        if ($resolved_types === null) {
            return $type;
        }

        return IntMask::forgetUnfitBits($type->setTypes(self::keyAtomics($resolved_types, $codebase)));
    }

    /**
     * The type an assertion compares a value with: a variable stands for the values given to it so far. It is null if
     * nothing is known of them, where the assertion says nothing.
     *
     * @psalm-external-mutation-free
     */
    public static function resolveAsserted(Union $type, ?Codebase $codebase): ?Union
    {
        $resolved_type = self::resolveTopLevel($type, $codebase);

        return $resolved_type !== $type && ($resolved_type->hasMixed() || $resolved_type->isNever())
            ? null
            : $resolved_type;
    }

    /**
     * Replaces the variables the arrays of a type hold with the values they stand for so far, leaving those of
     * objects live. The variables are resolved where this is called, not where the array was read: what is added to
     * the collection it was read from before then counts too.
     */
    public static function resolveInArrays(Union $type, ?Codebase $codebase): Union
    {
        if ($type->hasArray()) {
            (new self($codebase, construction_site_only: false, only_in_arrays: true))->traverse($type);
        }

        return $type;
    }

    /**
     * Replaces the variables of the results of calls with the values they stand for so far, to compare the type: a
     * variable met again in its own bounds is kept, as `mixed` would compare differently
     */
    public static function resolveCallResults(Union $type, Codebase $codebase): Union
    {
        (new self($codebase, construction_site_only: false, from_call: true))->traverse($type);

        return $type;
    }

    /**
     * The type as a message shows it: `Box<int>` for a `Box<`_0>` a call returned, whose variable holds an int, and
     * `Box<Box<mixed>>` for a box that holds itself, as in the docblocks Psalter writes
     *
     * @param ?bool $from_call resolve only the variables of the results of calls, or with null every variable
     */
    public static function resolveForMessage(Union $type, Codebase $codebase, ?bool $from_call = true): Union
    {
        (new self($codebase, construction_site_only: false, from_call: $from_call, cycles_as_mixed: true))
            ->traverse($type);

        return $type;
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
     * @param non-empty-array<Atomic> $atomic_types
     * @param bool $only_never_bound resolve only variables minted for an empty construction
     * @param bool $keep_never_bound leave variables minted for an empty construction live
     * @param bool $construction_site_only resolve through the construction-site bounds only
     * @param array<string, true> $unrolling the variables being unrolled further up the stack
     * @param ?bool $from_call resolve only the variables of the results of calls, or with false only the others
     * @return non-empty-list<Atomic>|null
     * @psalm-external-mutation-free
     */
    private static function resolveAtomics(
        array $atomic_types,
        ?Codebase $codebase,
        bool $only_never_bound,
        bool $keep_never_bound,
        bool $construction_site_only,
        array $unrolling = [],
        ?bool $from_call = null,
    ): ?array {
        $resolved_types = [];
        $changed = false;

        foreach ($atomic_types as $atomic_type) {
            if (!$atomic_type instanceof TTypeVariable
                || isset($unrolling[self::getUnrollingKey($atomic_type)])
                || ($from_call !== null && $from_call !== ($atomic_type->bounds->from_call ?? false))
                || ($only_never_bound && !$atomic_type->isNeverBound())
                || ($keep_never_bound && $atomic_type->isNeverBound())
                || ($resolved = $atomic_type->getResolvedType($codebase, $construction_site_only)) === null
            ) {
                $resolved_types[] = $atomic_type;
                continue;
            }

            $changed = true;

            $nested_unrolling = $unrolling;
            $nested_unrolling[self::getUnrollingKey($atomic_type)] = true;

            $resolved_atomics = self::resolveAtomics(
                $resolved->getAtomicTypes(),
                $codebase,
                $only_never_bound,
                $keep_never_bound,
                $construction_site_only,
                $nested_unrolling,
                $from_call,
            ) ?? array_values($resolved->getAtomicTypes());

            foreach ($resolved_atomics as $resolved_atomic) {
                $resolved_types[] = $resolved_atomic;
            }
        }

        if (!$changed) {
            return null;
        }

        return $resolved_types;
    }

    /**
     * A variable is its bounds, which every occurrence shares: two variables of the same name can come from
     * different trackers (one per namespace block of a file)
     *
     * @psalm-pure
     */
    private static function getUnrollingKey(TTypeVariable $variable): string
    {
        return $variable->bounds !== null ? "#" . spl_object_id($variable->bounds) : $variable->name;
    }

    /**
     * Atomics of the same key (`array<int, int>` resolved next to `array<int, string>`) are combined, not overwritten
     *
     * @param non-empty-list<Atomic> $atomic_types
     * @return non-empty-array<string, Atomic>
     * @psalm-external-mutation-free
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

    /**
     * @template T as TypeNode
     * @param T $node
     * @param-out T $node
     */
    #[Override]
    public function traverse(TypeNode &$node): bool
    {
        if ($this->cycles_as_mixed
            && $node instanceof TTypeVariable
            && isset($this->unrolling[self::getUnrollingKey($node)])
        ) {
            /** @var T $node */
            $node = new TMixed();

            return true;
        }

        $result = parent::traverse($node);

        // a list whose element variable resolved to `never` is the empty
        // array, the same shape template replacement gives `list<never>`
        // (TKeyedArray::make); the analysis of emptiness relies on it
        if ($node instanceof TKeyedArray
            && count($node->properties) === 1
            && $node->properties[array_key_first($node->properties)]->isNever()
            && ($node->fallback_params === null || $node->fallback_params[1]->isNever())
        ) {
            $never = $node->properties[array_key_first($node->properties)]->setPossiblyUndefined(false);
            /** @var T $node */
            $node = new TArray([$never, $never], $node->from_docblock);
        }

        return $result;
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Union) {
            return $this->only_in_arrays && !$type instanceof TArray && !$type instanceof TKeyedArray
                ? self::DONT_TRAVERSE_CHILDREN
                : null;
        }

        // the members are traversed here: only what a variable resolves to is traversed with that variable kept,
        // so `T|array<int, T>` still resolves the `T` of its array. A type several variables share as their bound
        // is traversed once, or bounds shared along a chain of variables are expanded exponentially often; it is
        // the same object, as types equal by id (`non-empty-array`s of different counts) are combined below
        $atomic_types = [];
        $changed = false;
        /** @var array<int, array{Atomic, array<string, true>}> */
        $replacements = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $resolved_atomics = $atomic_type instanceof TTypeVariable
                ? self::resolveAtomics(
                    [$atomic_type],
                    $this->codebase,
                    $this->only_never_bound,
                    $this->keep_never_bound,
                    $this->construction_site_only,
                    $this->unrolling,
                    $this->from_call,
                )
                : null;

            if ($resolved_atomics === null) {
                $original_atomic_type = $atomic_type;
                $this->traverse($atomic_type);
                $changed = $changed || $atomic_type !== $original_atomic_type;
                $atomic_types[] = $atomic_type;

                continue;
            }

            /** @var TTypeVariable $atomic_type */
            $this->resolved_a_variable = true;
            $changed = true;

            foreach ($resolved_atomics as $resolved_atomic) {
                $replacements[spl_object_id($resolved_atomic)][0] = $resolved_atomic;
                $replacements[spl_object_id($resolved_atomic)][1][self::getUnrollingKey($atomic_type)] = true;
            }
        }

        $outer_unrolling = $this->unrolling;

        foreach ($replacements as [$resolved_atomic, $variable_names]) {
            $this->unrolling = $outer_unrolling + $variable_names;
            $this->traverse($resolved_atomic);
            $atomic_types[] = $resolved_atomic;
        }

        $this->unrolling = $outer_unrolling;

        if ($changed && $atomic_types !== []) {
            // rebuild through the builder so the union's own properties survive:
            // a `list<T>` is a keyed array whose first entry is a *possibly
            // undefined* `T`, and constructing a bare `new Union` here would drop
            // that flag and silently turn the list into a non-empty-list
            $type = IntMask::forgetUnfitBits($type->setTypes(self::keyAtomics($atomic_types, $this->codebase)));
        }

        return self::DONT_TRAVERSE_CHILDREN;
    }
}
