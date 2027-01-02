<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\ContainsTypeVariableVisitor;
use Psalm\Internal\TypeVisitor\DetailsMissingFromIdCollector;
use Psalm\Internal\TypeVisitor\LiteralStringHasher;
use Psalm\Internal\TypeVisitor\OwnTemplatesRemover;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\ArgumentTypeCoercion;
use Psalm\Issue\IncompatibleTypeParameters;
use Psalm\Issue\MixedArgumentTypeCoercion;
use Psalm\Issue\MixedPropertyTypeCoercion;
use Psalm\Issue\MixedReturnTypeCoercion;
use Psalm\Issue\PropertyTypeCoercion;
use Psalm\IssueBuffer;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_filter;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_splice;
use function array_unique;
use function count;
use function implode;
use function json_encode;
use function usort;

use const JSON_THROW_ON_ERROR;

/**
 * Tracks the type variables minted in a top-level function-like (or in the
 * statements of a file's global scope), accumulating constraints on each
 * until the function-like has been analyzed, at which point the lower and
 * upper bounds of every variable are reconciled with each other.
 *
 * One tracker is shared between a function-like and any closures nested
 * within it, so a constraint recorded inside a closure still reconciles when
 * the outermost function-like completes.
 *
 * @internal
 */
final class TypeVariableTracker
{
    /** @var array<string, TypeVariableBounds> */
    private array $bounds = [];

    /**
     * The recording order of each position that recorded bounds, kept from its first time so a loop body analyzed
     * again doesn't move its bounds after the ones that follow it
     *
     * @var array<string, int>
     */
    private array $position_orders = [];

    /**
     * The upper bounds compared since addBounds() recorded a bound, by their variable and their type
     *
     * @var array<string, true>
     */
    private array $compared_upper_bounds = [];

    public function __construct(private readonly Codebase $codebase)
    {
    }

    /**
     * The type variables of the templates of a call or a `new`, by the expression and the template, then by the types
     * the arguments gave it
     *
     * @var array<string, array<string, TTypeVariable>>
     */
    private array $minted_variables = [];

    /**
     * The expression and the template each type variable of a `new`, or of a call given nothing, was minted for, by its
     * name
     *
     * @var array<string, string>
     */
    private array $templates_of_new = [];

    /**
     * The templates of a `new` whose objects are given values later (`$box->set('a')`) that the arguments didn't give
     *
     * @var array<string, true>
     */
    private array $templates_given_values = [];

    /**
     * The number of the last reuse of a type variable of each template, see getMintedVariable()
     *
     * @var array<string, int>
     */
    private array $last_reuses = [];

    private int $reuse_count = 0;

    /**
     * Mints a fresh type variable name, registering its bound storage.
     *
     * @psalm-external-mutation-free
     */
    public function addVariable(TypeVariableBounds $bounds): string
    {
        $name = '`_' . count($this->bounds);
        $this->bounds[$name] = $bounds;
        return $name;
    }

    /**
     * The type variable an expression analyzed before, in a loop or for another type of a union, was given for the
     * same types: a new one each time would add a type to the union the result is in (`$query = $query->map(...)`,
     * `$items[$id] = new ArrayIterator($items[$id])`).
     *
     * Null if there is none, or if later code gives the objects of the `new` values its arguments didn't
     * (`$box->set('a')`), which the new one doesn't have yet. The result of a call keeps its variable, unless the call
     * was given nothing for the template (`collect()`).
     *
     * @param string $template the expression and the template
     * @param string $types what the arguments gave the template
     * @psalm-external-mutation-free
     */
    public function getMintedVariable(string $template, string $types): ?Union
    {
        if (!isset($this->minted_variables[$template][$types]) || isset($this->templates_given_values[$template])) {
            return null;
        }

        $this->last_reuses[$template] = ++$this->reuse_count;

        return new Union([$this->minted_variables[$template][$types]]);
    }

    /**
     * @param string $template see getMintedVariable()
     * @param string $types see getMintedVariable()
     * @psalm-external-mutation-free
     */
    public function mintVariable(string $template, string $types, TypeVariableBounds $bounds): Union
    {
        $type_variable = new TTypeVariable($this->addVariable($bounds), $bounds);
        $this->minted_variables[$template][$types] = $type_variable;

        // `collect()` makes an object from nothing, as `new Collection()` does
        if (!$bounds->from_call
            || array_all($bounds->lower_bounds, static fn(TemplateBound $bound): bool => $bound->type->isNever())
        ) {
            $this->templates_of_new[$type_variable->name] = $template;
        }

        return new Union([$type_variable]);
    }

    /**
     * The id of a type with what it leaves out: the end of long strings and the sizes of arrays
     */
    public static function getFullId(Union $type): string
    {
        $details = new DetailsMissingFromIdCollector();
        $details->traverse($type);
        (new LiteralStringHasher())->traverse($type);

        return $type->getId() . json_encode($details->getDetails(), JSON_THROW_ON_ERROR);
    }

    /**
     * @psalm-mutation-free
     */
    public function getReuseCount(): int
    {
        return $this->reuse_count;
    }

    /**
     * Whether a `new` got the type variable of its earlier objects since the count was $reuse_count, and later code
     * gives them values: one given to an earlier object (`$previous->set('a')`) is in the type of the new one too. The
     * `new` gets a variable of its own if it's analyzed again.
     *
     * @psalm-mutation-free
     */
    public function hasOutdatedReuseSince(int $reuse_count): bool
    {
        return array_any(
            $this->last_reuses,
            fn(int $last_reuse, string $template): bool => $last_reuse > $reuse_count
                && isset($this->templates_given_values[$template]),
        );
    }

    /**
     * Whether any type variable has been minted in the tracked function-like
     * so far; when none has, no type can mention one.
     *
     * @psalm-mutation-free
     */
    public function hasVariables(): bool
    {
        return $this->bounds !== [];
    }

    /**
     * Transfers bounds recorded by a type comparison, stamping each with the
     * position of the expression that produced them. Bounds for unknown
     * variables are silently dropped.
     *
     * The suppressions in effect at that position are kept with the bounds, so
     * an issue raised against them at reconciliation honours a statement-level
     * `@psalm-suppress` the way the eagerly reported issue would have.
     *
     * @param list<array{string, TemplateBound}> $lower
     * @param list<array{string, TemplateBound}> $upper
     * @param array<string> $suppressed_issues
     */
    public function addBounds(
        array $lower,
        array $upper,
        ?CodeLocation $pos,
        array $suppressed_issues = [],
    ): void {
        $recorded_order = 0;

        if ($pos !== null) {
            $position_key = $pos->file_path . ':' . $pos->raw_file_start . ':' . $pos->raw_file_end;
            $recorded_order = $this->position_orders[$position_key] ??= count($this->position_orders) + 1;
        }

        foreach ([[true, $lower], [false, $upper]] as [$is_lower, $recorded_bounds]) {
            foreach ($recorded_bounds as [$name, $bound]) {
                if (isset($this->bounds[$name])) {
                    $bound->recordAt($pos, $suppressed_issues, $recorded_order);
                    $this->compared_upper_bounds = [];
                    $this->record($name, $bound, $is_lower);
                }
            }
        }
    }

    private function record(string $name, TemplateBound $bound, bool $is_lower): void
    {
        if ($is_lower) {
            $has_type_variable = self::hasTypeVariable($bound);
            $this->bounds[$name]->addLowerBound($bound);

            $template = $this->templates_of_new[$name] ?? null;

            if ($template !== null && !$this->isHeldByArguments($bound, $this->bounds[$name])) {
                $this->templates_given_values[$template] = true;
            }

            if ($has_type_variable) {
                foreach ($this->bounds[$name]->upper_bounds as $upper_bound) {
                    if (!self::hasTypeVariable($upper_bound)) {
                        $this->addBoundsBetween($name, $bound, $upper_bound);
                    }
                }
            }

            return;
        }

        $this->bounds[$name]->upper_bounds[] = $bound;

        if (!self::hasTypeVariable($bound)) {
            foreach ($this->bounds[$name]->lower_bounds as $lower_bound) {
                if (self::hasTypeVariable($lower_bound)) {
                    $this->addBoundsBetween($name, $lower_bound, $bound);
                }
            }
        }
    }

    /**
     * Whether the variable would stand for the same type without the value, for what the arguments of the `new` gave it
     */
    private function isHeldByArguments(TemplateBound $value, TypeVariableBounds $bounds): bool
    {
        $argument_bounds = array_slice($bounds->lower_bounds, 0, $bounds->initial_lower_bound_count);

        if ($argument_bounds === [] || self::hasTypeVariable($value)) {
            return false;
        }

        $type = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($argument_bounds, $this->codebase);
        $type_with_value = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
            [...$argument_bounds, $value],
            $this->codebase,
        );

        return self::getFullId($type_with_value) === self::getFullId($type);
    }

    /**
     * A type variable stands between what flows into it and what it flows to, so what flows in has to be what it
     * flows to. When the value has type variables and what it flows to is concrete, its variables are bound now
     * rather than only once the bounds are reconciled, so that a read before then resolves them (a `new WeakMap()`
     * stored in a `new WeakMap()` that a typed property holds).
     *
     * Objects that hold each other, given as a recursive type, put the same upper bound on their variables again and
     * again: it is recorded once.
     */
    private function addBoundsBetween(string $name, TemplateBound $lower, TemplateBound $upper): void
    {
        $comparison_result = new TypeComparisonResult();

        if (!UnionTypeComparator::isContainedBy(
            $this->codebase,
            $lower->type,
            $upper->type,
            false,
            false,
            $comparison_result,
        )) {
            return;
        }

        $this->compared_upper_bounds[$name . ':' . $upper->type->getId()] = true;

        foreach (self::getNestedBounds($comparison_result, $lower) as [$nested_name, $is_lower, $nested_bound]) {
            if (isset($this->bounds[$nested_name])
                && ($is_lower
                    || !isset($this->compared_upper_bounds[$nested_name . ':' . $nested_bound->type->getId()]))
            ) {
                $this->record($nested_name, $nested_bound, $is_lower);
            }
        }
    }

    /**
     * What a lower bound held by an upper bound puts on the variables they name (`list{'a'}` held by `list<T>` puts
     * `'a'` below `T`): the name of the variable, whether the bound is a lower one, and the bound. A violation is
     * reported where the value that causes it was given.
     *
     * @return list<array{string, bool, TemplateBound}>
     */
    private static function getNestedBounds(TypeComparisonResult $comparison_result, TemplateBound $lower_bound): array
    {
        $nested_bounds = [];

        foreach ([
            [true, $comparison_result->type_variable_lower_bounds],
            [false, $comparison_result->type_variable_upper_bounds],
        ] as [$is_lower, $recorded_bounds]) {
            foreach ($recorded_bounds as [$name, $bound]) {
                $bound->recordAt($lower_bound->pos, $lower_bound->suppressed_issues, $lower_bound->recorded_order);

                $nested_bounds[] = [$name, $is_lower, $bound];
            }
        }

        return $nested_bounds;
    }

    private static function hasTypeVariable(TemplateBound $bound): bool
    {
        $bound->has_type_variable ??= (new ContainsTypeVariableVisitor())->isIn($bound->type);

        return $bound->has_type_variable;
    }

    /**
     * Transfers the bounds recorded while checking a value assigned to a property against its declared type; a value
     * that only reaches an upper bound through mixed is reported as MixedPropertyTypeCoercion at reconciliation.
     *
     * @param array<string> $suppressed_issues
     */
    public function addPropertyAssignmentBounds(
        TypeComparisonResult $comparison_result,
        string $property_id,
        CodeLocation $pos,
        array $suppressed_issues,
    ): void {
        foreach ($comparison_result->type_variable_upper_bounds as [$_, $upper_bound]) {
            $upper_bound->property_requirement_id = $property_id;
        }

        foreach ($comparison_result->type_variable_lower_bounds as [$_, $lower_bound]) {
            $lower_bound->property_value_id = $property_id;
        }

        $this->addBounds(
            $comparison_result->type_variable_lower_bounds,
            $comparison_result->type_variable_upper_bounds,
            $pos,
            $suppressed_issues,
        );
    }

    /**
     * How many lower and upper bounds each variable has so far.
     *
     * @return array<string, array{int, int}>
     * @psalm-mutation-free
     */
    public function snapshotBounds(): array
    {
        return array_map(
            static fn(TypeVariableBounds $bounds): array => [
                count($bounds->lower_bounds),
                count($bounds->upper_bounds),
            ],
            $this->bounds,
        );
    }

    /**
     * Drops the bounds recorded between two calls to snapshotBounds() (or since
     * the first one, without the second) by analyses whose results are
     * discarded (a loop pass followed by another one, a pre-analysis) on the
     * variables minted before them. A variable minted by such an analysis
     * keeps its bounds: the types it is in can outlive it, and only the
     * analysis that minted it constrains them.
     *
     * @param array<string, array{int, int}> $from
     * @param array<string, array{int, int}>|null $to
     */
    public function discardBoundsRecordedBetween(array $from, ?array $to = null): void
    {
        foreach ($from as $name => [$lower_from, $upper_from]) {
            if (!isset($this->bounds[$name])) {
                continue;
            }

            $bounds = $this->bounds[$name];

            [$lower_to, $upper_to] = $to[$name] ?? [count($bounds->lower_bounds), count($bounds->upper_bounds)];

            array_splice($bounds->lower_bounds, $lower_from, $lower_to - $lower_from);
            array_splice($bounds->upper_bounds, $upper_from, $upper_to - $upper_from);
        }
    }

    /**
     * Resolves any top-level type variables in a union through the bounds
     * attached to them: the union of the lower bounds recorded so far, or the
     * constraint the variable was minted with when nothing has bound it from
     * below. Used where a concrete shape is required (property reads, method
     * call returns); the variable itself stays in the object's type params,
     * so later uses still constrain it.
     *
     * @psalm-external-mutation-free
     * @psalm-suppress ImpureMethodCall the resolver only mutates itself and the
     *      union it is handed
     */
    public static function resolveTypeVariables(Union $type, ?Codebase $codebase): Union
    {
        $resolved = self::doResolveTypeVariables($type, $codebase, []);

        if (LeafTypes::isLeafUnion($resolved)) {
            return $resolved;
        }

        // A variable minted for an empty construction stands for `never`
        // wherever it is nested as well: a `list<T>` read off an empty
        // collection is an empty list, and the surrounding analysis can
        // only see that once the variable has become `never`. Variables
        // bound to something stay live in there for later constraints.
        // The object a call made from no value can still be given some: only
        // what an array holds of it is `never` (below).
        $nested_resolver = new TypeVariableResolver($codebase, true, from_call: false);
        $nested_resolver->traverse($resolved);

        // An array is a copy: adding to it doesn't add to the collection it
        // was read from. So it holds the values the variable of a call's
        // result has, which every function that takes an array can read.
        if ($resolved->hasArray()) {
            $array_resolver = new TypeVariableResolver(
                $codebase,
                construction_site_only: false,
                from_call: true,
                only_in_arrays: true,
            );
            $array_resolver->traverse($resolved);
        }

        return $resolved;
    }

    /**
     * @param array<string, true> $seen names currently being resolved, so a
     *      cyclic bound (`_a` bounded by `_b` bounded by `_a`) stops instead of
     *      recursing forever.
     * @psalm-external-mutation-free
     */
    private static function doResolveTypeVariables(Union $type, ?Codebase $codebase, array $seen): Union
    {
        if (!array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TTypeVariable,
        )) {
            return $type;
        }

        $resolved_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $resolved = null;

            if ($atomic_type instanceof TTypeVariable && !isset($seen[$atomic_type->name])) {
                $resolved = $atomic_type->getResolvedType($codebase, false);

                // A bound may itself be, or contain, another type variable
                // (`_b` whose bound is `_a` whose bound is a concrete type).
                // Resolve through to the concrete bound so a single call reaches
                // a fixpoint, guarding against cyclic bounds.
                if ($resolved) {
                    $resolved = self::doResolveTypeVariables(
                        $resolved,
                        $codebase,
                        $seen + [$atomic_type->name => true],
                    );
                }
            }

            if ($resolved) {
                foreach ($resolved->getAtomicTypes() as $resolved_atomic_type) {
                    $resolved_types[] = $resolved_atomic_type;
                }
            } else {
                $resolved_types[] = $atomic_type;
            }
        }

        return IntMask::forgetUnfitBits(
            $type->setTypes(TypeCombiner::combine($resolved_types, $codebase)->getAtomicTypes()),
        );
    }

    /**
     * Reconciles every accumulated bound set, then clears the map so a
     * re-analysis of the same function-like starts fresh.
     *
     * @param array<string> $suppressed_issues
     */
    public function reconcile(
        CodeLocation $fallback_location,
        array $suppressed_issues,
    ): void {
        $codebase = $this->codebase;
        $all_bounds = $this->bounds;
        $this->bounds = [];
        $this->position_orders = [];
        $this->minted_variables = [];
        $this->templates_of_new = [];
        $this->templates_given_values = [];
        $this->last_reuses = [];

        // a bound may name another variable (the `list<TItem>` bounding `TList` in a `new Lists()`), which was
        // minted before it: going from the latest variable back, what the bounds of the others put on a variable
        // is known before it is reconciled
        $nested_lower_bounds = [];
        $nested_upper_bounds = [];

        foreach (array_reverse($all_bounds, true) as $name => $bounds) {
            $upper_bounds = $bounds->upper_bounds;

            // a bound that names the variable itself (`T of Comparable<T>`) is checked for what the variable holds
            if ($bounds->lower_bounds) {
                foreach ($upper_bounds as $i => $upper_bound) {
                    if (self::hasTypeVariable($upper_bound)
                        && (new ContainsTypeVariableVisitor($name))->isIn($upper_bound->type)
                    ) {
                        $resolved_bound = clone $upper_bound;
                        (new TypeVariableResolver($codebase, false, false, false))->traverse($resolved_bound->type);
                        $upper_bounds[$i] = $resolved_bound;
                    }
                }
            }

            $nested_bounds = self::reconcileLowerBoundsWithUpperBounds(
                $codebase,
                [...$bounds->lower_bounds, ...$nested_lower_bounds[$name] ?? []],
                [...$upper_bounds, ...$nested_upper_bounds[$name] ?? []],
                $fallback_location,
                $suppressed_issues,
            );

            unset($all_bounds[$name], $nested_lower_bounds[$name], $nested_upper_bounds[$name]);

            foreach ($nested_bounds as [$nested_name, $is_lower, $nested_bound]) {
                if (!isset($all_bounds[$nested_name])) {
                    continue;
                }

                if ($is_lower) {
                    $nested_lower_bounds[$nested_name][] = $nested_bound;
                } else {
                    $nested_upper_bounds[$nested_name][] = $nested_bound;
                }
            }
        }
    }

    /**
     * Reconciles the lower/upper/equality bounds accumulated for a type
     * variable, raising IncompatibleTypeParameters when they cannot hold
     * simultaneously.
     *
     * Valid constraints:
     *
     *   T <: int|float, T >: int --- implies T is an int
     *   T = int --- implies T is an int
     *
     * Invalid constraints:
     *
     *   T <: int|string, T >: string|float --- implies T <: int and T >: float,
     *   which is impossible
     *   T = int, T >: string --- implies T is an int that holds a string
     *
     * @param list<TemplateBound> $lower_bounds
     * @param list<TemplateBound> $upper_bounds
     * @param array<string> $suppressed_issues
     * @return list<array{string, bool, TemplateBound}> see getNestedBounds()
     */
    private static function reconcileLowerBoundsWithUpperBounds(
        Codebase $codebase,
        array $lower_bounds,
        array $upper_bounds,
        CodeLocation $fallback_location,
        array $suppressed_issues,
    ): array {
        $nested_bounds = [];
        $has_issue = false;

        $content_lower_bounds = array_filter(
            $lower_bounds,
            static fn(TemplateBound $bound): bool => !$bound->from_invariant_argument_mirror,
        );

        foreach ($content_lower_bounds ?: $lower_bounds as $lower_bound) {
            if ($lower_bound->from_constraint_fallback) {
                // the constraint standing in for an argument that was
                // rejected as invalid says nothing about the content, and
                // that argument has already been reported
                continue;
            }

            foreach ($upper_bounds as $upper_bound) {
                $comparison_result = new TypeComparisonResult();

                if (UnionTypeComparator::isContainedBy(
                    $codebase,
                    $lower_bound->type,
                    $upper_bound->type,
                    false,
                    false,
                    $comparison_result,
                )) {
                    $nested_bounds = [...$nested_bounds, ...self::getNestedBounds($comparison_result, $lower_bound)];
                } elseif (self::reportViolatedUpperBound(
                    $lower_bound,
                    $upper_bound,
                    $comparison_result,
                    $fallback_location,
                    $suppressed_issues,
                )) {
                    $has_issue = true;
                }
            }
        }

        if (!$has_issue && $content_lower_bounds) {
            $has_issue = self::reportConflictingRequirements(
                $codebase,
                $upper_bounds,
                $fallback_location,
                $suppressed_issues,
            );
        }

        if (!$has_issue && count($lower_bounds) > 1) {
            $bounds_with_equality = array_filter(
                $lower_bounds,
                static fn(TemplateBound $bound): bool => $bound->equality_bound_classlike !== null,
            );

            if ($bounds_with_equality === []) {
                return $nested_bounds;
            }

            $has_issue = self::reportValuesOutsideOfEqualityBounds(
                $codebase,
                $lower_bounds,
                $bounds_with_equality,
                $fallback_location,
                $suppressed_issues,
            );
        }

        if (!$has_issue) {
            self::reportConflictsWithExactUpperBounds(
                $codebase,
                $upper_bounds,
                $fallback_location,
                $suppressed_issues,
            );
        }

        return $nested_bounds;
    }

    /**
     * Reports a lower bound an upper bound doesn't hold, unless it only fails to through a mixed that is tolerated.
     *
     * @param array<string> $suppressed_issues
     */
    private static function reportViolatedUpperBound(
        TemplateBound $lower_bound,
        TemplateBound $upper_bound,
        TypeComparisonResult $comparison_result,
        CodeLocation $fallback_location,
        array $suppressed_issues,
    ): bool {
        // a value passed or assigned after the requirement was set
        // (`$this->p = new Coll(); $this->p->add($v)`) is reported
        // there, as the issue the eager template model reported there
        $lower_bound_is_later = $lower_bound->recorded_order > $upper_bound->recorded_order
            && ($lower_bound->from_argument_value || $lower_bound->property_value_id !== null);

        // argument requirements, and any requirement a mixed value reaches, point
        // at the later of the two positions; return types and constraints point
        // at where the value entered
        $is_reported_at_requirement = !$lower_bound_is_later
            && ($upper_bound->from_argument_requirement || $comparison_result->type_coerced_from_mixed);
        $pos = $is_reported_at_requirement
            ? ($upper_bound->pos ?? $lower_bound->pos ?? $fallback_location)
            : ($lower_bound->pos ?? $upper_bound->pos ?? $fallback_location);

        // suppressions in effect where either bound was recorded
        // apply to the issue, as the statement-level suppression
        // of an eagerly reported coercion would have (the keys are
        // the suppressions' source offsets, which mark them as used);
        // those of the construction only apply to what is reported there
        foreach ([$upper_bound, $lower_bound] as $bound) {
            if ($bound->recorded_order > 0 || $pos === $bound->pos) {
                $suppressed_issues += $bound->suppressed_issues;
            }
        }

        $message = 'Type ' . $lower_bound->type->getId() . ' should be a subtype of ' . $upper_bound->type->getId();

        if ($comparison_result->type_coerced_from_mixed) {
            // a value that entered the variable as mixed (e.g. `new Box($mixed)`)
            // and is then required to be something concrete by an argument,
            // property or return position gets the same Mixed*TypeCoercion the
            // eager template model reported for `Box<mixed>` in that position
            // (a return position, as before, tolerates a template resolved
            // through its `as mixed` constraint); any other bound inferred
            // through mixed gets the same loose gate Psalm applies when binding
            // templates from mixed arguments
            if (!$upper_bound->from_argument_requirement
                && $upper_bound->property_requirement_id === null
                && (!$upper_bound->from_return_requirement || $comparison_result->type_coerced_from_as_mixed)
            ) {
                return false;
            }

            self::reportMixedCoercion(
                $message,
                $pos,
                $lower_bound,
                $upper_bound,
                $lower_bound_is_later,
                $suppressed_issues,
            );

            return true;
        }

        [$from_argument, $property_id] = $lower_bound_is_later
            ? [$lower_bound->from_argument_value, $lower_bound->property_value_id]
            : [$upper_bound->from_argument_requirement, $upper_bound->property_requirement_id];

        self::reportMismatch(
            $message,
            $pos,
            $comparison_result,
            $from_argument,
            $property_id,
            $suppressed_issues,
        );

        return true;
    }

    /**
     * Reports what the object was given after an invariant argument of its constructor (`Box<T>`) said what the type
     * is. Arguments that say different things are reported where the constructor is called, and then say nothing of
     * what it can be given.
     *
     * @param list<TemplateBound> $lower_bounds
     * @param non-empty-array<int, TemplateBound> $bounds_with_equality
     * @param array<string> $suppressed_issues
     */
    private static function reportValuesOutsideOfEqualityBounds(
        Codebase $codebase,
        array $lower_bounds,
        array $bounds_with_equality,
        CodeLocation $fallback_location,
        array $suppressed_issues,
    ): bool {
        $fixed_ids = [];

        foreach ($bounds_with_equality as $bound) {
            if (!self::hasTypeVariable($bound)) {
                $fixed_ids[$bound->type->getId()] = true;
            }
        }

        if (count($fixed_ids) > 1) {
            return true;
        }

        $has_issue = false;

        foreach ($lower_bounds as $lower_bound) {
            if ($lower_bound->equality_bound_classlike !== null
                || array_all(
                    $bounds_with_equality,
                    static fn(TemplateBound $bound): bool => UnionTypeComparator::isContainedBy(
                        $codebase,
                        $lower_bound->type,
                        $bound->type,
                    ),
                )
            ) {
                continue;
            }

            $equality_ids = array_unique(array_map(
                static fn(TemplateBound $bound): string => $bound->type->getId(),
                $bounds_with_equality,
            ));

            $has_issue = true;

            IssueBuffer::maybeAdd(
                new IncompatibleTypeParameters(
                    'Incompatible types found for type variable (' . $lower_bound->type->getId()
                        . ' is not in ' . implode(', ', $equality_ids) . ')',
                    $lower_bound->pos ?? $fallback_location,
                ),
                $suppressed_issues + $lower_bound->suppressed_issues,
            );
        }

        return $has_issue;
    }

    /**
     * Reports the upper bounds that can't be the exact type another one requires, such as that of a declared return
     * type
     *
     * @param list<TemplateBound> $upper_bounds
     * @param array<string> $suppressed_issues
     */
    private static function reportConflictsWithExactUpperBounds(
        Codebase $codebase,
        array $upper_bounds,
        CodeLocation $fallback_location,
        array $suppressed_issues,
    ): void {
        foreach ($upper_bounds as $exact_bound) {
            if ($exact_bound->equality_bound_classlike === null) {
                continue;
            }

            foreach ($upper_bounds as $upper_bound) {
                if ($upper_bound !== $exact_bound
                    && !UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        $exact_bound->type,
                        $upper_bound->type,
                    )
                ) {
                    IssueBuffer::maybeAdd(
                        new IncompatibleTypeParameters(
                            'Incompatible types found for type variable (' . $upper_bound->type->getId()
                                . ' is not in ' . $exact_bound->type->getId() . ')',
                            $upper_bound->pos ?? $fallback_location,
                        ),
                        $suppressed_issues + $upper_bound->suppressed_issues + $exact_bound->suppressed_issues,
                    );
                }
            }
        }
    }

    /**
     * Reports an object required to have two different type arguments (`Box<Animal>`, then `Box<Dog>`), or one its
     * constructor's arguments don't allow (`Box<Animal>` for a callback that only takes a `Dog`), where the later
     * requirement is. What the object holds may fit them all.
     *
     * @param list<TemplateBound> $upper_bounds
     * @param array<string> $suppressed_issues
     */
    private static function reportConflictingRequirements(
        Codebase $codebase,
        array $upper_bounds,
        CodeLocation $fallback_location,
        array $suppressed_issues,
    ): bool {
        $requirements = array_filter(
            $upper_bounds,
            static fn(TemplateBound $bound): bool => $bound->from_invariant_argument,
        );
        usort(
            $requirements,
            static fn(TemplateBound $bound_a, TemplateBound $bound_b): int
                => $bound_a->recorded_order <=> $bound_b->recorded_order,
        );

        $earlier_bounds = array_filter(
            $upper_bounds,
            static fn(TemplateBound $bound): bool => $bound->from_constructor_argument,
        );
        // `$this` has the templates of its class in the type of a property, not in a declared return type
        $own_templates_remover = new OwnTemplatesRemover($codebase);
        $has_issue = false;

        foreach ($requirements as $requirement) {
            // whether the key an element is compared from is optional says nothing about the type
            $requirement_type = $requirement->type->setPossiblyUndefined(false, false);
            $own_templates_remover->traverse($requirement_type);

            foreach ($earlier_bounds as $earlier_bound) {
                $comparison_result = new TypeComparisonResult();
                $wider = $requirement;
                $narrower = $earlier_bound;
                $earlier_type = $earlier_bound->type->setPossiblyUndefined(false, false);
                $own_templates_remover->traverse($earlier_type);

                // as for a declared type, `Box<1|2>` is accepted as a `Box<int>`
                $is_compatible = $earlier_bound->type->containsAnyLiteral()
                    || UnionTypeComparator::isContainedBy(
                        $codebase,
                        $requirement_type,
                        $earlier_type,
                        false,
                        false,
                        $comparison_result,
                    );

                if ($is_compatible && !$earlier_bound->from_constructor_argument) {
                    $comparison_result = new TypeComparisonResult();
                    $wider = $earlier_bound;
                    $narrower = $requirement;

                    $is_compatible = UnionTypeComparator::isContainedBy(
                        $codebase,
                        $earlier_type,
                        $requirement_type,
                        false,
                        false,
                        $comparison_result,
                    );
                }

                if ($is_compatible) {
                    continue;
                }

                $bound_suppressed_issues = $suppressed_issues
                    + $requirement->suppressed_issues
                    + $earlier_bound->suppressed_issues;

                $message = 'Type ' . $wider->type->getId() . ' should be a subtype of ' . $narrower->type->getId();
                $pos = $requirement->pos ?? $fallback_location;

                if ($comparison_result->type_coerced_from_mixed) {
                    if ($requirement->from_return_requirement && $comparison_result->type_coerced_from_as_mixed) {
                        continue;
                    }

                    self::reportMixedCoercion(
                        $message,
                        $pos,
                        $wider,
                        $requirement,
                        false,
                        $bound_suppressed_issues,
                    );
                } else {
                    self::reportMismatch(
                        $message,
                        $pos,
                        $comparison_result,
                        $requirement->from_argument_requirement,
                        $requirement->property_requirement_id,
                        $bound_suppressed_issues,
                    );
                }

                $has_issue = true;

                continue 2;
            }

            $earlier_bounds[] = $requirement;
        }

        return $has_issue;
    }

    /**
     * A value that is only a parent type of what an argument or property position requires (`Box<Base>` where
     * `Box<Child>` is expected) is reported as the coercion the eager template model reported in that position, so
     * the same suppression covers it
     *
     * @param array<string> $suppressed_issues
     */
    private static function reportMismatch(
        string $message,
        CodeLocation $pos,
        TypeComparisonResult $comparison_result,
        bool $from_argument,
        ?string $property_id,
        array $suppressed_issues,
    ): void {
        if ($comparison_result->type_coerced && $from_argument) {
            $issue = new ArgumentTypeCoercion($message, $pos);
        } elseif ($comparison_result->type_coerced && $property_id !== null) {
            $issue = new PropertyTypeCoercion($message, $pos, $property_id);
        } else {
            $issue = new IncompatibleTypeParameters($message, $pos);
        }

        IssueBuffer::maybeAdd($issue, $suppressed_issues);
    }

    /**
     * Reports a lower bound that only reached a requirement through mixed, as
     * the coercion issue matching the later of the two positions.
     *
     * @param array<string> $suppressed_issues
     */
    private static function reportMixedCoercion(
        string $message,
        CodeLocation $pos,
        TemplateBound $lower_bound,
        TemplateBound $upper_bound,
        bool $lower_bound_is_later,
        array $suppressed_issues,
    ): void {
        if ($lower_bound_is_later) {
            $issue = $lower_bound->from_argument_value
                ? new MixedArgumentTypeCoercion($message, $pos)
                : new MixedPropertyTypeCoercion($message, $pos, (string) $lower_bound->property_value_id);
        } elseif ($upper_bound->from_argument_requirement) {
            $issue = new MixedArgumentTypeCoercion($message, $pos);
        } elseif ($upper_bound->from_return_requirement) {
            $issue = new MixedReturnTypeCoercion($message, $pos);
        } else {
            $issue = new MixedPropertyTypeCoercion(
                $message,
                $pos,
                (string) $upper_bound->property_requirement_id,
            );
        }

        IssueBuffer::maybeAdd($issue, $suppressed_issues);
    }
}
