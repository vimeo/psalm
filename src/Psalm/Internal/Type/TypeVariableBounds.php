<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type\TaintKind;

use function array_map;
use function count;

/**
 * Bounds accumulated for a type variable: constraints recorded while a
 * TTypeVariable flows through a function body, reconciled against each other
 * when the surrounding function-like has been analyzed.
 *
 * @internal
 * @psalm-mutable
 */
final class TypeVariableBounds
{
    /**
     * How many of the lower bounds were inferred at the construction site
     * (the rest were recorded by later uses).
     */
    public readonly int $initial_lower_bound_count;

    /**
     * Invalid mixed values and the declared constraints they failed; these values do not bind the variable.
     *
     * @var list<array{TemplateBound, TemplateBound, Comparator\TypeComparisonResult}>
     */
    public array $rejected_mixed_bounds = [];

    /**
     * @param list<TemplateBound> $lower_bounds
     * @param list<TemplateBound> $upper_bounds
     * @param bool $from_call whether the variable stands for a template of a called function-like: a use that what
     *     the arguments gave it doesn't fit is reported there, and only what later uses add is left to reconciliation
     * @psalm-mutation-free
     */
    public function __construct(
        public array $lower_bounds = [],
        public array $upper_bounds = [],
        public readonly bool $from_call = false,
    ) {
        $this->initial_lower_bound_count = count($lower_bounds);

        $this->lower_bounds = array_map($this->getMarkedLowerBound(...), $lower_bounds);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addLowerBound(TemplateBound $lower_bound): void
    {
        $this->lower_bounds[] = $this->getMarkedLowerBound($lower_bound);
    }

    /**
     * A lower bound is only what is known to have reached the variable: its constraint is what can reach it, such as
     * in a function the object is passed to
     *
     * @psalm-mutation-free
     */
    private function getMarkedLowerBound(TemplateBound $lower_bound): TemplateBound
    {
        $constraint = $this->upper_bounds[0]->type ?? null;
        $taints_the_constraint_removes = $constraint?->getTaintsToRemove(TaintKind::ALL) ?? 0;

        if ($taints_the_constraint_removes !== 0
            && ($lower_bound->type->getTaintsToRemove(TaintKind::ALL) & ~$taints_the_constraint_removes) === 0
        ) {
            return $lower_bound;
        }

        $marked_lower_bound = clone $lower_bound;
        $marked_lower_bound->type = $lower_bound->type->setFromTypeVariable(true);

        return $marked_lower_bound;
    }
}
