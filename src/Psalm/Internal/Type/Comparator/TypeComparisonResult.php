<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Internal\Type\TemplateBound;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function array_merge;

/**
 * @internal
 */
final class TypeComparisonResult
{
    /**
     * This is used to trigger `InvalidScalarArgument` in situations where we know PHP
     * will try to coerce one scalar type to another.
     */
    public ?bool $scalar_type_match_found = null;

    public ?bool $type_coerced = null;

    public ?bool $type_coerced_from_mixed = null;

    public ?bool $type_coerced_from_as_mixed = null;

    public ?bool $to_string_cast = null;

    /**
     * Whether the comparison only fails for want of a class Psalm doesn't know, which may be any class: it is
     * reported where it is named
     */
    public ?bool $fails_on_an_unknown_class = null;

    /**
     * A callable that takes a parameter by reference was given where it is called with a value for it: it is
     * accepted, and reported where the type is checked (`CallableByReferenceMismatch`).
     */
    public ?bool $callable_by_reference_mismatch = null;

    /**
     * This is primarily used for array access.
     * For example in this function we know that there are only two possible keys, 0 and 1
     * But we allow the array to be addressed by an arbitrary integer $i.
     *
     * function takesAnInt(int $i): string {
     *     return ["foo", "bar"][$i];
     * }
     */
    public ?bool $type_coerced_from_scalar = null;

    public ?Union $replacement_union_type = null;

    public ?Atomic $replacement_atomic_type = null;

    /**
     * The parts of the input that do not fit the container, each with its reason, when the comparison is made to
     * explain a mismatch (see MismatchReasonPrinter::explain()). Null when it is not, and once a part failed without
     * a reason, so that the reasons never explain only some of the mismatch.
     *
     * A comparator records reasons only into a result created for the two types it compares: one that hands its
     * result to the comparison of other types (a callable's params, a template's bound, a conditional's branches)
     * calls stopRecordingReasons() on it first. No comparator reads it to decide its outcome or a flag, so the
     * comparison that explains a mismatch finds the same mismatch.
     *
     * @var ?list<MismatchReason>
     */
    public ?array $mismatch_reasons = null;

    /**
     * The input always has a key the sealed shape it was compared with does not declare, so it is no parent type
     * of that shape. It is never taken from the comparison of a nested shape.
     */
    public bool $has_undeclared_key = false;

    /**
     * Lower bounds recorded for type variables encountered in container
     * position: `name >: input`.
     *
     * @var list<array{string, TemplateBound}>
     */
    public array $type_variable_lower_bounds = [];

    /**
     * Upper bounds recorded for type variables encountered in input position:
     * `name <: container`.
     *
     * @var list<array{string, TemplateBound}>
     */
    public array $type_variable_upper_bounds = [];

    /**
     * What the container declares for the type arguments of objects built empty, by the name of their type variable:
     * `string` for a `Bag<`_0>` compared with a `Bag<string>`.
     *
     * @var array<string, Union>
     */
    public array $empty_construction_types = [];

    /**
     * Takes the type-variable bounds recorded by the comparison of a part (an array value, a shape entry).
     *
     * @psalm-external-mutation-free
     */
    public function addTypeVariableBounds(self $part_comparison_result): void
    {
        $this->type_variable_lower_bounds = array_merge(
            $this->type_variable_lower_bounds,
            $part_comparison_result->type_variable_lower_bounds,
        );

        $this->type_variable_upper_bounds = array_merge(
            $this->type_variable_upper_bounds,
            $part_comparison_result->type_variable_upper_bounds,
        );

        $this->empty_construction_types += $part_comparison_result->empty_construction_types;
    }

    /**
     * Takes the types that every alternative accepting the same input declares: a `Bag<int>|Bag<string>` or a
     * `Bag<int>|object` doesn't tell what the object holds.
     *
     * @param list<self> $alternatives
     * @psalm-external-mutation-free
     */
    public function addCommonEmptyConstructionTypes(array $alternatives): void
    {
        foreach ($alternatives[0]->empty_construction_types ?? [] as $name => $type) {
            foreach ($alternatives as $alternative) {
                if (($alternative->empty_construction_types[$name] ?? null)?->getId() !== $type->getId()) {
                    continue 2;
                }
            }

            $this->empty_construction_types[$name] ??= $type;
        }
    }

    /**
     * Takes the result of a failed comparison of a part (a type param, a key, a value): each of these flags holds
     * only if it holds for every failed part.
     *
     * @param ?MismatchReason $reason the part that failed, if the comparator names it and $mismatch_reasons is set
     * @psalm-external-mutation-free
     */
    public function mergeFailedPart(self $part_comparison_result, ?MismatchReason $reason = null): void
    {
        $this->type_coerced = $part_comparison_result->type_coerced === true
            && $this->type_coerced !== false;
        $this->type_coerced_from_mixed = $part_comparison_result->type_coerced_from_mixed === true
            && $this->type_coerced_from_mixed !== false;
        $this->type_coerced_from_as_mixed = $part_comparison_result->type_coerced_from_as_mixed === true
            && $this->type_coerced_from_as_mixed !== false;
        $this->type_coerced_from_scalar = $part_comparison_result->type_coerced_from_scalar === true
            && $this->type_coerced_from_scalar !== false;
        $this->scalar_type_match_found = $part_comparison_result->scalar_type_match_found === true
            && $this->scalar_type_match_found !== false;
        $this->fails_on_an_unknown_class = $part_comparison_result->fails_on_an_unknown_class === true
            && $this->fails_on_an_unknown_class !== false;

        if ($reason === null) {
            $this->mismatch_reasons = null;
        } elseif ($this->mismatch_reasons !== null) {
            $this->mismatch_reasons[] = $reason;
        }
    }

    /**
     * Takes a part that failed without a comparison of its own (a key the input lacks, a key the container lacks),
     * if $mismatch_reasons is set
     *
     * @psalm-external-mutation-free
     */
    public function addMismatchReason(MismatchKind $kind, int|string $name, Atomic $owner): void
    {
        if ($this->mismatch_reasons !== null) {
            $this->mismatch_reasons[] = new MismatchReason($kind, $name, $owner);
        }
    }

    /**
     * Stops recording reasons in this result for good, and returns it, to hand to the comparison of other types than
     * those it was created for: their reasons would not say why its own types do not fit
     *
     * @psalm-external-mutation-free
     */
    public function stopRecordingReasons(): self
    {
        $this->mismatch_reasons = null;

        return $this;
    }
}
