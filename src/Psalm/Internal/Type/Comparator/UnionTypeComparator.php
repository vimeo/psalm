<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\SimpleNegatedAssertionReconciler;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateKeyOrValueOf;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntMask;
use Psalm\Type\Atomic\TIntMaskOf;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TPropertiesOf;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_merge;
use function array_push;
use function array_shift;
use function array_slice;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function get_object_vars;
use function implode;
use function sort;

use const PHP_INT_MAX;

/**
 * @internal
 */
final class UnionTypeComparator
{
    /**
     * The comparisons of recursive types assumed to match: those being made, and those that matched under them
     *
     * @var array<string, true>
     */
    private static array $comparing = [];

    /**
     * How many comparisons of recursive types are being made
     */
    private static int $comparing_depth = 0;

    /** How many comparisons of recursive types are made inside one another */
    private const MAX_COMPARING_DEPTH = 20;

    /**
     * The comparisons that failed during the outermost one: assuming others match can't have made them fail
     *
     * @var array<string, TypeComparisonResult>
     */
    private static array $failed = [];

    /**
     * Whether two recursive types can be identical, during the outermost comparison: true is only assumed
     *
     * @var array<string, bool>
     */
    private static array $identical = [];

    /**
     * Whether what the comparisons found is kept after the outermost one
     */
    private static bool $keeps_comparisons = false;

    /**
     * Keeps what the comparisons find until it is called again with the value it gives: walking two recursive types
     * compares the same ones many times
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function keepComparisons(bool $keep): bool
    {
        $previous = self::$keeps_comparisons;
        self::$keeps_comparisons = $keep;

        if (!$keep && self::$comparing_depth === 0) {
            self::$comparing = [];
            self::$failed = [];
        }

        return $previous;
    }

    /**
     * Replaces the comparisons being made, and gives the previous ones
     *
     * @param array{array<string, true>, array<string, TypeComparisonResult>, int} $comparisons
     * @return array{array<string, true>, array<string, TypeComparisonResult>, int}
     */
    public static function setComparisons(array $comparisons): array
    {
        $previous = [self::$comparing, self::$failed, self::$comparing_depth];
        [self::$comparing, self::$failed, self::$comparing_depth] = $comparisons;

        return $previous;
    }

    private static function isRecursiveContainedBy(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_null,
        bool $ignore_false,
        ?TypeComparisonResult $union_comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        // shapes being combined in the body of an alias are kept apart unless they are written the same
        if (TypeExpander::isUnfoldingAny()) {
            return $input_type->getId() === $container_type->getId();
        }

        if ($container_type->isVanillaMixed()) {
            return true;
        }

        if ($input_type->isNever()) {
            return true;
        }

        $pair = $input_type->getId() . "\0" . $container_type->getId() . "\0"
            . (int) $ignore_null . (int) $ignore_false . (int) $allow_interface_equality
            . (int) $allow_float_int_equality . (int) $input_type->possibly_undefined
            . (int) $container_type->possibly_undefined;

        // the comparison of these types goes on around this one, and nothing found so far says they don't match
        if (isset(self::$comparing[$pair])) {
            return true;
        }

        if (isset(self::$failed[$pair])) {
            if ($union_comparison_result) {
                foreach (get_object_vars(self::$failed[$pair]) as $name => $value) {
                    $union_comparison_result->{$name} = $value;
                }
            }

            return false;
        }

        // types that never repeat could be compared forever: `Node<T>` with a property of type `Node<list<T>>`
        if (self::$comparing_depth >= self::MAX_COMPARING_DEPTH) {
            return true;
        }

        $assumed = self::$comparing;
        self::$comparing[$pair] = true;
        self::$comparing_depth++;
        $result = $union_comparison_result ?? new TypeComparisonResult();
        $is_contained = false;

        try {
            $is_contained = self::isUnfoldedContainedBy(
                $codebase,
                $input_type,
                $container_type,
                $ignore_null,
                $ignore_false,
                $result,
                $allow_interface_equality,
                $allow_float_int_equality,
            );

            if (!$is_contained) {
                self::$failed[$pair] = clone $result;
            }

            return $is_contained;
        } finally {
            self::$comparing_depth--;

            if (self::$comparing_depth === 0 && !self::$keeps_comparisons) {
                self::$comparing = [];
                self::$failed = [];
            } elseif (!$is_contained) {
                // what matched meanwhile may have relied on this one
                self::$comparing = $assumed;
            }
        }
    }

    /**
     * Does the input param type match the given param type
     */
    public static function isContainedBy(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_null = false,
        bool $ignore_false = false,
        ?TypeComparisonResult $union_comparison_result = null,
        bool $allow_interface_equality = false,
        bool $allow_float_int_equality = true,
    ): bool {
        if ($input_type instanceof RecursiveUnion || $container_type instanceof RecursiveUnion) {
            return self::isRecursiveContainedBy(
                $codebase,
                $input_type,
                $container_type,
                $ignore_null,
                $ignore_false,
                $union_comparison_result,
                $allow_interface_equality,
                $allow_float_int_equality,
            );
        }

        if ($container_type->isVanillaMixed()) {
            return true;
        }

        if ($input_type->isNever()) {
            return true;
        }

        return self::isUnfoldedContainedBy(
            $codebase,
            $input_type,
            $container_type,
            $ignore_null,
            $ignore_false,
            $union_comparison_result,
            $allow_interface_equality,
            $allow_float_int_equality,
        );
    }

    /**
     * Compares an iterable input part with the container: null when it is contained, else the result of the
     * comparison to record as failed, or false when there is no result to fill. The type variable bounds it finds are
     * added to $union_comparison_result either way. True when the container has parts of its own for the array and
     * the Traversable the iterable may be, and they don't hold them apart: its parts are then compared one by one.
     *
     * @param list<Atomic> $container_type_parts
     */
    private static function compareIterablePart(
        Codebase $codebase,
        TIterable $input_type_part,
        Union $container_type,
        array $container_type_parts,
        bool $ignore_null,
        bool $ignore_false,
        ?TypeComparisonResult $union_comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): TypeComparisonResult|bool|null {
        if (self::hasIterableOrSymbolicPart($container_type_parts)) {
            return self::isSplitIterableContainedBy(
                $codebase,
                $input_type_part,
                $container_type,
                $ignore_null,
                $ignore_false,
                $union_comparison_result,
                $allow_interface_equality,
                $allow_float_int_equality,
            ) ? null : true;
        }

        $iterable_comparison_result = $union_comparison_result ? new TypeComparisonResult() : null;
        $iterable_contained = self::isIterableContainedBy(
            $codebase,
            $input_type_part,
            $container_type,
            $ignore_null,
            $ignore_false,
            $iterable_comparison_result,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        if (!$union_comparison_result || !$iterable_comparison_result) {
            return $iterable_contained ? null : false;
        }

        $union_comparison_result->addTypeVariableBounds($iterable_comparison_result);

        return $iterable_contained ? null : $iterable_comparison_result;
    }

    /**
     * Whether the null and the false of the input are left out of the comparison: the caller reports a null or false
     * of the input union itself, but not one only a part of it stands for (`value-of<T>`, `T[K]`), so that one is
     * compared; an ignored null or false still flows into a type variable, and has to be recorded as its bound
     *
     * @param array<Atomic> $container_type_parts
     * @return array{bool, bool}
     * @psalm-pure
     */
    private static function getSkippedNullAndFalse(
        Union $input_type,
        array $container_type_parts,
        bool $ignore_null,
        bool $ignore_false,
    ): array {
        foreach ($container_type_parts as $container_type_part) {
            if ($container_type_part instanceof TTypeVariable) {
                return [false, false];
            }
        }

        return [
            $ignore_null && self::allowsNull($input_type),
            $ignore_false && self::allowsFalse($input_type),
        ];
    }

    /**
     * Compares recursive types by what they hold
     */
    private static function isUnfoldedContainedBy(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_null,
        bool $ignore_false,
        ?TypeComparisonResult $union_comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        if ($union_comparison_result) {
            $union_comparison_result->scalar_type_match_found = true;
        }

        if ($input_type->possibly_undefined
            && !$input_type->possibly_undefined_from_try
            && !$container_type->possibly_undefined
        ) {
            return false;
        }

        if (self::isTriviallyContainedBy($codebase, $input_type, $container_type)) {
            return true;
        }

        $container_type_parts = self::getTypeParts($codebase, $container_type);

        // the container's int and string literals, and its enum cases, by key and its other parts: split once an
        // input literal or enum case needs them
        $container_parts_by_key = [];

        $input_atomic_types = self::getInputParts(
            $codebase,
            $input_type,
            $container_type,
            $container_type_parts,
            $union_comparison_result,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        // every input part no container part accepts is examined before the comparison fails, so that the result
        // does not depend on the order of the input parts
        $failed_parts = [];

        [$skip_null, $skip_false] = self::getSkippedNullAndFalse(
            $input_type,
            $container_type_parts,
            $ignore_null,
            $ignore_false,
        );

        foreach ($input_atomic_types as $input_type_part) {
            if ($input_type_part instanceof TNull && $skip_null) {
                continue;
            }

            if ($input_type_part instanceof TFalse && $skip_false) {
                continue;
            }

            if ($input_type_part instanceof TTypeVariable) {
                array_push($failed_parts, ...self::compareTypeVariablePart(
                    $codebase,
                    $input_type_part,
                    !$input_type->isSingleAtomic(),
                    $container_type,
                    $ignore_null,
                    $ignore_false,
                    $union_comparison_result,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                ));

                if ($failed_parts && !$union_comparison_result) {
                    return false;
                }

                continue;
            }

            if ($input_type_part instanceof TIterable) {
                $failed_iterable_part = self::compareIterablePart(
                    $codebase,
                    $input_type_part,
                    $container_type,
                    $container_type_parts,
                    $ignore_null,
                    $ignore_false,
                    $union_comparison_result,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                );

                if ($failed_iterable_part === false) {
                    return false;
                }

                if ($failed_iterable_part !== true) {
                    if ($failed_iterable_part !== null) {
                        $failed_parts[] = $failed_iterable_part;
                    }

                    continue;
                }
            }

            if ($input_type_part instanceof TIntRange && $container_type->hasInt()) {
                if (IntegerRangeComparator::isContainedByUnion(
                    $input_type_part,
                    $container_type,
                )) {
                    continue;
                }
            }

            // Type variables among the container parts are only fallen back
            // to when no concrete container part accepts the input part: a
            // value that a concrete alternative already accounts for should
            // not constrain a variable it never has to flow into.
            $type_variable_container_parts = [];

            $type_match_found = false;

            // what the container parts that accept the input part found, and what the others did: filled only when
            // there is a result to fill
            $matching_results = [];
            $failed_results = [];

            $container_parts_to_compare = $input_type_part::class === TLiteralInt::class
                || $input_type_part::class === TLiteralString::class
                || $input_type_part::class === TEnumCase::class
                ? self::getPartsThatCanContain(
                    $input_type_part,
                    $container_type_parts,
                    $container_parts_by_key,
                )
                : $container_type_parts;

            foreach ($container_parts_to_compare as $container_type_part) {
                if ($ignore_null
                    && $container_type_part instanceof TNull
                    && !$input_type_part instanceof TNull
                    && !$input_type_part instanceof TMixed
                ) {
                    continue;
                }

                if ($ignore_false
                    && $container_type_part instanceof TFalse
                    && !$input_type_part instanceof TFalse
                    && !$input_type_part instanceof TMixed
                    && $input_type_part::class !== TBool::class
                    && !$input_type_part instanceof TScalar
                ) {
                    continue;
                }

                if ($container_type_part instanceof TTypeVariable) {
                    $type_variable_container_parts[] = $container_type_part;
                    continue;
                }

                // too few or too many non-optional params provided in callback
                if ($container_type_part instanceof TCallable
                    && $container_type_part->params !== null
                    && $input_type_part instanceof TCallable
                    && !self::acceptsParamCount($input_type_part->params, $container_type_part->params)
                ) {
                    continue;
                }

                $atomic_comparison_result = null;

                if ($union_comparison_result) {
                    $atomic_comparison_result = new TypeComparisonResult();
                    if ($union_comparison_result->mismatch_reasons !== null) {
                        $atomic_comparison_result->mismatch_reasons = [];
                    }
                }

                $is_atomic_contained_by = AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $input_type_part,
                    $container_type_part,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                    $atomic_comparison_result,
                );

                if (!$union_comparison_result || !$atomic_comparison_result) {
                    if ($is_atomic_contained_by) {
                        // without a result to fill, the other container parts cannot change anything
                        $type_match_found = true;
                        break;
                    }

                    continue;
                }

                if (!$is_atomic_contained_by) {
                    $failed_results[] = $atomic_comparison_result;
                    continue;
                }

                $type_match_found = true;
                $matching_results[] = $atomic_comparison_result;

                // a part of a template's bound is no part of the argument: the argument keeps its template
                if ($atomic_comparison_result->replacement_atomic_type
                    && isset($input_type->getAtomicTypes()[$input_type_part->getKey()])
                ) {
                    $replacement = ($union_comparison_result->replacement_union_type ?? $input_type)->getBuilder();
                    $replacement->removeType($input_type_part->getKey());
                    $replacement->addType($atomic_comparison_result->replacement_atomic_type);
                    $union_comparison_result->replacement_union_type = $replacement->freeze();
                }
            }

            if ($type_match_found) {
                if ($union_comparison_result && $matching_results) {
                    self::recordMatchingResults($codebase, $union_comparison_result, $matching_results);
                }

                continue;
            }

            if (self::isEachFormContainedBy(
                $codebase,
                $input_type_part,
                $type_variable_container_parts
                    ? array_filter(
                        $container_type_parts,
                        static fn(Atomic $part): bool => !$part instanceof TTypeVariable,
                    )
                    : $container_type_parts,
                $union_comparison_result,
                $allow_interface_equality,
                $allow_float_int_equality,
            )) {
                continue;
            }

            if ($type_variable_container_parts) {
                if (self::isCallableOfUnknownReturn($input_type_part, $failed_results)) {
                    continue;
                }

                // A type variable in container position is constrained from
                // below by an input part no concrete container part accepted:
                // record `name >: part` and treat it as a match. Where several
                // variables could take the part, only one needs to, and with
                // nothing to tell them apart the first is constrained.
                //
                // The input part is never the variable itself (that case is
                // handled above), so the bound cannot refer back to it.
                if ($union_comparison_result) {
                    $union_comparison_result->type_variable_lower_bounds[] = [
                        $type_variable_container_parts[0]->name,
                        new TemplateBound(new Union([$input_type_part])),
                    ];
                }

                continue;
            }

            if (!$union_comparison_result) {
                return false;
            }

            $failed_part = self::mergeFailedResults($failed_results, $input_type, $input_type_part);

            if ($failed_part->to_string_cast) {
                $union_comparison_result->to_string_cast = true;
            }

            $failed_parts[] = $failed_part;
        }

        if (!$failed_parts) {
            return true;
        }

        if ($union_comparison_result) {
            self::recordFailedParts($union_comparison_result, $failed_parts);
        }

        return false;
    }

    /**
     * Whether both unions are one type, and AtomicTypeComparator accepts that pair with nothing to record: a type of
     * the kind of every int, string or float, or an object of the same class
     */
    private static function isTriviallyContainedBy(Codebase $codebase, Union $input_type, Union $container_type): bool
    {
        if (!$container_type->isSingleAtomic() || !$input_type->isSingleAtomic()) {
            return false;
        }

        $container_part = $container_type->getSingleAtomic();
        $input_part = $input_type->getSingleAtomic();

        return match ($container_part::class) {
            TString::class => $input_part instanceof TString,
            TInt::class => $input_part instanceof TInt,
            TFloat::class => $input_part instanceof TFloat,
            TNamedObject::class => $input_part::class === TNamedObject::class
                && $input_part->value === $container_part->value
                && !$input_part->extra_types
                && !$container_part->extra_types
                && ($input_part->is_static || !$container_part->is_static)
                && !ConstFetchAnalyzer::isConstantType($codebase, $input_part)
                && !ConstFetchAnalyzer::isConstantType($codebase, $container_part),
            default => false,
        };
    }

    /**
     * What the container parts that accept an input part make of the comparison: only one of them needs to hold
     *
     * @param non-empty-list<TypeComparisonResult> $matching_results
     */
    private static function recordMatchingResults(
        Codebase $codebase,
        TypeComparisonResult $union_comparison_result,
        array $matching_results,
    ): void {
        $all_to_string_cast = true;
        $all_by_reference_mismatch = true;
        $alternative_bounds = [];

        foreach ($matching_results as $result) {
            $all_to_string_cast = $all_to_string_cast && $result->to_string_cast === true;
            $all_by_reference_mismatch = $all_by_reference_mismatch
                && $result->callable_by_reference_mismatch === true;

            if ($result->type_variable_lower_bounds || $result->type_variable_upper_bounds) {
                $alternative_bounds[] = [$result->type_variable_lower_bounds, $result->type_variable_upper_bounds];
            }
        }

        $union_comparison_result->addCommonEmptyConstructionTypes($matching_results);

        // only set this flag if we're definite that the only reason the type match has been found is because there
        // was a __toString cast
        if ($all_to_string_cast) {
            $union_comparison_result->to_string_cast = true;
        }

        if ($all_by_reference_mismatch) {
            $union_comparison_result->callable_by_reference_mismatch = true;
        }

        // when every accepting alternative constrained a type variable, whichever holds, the variables are bound by at
        // least their reconciliation; an alternative that accepted the part outright leaves them unconstrained instead
        if ($alternative_bounds && count($alternative_bounds) === count($matching_results)) {
            [$lower_bounds, $upper_bounds] = self::mergeAlternativeBounds($alternative_bounds, $codebase);

            $union_comparison_result->type_variable_lower_bounds = array_merge(
                $union_comparison_result->type_variable_lower_bounds,
                $lower_bounds,
            );

            $union_comparison_result->type_variable_upper_bounds = array_merge(
                $union_comparison_result->type_variable_upper_bounds,
                $upper_bounds,
            );
        }
    }

    /**
     * Whether only what a closure returns, which is unknown, keeps it from the `callable(T): bool` of a
     * `(callable(T): bool)|T`: it is that callable, not an item
     *
     * @param list<TypeComparisonResult> $failed_results
     * @psalm-capabilities read-props
     */
    private static function isCallableOfUnknownReturn(Atomic $input_type_part, array $failed_results): bool
    {
        return ($input_type_part instanceof TCallable || $input_type_part instanceof TClosure)
            && ($input_type_part->return_type === null || $input_type_part->return_type->hasMixed())
            && array_any(
                $failed_results,
                static fn(TypeComparisonResult $result): bool => $result->type_coerced_from_mixed === true,
            );
    }

    /**
     * What an input part no container part accepts is to the whole container
     *
     * @param list<TypeComparisonResult> $failed_results one per container part it was compared with
     * @psalm-capabilities read-props
     */
    private static function mergeFailedResults(
        array $failed_results,
        Union $input_type,
        Atomic $input_type_part,
    ): TypeComparisonResult {
        $can_be_cast_to_string = $input_type_part instanceof TNamedObject
            || $input_type_part instanceof TObjectWithProperties;
        $is_docblock_template_default = $input_type->from_template_default && $input_type->from_docblock;

        $merged = new TypeComparisonResult();
        $all_coerced_from_as_mixed = true;
        $reasons = [];

        foreach ($failed_results as $result) {
            $merged->type_coerced = $merged->type_coerced || $result->type_coerced;
            $merged->type_coerced_from_mixed = $merged->type_coerced_from_mixed || $result->type_coerced_from_mixed;
            $merged->type_coerced_from_scalar = $merged->type_coerced_from_scalar || $result->type_coerced_from_scalar;
            $merged->to_string_cast = $merged->to_string_cast || ($can_be_cast_to_string && $result->to_string_cast);
            $merged->scalar_type_match_found = $result->scalar_type_match_found ?? $merged->scalar_type_match_found;
            $all_coerced_from_as_mixed = $all_coerced_from_as_mixed && $result->type_coerced_from_as_mixed;

            if ($result->mismatch_reasons !== []) {
                $reasons[] = $result->mismatch_reasons;
            }
        }

        $merged->type_coerced_from_as_mixed = $merged->type_coerced_from_mixed
            && ($is_docblock_template_default || $all_coerced_from_as_mixed);

        // the reasons of the one container part the input part was compared with part by part, none if there are
        // several such parts
        $merged->mismatch_reasons = count($reasons) === 1 ? $reasons[0] : null;

        // a mixed already includes the null or false next to it
        if (($input_type_part instanceof TNull || $input_type_part instanceof TFalse)
            && isset($input_type->getAtomicTypes()['mixed'])
            && $input_type->getAtomicTypes()['mixed']::class === TMixed::class
        ) {
            $merged->type_coerced = true;
            $merged->type_coerced_from_mixed = true;
        }

        // a mixed whose offset is checked may be an array: where one fits, the object it may be too is as little known
        if ($input_type_part instanceof TNamedObject
            && $input_type_part->from_checked_offset
            && isset($input_type->getAtomicTypes()['array'])
        ) {
            $merged->type_coerced = true;
            $merged->type_coerced_from_mixed = true;
        }

        return $merged;
    }

    /**
     * Whether a callable can be called with the arguments the expected one is called with
     *
     * @param array<int, FunctionLikeParameter>|null $input_params
     * @param array<int, FunctionLikeParameter> $container_params
     * @psalm-capabilities read-props
     */
    private static function acceptsParamCount(?array $input_params, array $container_params): bool
    {
        $container_fixed_param_count = count($container_params);
        $container_required_param_count = 0;
        foreach ($container_params as $index => $container_param) {
            if ($container_param->is_variadic === true) {
                // a variadic parameter and the optional ones before it may get no argument at all
                $container_fixed_param_count = $container_required_param_count;
            } elseif (!$container_param->is_optional) {
                $container_required_param_count = $index + 1;
            }
        }

        $input_required_param_count = 0;
        if ($input_params === null) {
            // it's not declared, there can be an arbitrary number of params
            $input_all_param_count = PHP_INT_MAX;
        } else {
            $input_all_param_count = count($input_params);
            foreach ($input_params as $index => $input_param) {
                if ($input_param->is_variadic === true) {
                    $input_all_param_count = PHP_INT_MAX;
                } elseif (!$input_param->is_optional) {
                    $input_required_param_count = $index + 1;
                }
            }
        }

        return $container_fixed_param_count <= $input_all_param_count
            && $container_required_param_count <= $input_all_param_count
            && $input_required_param_count <= $container_required_param_count;
    }

    /**
     * A type variable in input position is constrained from above by the container: `name <: container` is recorded
     * and it is treated as contained. But later uses can only widen what the arguments of a call gave the variable of
     * its result: if the container doesn't accept that, the result doesn't fit.
     *
     * @return list<TypeComparisonResult> what the parts of it that don't fit are to the container
     */
    private static function compareTypeVariablePart(
        Codebase $codebase,
        TTypeVariable $variable,
        bool $is_union_part,
        Union $container_type,
        bool $ignore_null,
        bool $ignore_false,
        ?TypeComparisonResult $union_comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): array {
        // A container that already holds the variable itself (`T <: T|X`) constrains nothing, and recording it would
        // make the variable's bounds refer back to the variable, which can never be rendered or resolved to a finite
        // type.
        if (isset($container_type->getAtomicTypes()[$variable->name])) {
            return [];
        }

        $bounds = $variable->bounds;
        $call_bounds = $bounds?->from_call
            ? array_slice($bounds->lower_bounds, 0, $bounds->initial_lower_bound_count)
            : [];
        $failed_parts = [];

        foreach ($call_bounds as $call_bound) {
            $comparison_result = new TypeComparisonResult();

            if (!self::isContainedBy(
                $codebase,
                $call_bound->type,
                $container_type,
                $ignore_null,
                $ignore_false,
                $comparison_result,
                $allow_interface_equality,
                $allow_float_int_equality,
            )) {
                $failed_parts[] = $comparison_result;
            }
        }

        if (!$failed_parts && $union_comparison_result) {
            $upper_bound = new TemplateBound($container_type);
            $upper_bound->from_union_part = $is_union_part;

            $union_comparison_result->type_variable_upper_bounds[] = [$variable->name, $upper_bound];
        }

        return $failed_parts;
    }

    /**
     * What the input parts no container part accepts make of the comparison of the whole input
     *
     * @param non-empty-list<TypeComparisonResult> $failed_parts
     */
    private static function recordFailedParts(TypeComparisonResult $union_comparison_result, array $failed_parts): void
    {
        $all_coerced = true;
        $any_to_string_cast = false;
        $all_coerced_from_mixed = true;
        $all_coerced_from_as_mixed = true;
        $all_coerced_from_scalar = true;
        $any_scalar_match = false;
        $all_scalar_match = true;
        // the reasons every failed part gives: those of one part would read as those of the whole input
        $mismatch_reasons = null;
        $first_failed_part = true;

        foreach ($failed_parts as $failed_part) {
            $all_coerced = $all_coerced && $failed_part->type_coerced;
            $any_to_string_cast = $any_to_string_cast || $failed_part->to_string_cast;
            $all_coerced_from_mixed = $all_coerced_from_mixed && $failed_part->type_coerced_from_mixed;
            $all_coerced_from_as_mixed = $all_coerced_from_as_mixed && $failed_part->type_coerced_from_as_mixed;
            $all_coerced_from_scalar = $all_coerced_from_scalar && $failed_part->type_coerced_from_scalar;
            $any_scalar_match = $any_scalar_match || $failed_part->scalar_type_match_found;

            // a part that only fails because it is mixed says nothing about the scalar match of the others
            $all_scalar_match = $all_scalar_match
                && ($failed_part->scalar_type_match_found || $failed_part->type_coerced_from_mixed);

            if ($failed_part->mismatch_reasons === null || $failed_part->mismatch_reasons === []) {
                $mismatch_reasons = null;
            } elseif ($first_failed_part) {
                $mismatch_reasons = $failed_part->mismatch_reasons;
            } elseif ($mismatch_reasons !== null) {
                $mismatch_reasons = MismatchReason::getCommon($mismatch_reasons, $failed_part->mismatch_reasons);
            }

            $first_failed_part = false;
        }

        if ($all_coerced) {
            $union_comparison_result->type_coerced = true;
        } elseif ($any_to_string_cast) {
            $union_comparison_result->type_coerced = false;
        }

        if ($all_coerced_from_mixed) {
            $union_comparison_result->type_coerced_from_mixed = true;

            if ($all_coerced_from_as_mixed) {
                $union_comparison_result->type_coerced_from_as_mixed = true;
            }
        }

        $union_comparison_result->type_coerced_from_scalar = $all_coerced_from_scalar;

        if (!$any_scalar_match || !$all_scalar_match) {
            $union_comparison_result->scalar_type_match_found = false;
        }

        $union_comparison_result->mismatch_reasons = $mismatch_reasons;
    }

    /**
     * @param list<Atomic> $container_parts
     * @return list<Atomic>
     */
    private static function getInputParts(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        array $container_parts,
        ?TypeComparisonResult $union_comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): array {
        return self::withEnumsOfEveryCaseSplit(
            $codebase,
            self::getReplacedInputParts(
                $codebase,
                $input_type,
                $container_type,
                $container_parts,
                $union_comparison_result,
                $allow_interface_equality,
                $allow_float_int_equality,
            ),
            $container_parts,
        );
    }

    /**
     * The parts of the input to compare: key-of<T>, value-of<T> and T[K] are within their bound, but only such types
     * are within them, and a template no template of the container accepts stands for its `as`
     *
     * @param list<Atomic> $container_parts
     * @return list<Atomic>
     */
    private static function getReplacedInputParts(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        array $container_parts,
        ?TypeComparisonResult $union_comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): array {
        if (!self::hasInputPartToReplace($codebase, $input_type)) {
            return array_values($input_type->getAtomicTypes());
        }

        $expand_template_projections = !self::hasTemplateProjection($container_parts);
        $input_parts = self::withDependentGetClassesOfUnionsSplit(self::withConditionalsSplit(
            $codebase,
            self::getTypeParts($codebase, $input_type, $expand_template_projections),
        ));

        $parts = [];

        while ($input_part = array_shift($input_parts)) {
            // key-of<T>, value-of<T> or T[K] a template stands for are within their bound as they are in the input
            if ($expand_template_projections
                && ($input_part instanceof TTemplateKeyOf
                    || $input_part instanceof TTemplateValueOf
                    || $input_part instanceof TTemplateIndexedAccess
                    || TemplateKeyOrValueOf::isOfPropertiesOfATemplate($input_part))
            ) {
                $bound_parts = self::getTypeParts($codebase, new Union([$input_part]), true);

                if ($bound_parts !== [$input_part]) {
                    $input_parts = [...$input_parts, ...$bound_parts];
                    continue;
                }
            }

            // a rigid template of a callable type with no bound is no stand-in for mixed, see AtomicTypeComparator
            if ($input_part instanceof TTemplateParam
                && !$input_part->extra_types
                && ($input_part->defining_class !== CallableTemplates::RIGID_OWNER || !$input_part->as->hasMixed())
                && !self::isComparedWhole(
                    $codebase,
                    $input_part,
                    $container_type,
                    $container_parts,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                )
            ) {
                $input_parts = [
                    ...$input_parts,
                    ...array_values(self::getTemplatePartsToCompare(
                        $codebase,
                        $input_part,
                        $container_parts,
                        $union_comparison_result,
                    )),
                ];
                continue;
            }

            // an intersected one is contained by what contains its whole bound, else by what contains a type it is
            // intersected with, see AtomicTypeComparator
            if ($input_part instanceof TTemplateParam
                && $input_part->extra_types
                && $input_part->defining_class === CallableTemplates::RIGID_OWNER
                && !$input_part->as->hasMixed()
                && self::isContainedBy($codebase, $input_part->as, $container_type)
            ) {
                continue;
            }

            if ($input_part instanceof TTemplateParamClass
                && !array_any(
                    $container_parts,
                    static fn(Atomic $container_part): bool => $container_part instanceof TTypeVariable
                        || $container_part instanceof TTemplateParamClass,
                )
            ) {
                $bound_class_strings = ClassLikeStringComparator::expandUnionBound($input_part);

                if ($bound_class_strings !== []) {
                    $input_parts = [...$input_parts, ...$bound_class_strings];
                    continue;
                }
            }

            $parts[] = $input_part;
        }

        return $parts;
    }

    /**
     * Whether a template is compared as itself: when a template, an intersection or `static` accepts it whole, or when
     * its bound says nothing more. Otherwise each part of its bound has to fit.
     *
     * @param list<Atomic> $container_parts
     */
    private static function isComparedWhole(
        Codebase $codebase,
        TTemplateParam $template,
        Union $container_type,
        array $container_parts,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        // the mixed of a bound would fit any template without a bound
        if ($template->as->hasMixed()) {
            return $container_type->hasTemplateOrStatic();
        }

        $has_only_templates = true;

        foreach ($container_parts as $container_part) {
            if (!$container_part instanceof TTemplateParam) {
                $has_only_templates = false;

                if ($container_part instanceof TNamedObject && $container_part->is_static) {
                    // a template is accepted where `static` is expected if its whole bound is of the class
                    $bound_container = self::withoutIntersectedTemplates($container_part->setIsStatic(false));
                } elseif (($container_part instanceof TObjectWithProperties || $container_part instanceof TIterable)
                    && array_any(
                        $container_part->extra_types,
                        static fn(Atomic $extra_type): bool => $extra_type instanceof TTemplateParam,
                    )
                ) {
                    $bound_container = self::withoutIntersectedTemplates($container_part);
                } elseif ($container_part instanceof TIntersection
                    || ($container_part instanceof TNamedObject && $container_part->extra_types)
                ) {
                    $bound_container = null;
                } else {
                    continue;
                }

                // AtomicTypeComparator would accept the template for one part of its bound
                if ($bound_container
                    && !self::isContainedBy(
                        $codebase,
                        $template->as,
                        new Union([$bound_container]),
                        allow_interface_equality: $allow_interface_equality,
                        allow_float_int_equality: $allow_float_int_equality,
                    )
                ) {
                    continue;
                }
            }

            if (AtomicTypeComparator::isContainedBy(
                $codebase,
                $template,
                $container_part,
                $allow_interface_equality,
                $allow_float_int_equality,
            )) {
                return true;
            }
        }

        return $has_only_templates;
    }

    /**
     * @psalm-pure
     */
    private static function withoutIntersectedTemplates(
        TNamedObject|TObjectWithProperties|TIterable $part,
    ): TNamedObject|TObjectWithProperties|TIterable {
        return $part->setIntersectionTypes(array_filter(
            $part->extra_types,
            static fn(Atomic $extra_type): bool => !$extra_type instanceof TTemplateParam,
        ));
    }

    /**
     * An enum stands for its cases when the container has every one of them
     *
     * @param list<Atomic> $input_parts
     * @param list<Atomic> $container_parts
     * @return list<Atomic>
     * @psalm-capabilities read-props
     */
    private static function withEnumsOfEveryCaseSplit(
        Codebase $codebase,
        array $input_parts,
        array $container_parts,
    ): array {
        $container_cases = [];

        foreach ($container_parts as $container_part) {
            if ($container_part instanceof TEnumCase) {
                $container_cases[$container_part->value][$container_part->case_name] = true;
            }
        }

        if ($container_cases === []) {
            return $input_parts;
        }

        $parts = [];

        foreach ($input_parts as $input_part) {
            if ($input_part::class === TNamedObject::class
                && !$input_part->extra_types
                && isset($container_cases[$input_part->value])
                && $codebase->classlike_storage_provider->has($input_part->value)
            ) {
                $storage = $codebase->classlike_storage_provider->get($input_part->value);

                if ($storage->is_enum && !array_diff_key($storage->enum_cases, $container_cases[$input_part->value])) {
                    foreach ($storage->enum_cases as $case_name => $_) {
                        $parts[] = new TEnumCase($input_part->value, $case_name);
                    }

                    continue;
                }
            }

            $parts[] = $input_part;
        }

        return $parts;
    }

    /**
     * Whether getInputParts() can replace a part of the input: only its top-level parts are replaced
     */
    private static function hasInputPartToReplace(Codebase $codebase, Union $input_type): bool
    {
        foreach ($input_type->getAtomicTypes() as $part) {
            if ($part instanceof TTemplateParam
                || ($part instanceof TTemplateParamClass && $part->getEffectiveUnionBound() !== null)
                || $part instanceof TConditional
                || $part instanceof TDependentGetClass
                || $part instanceof TTemplateKeyOf
                || $part instanceof TTemplateValueOf
                || $part instanceof TTemplateIndexedAccess
                || TemplateKeyOrValueOf::isOfPropertiesOfATemplate($part)
                || self::isExpandable($codebase, $part)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parts with each array type that holds a union of shapes replaced with its shapes, also in the bound of a
     * template: a template bounded by a union of shapes is one template for each of them
     *
     * @param array<Atomic> $parts
     * @return list<Atomic>
     * @psalm-capabilities read-props
     */
    private static function withDisjointShapesSplit(array $parts): array
    {
        $split_parts = [];

        foreach ($parts as $part) {
            if ($part instanceof TKeyedArray && $part->hasDisjointMembers()) {
                $split_parts = [...$split_parts, ...$part->getDisjointMembers()];
            } elseif ($part instanceof TTemplateParam
                && ($bound_parts = self::withDisjointShapesSplit($part->as->getAtomicTypes()))
                    !== array_values($part->as->getAtomicTypes())
            ) {
                foreach ($bound_parts as $bound_part) {
                    $split_parts[] = $part->replaceAs(new Union([$bound_part]));
                }
            } else {
                $split_parts[] = $part;
            }
        }

        return $split_parts;
    }

    /**
     * The name `get_class()` gives of a union of classes is the name of any one of them, so each has to fit
     *
     * @param list<Atomic> $parts
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function withDependentGetClassesOfUnionsSplit(array $parts): array
    {
        $split_parts = [];

        foreach ($parts as $part) {
            if (!$part instanceof TDependentGetClass || $part->as_type->isSingleAtomic()) {
                $split_parts[] = $part;

                continue;
            }

            foreach ($part->as_type->getAtomicTypes() as $class_type) {
                if ($class_type instanceof TTemplateParam) {
                    $bound = $class_type->as->isSingleAtomic() ? $class_type->as->getSingleAtomic() : null;

                    $split_parts[] = TTemplateParamClass::ofTemplateBoundedByTemplate($class_type)
                        ?? new TTemplateParamClass(
                            $class_type->param_name,
                            $class_type->as->getId(),
                            $bound instanceof TNamedObject ? $bound : null,
                            $class_type->defining_class,
                        );

                    continue;
                }

                $split_parts[] = new TClassString('object', $class_type instanceof TNamedObject ? $class_type : null);
            }
        }

        return $split_parts;
    }

    /**
     * A template is compared through what it stands for, except where the other parts of the container don't all
     * take it: a type variable of the container is then bound to the template itself, and nothing is left to compare
     *
     * @param list<Atomic> $container_parts
     * @return array<Atomic>
     */
    private static function getTemplatePartsToCompare(
        Codebase $codebase,
        TTemplateParam $template,
        array $container_parts,
        ?TypeComparisonResult $union_comparison_result,
    ): array {
        $type_variable = null;
        $concrete_parts = [];

        foreach ($container_parts as $container_part) {
            if (!$container_part instanceof TTypeVariable) {
                $concrete_parts[] = $container_part;
            } elseif ($type_variable === null) {
                $type_variable = $container_part;
            }
        }

        if ($type_variable === null
            || ($concrete_parts && self::isContainedBy($codebase, $template->as, new Union($concrete_parts)))
        ) {
            return $template->as->getAtomicTypes();
        }

        if ($union_comparison_result) {
            $union_comparison_result->type_variable_lower_bounds[] = [
                $type_variable->name,
                new TemplateBound(new Union([$template])),
            ];
        }

        return [];
    }

    /**
     * Iterable and symbolic containers are compared with an iterable directly; symbolic comparisons must record
     * constraints on the original input
     *
     * @param list<Atomic> $container_parts
     * @psalm-pure
     */
    private static function hasIterableOrSymbolicPart(array $container_parts): bool
    {
        foreach ($container_parts as $container_part) {
            if ($container_part instanceof TIterable
                || $container_part instanceof TTemplateParam
                || $container_part instanceof TTypeVariable
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the array and the Traversable an iterable may be are held by different parts of a container that is also
     * compared with the iterable directly
     */
    private static function isSplitIterableContainedBy(
        Codebase $codebase,
        TIterable $input,
        Union $container,
        bool $ignore_null,
        bool $ignore_false,
        ?TypeComparisonResult $union_comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        if ($input->extra_types
            || !$container->hasArray()
            || (!$container->hasObject() && !$container->containsClassLike('traversable'))
        ) {
            return false;
        }

        [$key_type, $value_type] = $input->type_params;
        $comparison_result = $union_comparison_result ? new TypeComparisonResult() : null;

        $is_contained = self::isContainedBy(
            $codebase,
            new Union([
                new TArray([
                    self::isContainedBy($codebase, $key_type, Type::getArrayKey())
                        ? $key_type
                        : Type::getArrayKey(),
                    $value_type,
                ]),
                new TGenericObject('Traversable', [$key_type, $value_type]),
            ]),
            $container,
            $ignore_null,
            $ignore_false,
            $comparison_result,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        if ($is_contained && $union_comparison_result && $comparison_result) {
            $union_comparison_result->addTypeVariableBounds($comparison_result);

            if ($comparison_result->to_string_cast) {
                $union_comparison_result->to_string_cast = true;
            }
        }

        return $is_contained;
    }

    /**
     * Compare the Traversable form and, unless an object intersection excludes it,
     * the array form with keys restricted to array-key. Merge diagnostics only after
     * both comparisons: a coercion cannot hide a hard mismatch in the other half.
     */
    private static function isIterableContainedBy(
        Codebase $codebase,
        TIterable $input,
        Union $container,
        bool $ignore_null,
        bool $ignore_false,
        ?TypeComparisonResult $comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        $parts = [new TGenericObject(
            'Traversable',
            [...$input->type_params, $input->purity],
            extra_types: $input->extra_types,
        )];
        $has_array_part = true;
        foreach ($input->extra_types as $extra_type) {
            if ($extra_type->isObjectType()) {
                $has_array_part = false;
                break;
            }
        }
        if ($has_array_part) {
            $key = Type::intersectUnionTypes($input->type_params[0], Type::getArrayKey(), $codebase)
                ?? Type::getNever();
            // Impossible keys or values permit only the empty array, not arbitrary array keys.
            $parts[] = $key->isNever() || $input->type_params[1]->isNever()
                ? Type::getEmptyArray()->getSingleAtomic()
                : new TArray([$key, $input->type_params[1]]);
        }

        $all_contained = true;
        $all_coercible = true;
        $some_mixed = false;
        $some_as_mixed = false;
        foreach ($parts as $part) {
            $part_result = $comparison_result ? new TypeComparisonResult() : null;
            $contained = self::isContainedBy(
                $codebase,
                new Union([$part]),
                $container,
                $ignore_null,
                $ignore_false,
                $part_result,
                $allow_interface_equality,
                $allow_float_int_equality,
            );

            if (!$comparison_result || !$part_result) {
                if (!$contained) {
                    return false;
                }

                continue;
            }

            if ($contained) {
                $comparison_result->addTypeVariableBounds($part_result);
            }

            $all_contained = $all_contained && $contained;
            $all_coercible = $all_coercible && ($contained || $part_result->type_coerced);
            $some_mixed = $some_mixed || $part_result->type_coerced_from_mixed;
            $some_as_mixed = $some_as_mixed || $part_result->type_coerced_from_as_mixed;
        }
        if ($comparison_result && !$all_contained) {
            $comparison_result->scalar_type_match_found = false;
            $comparison_result->type_coerced = $all_coercible;
            $comparison_result->type_coerced_from_mixed = $all_coercible && $some_mixed;
            // Preserve whether the component coercion came from a template default.
            $comparison_result->type_coerced_from_as_mixed = $all_coercible && $some_as_mixed;
        }
        return $all_contained;
    }

    /**
     * A callable is a function name, an array or an object, a numeric an int, a float or a string, each maybe in
     * another part of the container. The callable parts of the container are left out: they take a string or an array
     * without checking the signature.
     *
     * @param array<int, Atomic> $container_parts
     */
    private static function isEachFormContainedBy(
        Codebase $codebase,
        Atomic $input,
        array $container_parts,
        ?TypeComparisonResult $comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        $forms = $input instanceof TCallable
            ? AtomicParts::split($input, new TObject(), $codebase)
            : AtomicParts::getKindParts($input);

        if ($forms === null) {
            return false;
        }

        $other_parts = array_filter(
            $container_parts,
            static fn(Atomic $container_part): bool => !$container_part instanceof TCallable,
        );

        if ($other_parts === []) {
            return false;
        }

        $forms_result = $comparison_result ? new TypeComparisonResult() : null;

        if (!self::isContainedBy(
            $codebase,
            new Union($forms),
            new Union($other_parts),
            false,
            false,
            $forms_result,
            $allow_interface_equality,
            $allow_float_int_equality,
        )) {
            return false;
        }

        if ($comparison_result && $forms_result) {
            $comparison_result->addTypeVariableBounds($forms_result);

            if ($forms_result->callable_by_reference_mismatch) {
                $comparison_result->callable_by_reference_mismatch = true;
            }
        }

        return true;
    }

    /**
     * Whether null is a value of the type: of a conditional type when one of its branches allows it, as the type is
     * compared as both of them until the condition is resolved
     *
     * @psalm-pure
     */
    public static function allowsNull(Union $type): bool
    {
        if ($type->isNullable()) {
            return true;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TConditional
                && (self::allowsNull($atomic->if_type) || self::allowsNull($atomic->else_type))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether false is a value of the type, as allowsNull() for null
     *
     * @psalm-pure
     */
    public static function allowsFalse(Union $type): bool
    {
        if ($type->isFalsable()) {
            return true;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TConditional
                && (self::allowsFalse($atomic->if_type) || self::allowsFalse($atomic->else_type))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Used for comparing signature typehints, uses PHP's light contravariance rules
     *
     * @psalm-pure
     */
    public static function isContainedByInPhp(
        ?Union $input_type,
        Union $container_type,
    ): bool {
        if ($container_type->isMixed()) {
            return true;
        }

        if (!$input_type) {
            return false;
        }

        if ($input_type->isNever()) {
            return true;
        }

        if ($input_type->getId() === $container_type->getId()) {
            return true;
        }

        if ($input_type->isNullable() && !$container_type->isNullable()) {
            return false;
        }

        $input_type_not_null = $input_type->getBuilder();
        $input_type_not_null->removeType('null');

        $container_type_not_null = $container_type->getBuilder();
        $container_type_not_null->removeType('null');

        if ($input_type_not_null->getId() === $container_type_not_null->getId()) {
            return true;
        }

        if ($input_type_not_null->hasArray() && $container_type_not_null->hasType('iterable')) {
            return true;
        }

        return false;
    }

    /**
     * Does the input param type match the given param type
     *
     * @param bool $ignore_null  a null input value does not count as fitting
     * @param bool $ignore_false a false input value does not count as fitting
     * @param bool $coerced_parts_match an input part the container only accepts as a parent type (object for
     *                                  Foo) counts as fitting
     * @param bool $input_is_expanded the input comes from getComparedInputType(): its parts are compared as they are,
     *                                so that the matching keys are those of its parts
     */
    public static function canBeContainedBy(
        Codebase $codebase,
        Union $input_type,
        Union $container_type,
        bool $ignore_null = false,
        bool $ignore_false = false,
        array &$matching_input_keys = [],
        bool $coerced_parts_match = false,
        bool $input_is_expanded = false,
    ): bool {
        if ($container_type->hasMixed()) {
            return true;
        }

        if ($input_type->isNever()) {
            return true;
        }

        if ($input_type->possibly_undefined && !$container_type->possibly_undefined) {
            return false;
        }

        $container_type_parts = self::getTypeParts($codebase, $container_type);
        $input_type_parts = [];

        $parts_to_compare = $input_is_expanded
            ? $input_type->getAtomicTypes()
            : self::withDependentGetClassesOfUnionsSplit(self::getTypeParts($codebase, $input_type));

        // a union of shapes is held in one array type: like a member of a union, one of the shapes may fit
        if ($coerced_parts_match) {
            $parts_to_compare = self::withDisjointShapesSplit($parts_to_compare);
        }

        foreach ($parts_to_compare as $input_type_part) {
            // a rigid template of a callable type fits no part of a union alone: it fits the union or not at all
            if ($input_type_part instanceof TTemplateParam
                && $input_type_part->defining_class === CallableTemplates::RIGID_OWNER
            ) {
                if (self::isContainedBy($codebase, new Union([$input_type_part]), $container_type)) {
                    $matching_input_keys[$input_type_part->getKey()] = true;
                }

                continue;
            }

            if (!$input_type_part instanceof TTypeVariable
                && (($ignore_null && AtomicTypeComparator::isContainedBy($codebase, $input_type_part, new TNull()))
                    || ($ignore_false
                        && AtomicTypeComparator::isContainedBy($codebase, $input_type_part, new TFalse())))
            ) {
                continue;
            }

            if ($input_type_part instanceof TCallable
                && self::isEachFormContainedBy(
                    $codebase,
                    $input_type_part,
                    $container_type_parts,
                    null,
                    false,
                    false,
                )
            ) {
                $matching_input_keys[$input_type_part->getKey()] = true;

                continue;
            }

            if ($coerced_parts_match && $input_type_part instanceof TIterable) {
                // Compare iterable targets directly to preserve their purity requirements.
                // For other targets, either the array or the Traversable form can match.
                $other_parts = array_filter(
                    $container_type_parts,
                    static fn(Atomic $part): bool => !$part instanceof TIterable,
                );

                if ($other_parts && self::canBeContainedBy(
                    $codebase,
                    new Union(AtomicParts::splitIterable($input_type_part, $codebase)),
                    new Union($other_parts),
                    $ignore_null,
                    $ignore_false,
                    coerced_parts_match: true,
                )) {
                    $matching_input_keys[$input_type_part->getKey()] = true;
                    continue;
                }
            }

            $input_type_parts[] = $input_type_part;
        }

        foreach ($container_type_parts as $container_type_part) {
            foreach ($input_type_parts as $i => $input_type_part) {
                if ($input_type_part instanceof TTypeVariable) {
                    // an unresolved type variable can still become anything
                    // its bounds allow, so it can be contained here; it is
                    // bound as itself (read sites unroll a variable nested in
                    // another variable's bound), and the constraint is
                    // reconciled when the surrounding function-like has been
                    // analyzed, exactly as self::isContainedBy() treats it
                    $matching_input_keys[$input_type_part->getKey()] = true;
                    unset($input_type_parts[$i]);
                    continue;
                }

                // a truthy value, as a non-empty-mixed, is neither
                if (($container_type_part instanceof TNull || $container_type_part instanceof TFalse)
                    && $input_type_part->isTruthy()
                ) {
                    continue;
                }

                $atomic_comparison_result = new TypeComparisonResult();
                $is_atomic_contained_by = AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $input_type_part,
                    $container_type_part,
                    false,
                    false,
                    $atomic_comparison_result,
                );

                // Element conversions do not change the outer array or object type.
                $outer_string_cast = $atomic_comparison_result->to_string_cast
                    && ($container_type_part instanceof TString
                        || $container_type_part instanceof TScalar);
                if (($is_atomic_contained_by && !$outer_string_cast)
                    || $atomic_comparison_result->type_coerced_from_mixed
                    || ($coerced_parts_match
                        && $atomic_comparison_result->type_coerced
                        && !$atomic_comparison_result->to_string_cast)
                ) {
                    $matching_input_keys[$input_type_part->getKey()] = true;
                    unset($input_type_parts[$i]);
                }
            }
        }

        // numeric and array-key stand for several kinds, and fit where one of them does; the parts of a scalar are
        // wider than it (int for a non-empty-scalar), and a scalar is compared as a coercion anyway; a template binds
        // the parts of its input as they are, so it is not given a type its bound refuses
        foreach ($input_is_expanded ? [] : $input_type_parts as $input_type_part) {
            $kind_parts = $input_type_part instanceof TScalar ? null : AtomicParts::getKindParts($input_type_part);

            if ($kind_parts !== null && self::canBeContainedBy(
                $codebase,
                new Union($kind_parts),
                $container_type,
                $ignore_null,
                $ignore_false,
                coerced_parts_match: $coerced_parts_match,
            )) {
                $matching_input_keys[$input_type_part->getKey()] = true;
            }
        }

        return (bool)$matching_input_keys;
    }

    /**
     * Merges the type-variable bounds recorded by the alternatives of a union
     * container that each accepted the same input part. Only one alternative
     * needs to hold, so a bound recorded by some of them constrains nothing on
     * its own; what remains is what every alternative agrees on:
     *
     * - a variable every alternative bounded from above is bounded by the
     *   union of the recorded types (a single alternative's several upper
     *   bounds are folded the same way, which can only loosen them), flagged
     *   as merged from union alternatives so it is never pinned as an
     *   equality bound;
     * - a variable every alternative bounded from below identically keeps that
     *   bound; differing lower bounds are dropped.
     *
     * @param non-empty-list<array{
     *     list<array{string, TemplateBound}>,
     *     list<array{string, TemplateBound}>
     * }> $alternatives
     * @return array{list<array{string, TemplateBound}>, list<array{string, TemplateBound}>}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function mergeAlternativeBounds(array $alternatives, Codebase $codebase): array
    {
        $alternative_count = count($alternatives);

        if ($alternative_count === 1) {
            return $alternatives[0];
        }

        /** @var array<string, array<int, list<TemplateBound>>> $lower_by_name */
        $lower_by_name = [];
        /** @var array<string, array<int, list<TemplateBound>>> $upper_by_name */
        $upper_by_name = [];

        foreach ($alternatives as $i => [$lower_bounds, $upper_bounds]) {
            foreach ($lower_bounds as [$name, $bound]) {
                $lower_by_name[$name][$i][] = $bound;
            }

            foreach ($upper_bounds as [$name, $bound]) {
                $upper_by_name[$name][$i][] = $bound;
            }
        }

        $merged_lower_bounds = [];

        foreach ($lower_by_name as $name => $bounds_by_alternative) {
            if (count($bounds_by_alternative) !== $alternative_count) {
                continue;
            }

            foreach (self::getSharedBounds($bounds_by_alternative) ?? [] as $bound) {
                $merged_lower_bounds[] = [$name, $bound];
            }
        }

        $merged_upper_bounds = [];

        foreach ($upper_by_name as $name => $bounds_by_alternative) {
            if (count($bounds_by_alternative) !== $alternative_count) {
                continue;
            }

            $shared_bounds = self::getSharedBounds($bounds_by_alternative);

            if ($shared_bounds !== null) {
                foreach ($shared_bounds as $bound) {
                    $merged_upper_bounds[] = [$name, $bound];
                }

                continue;
            }

            $merged_type = null;
            $first_bound = null;
            $all_mirrors = true;
            $all_requirements = true;

            foreach ($bounds_by_alternative as $bounds) {
                foreach ($bounds as $bound) {
                    $merged_type = Type::combineUnionTypes($merged_type, $bound->type, $codebase);
                    $first_bound ??= $bound;
                    $all_mirrors = $all_mirrors && $bound->from_invariant_argument_mirror;
                    $all_requirements = $all_requirements && $bound->from_argument_requirement;
                }
            }

            assert($merged_type !== null && $first_bound !== null);

            // the arms are alternatives the value need only satisfy one of, the
            // way Hack localizes `Foo<int>|Foo<string>` to `Foo<int|string>`
            // for a covariant Foo: the merged bound is never an equality bound
            $merged_bound = new TemplateBound(
                $merged_type,
                $first_bound->appearance_depth,
                $first_bound->arg_offset,
            );
            $merged_bound->from_union_alternatives = true;
            $merged_bound->from_union_part = true;
            $merged_bound->from_invariant_argument_mirror = $all_mirrors;
            $merged_bound->from_argument_requirement = $all_requirements;

            $merged_upper_bounds[] = [$name, $merged_bound];
        }

        return [$merged_lower_bounds, $merged_upper_bounds];
    }

    /**
     * The bounds of a variable every alternative recorded, or null if they differ
     *
     * @param array<int, list<TemplateBound>> $bounds_by_alternative
     * @return list<TemplateBound>|null
     * @psalm-capabilities read-props
     */
    private static function getSharedBounds(array $bounds_by_alternative): ?array
    {
        return count(array_unique(array_map(self::getBoundsId(...), $bounds_by_alternative))) === 1
            ? (array_values($bounds_by_alternative)[0] ?? null)
            : null;
    }

    /**
     * @param list<TemplateBound> $bounds
     * @psalm-capabilities read-props
     */
    private static function getBoundsId(array $bounds): string
    {
        $ids = array_map(static fn(TemplateBound $bound): string => $bound->type->getId(), $bounds);
        sort($ids);

        return implode('|', $ids);
    }

    /**
     * Can any part of the $type1 be equal to any part of $type2
     */
    public static function canExpressionTypesBeIdentical(
        Codebase $codebase,
        Union $type1,
        Union $type2,
        bool $allow_interface_equality = true,
    ): bool {
        if (!$type1 instanceof RecursiveUnion && !$type2 instanceof RecursiveUnion) {
            return self::canUnfoldedTypesBeIdentical($codebase, $type1, $type2, $allow_interface_equality);
        }

        $pair = $type1->getId() . "\0" . $type2->getId() . "\0" . (int) $allow_interface_equality;

        // as in isContainedBy(), assumed until a difference is found
        if (isset(self::$identical[$pair])) {
            return self::$identical[$pair];
        }

        $assumed = self::$identical;
        self::$identical[$pair] = true;
        $kept_comparisons = self::keepComparisons(true);
        $can_be_identical = false;

        try {
            return $can_be_identical = self::canUnfoldedTypesBeIdentical(
                $codebase,
                $type1,
                $type2,
                $allow_interface_equality,
            );
        } finally {
            self::keepComparisons($kept_comparisons);

            if ($assumed === []) {
                self::$identical = [];
            } elseif (!$can_be_identical) {
                self::$identical = [
                    ...$assumed,
                    ...array_filter(self::$identical, static fn(bool $identical): bool => !$identical),
                    $pair => false,
                ];
            }
        }
    }

    private static function canUnfoldedTypesBeIdentical(
        Codebase $codebase,
        Union $type1,
        Union $type2,
        bool $allow_interface_equality,
    ): bool {
        if ($type1->hasMixed() || $type2->hasMixed()) {
            // a non-empty mixed is never a falsy value, nor an empty mixed a truthy one
            return !self::isMixedOfOppositeTruthiness($type1, $type2)
                && !self::isMixedOfOppositeTruthiness($type2, $type1);
        }

        if ($type1->isNullable() && $type2->isNullable()) {
            return true;
        }

        [$type1_literals, $type1_others] = self::splitLiterals(self::getTypeParts($codebase, $type1, true));
        [$type2_literals, $type2_others] = self::splitLiterals(self::getTypeParts($codebase, $type2, true));

        if (array_intersect_key($type1_literals, $type2_literals) !== []) {
            return true;
        }

        // two different literals are never identical: only pairs with a non-literal part are left to compare
        $part_lists = [[$type1_others, [...$type2_literals, ...$type2_others]], [$type1_literals, $type2_others]];

        foreach ($part_lists as [$type1_parts, $type2_parts]) {
            foreach ($type1_parts as $type1_part) {
                foreach ($type2_parts as $type2_part) {
                    //special case for TIntRange because it can contain a part of another TIntRange.
                    //For example int<0,10> and int<5, 15> can be identical but none contain the other
                    if ($type1_part instanceof TIntRange && $type2_part instanceof TIntRange) {
                        if (TIntRange::intersectIntRanges($type1_part, $type2_part) !== null) {
                            return true;
                        }

                        continue;
                    }

                    if (AtomicTypeComparator::canBeIdentical(
                        $codebase,
                        $type1_part,
                        $type2_part,
                        $allow_interface_equality,
                    )) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Splits int and string literals and enum cases, keyed by getKey(), from the other parts
     *
     * @param list<Atomic> $parts
     * @return array{array<string, TLiteralInt|TLiteralString|TEnumCase>, list<Atomic>}
     * @psalm-pure
     */
    private static function splitLiterals(array $parts): array
    {
        $literals = [];
        $others = [];

        foreach ($parts as $part) {
            if ($part::class === TLiteralString::class
                || $part::class === TLiteralInt::class
                || ($part::class === TEnumCase::class && $part->extra_types === [])
            ) {
                $literals[$part->getKey()] = $part;
            } else {
                $others[] = $part;
            }
        }

        return [$literals, $others];
    }

    /**
     * @psalm-pure
     */
    private static function isMixedOfOppositeTruthiness(Union $mixed, Union $other): bool
    {
        if (!$mixed->isSingleAtomic()) {
            return false;
        }

        $mixed_atomic = $mixed->getSingleAtomic();

        return ($mixed_atomic instanceof TNonEmptyMixed && $other->isAlwaysFalsy())
            || ($mixed_atomic instanceof TEmptyMixed && $other->isAlwaysTruthy());
    }

    /**
     * @psalm-pure
     */
    public static function hasTemplateKeyOrValueOf(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateKeyOf
                || $atomic_type instanceof TTemplateValueOf
                || TemplateKeyOrValueOf::isOfPropertiesOfATemplate($atomic_type)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Atomic> $atomic_types
     * @psalm-pure
     */
    private static function hasTemplateProjection(array $atomic_types): bool
    {
        foreach ($atomic_types as $atomic_type) {
            if ($atomic_type instanceof TTemplateKeyOf
                || $atomic_type instanceof TTemplateValueOf
                || $atomic_type instanceof TTemplateIndexedAccess
                || TemplateKeyOrValueOf::isOfPropertiesOfATemplate($atomic_type)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a value of the atomic type is of the type a conditional checks, as the conditional resolves it: an object
     * only castable to a string is not of a string condition, an int is never of a float one, and a type that may be
     * falsy is not of a `non-empty-mixed` one
     */
    public static function isOfConditionalType(
        Codebase $codebase,
        Atomic $candidate,
        Union $conditional_type,
        ?TypeComparisonResult $comparison_result = null,
    ): bool {
        $comparison_result ??= new TypeComparisonResult();
        $candidate_type = new Union([$candidate]);

        if (!$candidate->isTruthy()
            && ($conditional_type->getAtomicTypes()['mixed'] ?? null) instanceof TNonEmptyMixed
        ) {
            $other_types = $conditional_type->getBuilder();
            $other_types->removeType('mixed');

            if ($other_types->isUnionEmpty()) {
                return false;
            }

            $conditional_type = $other_types->freeze();

            // only the falsy values have to be of the other types, e.g. a bool is of `non-empty-mixed|false`
            $candidate_type = SimpleNegatedAssertionReconciler::reconcile(
                $codebase,
                new Falsy(),
                $candidate instanceof TTemplateParam ? $candidate->as : $candidate_type,
            ) ?? $candidate_type;
        }

        return self::isContainedBy(
            $codebase,
            $candidate_type,
            $conditional_type,
            false,
            false,
            $comparison_result,
            false,
            false,
        )
            && !$comparison_result->to_string_cast
            && (!$candidate instanceof TInt || !$conditional_type->isFloat());
    }

    /**
     * A conditional is contained if each of its branches is, possibly by different container parts
     * (`($a is null ? T : TA)` by `T|TA`), so it is compared as the parts of its branches
     *
     * @param list<Atomic> $atomic_types
     * @param array<string, Union> $narrowed_bounds the bounds of the templates the enclosing conditionals are on,
     *     narrowed for the branch, by `name:defining class`
     * @return list<Atomic>
     */
    private static function withConditionalsSplit(
        Codebase $codebase,
        array $atomic_types,
        array $narrowed_bounds = [],
    ): array {
        $split_types = [];

        foreach ($atomic_types as $atomic_type) {
            if ($atomic_type instanceof TConditional) {
                $if_bounds = $narrowed_bounds;
                $else_bounds = $narrowed_bounds;

                // a template the condition is on is within the conditional type in the if branch, outside it in the
                // else branch
                if ($atomic_type->subject_type === null) {
                    $key = $atomic_type->param_name . ':' . $atomic_type->defining_class;
                    $as_type = $narrowed_bounds[$key] ?? $atomic_type->as_type;

                    if (self::isContainedBy($codebase, $atomic_type->conditional_type, $as_type)) {
                        $if_bounds[$key] = $atomic_type->conditional_type;
                    }

                    $else_parts = array_filter(
                        $as_type->getAtomicTypes(),
                        static fn(Atomic $part): bool => !self::isOfConditionalType(
                            $codebase,
                            $part,
                            $atomic_type->conditional_type,
                        ),
                    );

                    if ($else_parts !== [] && count($else_parts) < count($as_type->getAtomicTypes())) {
                        $else_bounds[$key] = new Union(array_values($else_parts));
                    }
                }

                $split_types = [
                    ...$split_types,
                    ...self::withConditionalsSplit(
                        $codebase,
                        array_values($atomic_type->if_type->getAtomicTypes()),
                        $if_bounds,
                    ),
                    ...self::withConditionalsSplit(
                        $codebase,
                        array_values($atomic_type->else_type->getAtomicTypes()),
                        $else_bounds,
                    ),
                ];
            } elseif ($atomic_type instanceof TTemplateParam
                && isset($narrowed_bounds[$atomic_type->param_name . ':' . $atomic_type->defining_class])
            ) {
                $split_types[] = $atomic_type->replaceAs(
                    $narrowed_bounds[$atomic_type->param_name . ':' . $atomic_type->defining_class],
                );
            } else {
                $split_types[] = $atomic_type;
            }
        }

        return $split_types;
    }

    /**
     * @param bool $expand_template_projections whether key-of<T>, value-of<T> and T[K] stand for their bound
     * @return list<Atomic>
     */
    private static function getTypeParts(
        Codebase $codebase,
        Union $union_type,
        bool $expand_template_projections = false,
    ): array {
        $atomic_types = [];
        foreach ($union_type->getAtomicTypes() as $atomic_type) {
            if ($expand_template_projections) {
                // T[K] is one of the values of T
                $value_of = $atomic_type instanceof TTemplateIndexedAccess ? $atomic_type->getValueOf() : $atomic_type;
                $bound = $value_of ? TemplateKeyOrValueOf::getBound($value_of, $codebase) : null;

                if ($bound !== null) {
                    array_push($atomic_types, ...self::getTypeParts($codebase, $bound, true));
                    continue;
                }
            }

            if (!self::isExpandable($codebase, $atomic_type)) {
                $atomic_types[] = $atomic_type;
                continue;
            }

            // an offset access whose templates are not bound is what it gives at their bounds
            $fq_classlike_name = match (true) {
                $atomic_type instanceof TTypeAlias => $atomic_type->declaring_fq_classlike_name,
                $atomic_type instanceof TClassConstant => $atomic_type->fq_classlike_name,
                default => null,
            };

            $expanded = TypeExpander::expandAtomic(
                $codebase,
                $atomic_type,
                $fq_classlike_name,
                $fq_classlike_name,
                null,
                true,
                true,
            );

            array_push($atomic_types, ...$expanded);
        }

        return $atomic_types;
    }

    /**
     * Whether a type only names the types that are compared
     */
    private static function isExpandable(Codebase $codebase, Atomic $type): bool
    {
        return $type instanceof TTypeAlias
            || $type instanceof TIndexedAccess
            || $type instanceof TKeyOf
            || $type instanceof TValueOf
            || $type instanceof TPropertiesOf
            || $type instanceof TIntMask
            || $type instanceof TIntMaskOf
            || ConstFetchAnalyzer::isConstantType($codebase, $type);
    }

    /**
     * The input as canBeContainedBy() compares it, i.e. what its type aliases and constants (down to a type
     * that is none) stand for, and the classes of a `get_class()` of a union apart: the keys of the matching
     * input parts it reports are those of this type, not of the input
     */
    public static function getComparedInputType(Codebase $codebase, Union $input_type): Union
    {
        foreach ($input_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TDependentGetClass || self::isExpandable($codebase, $atomic_type)) {
                $compared_type = $input_type;
                $seen_ids = [];

                // a constant can stand for another one, e.g. by its docblock; a cycle of them stops at its repeat
                do {
                    /** @var non-empty-list<Atomic> $parts a union has a part, and so has what it stands for */
                    $parts = self::withDependentGetClassesOfUnionsSplit(self::getTypeParts($codebase, $compared_type));

                    if ($parts === array_values($compared_type->getAtomicTypes())) {
                        break;
                    }

                    // only the parts of a key are combined (`string` and `non-empty-string`): an other combination
                    // would merge what is matched apart, e.g. the ranges `int<1, 10>` and `0` into `int<0, 10>`
                    $parts_by_key = [];

                    foreach ($parts as $part) {
                        $parts_by_key[$part->getKey()][] = $part;
                    }

                    $compared_type = $input_type->setTypes(array_merge(...array_map(
                        static fn(array $same_key_parts): array => count($same_key_parts) === 1
                            ? $same_key_parts
                            : TypeCombiner::combine($same_key_parts, $codebase)->getAtomicTypes(),
                        array_values($parts_by_key),
                    )));
                    $id = $compared_type->getId();
                    $is_repeat = isset($seen_ids[$id]);
                    $seen_ids[$id] = true;
                } while (!$is_repeat);

                return $compared_type;
            }
        }

        return $input_type;
    }

    /**
     * Only the container's int or string literal, or enum case, with the same key can contain such an input, and
     * comparing it with the other ones has no effect: they are left out.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     * @param array<Atomic> $container_type_parts
     * @param array<int, array{array<string, Atomic>, list<Atomic>}> $container_parts_by_key
     * @return array<Atomic>
     */
    private static function getPartsThatCanContain(
        Atomic $input_type_part,
        array $container_type_parts,
        array &$container_parts_by_key,
    ): array {
        if ($input_type_part::class === TLiteralInt::class || $input_type_part::class === TLiteralString::class) {
            $enum_cases = 0;
        } elseif ($input_type_part::class === TEnumCase::class && !$input_type_part->extra_types) {
            $enum_cases = 1;
        } else {
            return $container_type_parts;
        }

        if (!isset($container_parts_by_key[$enum_cases])) {
            $by_key = [];
            $other_parts = [];

            foreach ($container_type_parts as $part) {
                if ($enum_cases
                    ? $part::class === TEnumCase::class && !$part->extra_types
                    : $part::class === TLiteralInt::class || $part::class === TLiteralString::class
                ) {
                    $by_key[$part->getKey()] = $part;
                } else {
                    $other_parts[] = $part;
                }
            }

            $container_parts_by_key[$enum_cases] = [$by_key, $other_parts];
        }

        [$by_key, $parts] = $container_parts_by_key[$enum_cases];

        $input_key = $input_type_part->getKey();

        if (isset($by_key[$input_key])) {
            $parts[] = $by_key[$input_key];
        }

        return $parts;
    }
}
