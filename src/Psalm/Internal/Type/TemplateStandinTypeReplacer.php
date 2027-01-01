<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Closure;
use InvalidArgumentException;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\ClassLikeStringComparator;
use Psalm\Internal\Type\Comparator\KeyedArrayComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\ClassStringMapBoundReplacer;
use Psalm\Internal\TypeVisitor\ConditionalTemplateVisitor;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeLocalizer;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TPropertiesOf;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\MutableUnion;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_fill;
use function array_filter;
use function array_flip;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function in_array;
use function max;
use function reset;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function strpos;
use function strtolower;
use function substr;
use function usort;

/**
 * @internal
 */
final class TemplateStandinTypeReplacer
{
    /**
     * This method fills in the values in $template_result based on how the various atomic types
     * of $union_type match up to the types inside $input_type.
     */
    public static function fillTemplateResult(
        Union $union_type,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        ?Union $input_type,
        ?int $input_arg_offset = null,
        ?string $calling_class = null,
        ?string $calling_function = null,
        bool $replace = true,
        bool $by_ref = false,
    ): void {
        self::replace(
            $union_type,
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            by_ref: $by_ref,
        );
    }

    /**
     * @return array<string, array<string, int>>
     * @psalm-capabilities read-props
     */
    private static function countLowerBounds(TemplateResult $template_result): array
    {
        return array_map(
            static fn(array $bounds_by_class): array => array_map(count(...), $bounds_by_class),
            $template_result->lower_bounds,
        );
    }

    /**
     * Gives the lower bounds recorded after $bound_counts was taken the depth $depth
     *
     * @param array<string, array<string, int>> $bound_counts
     */
    private static function setDepthOfBoundsAddedSince(
        TemplateResult $template_result,
        array $bound_counts,
        int $depth,
    ): void {
        foreach ($template_result->lower_bounds as $template_name => $bounds_by_class) {
            foreach ($bounds_by_class as $defining_class => $bounds) {
                foreach ($bounds as $offset => $bound) {
                    if ($offset >= ($bound_counts[$template_name][$defining_class] ?? 0)) {
                        $bound->appearance_depth = $depth;
                    }
                }
            }
        }
    }

    /**
     * @param array<string, Atomic> $original_atomic_types
     * @return ?array<string, array<string, int>>
     * @psalm-capabilities read-props
     */
    private static function countLowerBoundsForUnion(
        ?Union $input_type,
        array $original_atomic_types,
        TemplateResult $template_result,
    ): ?array {
        return $input_type && count($original_atomic_types) > 1
            ? self::countLowerBounds($template_result)
            : null;
    }

    /**
     * Leaves out the bounds that other atoms of the union found in a way that wins over theirs
     *
     * @param array<string, array<string, array<int, array{Atomic, list<Atomic>, ?Union}>>> $bound_sources
     * @param array<string, array<string, list<array{Atomic, TemplateBound, int, list<Atomic>}>>> $repeated_bounds
     */
    private static function dropBoundsOfOtherAlternatives(
        Codebase $codebase,
        TemplateResult $template_result,
        array $bound_sources,
        array $repeated_bounds,
    ): void {
        self::markBoundsWithDeeperAlternative($template_result, $bound_sources, $repeated_bounds);

        self::dropEqualityBoundsSubsumedByCovariantBounds($codebase, $template_result, $bound_sources, $repeated_bounds);
    }

    /**
     * Records which union atom (its standin-replaced atomics) found again each lower bound repeated after the first
     * $repeated_count, with the depth of the bound, or $depth
     *
     * @param list<Atomic> $handled_atomics
     * @param array<string, array<string, list<array{Atomic, TemplateBound, int, list<Atomic>}>>> $repeated_bounds
     * @psalm-capabilities read-props|write-refs
     */
    private static function recordRepeatedBoundsSince(
        TemplateResult $template_result,
        int $repeated_count,
        Atomic $atomic_type,
        array $handled_atomics,
        ?int $depth,
        array &$repeated_bounds,
    ): void {
        foreach (array_slice($template_result->repeated_lower_bounds, $repeated_count) as [$name, $class, $bound]) {
            $repeated_bounds[$name][$class][] = [
                $atomic_type,
                $bound,
                $depth ?? $bound->appearance_depth,
                $handled_atomics,
            ];
        }
    }

    /**
     * Records which union atom (its standin-replaced atomics and input type) produced each lower bound
     * added after $bound_counts was taken
     *
     * @param ?array<string, array<string, int>> $bound_counts
     * @param list<Atomic> $handled_atomics
     * @param array<string, array<string, array<int, array{Atomic, list<Atomic>, ?Union}>>> $bound_sources
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function recordBoundSourcesSince(
        TemplateResult $template_result,
        ?array $bound_counts,
        Atomic $source_atomic,
        array $handled_atomics,
        ?Union $source_input,
        array &$bound_sources,
    ): void {
        if ($bound_counts === null) {
            return;
        }

        foreach ($template_result->lower_bounds as $template_name => $bounds_by_class) {
            foreach ($bounds_by_class as $defining_class => $bounds) {
                $previous_count = $bound_counts[$template_name][$defining_class] ?? 0;

                foreach ($bounds as $offset => $_bound) {
                    if ($offset >= $previous_count) {
                        $bound_sources[$template_name][$defining_class][$offset] = [
                            $source_atomic,
                            $handled_atomics,
                            $source_input,
                        ];
                    }
                }
            }
        }
    }

    /**
     * `Box<int>|string` binds `int|string` for `T|Box<T>`: the bounds of an argument must share a depth, or the deeper
     * ones hide the others. The ones recorded at the depth $depth of the union take the depth of the one `Box<T>` or
     * `iterable<T>` gives, and so does the one of `Closure(): T`, whose return type is bound at depth 1. The depths stay
     * apart when `Box` is invariant, as it pins the template, and when another atom takes part of the argument
     *
     * @param array<string, array<string, array<int, array{Atomic, list<Atomic>, ?Union}>>> $bound_sources
     * @param array<string, array<string, list<array{Atomic, TemplateBound, int, list<Atomic>}>>> $repeated_bounds the bounds the atoms
     *     found again, with their depth
     */
    private static function keepBoundsBesideContainers(
        TemplateResult $template_result,
        array $bound_sources,
        array $repeated_bounds,
        int $depth,
    ): void {
        foreach ($bound_sources as $template_name => $sources_by_class) {
            foreach ($sources_by_class as $defining_class => $sources_by_offset) {
                $object_depth = $depth;
                $shallow_bounds = [];

                foreach ($repeated_bounds[$template_name][$defining_class] ?? [] as [$source_atomic, $bound, $bound_depth]) {
                    if ($source_atomic instanceof TGenericObject || $source_atomic instanceof TIterable) {
                        if ($bound->equality_bound_classlike !== null) {
                            continue 2;
                        }

                        $object_depth = max($object_depth, $bound_depth);
                    }
                }

                foreach ($sources_by_offset as $offset => [$source_atomic, , $source_input]) {
                    $bound = $template_result->lower_bounds[$template_name][$defining_class][$offset] ?? null;

                    if ($bound === null) {
                        continue;
                    }

                    if ($source_atomic instanceof TClosure || $source_atomic instanceof TCallable) {
                        // a callable it does not take binds the bare template as a whole, not with its return type
                        if (self::requiresMoreParamsThan($source_input, $source_atomic)) {
                            continue 2;
                        }

                        // the return type is bound at depth 1 whatever the depth of the union
                        $shallow_bounds[] = $bound;
                    } elseif (($source_atomic instanceof TGenericObject || $source_atomic instanceof TIterable)
                        && $bound->equality_bound_classlike === null
                    ) {
                        $object_depth = max($object_depth, $bound->appearance_depth);
                    } elseif ($bound->appearance_depth === $depth
                        && ($source_atomic instanceof TTemplateParam
                            || $source_atomic instanceof TTemplateParamClass
                            || $source_atomic instanceof TArray
                            || $source_atomic instanceof TKeyedArray)
                    ) {
                        $shallow_bounds[] = $bound;
                    } else {
                        continue 2;
                    }
                }

                foreach ($shallow_bounds as $bound) {
                    $bound->appearance_depth = $object_depth;
                }
            }
        }
    }

    /**
     * Only one of the alternatives of a union gives an argument its type, the one that binds the template deepest: `1`
     * rather than `list{1}` for `T|iterable<T>`. The items of `array{T, list<T>}` are all there, so the depths don't
     * choose between them.
     *
     * @param array<string, array<string, array<int, array{Atomic, list<Atomic>, ?Union}>>> $bound_sources
     * @param array<string, array<string, list<array{Atomic, TemplateBound, int, list<Atomic>}>>> $repeated_bounds the bounds the
     *     alternatives found again, with their depth
     */
    private static function markBoundsWithDeeperAlternative(
        TemplateResult $template_result,
        array $bound_sources,
        array $repeated_bounds,
    ): void {
        foreach ($bound_sources as $template_name => $sources_by_class) {
            foreach ($sources_by_class as $defining_class => $sources_by_offset) {
                $max_depth = 0;
                $depth_by_alternative = [];
                $bounds_by_alternative = [];

                foreach ($repeated_bounds[$template_name][$defining_class] ?? [] as [$source_atomic, , $bound_depth]) {
                    $alternative = spl_object_id($source_atomic);
                    $depth_by_alternative[$alternative] = max($depth_by_alternative[$alternative] ?? 0, $bound_depth);
                    $max_depth = max($max_depth, $bound_depth);
                }

                foreach ($sources_by_offset as $offset => [$source_atomic]) {
                    $bound = $template_result->lower_bounds[$template_name][$defining_class][$offset] ?? null;

                    if ($bound === null) {
                        continue;
                    }

                    $alternative = spl_object_id($source_atomic);
                    $bounds_by_alternative[$alternative][] = $bound;
                    $depth_by_alternative[$alternative] = max(
                        $depth_by_alternative[$alternative] ?? 0,
                        $bound->appearance_depth,
                    );
                    $max_depth = max($max_depth, $bound->appearance_depth);
                }

                foreach ($bounds_by_alternative as $alternative => $bounds) {
                    if ($depth_by_alternative[$alternative] === $max_depth) {
                        continue;
                    }

                    foreach ($bounds as $bound) {
                        $bound->has_deeper_alternative = true;
                    }
                }
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function requiresMoreParamsThan(?Union $input_type, TClosure|TCallable $callable): bool
    {
        if ($input_type === null || $callable->params === null) {
            return false;
        }

        $param_count = count($callable->params);

        return array_any(
            $input_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => ($atomic instanceof TClosure || $atomic instanceof TCallable)
                && isset($atomic->params[$param_count])
                && !$atomic->params[$param_count]->is_optional
                && !$atomic->params[$param_count]->is_variadic,
        );
    }

    /**
     * Checks whether every input atom that matches $source_handled is also contained by $covariant_handled. When
     * the equality bounds have several types, which conflict whether the values fit or not, coercion from mixed is
     * enough, and an atom neither takes is left to the argument check.
     * Bare TTemplateParam is excluded: e.g. `Box<int>` is not subsumed by bare `T` in `Box<T>|T`.
     *
     * @param list<Atomic> $source_handled
     * @param list<Atomic> $covariant_handled
     */
    private static function inputMatchingAtomIsContainedBy(
        Codebase $codebase,
        ?Union $source_input,
        array $source_handled,
        Atomic $covariant_source,
        array $covariant_handled,
        bool $equality_bounds_conflict,
    ): bool {
        if ($source_input === null || $covariant_source instanceof TTemplateParam) {
            return false;
        }

        $matched_any = $equality_bounds_conflict;

        foreach ($source_input->getAtomicTypes() as $input_atomic) {
            if (!self::isContainedByAny($codebase, $input_atomic, $source_handled)) {
                continue;
            }

            $matched_any = true;

            if (!self::isContainedByAny($codebase, $input_atomic, $covariant_handled, $equality_bounds_conflict)) {
                return false;
            }
        }

        return $matched_any;
    }

    /**
     * When a union parameter like `Bag<T>|iterable<T>` or `Arrayable<TKey, TValue>|iterable<TKey, TValue>`
     * binds a template with an equality bound from one atom and also with a covariant bound of the same
     * type from another atom that accepts either the parameter atom or every matching input atom,
     * the equality bound is redundant: a wider template type is still accepted via the covariant branch.
     *
     * @param array<string, array<string, array<int, array{Atomic, list<Atomic>, ?Union}>>> $bound_sources
     * @param array<string, array<string, list<array{Atomic, TemplateBound, int, list<Atomic>}>>> $repeated_bounds the
     *     covariant bounds an earlier inference of the same arguments found already count too
     */
    private static function dropEqualityBoundsSubsumedByCovariantBounds(
        Codebase $codebase,
        TemplateResult $template_result,
        array $bound_sources,
        array $repeated_bounds,
    ): void {
        foreach ($bound_sources as $template_name => $sources_by_class) {
            foreach ($sources_by_class as $defining_class => $sources_by_offset) {
                $bounds = $template_result->lower_bounds[$template_name][$defining_class] ?? null;

                if ($bounds === null) {
                    continue;
                }

                /** @var array<string, list<array{Atomic, list<Atomic>}>> $covariant_sources */
                $covariant_sources = [];
                $equality_types = [];

                foreach ($sources_by_offset as $offset => [$source_atomic, $handled_atomics]) {
                    $bound = $bounds[$offset] ?? null;

                    if ($bound === null) {
                        continue;
                    }

                    $key = $bound->arg_offset . ':' . $bound->type->getId();

                    if ($bound->equality_bound_classlike === null) {
                        $covariant_sources[$key][] = [$source_atomic, $handled_atomics];
                    } else {
                        $equality_types[$key] = true;
                    }
                }

                foreach ($repeated_bounds[$template_name][$defining_class] ?? [] as [$source_atomic, $bound, , $handled]) {
                    if ($bound->equality_bound_classlike === null) {
                        $covariant_sources[$bound->arg_offset . ':' . $bound->type->getId()][] = [
                            $source_atomic,
                            $handled,
                        ];
                    }
                }

                if ($covariant_sources === []) {
                    continue;
                }

                $filtered_bounds = [];
                $dropped = false;

                foreach ($bounds as $offset => $bound) {
                    $source_entry = $sources_by_offset[$offset] ?? null;

                    if ($source_entry !== null
                        && $bound->equality_bound_classlike !== null
                        && isset($covariant_sources[$key = $bound->arg_offset . ':' . $bound->type->getId()])
                        && array_any(
                            $covariant_sources[$key],
                            static fn(array $covariant_entry): bool => $covariant_entry[0] !== $source_entry[0]
                                && (
                                    AtomicTypeComparator::isContainedBy(
                                        $codebase,
                                        $source_entry[0],
                                        $covariant_entry[0],
                                    )
                                    || self::inputMatchingAtomIsContainedBy(
                                        $codebase,
                                        $source_entry[2],
                                        $source_entry[1],
                                        $covariant_entry[0],
                                        $covariant_entry[1],
                                        count($equality_types) > 1,
                                    )
                                ),
                        )
                    ) {
                        $dropped = true;
                        continue;
                    }

                    $filtered_bounds[] = $bound;
                }

                if ($dropped && $filtered_bounds !== []) {
                    $template_result->lower_bounds[$template_name][$defining_class] = $filtered_bounds;
                }
            }
        }
    }

    /**
     * @param non-empty-array<Atomic> $atomic_types
     * @psalm-pure
     */
    private static function holdsATemplate(array $atomic_types): bool
    {
        $template_collector = new TemplateTypeCollector();
        $template_collector->traverseArray($atomic_types);

        return $template_collector->getTemplateTypes() !== [];
    }

    /**
     * An input atom contained by a template-free atom of the union, `'a'` for `string`, is that atom's and
     * not the template's, unless
     * - it is also contained by an atom that holds a template (`class-string<T>`, `iterable<T>`), which it
     *   binds, or
     * - it is all that is left (`notString("only")` binds `'only'`)
     *
     * @param array<string, Atomic> $original_atomic_types
     */
    private static function removeInputOfTemplateFreeAtomics(
        Codebase $codebase,
        TemplateResult $template_result,
        Union $other_input_type,
        array $original_atomic_types,
    ): Union {
        $template_free_atomic_types = [];
        $templated_atomic_types = [];

        foreach ($original_atomic_types as $original_atomic_type) {
            if (!self::holdsATemplate([$original_atomic_type])) {
                $template_free_atomic_types[] = $original_atomic_type;
            } elseif ($original_atomic_type instanceof TTemplateParamClass) {
                $templated_atomic_types = [
                    ...$templated_atomic_types,
                    ...self::getClassStringsOfTemplateParamClass($original_atomic_type, $template_result),
                ];
            } elseif (!$original_atomic_type instanceof TTemplateParam) {
                $templated_atomic_types[] = $original_atomic_type;
            }
        }

        return self::withoutAtomicTypes(
            $other_input_type,
            static fn(Atomic $input_atomic_type): bool
                => self::isContainedByAny($codebase, $input_atomic_type, $template_free_atomic_types)
                    && !self::isContainedByAny($codebase, $input_atomic_type, $templated_atomic_types),
        ) ?? $other_input_type;
    }

    /**
     * Whether the template-free atoms of the union take all of the input, as `null` does for `T|null`
     *
     * @param array<string, Atomic> $original_atomic_types
     */
    private static function isTakenByTemplateFreeAtomics(
        Codebase $codebase,
        Union $input_type,
        array $original_atomic_types,
    ): bool {
        $template_free_atomic_types = array_filter(
            $original_atomic_types,
            static fn(Atomic $atomic_type): bool => !self::holdsATemplate([$atomic_type]),
        );

        return array_all(
            $input_type->getAtomicTypes(),
            static function (Atomic $input_atomic_type) use ($codebase, $template_free_atomic_types): bool {
                // an `object` and a literal string are contained by a callable, even if they are not one
                $container_atomic_types = $input_atomic_type->isCallableType()
                    ? $template_free_atomic_types
                    : array_filter(
                        $template_free_atomic_types,
                        static fn(Atomic $atomic_type): bool => !$atomic_type instanceof TCallable,
                    );
                $comparison_result = new TypeComparisonResult();

                return $container_atomic_types !== []
                    && UnionTypeComparator::isContainedBy(
                        $codebase,
                        new Union([$input_atomic_type]),
                        new Union($container_atomic_types),
                        union_comparison_result: $comparison_result,
                        // an int given for a float is still an int
                        allow_float_int_equality: false,
                    )
                    && !$comparison_result->to_string_cast;
            },
        );
    }

    /**
     * The input as the atoms of the union match it
     *
     * @psalm-external-mutation-free
     */
    private static function getInputToMatch(?Union $input_type, Union $union_type, Codebase $codebase): ?Union
    {
        if (!$input_type) {
            return null;
        }

        // a bare `T` takes the variable of a `Coll<`_0>` a call returned; `Coll<T>`, `class-string<T>` and `T|null`
        // match what that variable holds
        if (!($union_type->isSingleAtomic() && $union_type->hasTemplate())) {
            $input_type = TypeVariableResolver::resolveTopLevel($input_type, $codebase, from_call: true);
        }

        $atomic_types = $union_type->getAtomicTypes();

        // `bool` is `true|false`: a `false` or `true` atom of the union takes its half, the template the other
        if ($input_type->hasType('bool')
            && !isset($atomic_types['bool'])
            && isset($atomic_types['false']) !== isset($atomic_types['true'])
        ) {
            $builder = $input_type->getBuilder();
            $builder->removeType('bool');
            $builder->addType(isset($atomic_types['false']) ? new TTrue() : new TFalse());

            return $builder->freeze();
        }

        return $input_type;
    }

    /**
     * This replaces template types in unions with standins (normally the template as type)
     *
     * $input_type here is normally the argument passed to a templated function or method.
     *
     * This method fills in the values in $template_result based on how the various atomic types
     * of $union_type match up to the types inside $input_type
     *
     * @param bool $by_ref whether $input_type is what an argument passed by reference holds before the call
     */
    public static function replace(
        Union $union_type,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        ?Union $input_type,
        ?int $input_arg_offset = null,
        ?string $calling_class = null,
        ?string $calling_function = null,
        bool $replace = true,
        bool $add_lower_bound = false,
        ?string $bound_equality_classlike = null,
        int $depth = 1,
        bool $by_ref = false,
    ): Union {
        if ($union_type->getRecursiveParts() !== null) {
            return $union_type;
        }

        if (LeafTypes::isLeafUnion($union_type)) {
            return $union_type;
        }

        $atomic_types = [];

        $original_atomic_types = $union_type->getAtomicTypes();

        $input_type = self::getInputToMatch($input_type, $union_type, $codebase);

        // input atoms that share a key with a union atom are matched by that atom, so they
        // never become part of the type inferred for the other atoms, e.g. `null` for `T|null`.
        // The same template on both sides (a recursive call) is what the bare template takes
        $other_input_type = $input_type;
        $matched_input_type = null;
        $has_input = $input_type !== null;

        if ($input_type && !$input_type->isSingleAtomic()) {
            $other_input_type = self::withoutAtomicTypes(
                $input_type,
                static fn(Atomic $_, string $key): bool => isset($original_atomic_types[$key])
                    && !$original_atomic_types[$key] instanceof TTemplateParam,
            );

            if ($other_input_type) {
                $other_input_type = self::removeInputOfTemplateFreeAtomics(
                    $codebase,
                    $template_result,
                    $other_input_type,
                    $original_atomic_types,
                );
            }

            // a bare template takes only the input atoms no other atom matches; an atom holding the template takes
            // the matched ones below, at the bare template's depth
            if (array_any(
                $original_atomic_types,
                static fn(Atomic $atomic_type): bool => $atomic_type instanceof TTemplateParam,
            )) {
                $matched_input_type = $input_type;
                $input_type = $other_input_type;
            }
        }

        $had_template = false;

        /** @var array<string, array<string, array<int, array{Atomic, list<Atomic>, ?Union}>>> $bound_sources */
        $bound_sources = [];

        /** @var array<string, array<string, list<array{Atomic, TemplateBound, int, list<Atomic>}>>> $repeated_bounds */
        $repeated_bounds = [];

        foreach ($original_atomic_types as $key => $atomic_type) {
            // it binds nothing and stays as it is
            if (isset(LeafTypes::LEAF_CLASSES[$atomic_type::class])) {
                $atomic_types[] = $atomic_type;
                continue;
            }

            $matches_input_key = $input_type && $input_type->hasType($key);
            $atomic_input_type = $matches_input_key ? $input_type : $other_input_type;
            $bound_counts = null;

            // an atom holding the template (`list<T>` of `T|list<T>`) takes the input atoms of its kind, and binds the
            // template beside the bare one, not deeper than it: `list<int>|string` binds `int|string`
            if ($matched_input_type !== null
                && !$atomic_type instanceof TTemplateParam
                && $matched_input_type->hasType($key)
                && self::holdsATemplate([$atomic_type])
            ) {
                $atomic_input_type = $matched_input_type;
                $bound_counts = self::countLowerBounds($template_result);
            }

            if ($atomic_input_type) {
                $atomic_input_type = self::withoutInputOfOtherAtomicTypes(
                    $codebase,
                    $template_result,
                    $atomic_input_type,
                    $atomic_type,
                    $original_atomic_types,
                );
            }

            // nothing is left to infer the other atoms from, so keep them as they are
            // the receiver's binding of a bare template still applies when the other atoms took the whole argument
            if ($has_input && !$atomic_input_type
                && !($template_result->of_receiver && $atomic_type instanceof TTemplateParam)
            ) {
                $atomic_types[] = $atomic_type;
                continue;
            }

            $atom_bound_counts = self::countLowerBoundsForUnion($atomic_input_type, $original_atomic_types, $template_result);
            $repeated_count = count($template_result->repeated_lower_bounds);

            $handled_atomics = self::handleAtomicStandin(
                $atomic_type,
                $key,
                $template_result,
                $codebase,
                $statements_analyzer,
                $atomic_input_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                $bound_equality_classlike,
                $depth,
                $original_atomic_types,
                $had_template,
                $by_ref,
            );
            $atomic_types = [...$atomic_types, ...$handled_atomics];

            if ($bound_counts !== null) {
                self::setDepthOfBoundsAddedSince($template_result, $bound_counts, $depth);
            }

            self::recordBoundSourcesSince(
                $template_result,
                $atom_bound_counts,
                $atomic_type,
                $handled_atomics,
                $atomic_input_type,
                $bound_sources,
            );

            if ($atom_bound_counts !== null) {
                self::recordRepeatedBoundsSince(
                    $template_result,
                    $repeated_count,
                    $atomic_type,
                    $handled_atomics,
                    // as setDepthOfBoundsAddedSince() does for the new bounds
                    $bound_counts !== null ? $depth : null,
                    $repeated_bounds,
                );
            }
        }

        if ($matched_input_type !== null) {
            self::keepBoundsBesideContainers($template_result, $bound_sources, $repeated_bounds, $depth);
        }

        self::dropBoundsOfOtherAlternatives($codebase, $template_result, $bound_sources, $repeated_bounds);

        // the result keeps the parent nodes: this also runs on argument types, whose data flow must survive
        if ($replace) {
            return self::buildReplacedUnion(
                $union_type,
                $original_atomic_types,
                $atomic_types,
                $template_result,
                $codebase,
                $had_template,
            );
        }

        return $union_type;
    }

    /**
     * The input of an atom of a union without what another atom of the union takes, or null if nothing is left
     *
     * @param array<string, Atomic> $original_atomic_types
     */
    private static function withoutInputOfOtherAtomicTypes(
        Codebase $codebase,
        TemplateResult $template_result,
        Union $input_type,
        Atomic $atomic_type,
        array $original_atomic_types,
    ): ?Union {
        if (count($original_atomic_types) === 1) {
            return $input_type;
        }

        if ($atomic_type instanceof TTemplateParam) {
            // each template of `K|V` given for `K|V` takes itself
            if ($input_type->hasType($atomic_type->getKey())) {
                $input_type = self::withoutAtomicTypes(
                    $input_type,
                    static fn(Atomic $_, string $key): bool => $key !== $atomic_type->getKey()
                        && ($original_atomic_types[$key] ?? null) instanceof TTemplateParam,
                );
            }

            // a class string a `class-string<T>` of the union takes binds that atom, not the bare `T` of the union
            // (`Foo::class` for `class-string<T>|T` is not a `T`)
            $class_strings = self::getClassStringsOfTemplateParamClasses($original_atomic_types, $template_result)
                [$atomic_type->param_name][$atomic_type->defining_class] ?? null;

            if ($input_type !== null && $class_strings !== null) {
                $input_type = self::withoutAtomicTypes(
                    $input_type,
                    static fn(Atomic $input_atomic_type): bool
                        => self::isContainedByAny($codebase, $input_atomic_type, $class_strings),
                );
            }

            // an object a generic atom of the union takes for the same template binds that atom, not the bare `T`
            // (`Box<int>` for `Box<T>|T` is not a `T`)
            return $input_type === null ? null : self::removeInputOfContainerAtomicTypes(
                $codebase,
                $input_type,
                $atomic_type,
                $original_atomic_types,
            );
        }

        // a class string outside the bound of `class-string<T>` is not one of its values when another atom of
        // the union takes it (`Foo::class` for `class-string<T>|string`, `T of Bar`), so it binds nothing
        if ($atomic_type instanceof TTemplateParamClass
            && ($bound_class_strings = self::getBoundClassStrings($atomic_type, $template_result)) !== null
        ) {
            return self::removeClassStringsOtherAtomicTypesTake(
                $codebase,
                $input_type,
                $atomic_type,
                $original_atomic_types,
                $bound_class_strings,
            );
        }

        return $input_type;
    }

    /**
     * @param array<string, Atomic> $original_atomic_types
     * @param list<Atomic> $atomic_types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function buildReplacedUnion(
        Union $union_type,
        array $original_atomic_types,
        array $atomic_types,
        TemplateResult $template_result,
        Codebase $codebase,
        bool $had_template,
    ): Union {
        if (array_values($original_atomic_types) === $atomic_types || !$atomic_types) {
            return $union_type;
        }

        $from_array_key = $union_type->from_array_key || array_any(
            $original_atomic_types,
            static fn(Atomic $type): bool => $type instanceof TTemplateParam
                && ($template_result->template_types[$type->param_name][$type->defining_class] ?? null)
                    ?->from_array_key === true,
        );

        $properties = [
            'ignore_nullable_issues' => $union_type->ignore_nullable_issues,
            'ignore_falsable_issues' => $union_type->ignore_falsable_issues,
            'possibly_undefined' => $union_type->possibly_undefined,
            'had_template' => $had_template,
            'parent_nodes' => $union_type->parent_nodes,
            // a template replaced with never leaves no value of its own: it doesn't say the function may
            // not return, as a `|never` the type was written with does
            'explicit_never' => $union_type->explicit_never,
            'from_array_key' => $from_array_key,
        ];

        if (count($atomic_types) > 1) {
            return TypeCombiner::combineDeclared($atomic_types, $codebase)
                ->setProperties($properties);
        }

        return new Union($atomic_types, $properties);
    }

    /**
     * The class strings of the `class-string<T>` atoms of a union, by template
     *
     * @param array<string, Atomic> $atomic_types
     * @return array<string, array<string, non-empty-list<TClassString>>>
     * @psalm-capabilities read-props
     */
    private static function getClassStringsOfTemplateParamClasses(
        array $atomic_types,
        TemplateResult $template_result,
    ): array {
        $class_strings = [];

        foreach ($atomic_types as $atomic_type) {
            if ($atomic_type instanceof TTemplateParamClass) {
                $class_strings[$atomic_type->param_name][$atomic_type->defining_class] = [
                    ...self::getClassStringsOfTemplateParamClass($atomic_type, $template_result),
                    ...$class_strings[$atomic_type->param_name][$atomic_type->defining_class] ?? [],
                ];
            }
        }

        return $class_strings;
    }

    /**
     * The class strings `class-string<T>` stands for: those of every class of the declared bound of `T`, and not only
     * of the first class of a bound like `A|B` the atom itself keeps
     *
     * @return non-empty-list<TClassString>
     * @psalm-capabilities read-props
     */
    private static function getClassStringsOfTemplateParamClass(
        TTemplateParamClass $atomic_type,
        TemplateResult $template_result,
    ): array {
        return self::getBoundClassStrings($atomic_type, $template_result)
            ?? [new TClassString(
                $atomic_type->as,
                $atomic_type->as_type,
                is_interface: $atomic_type->is_interface,
                is_enum: $atomic_type->is_enum,
            )];
    }

    /**
     * The class strings of the classes the declared bound of `T` in `class-string<T>` allows, whatever their type
     * arguments (`Box` for `T of Box<U>`), or null when the bound is not made of classes
     *
     * @return ?non-empty-list<TClassString>
     * @psalm-capabilities read-props
     */
    private static function getBoundClassStrings(
        TTemplateParamClass $atomic_type,
        TemplateResult $template_result,
    ): ?array {
        $bound = $template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class] ?? null;

        if ($bound === null) {
            return null;
        }

        $class_strings = [];

        foreach ($bound->getAtomicTypes() as $bound_atomic_type) {
            if ($bound_atomic_type instanceof TGenericObject) {
                $bound_atomic_type = new TNamedObject(
                    $bound_atomic_type->value,
                    $bound_atomic_type->is_static,
                    false,
                    $bound_atomic_type->extra_types,
                );
            }

            if ($bound_atomic_type instanceof TNamedObject) {
                $class_strings[] = self::getClassStringOf($bound_atomic_type, $atomic_type);
            } elseif ($bound_atomic_type instanceof TObject) {
                $class_strings[] = new TClassString(
                    is_interface: $atomic_type->is_interface,
                    is_enum: $atomic_type->is_enum,
                );
            } elseif (!$bound_atomic_type instanceof TNull) {
                return null;
            }
        }

        if ($class_strings === []) {
            return null;
        }

        return self::holdsATemplate($class_strings) ? null : $class_strings;
    }

    /**
     * @param array<string, Atomic> $union_atomic_types
     */
    private static function removeInputOfContainerAtomicTypes(
        Codebase $codebase,
        Union $input_type,
        TTemplateParam $template,
        array $union_atomic_types,
    ): ?Union {
        $generic_atomic_types = [];

        foreach ($union_atomic_types as $union_atomic_type) {
            if (!$union_atomic_type instanceof TGenericObject
                && !$union_atomic_type instanceof TIterable
                && !$union_atomic_type instanceof TClosure
                && !$union_atomic_type instanceof TCallable
            ) {
                continue;
            }

            $template_collector = new TemplateTypeCollector();
            $template_collector->traverseArray([$union_atomic_type]);

            $held_templates = $template_collector->getTemplateTypes();

            if (!array_any(
                $held_templates,
                static fn(TTemplateParam $held_template): bool => $held_template->param_name === $template->param_name
                    && $held_template->defining_class === $template->defining_class,
            )) {
                continue;
            }

            // the atom as it takes any type of the bounds of its templates: an invariant param holding one takes
            // any type within the bound, as it does for the template
            $bounds = [];
            foreach ($held_templates as $held_template) {
                $bounds[$held_template->param_name][$held_template->defining_class] = $held_template->as;
            }

            if ($union_atomic_type instanceof TClosure || $union_atomic_type instanceof TCallable) {
                $generic_atomic_types = [
                    ...$generic_atomic_types,
                    ...array_values(TemplateInferredTypeReplacer::replace(
                        new Union([$union_atomic_type]),
                        new TemplateResult([], $bounds),
                        $codebase,
                    )->getAtomicTypes()),
                ];
                continue;
            }

            $take_bounds = static function (Union $type_param) use ($bounds, $codebase): Union {
                $bound_type_param = TemplateInferredTypeReplacer::replace(
                    $type_param,
                    new TemplateResult([], $bounds),
                    $codebase,
                );

                return $type_param->hasTemplate()
                    ? $bound_type_param->setProperties(['had_template' => true])
                    : $bound_type_param;
            };

            $generic_atomic_types[] = $union_atomic_type instanceof TIterable
                ? $union_atomic_type->setTypeParams([
                    $take_bounds($union_atomic_type->type_params[0]),
                    $take_bounds($union_atomic_type->type_params[1]),
                ])
                : $union_atomic_type->setTypeParams(array_map($take_bounds, $union_atomic_type->type_params));
        }

        if ($generic_atomic_types === []) {
            return $input_type;
        }

        // a callable binds the templates of `Closure(): T` only with a known return type
        $non_callable_atomic_types = array_values(array_filter(
            $generic_atomic_types,
            static fn(Atomic $type): bool => !$type instanceof TClosure && !$type instanceof TCallable,
        ));

        // only what the atom takes: `Box<int>` is a candidate for the bare `T` of `Box<array<T>>|T`
        $input_type = self::withoutAtomicTypes(
            $input_type,
            // `[]` stays in the bare `T`, as beside `array<T>`: taking it from there would leave `T` with `never`
            static fn(Atomic $input_atomic_type): bool => !($input_atomic_type instanceof TArray
                && $input_atomic_type->isEmptyArray()
            ) && self::isContainedByAny(
                $codebase,
                $input_atomic_type,
                self::hasKnownReturnType($codebase, $input_atomic_type)
                    ? $generic_atomic_types
                    : $non_callable_atomic_types,
            ),
        );

        if ($input_type === null
            || !array_any(
                $union_atomic_types,
                static fn(Atomic $union_atomic_type): bool => self::returnsTheTemplate($union_atomic_type, $template),
            )
        ) {
            return $input_type;
        }

        // a closure is called by `callable(): T`, unlike a string or an array that may be data: given without
        // signature, it returns what isn't known, so `T` takes any type of its bound
        $input_without_closures = self::withoutAtomicTypes(
            $input_type,
            static fn(Atomic $input_atomic_type): bool => $input_atomic_type instanceof TClosure
                && $input_atomic_type->params === null
                && $input_atomic_type->return_type === null,
        );

        if ($input_without_closures === $input_type) {
            return $input_type;
        }

        // a bound naming another template stands for what that one is bound to at the call
        $bound = $template->as->hasTemplate() ? Type::getMixed() : $template->as;

        return $input_without_closures === null
            ? $bound
            : Type::combineUnionTypes($input_without_closures, $bound, $codebase);
    }

    /**
     * Whether the atom is a callable returning the template itself, or null, as `callable(): T` and `callable(): ?T`.
     * One that takes the template (`callable(T): T`) transforms a value rather than giving one
     *
     * @psalm-pure
     */
    private static function returnsTheTemplate(Atomic $atomic_type, TTemplateParam $template): bool
    {
        $is_template = static fn(Atomic $atomic): bool => $atomic instanceof TTemplateParam
            && $atomic->param_name === $template->param_name
            && $atomic->defining_class === $template->defining_class;

        if ((!$atomic_type instanceof TClosure && !$atomic_type instanceof TCallable)
            || array_any(
                $atomic_type->params ?? [],
                static fn(FunctionLikeParameter $param): bool => $param->type !== null
                    && array_any($param->type->getTemplateTypes(), $is_template),
            )
        ) {
            return false;
        }

        $returned = $atomic_type->return_type?->getAtomicTypes() ?? [];

        return array_any($returned, $is_template)
            && array_all($returned, static fn(Atomic $atomic): bool => $is_template($atomic) || $atomic instanceof TNull);
    }

    private static function hasKnownReturnType(Codebase $codebase, Atomic $atomic_type): bool
    {
        $callable = $atomic_type instanceof TCallableObject
            ? $atomic_type->callable
            : CallableTypeComparator::getCallableFromAtomic($codebase, $atomic_type);

        return $callable?->return_type !== null;
    }

    /**
     * The input of `class-string<T>` without the class strings outside its bound that another atom of the union takes
     *
     * @param array<Atomic> $atomic_types the atoms of the union
     * @param non-empty-list<TClassString> $bound_class_strings
     */
    private static function removeClassStringsOtherAtomicTypesTake(
        Codebase $codebase,
        Union $input_type,
        TTemplateParamClass $atomic_type,
        array $atomic_types,
        array $bound_class_strings,
    ): ?Union {
        // a bare template takes what its bound takes
        $other_atomic_types = [];

        foreach ($atomic_types as $other_atomic_type) {
            if ($other_atomic_type === $atomic_type) {
                continue;
            }

            if ($other_atomic_type instanceof TTemplateParam) {
                $other_atomic_types = [
                    ...$other_atomic_types,
                    ...array_values($other_atomic_type->as->getAtomicTypes()),
                ];
            } else {
                $other_atomic_types[] = $other_atomic_type;
            }
        }

        return self::withoutAtomicTypes(
            $input_type,
            static fn(Atomic $input_atomic_type): bool
                => !self::isContainedByAny($codebase, $input_atomic_type, $bound_class_strings)
                    && self::isContainedByAny($codebase, $input_atomic_type, $other_atomic_types),
        );
    }

    /**
     * The type without the atoms to remove, or null if none is left
     *
     * @param Closure[_](Atomic, string): bool $is_removed
     * @psalm-pure
     */
    private static function withoutAtomicTypes(Union $type, Closure $is_removed): ?Union
    {
        $builder = null;

        foreach ($type->getAtomicTypes() as $key => $atomic_type) {
            if ($is_removed($atomic_type, $key)) {
                $builder ??= $type->getBuilder();
                $builder->removeType($key);
            }
        }

        if ($builder === null) {
            return $type;
        }

        return $builder->isUnionEmpty() ? null : $builder->freeze();
    }

    /**
     * @param list<Atomic> $container_atomic_types
     */
    private static function isContainedByAny(
        Codebase $codebase,
        Atomic $input_atomic_type,
        array $container_atomic_types,
        bool $coerce_mixed = false,
    ): bool {
        return array_any(
            $container_atomic_types,
            static function (Atomic $atomic_type) use ($codebase, $input_atomic_type, $coerce_mixed): bool {
                $comparison_result = new TypeComparisonResult();

                return (AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $input_atomic_type,
                    $atomic_type,
                    atomic_comparison_result: $comparison_result,
                ) || ($coerce_mixed
                    && $comparison_result->type_coerced
                    && $comparison_result->type_coerced_from_mixed))
                    && !$comparison_result->to_string_cast;
            },
        );
    }

    /**
     * @param array<string, Atomic> $original_atomic_types those of the union $atomic_type is of
     * @return list<Atomic>
     */
    private static function handleAtomicStandin(
        Atomic $atomic_type,
        string $key,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        ?Union $input_type,
        ?int $input_arg_offset,
        ?string $calling_class,
        ?string $calling_function,
        bool $replace,
        bool $add_lower_bound,
        ?string $bound_equality_classlike,
        int $depth,
        array $original_atomic_types,
        bool &$had_template,
        bool $by_ref,
    ): array {
        $was_single = count($original_atomic_types) === 1;

        // the name, without the type parameters or purity arguments
        $key = substr($key, 0, strcspn($key, '<['));

        if ($atomic_type instanceof TTemplateParam
            && isset($template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class])
        ) {
            return self::handleTemplateParamStandin(
                $atomic_type,
                $key,
                $input_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $template_result,
                $codebase,
                $statements_analyzer,
                $replace,
                $add_lower_bound,
                $bound_equality_classlike,
                $depth,
                $was_single,
                $had_template,
                $by_ref,
                $by_ref
                    && $input_type
                    && self::isTakenByTemplateFreeAtomics($codebase, $input_type, $original_atomic_types),
            );
        }

        // a template of the class being analysed here is the caller's own: a call's bindings of the receiver's class
        // templates were applied to the declared type before
        if ($atomic_type instanceof TTemplateParam
            && isset($template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class])
            && ($atomic_type->defining_class !== $calling_class
                || $template_result->isForAnotherObject($calling_class))
        ) {
            $most_specific_type = self::getMostSpecificTypeFromBounds(
                $template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class],
                $codebase,
            );

            return array_values($most_specific_type->getAtomicTypes());
        }

        if ($replace
            && $atomic_type instanceof TTemplateParamClass
            && isset($template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class])
        ) {
            return self::handleTemplateParamClassStandin(
                $atomic_type,
                $input_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $template_result,
                $codebase,
                $statements_analyzer,
                $add_lower_bound,
                $bound_equality_classlike,
                $depth,
                $was_single,
            );
        }

        if ($replace
            && $atomic_type instanceof TTemplateParamClass
            && ($class_strings = self::replaceTemplateBound(
                $atomic_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $bound_equality_classlike,
                $depth,
            )) !== null
        ) {
            return $class_strings;
        }

        if ($atomic_type instanceof TTemplateIndexedAccess) {
            $replacement_type = $replace
                ? TemplateInferredTypeReplacer::resolveIndexedAccess($atomic_type, $template_result, $codebase)
                : null;

            return $replacement_type !== null ? array_values($replacement_type->getAtomicTypes()) : [$atomic_type];
        }

        if ($atomic_type instanceof TIndexedAccess) {
            if (!$replace) {
                return [$atomic_type];
            }

            // the template types of a receiver's class are what its templates stand for, and the templates of the
            // call are bound in a later pass
            if ($template_result->readonly) {
                $receiver_result = new TemplateResult([], $template_result->template_types);
                $replaced_type = $atomic_type->setTypes(
                    TemplateInferredTypeReplacer::replace($atomic_type->array_type, $receiver_result, $codebase),
                    TemplateInferredTypeReplacer::replace($atomic_type->offset, $receiver_result, $codebase),
                );

                return TypeExpander::expandAtomic($codebase, $replaced_type, null, null, null);
            }

            // a template no argument has bound yet stands for its bound, as it does on its own
            return array_values(TypeExpander::expandUnion(
                $codebase,
                TemplateInferredTypeReplacer::replace(new Union([$atomic_type]), $template_result, $codebase),
                null,
                null,
                null,
                true,
                true,
            )->getAtomicTypes());
        }

        if ($atomic_type instanceof TTemplateKeyOf
            || $atomic_type instanceof TTemplateValueOf) {
            if (!$replace) {
                return [$atomic_type];
            }

            $atomic_types = [];

            $include_first = true;
            $template_type = null;

            if (isset($template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class])) {
                $template_type = self::getReadTypeFromBounds(
                    $template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class],
                    $codebase,
                );
            } elseif (isset($template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class])) {
                // no argument binds the template: it is its bound, of what the templates there are bound to. A bound
                // naming the template (`T of array{b: value-of<T>}`), or one naming it back, leaves it as it is there
                $template_types = $template_result->template_types;
                unset($template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class]);

                try {
                    $template_type = self::replace(
                        $template_types[$atomic_type->param_name][$atomic_type->defining_class],
                        $template_result,
                        $codebase,
                        $statements_analyzer,
                        null,
                        $input_arg_offset,
                        $calling_class,
                        $calling_function,
                        true,
                        false,
                        null,
                        $depth + 1,
                    );
                } finally {
                    $template_result->template_types = $template_types;
                }
            }

            if ($template_type) {
                // a bound that is a class constant, an alias or properties-of is the array it stands for
                $template_type = self::expandBound($codebase, $template_type, $template_result, $calling_class);

                foreach ($template_type->getAtomicTypes() as $template_atomic) {
                    if (!$template_atomic instanceof TKeyedArray
                        && !$template_atomic instanceof TArray
                    ) {
                        return [$atomic_type];
                    }

                    if ($atomic_type instanceof TTemplateKeyOf) {
                        if ($template_atomic instanceof TKeyedArray) {
                            $template_atomic = $template_atomic->getGenericKeyType();
                        } else {
                            $template_atomic = $template_atomic->type_params[0];
                        }
                    } else {
                        if ($template_atomic instanceof TKeyedArray) {
                            $template_atomic = $template_atomic->getGenericValueType();
                        } else {
                            $template_atomic = $template_atomic->type_params[1];
                        }
                    }

                    $include_first = false;

                    foreach ($template_atomic->getAtomicTypes() as $key_atomic_type) {
                        $atomic_types[] = $key_atomic_type;
                    }
                }
            }

            if ($include_first) {
                $atomic_types[] = $atomic_type;
            }

            return $atomic_types;
        }

        if ($atomic_type instanceof TTemplatePropertiesOf) {
            if (!$replace) {
                return [$atomic_type];
            }

            $lower_bounds = $template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class]
                ?? null;
            $declared_bound = $template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class]
                ?? null;

            $argument_type = $lower_bounds !== null ? self::getReadTypeFromBounds($lower_bounds, $codebase) : null;
            // a template no argument has bound yet is its bound
            $type = $argument_type ?? $declared_bound;

            // an argument that is not known to be of a class (mixed, a template) leaves the classes of the bound, or
            // what properties-of gives for it where the bound has none
            return self::getPropertiesOfClasses($atomic_type, $argument_type)
                ?? self::getPropertiesOfClasses($atomic_type, $declared_bound)
                ?? (($type ? TemplateInferredTypeReplacer::getPropertiesOfTypes($atomic_type, $type) : [])
                    ?: [$atomic_type]);
        }

        if ($atomic_type instanceof TIntersection) {
            // the argument has the type of each member of the intersection
            $intersected_types = [];

            foreach ($atomic_type->types as $intersected_type) {
                $intersected_types[] = self::replace(
                    $intersected_type,
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $input_type,
                    $input_arg_offset,
                    $calling_class,
                    $calling_function,
                    $replace,
                    $add_lower_bound,
                    $bound_equality_classlike,
                    $depth + 1,
                );
            }

            return [$atomic_type->setTypes($intersected_types)];
        }

        if ($atomic_type instanceof TKeyOf || $atomic_type instanceof TValueOf) {
            return [self::replaceKeyOrValueOf(
                $atomic_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                $calling_class,
                $calling_function,
                $replace,
                $depth,
            )];
        }

        if (Type::isIntersectionType($atomic_type)
            && $atomic_type->getIntersectionTypes() !== []
        ) {
            return self::handleIntersectedAtomicStandin(
                $atomic_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                $bound_equality_classlike,
                $depth,
                $was_single,
                $had_template,
            );
        }

        return self::replacePlainAtomicStandin(
            $atomic_type,
            $key,
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            $depth,
            $was_single,
            $had_template,
        );
    }

    /**
     * `key-of<properties-of<T>>` of what T is: the templates in the type are read, never inferred from a key or value
     * given for them
     */
    private static function replaceKeyOrValueOf(
        TKeyOf|TValueOf $atomic_type,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        ?string $calling_class,
        ?string $calling_function,
        bool $replace,
        int $depth,
    ): TKeyOf|TValueOf {
        $type = self::replace(
            $atomic_type->type,
            $template_result,
            $codebase,
            $statements_analyzer,
            null,
            null,
            $calling_class,
            $calling_function,
            $replace,
            false,
            null,
            $depth + 1,
        );

        return TemplateKeyOrValueOf::withType($atomic_type, $type);
    }

    /**
     * The `properties-of<Foo>` of each class of the type, or null if it is not only made of classes
     *
     * @return ?non-empty-list<TPropertiesOf>
     * @psalm-pure
     */
    private static function getPropertiesOfClasses(TTemplatePropertiesOf $properties_of, ?Union $type): ?array
    {
        $properties_of_types = [];

        foreach ($type?->getAtomicTypes() ?? [] as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject) {
                return null;
            }

            $properties_of_types[] = new TPropertiesOf($atomic_type, $properties_of->visibility_filter);
        }

        return $properties_of_types ?: null;
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private static function replacePlainAtomicStandin(
        Atomic $atomic_type,
        string $key,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        ?Union $input_type,
        ?int $input_arg_offset,
        ?string $calling_class,
        ?string $calling_function,
        bool $replace,
        bool $add_lower_bound,
        int $depth,
        bool $was_single,
        bool &$had_template,
    ): array {
        // a literal has no template, and only the same literal matches it
        if ($atomic_type instanceof TLiteralInt
            || $atomic_type instanceof TLiteralFloat
            || $atomic_type instanceof TLiteralString
        ) {
            return [$atomic_type];
        }

        $matching_atomic_types = [];

        if ($input_type && !$input_type->hasMixed()) {
            $matching_atomic_types = self::findMatchingAtomicTypesForTemplate(
                $atomic_type,
                $key,
                $codebase,
                $statements_analyzer,
                $input_type,
            );
        }

        if ($matching_atomic_types === []) {
            $replaced_atomic_type = $atomic_type->replaceTemplateTypesWithStandins(
                $template_result,
                $codebase,
                $statements_analyzer,
                null,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                $depth + 1,
            );

            // not where another alternative stays in the union: what it holds is not given by the inferred template
            if ($was_single && $replaced_atomic_type !== $atomic_type && !$template_result->readonly) {
                $had_template = true;
            }

            return [$replaced_atomic_type];
        }

        return self::replaceMatchingAtomicTypes(
            $atomic_type,
            $matching_atomic_types,
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            $depth,
            $was_single,
            $had_template,
        );
    }

    /**
     * The type inferred for an untyped closure param is what the templates of the expected param were bound to: it
     * bounds them no further, so their upper bounds are put back after the callable is replaced. A template bound to
     * mixed (or not bound) still takes the param's type as its upper bound, and so does one that a typed param of the
     * same closure takes too.
     *
     * @return array<string, array<string, ?TemplateBound>>
     * @psalm-mutation-free
     */
    private static function getUpperBoundsBoundByUntypedParams(
        Atomic $atomic_type,
        Atomic $input_type,
        TemplateResult $template_result,
    ): array {
        if (!($atomic_type instanceof TCallable || $atomic_type instanceof TClosure)
            || !($input_type instanceof TCallable || $input_type instanceof TClosure)
            || $atomic_type->params === null
            || $input_type->params === null
        ) {
            return [];
        }

        $upper_bounds = [];
        $bound_by_typed_params = [];
        $untyped_params_templates = [];

        foreach ($atomic_type->params as $offset => $param) {
            $input_param = $input_type->params[$offset] ?? null;

            if ($param->type === null || $input_param === null) {
                continue;
            }

            $template_types = $param->type->getTemplateTypes();

            if ($input_param->type_inferred && $input_param->signature_type === null) {
                if ($template_types !== []) {
                    $untyped_params_templates[] = $template_types;
                }

                continue;
            }

            foreach ($template_types as $template_type) {
                $bound_by_typed_params[$template_type->param_name][$template_type->defining_class] = true;
            }
        }

        foreach ($untyped_params_templates as $template_types) {
            foreach ($template_types as $template_type) {
                if (isset($bound_by_typed_params[$template_type->param_name][$template_type->defining_class])) {
                    continue 2;
                }

                $lower_bounds = $template_result->lower_bounds
                    [$template_type->param_name][$template_type->defining_class] ?? [];

                if ($lower_bounds === []) {
                    continue 2;
                }

                foreach ($lower_bounds as $lower_bound) {
                    if ($lower_bound->type->hasMixed()) {
                        continue 3;
                    }
                }
            }

            foreach ($template_types as $template_type) {
                $upper_bound = $template_result->upper_bounds
                    [$template_type->param_name][$template_type->defining_class] ?? null;

                // a later bound narrows the object in place
                $upper_bounds[$template_type->param_name][$template_type->defining_class]
                    = $upper_bound !== null ? clone $upper_bound : null;
            }
        }

        return $upper_bounds;
    }

    /**
     * @param TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject $atomic_type
     * @return non-empty-list<Atomic>
     */
    private static function handleIntersectedAtomicStandin(
        Atomic $atomic_type,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        ?Union $input_type,
        ?int $input_arg_offset,
        ?string $calling_class,
        ?string $calling_function,
        bool $replace,
        bool $add_lower_bound,
        ?string $bound_equality_classlike,
        int $depth,
        bool $was_single,
        bool &$had_template,
    ): array {
        $extra_types = $atomic_type->getIntersectionTypes();
        $base_atomic = $atomic_type->setIntersectionTypes([]);
        $base_key = $base_atomic->getKey(false);
        $base_key = substr($base_key, 0, strcspn($base_key, '<['));

        $results = self::replacePlainAtomicStandin(
            $base_atomic,
            $base_key,
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            $depth,
            $was_single,
            $had_template,
        );

        $changed = $results !== [$base_atomic];

        foreach ($extra_types as $extra_type) {
            $replaced_extra_union = self::replace(
                new Union([$extra_type]),
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                $bound_equality_classlike,
                $depth,
            );

            if ($was_single && $replaced_extra_union->had_template) {
                $had_template = true;
            }

            if (!$replace) {
                continue;
            }

            // in a param of a callable, the type behind a type variable would bind the variable of a wider closure
            $read_extra_union = $add_lower_bound
                ? $replaced_extra_union
                : TypeVariableResolver::resolveTopLevel($replaced_extra_union, $codebase);

            $branches = [];
            foreach ($read_extra_union->getAtomicTypes() as $extra_atomic) {
                if ($extra_atomic !== $extra_type) {
                    $changed = true;
                }

                if (Type::isIntersectionType($extra_atomic)) {
                    $branches[] = self::flattenIntersectionMember($extra_atomic);
                } elseif ($extra_atomic instanceof TObject) {
                    $branches[] = [];
                    $changed = true;
                }
            }

            if ($branches === []) {
                $branches = [[$extra_type]];
            }

            $next_results = [];
            foreach ($results as $result) {
                if (!Type::isIntersectionType($result)) {
                    $next_results[] = $result;
                    continue;
                }

                $base_result = $result->getIntersectionTypes() === []
                    ? $result
                    : $result->setIntersectionTypes([]);
                foreach ($branches as $branch) {
                    $combined_extra_types = $result->getIntersectionTypes();
                    foreach ($branch as $part) {
                        if (!$part->equals($base_result, false)) {
                            $combined_extra_types[$part->getKey()] = $part;
                        }
                    }

                    $next_results[] = $result->setIntersectionTypes($combined_extra_types);
                }
            }

            $results = $next_results;
        }

        if (!$replace || !$changed) {
            return [$atomic_type];
        }

        return $results;
    }

    /**
     * @param TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject $atomic
     * @return non-empty-list<TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject>
     */
    private static function flattenIntersectionMember(Atomic $atomic): array
    {
        $extra_types = $atomic->getIntersectionTypes();
        if ($extra_types === []) {
            return [$atomic];
        }

        $parts = [$atomic->setIntersectionTypes([])];

        foreach ($extra_types as $extra_type) {
            foreach (self::flattenIntersectionMember($extra_type) as $extra_part) {
                $parts[] = $extra_part;
            }
        }

        return $parts;
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private static function getIntersectionAtomics(Atomic $atomic): array
    {
        return Type::isIntersectionType($atomic)
            ? self::flattenIntersectionMember($atomic)
            : [$atomic];
    }

    /**
     * @param non-empty-list<Atomic> $matching_atomic_types
     * @return non-empty-list<Atomic>
     */
    private static function replaceMatchingAtomicTypes(
        Atomic $atomic_type,
        array $matching_atomic_types,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        ?int $input_arg_offset,
        ?string $calling_class,
        ?string $calling_function,
        bool $replace,
        bool $add_lower_bound,
        int $depth,
        bool $was_single,
        bool &$had_template,
    ): array {
        $atomic_types = [];

        foreach ($matching_atomic_types as $matching_atomic_type) {
            $upper_bounds_before = self::getUpperBoundsBoundByUntypedParams(
                $atomic_type,
                $matching_atomic_type,
                $template_result,
            );

            // the bounds of the templates a generic callable declares take what the call inferred of its templates
            if (($atomic_type instanceof TCallable || $atomic_type instanceof TClosure)
                && $atomic_type->templates !== null
                && $template_result->lower_bounds
            ) {
                $atomic_type = CallableTemplates::withInferredBounds($codebase, $atomic_type, $template_result);
            }

            $template_result_before = null;
            $rigid_names = [];
            $is_generic_callable = ($matching_atomic_type instanceof TCallable
                    || $matching_atomic_type instanceof TClosure)
                && $matching_atomic_type->templates !== null
                && ($atomic_type instanceof TCallable || $atomic_type instanceof TClosure);

            // a generic callable is given as the instance the parameter calls, which infers no template of its own:
            // the templates of a generic parameter are rigid for it
            if ($is_generic_callable) {
                $rigid_params = CallableTemplates::rigid($codebase, $atomic_type, $matching_atomic_type)->params;

                foreach ($rigid_params ?? [] as $rigid_param) {
                    foreach ($rigid_param->type?->getTemplateTypes() ?? [] as $template) {
                        if ($template->defining_class === CallableTemplates::RIGID_OWNER) {
                            $rigid_names[$template->param_name] = true;
                        }
                    }
                }

                $template_result_before = clone $template_result;
                // a callable that can't take the parameters is reported where it is compared
                $matching_atomic_type = CallableTemplates::instantiateFor(
                    $codebase,
                    $matching_atomic_type,
                    $rigid_params,
                    $template_result,
                ) ?? CallableTemplates::atBounds($codebase, $matching_atomic_type);
            }

            $replaced_atomic_type = $atomic_type->replaceTemplateTypesWithStandins(
                $template_result,
                $codebase,
                $statements_analyzer,
                $matching_atomic_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                $depth + 1,
            );

            if ($upper_bounds_before !== []) {
                $template_result->restoreUpperBounds($upper_bounds_before);
            }

            if ($template_result_before && $rigid_names) {
                self::forgetRigidBounds($template_result, $template_result_before, $rigid_names);
            }

            // not where another alternative stays in the union: what it holds is not given by the inferred template
            if ($was_single && $replaced_atomic_type !== $atomic_type && !$template_result->readonly) {
                // a generic object in a type param of another generic is compared invariantly: an argument of a
                // subclass has to match what it inferred
                $inferred_type = $replace
                    && $input_arg_offset !== null
                    && $depth > 1
                    && $atomic_type instanceof TGenericObject
                    && $matching_atomic_type instanceof TNamedObject
                    && strtolower($matching_atomic_type->value) !== strtolower($atomic_type->value)
                        ? TemplateInferredTypeReplacer::replace(new Union([$atomic_type]), $template_result, $codebase)
                        : null;

                $template_collector = new TemplateTypeCollector(true);

                if ($inferred_type !== null) {
                    // also through `key-of<T>`, `value-of<T>`, `properties-of<T>` and `T[K]`, at any depth
                    $template_collector->traverseArray($inferred_type->getAtomicTypes());
                }

                if ($inferred_type !== null
                    && $inferred_type->isSingleAtomic()
                    && $template_collector->getTemplateTypes() === []
                ) {
                    $replaced_atomic_type = $inferred_type->getSingleAtomic();
                } else {
                    $had_template = true;
                }
            }

            $atomic_types[] = $replaced_atomic_type;
        }

        return $atomic_types;
    }

    /**
     * Forgets the bounds that a generic callable given for one records in terms of the rigid templates
     * `$rigid_names` of the generic callable it is given for: what the call infers can't name them. The bounds
     * recorded before stay, as those in terms of the rigid templates of a comparison around this one.
     *
     * @param array<string, true> $rigid_names
     */
    private static function forgetRigidBounds(
        TemplateResult $template_result,
        TemplateResult $before,
        array $rigid_names,
    ): void {
        foreach ($template_result->lower_bounds as $template_name => $bounds_by_class) {
            foreach ($bounds_by_class as $defining_class => $bounds) {
                $bounds_before = $before->lower_bounds[$template_name][$defining_class] ?? [];
                $kept = array_values(array_filter(
                    $bounds,
                    static fn(TemplateBound $bound): bool => in_array($bound, $bounds_before, true)
                        || !self::namesRigidTemplate($bound->type, $rigid_names),
                ));

                if ($kept !== []) {
                    $template_result->lower_bounds[$template_name][$defining_class] = $kept;
                } else {
                    unset($template_result->lower_bounds[$template_name][$defining_class]);
                }
            }

            if (!$template_result->lower_bounds[$template_name]) {
                unset($template_result->lower_bounds[$template_name]);
            }
        }

        foreach ($template_result->upper_bounds as $template_name => $bounds_by_class) {
            foreach ($bounds_by_class as $defining_class => $bound) {
                if ($bound !== ($before->upper_bounds[$template_name][$defining_class] ?? null)
                    && self::namesRigidTemplate($bound->type, $rigid_names)
                ) {
                    unset($template_result->upper_bounds[$template_name][$defining_class]);
                }
            }

            if (!$template_result->upper_bounds[$template_name]) {
                unset($template_result->upper_bounds[$template_name]);
            }
        }
    }

    /**
     * @param array<string, true> $rigid_names
     * @psalm-pure
     */
    private static function namesRigidTemplate(Union $type, array $rigid_names): bool
    {
        foreach ($type->getTemplateTypes() as $template) {
            if ($template->defining_class === CallableTemplates::RIGID_OWNER && isset($rigid_names[$template->param_name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * This method attempts to find bits of the input type (normally the argument type of a method call)
     * that match the base type (normally the param type of the method). These matches are used to infer
     * more template types
     *
     * Example: when passing `array<string|int>` to a function that expects `array<T>`, a rule in this method
     * identifies the matching atomic types for `T` as `string|int`
     *
     * @return list<Atomic>
     */
    private static function findMatchingAtomicTypesForTemplate(
        Atomic $base_type,
        string $key,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        Union $input_type,
    ): array {
        $matching_atomic_types = [];

        foreach ($input_type->getAtomicTypes() as $atomic_input_type) {
            foreach (self::getIntersectionAtomics($atomic_input_type) as $part) {
                self::matchAtomicPartForTemplate(
                    $base_type,
                    $key,
                    $codebase,
                    $statements_analyzer,
                    $part,
                    $matching_atomic_types,
                );
            }
        }

        return array_values($matching_atomic_types);
    }

    /**
     * @param array<string, Atomic> $matching_atomic_types
     */
    private static function matchAtomicPartForTemplate(
        Atomic $base_type,
        string $key,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        Atomic $atomic_input_type,
        array &$matching_atomic_types,
    ): void {
        // a map given for another array holds the classes of its bound and their objects
        if ($atomic_input_type instanceof TClassStringMap
            && !$base_type instanceof TClassStringMap
            && ($key === 'array' || $key === 'iterable')
        ) {
            $atomic_input_type = new TArray([
                ClassStringMapBoundReplacer::getKeyType($atomic_input_type),
                ClassStringMapBoundReplacer::getValueType($atomic_input_type),
            ]);
        }

        $part_key = $atomic_input_type->getKey(false);
        $part_key = substr($part_key, 0, strcspn($part_key, '<['));

        if ($part_key === $key
            || ($base_type instanceof TClosure && $atomic_input_type instanceof TClosure)
            || ($base_type instanceof TCallable
                && ($atomic_input_type instanceof TClosure || $atomic_input_type instanceof TCallable))
            || ($key === 'iterable'
                && ($atomic_input_type instanceof TArray || $atomic_input_type instanceof TKeyedArray))
        ) {
            $matching_atomic_types[self::getMatchKey($atomic_input_type)] = $atomic_input_type;
            return;
        }

        // `Foo::class` is a `class-string<Foo>`, with the bounds of the templates of `Foo`
        if ($atomic_input_type instanceof TLiteralClassString
            && $base_type instanceof TClassString
            && self::holdsATemplate([$base_type])
        ) {
            $type_params = $codebase->classlike_storage_provider->has($atomic_input_type->value)
                ? $codebase->classlike_storage_provider->get($atomic_input_type->value)->getClassTemplateTypes()
                : [];
            $class_string = new TClassString(
                $atomic_input_type->value,
                $type_params === []
                    ? new TNamedObject($atomic_input_type->value)
                    : new TGenericObject($atomic_input_type->value, $type_params),
            );
            $matching_atomic_types[$class_string->getId()] = $class_string;
            return;
        }

        if (str_starts_with($part_key, $key . '&')) {
            $matching_atomic_types[$atomic_input_type->getId()] = $atomic_input_type;
            return;
        }

        if ($base_type instanceof TCallable
            || ($base_type instanceof TCallableObject && $base_type->callable !== null)
        ) {
            $matching_atomic_type = $atomic_input_type instanceof TCallableObject
                ? $atomic_input_type->callable
                : CallableTypeComparator::getCallableFromAtomic(
                    $codebase,
                    $atomic_input_type,
                    null,
                    $statements_analyzer,
                );

            if ($matching_atomic_type) {
                $matching_atomic_types[self::getMatchKey($matching_atomic_type)] = $matching_atomic_type;
                return;
            }
        }

        if ($atomic_input_type instanceof TNamedObject
            && ($base_type instanceof TNamedObject
                || $base_type instanceof TIterable)
        ) {
            $matching_base = $base_type;
            if ($matching_base instanceof TIterable) {
                if ($atomic_input_type->value === 'Traversable') {
                    $matching_atomic_types[$atomic_input_type->getId()] = $atomic_input_type;
                    return;
                }

                $matching_base = new TGenericObject(
                    'Traversable',
                    $matching_base->type_params,
                );
            }

            $matching_object = self::getObjectMatchingBase($codebase, $atomic_input_type, $matching_base);

            if ($matching_object) {
                $matching_atomic_types[$matching_object->getId()] = $matching_object;
                return;
            }
        }

        if ($atomic_input_type instanceof TNamedObject
            && $base_type instanceof TObjectWithProperties
        ) {
            $matching_object = KeyedArrayComparator::coerceToObjectWithProperties(
                $codebase,
                $atomic_input_type,
                $base_type,
            );

            if ($matching_object) {
                $matching_atomic_types[$matching_object->getId()] = $matching_object;
            }

            return;
        }

        if ($atomic_input_type instanceof TTemplateParam) {
            foreach (self::findMatchingAtomicTypesForTemplate(
                $base_type,
                $key,
                $codebase,
                $statements_analyzer,
                $atomic_input_type->as,
            ) as $match) {
                $matching_atomic_types[self::getMatchKey($match)] = $match;
            }
        }
    }

    /**
     * The id of a callable abbreviates long literal strings, its key doesn't
     *
     * @psalm-mutation-free
     */
    private static function getMatchKey(Atomic $atomic): string
    {
        return $atomic instanceof TClosure || $atomic instanceof TCallable || $atomic instanceof TCallableObject
            ? $atomic->getKey()
            : $atomic->getId();
    }

    private static function normalizeStringInput(
        Union $input_type,
        Union $as,
        Codebase $codebase,
    ): Union {
        $non_string_types = [];
        foreach ($as->getAtomicTypes() as $bound_type) {
            if (!$bound_type instanceof Atomic\TString) {
                $non_string_types[] = $bound_type;
            }
        }
        $non_string_bound = $non_string_types !== [] ? new Union($non_string_types) : null;

        // A nested cast does not convert the argument itself. Check conversion to
        // string directly, and keep inputs accepted by a non-string alternative.
        $converted_input = null;
        foreach ($input_type->getAtomicTypes() as $input_key => $input_atomic) {
            // only an object is cast to a string
            if (isset(LeafTypes::LEAF_CLASSES[$input_atomic::class])) {
                continue;
            }

            $candidate = new Union([$input_atomic]);
            $comparison = new TypeComparisonResult();
            if (!UnionTypeComparator::isContainedBy(
                $codebase,
                $candidate,
                Type::getString(),
                false,
                false,
                $comparison,
            ) || !$comparison->to_string_cast) {
                continue;
            }
            if ($non_string_bound
                && UnionTypeComparator::isContainedBy($codebase, $candidate, $non_string_bound)
            ) {
                continue;
            }
            $converted_input ??= $input_type->getBuilder();
            $converted_input->removeType($input_key);
            $converted_input->addType(new Atomic\TString());
        }
        return $converted_input?->freeze() ?? $input_type;
    }

    /**
     * `self` and `static` of a bound are those of the called method (the class it appears in and the receiver),
     * not those of the caller
     */
    private static function expandBound(
        Codebase $codebase,
        Union $bound,
        TemplateResult $template_result,
        ?string $calling_class,
    ): Union {
        $static_class_type = $template_result->static_class_type;

        if ($static_class_type instanceof TNamedObject) {
            $static_class_type = $static_class_type->value;
        }

        return TypeExpander::expandUnion(
            $codebase,
            $bound,
            $template_result->self_class ?? $calling_class,
            $static_class_type ?? $calling_class,
            null,
        );
    }

    /**
     * Whether a template isn't one of the code the replacement is for
     *
     * @psalm-pure
     */
    private static function isOutOfScope(
        TTemplateParam $template,
        ?string $calling_class,
        ?string $calling_function,
        ?StatementsAnalyzer $statements_analyzer,
    ): bool {
        return $template->defining_class !== $calling_class
            && $template->defining_class !== 'fn-' . $calling_function
            // a trait method is analysed as a method of the using class,
            // so its own templates don't match the `fn-` id of the calling function
            && !isset(
                ($statements_analyzer?->getTemplateTypeMapInScope() ?? [])[$template->param_name][$template->defining_class],
            );
    }

    /**
     * The bound of a template that is bounded by itself (`T of Comparable<T>`, or through another template), for the
     * type the input gives the template: `Comparable<Version>` for a `Version`.
     */
    private static function replaceInOwnBound(
        Codebase $codebase,
        TTemplateParam $template,
        Union $bound,
        TemplateResult $template_result,
        Union $input_type,
        int $depth,
        ?int $input_arg_offset,
    ): Union {
        $bound_result = self::getResultForOwnBound($bound, $template_result);
        $inferred_bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? [];
        $candidate_types = [];
        $joined_type = null;

        if ($inferred_bounds) {
            // `U of Comparable<U>` has no bound inside its own bound, where it is inferred from
            $input_template = $input_type->isSingleAtomic() ? $input_type->getSingleAtomic() : null;

            foreach ($inferred_bounds as $inferred_bound) {
                $inferred_template = $inferred_bound->type->isSingleAtomic()
                    ? $inferred_bound->type->getSingleAtomic()
                    : null;

                if ($input_template instanceof TTemplateParam
                    && $inferred_template instanceof TTemplateParam
                    && $inferred_template->param_name === $input_template->param_name
                    && $inferred_template->defining_class === $input_template->defining_class
                    && $inferred_template->as->isMixed()
                ) {
                    $inferred_bound->type = $input_type;
                }
            }

            $candidate_types[] = self::getMostSpecificTypeFromBounds($inferred_bounds, $codebase);

            // a covariant argument holds any of the types: `T` of `array<T>|string` is the array and each one in it
            if (array_all(
                $inferred_bounds,
                static fn(TemplateBound $inferred_bound): bool => $inferred_bound->equality_bound_classlike === null,
            )) {
                $joined_type = $input_type;

                foreach ($inferred_bounds as $inferred_bound) {
                    $joined_type = Type::combineUnionTypes($joined_type, $inferred_bound->type, $codebase);
                }

                $candidate_types[] = $joined_type;
            }
        }

        $candidate_types[] = $input_type;
        $rejecting_bound = null;

        foreach ($candidate_types as $candidate_type) {
            $bound_result->lower_bounds[$template->param_name][$template->defining_class] = [
                new TemplateBound($candidate_type),
            ];

            $own_bound = TemplateInferredTypeReplacer::replace($bound, $bound_result, $codebase);

            if (!UnionTypeComparator::isContainedBy($codebase, $candidate_type, $own_bound)) {
                continue;
            }

            if (UnionTypeComparator::isContainedBy($codebase, $input_type, $candidate_type)) {
                if ($candidate_type === $joined_type) {
                    $template_result->lower_bounds[$template->param_name][$template->defining_class] = [
                        new TemplateBound($joined_type, $depth, $input_arg_offset),
                    ];
                }

                return $own_bound;
            }

            // `Other implements Comparable<Version>` is of the bound of `Version`, but isn't a `Version`
            if (array_all(
                $input_type->getAtomicTypes(),
                static fn(Atomic $input_atomic_type): bool
                    => self::isContainedByAny(
                        $codebase,
                        $input_atomic_type,
                        array_values($candidate_type->getAtomicTypes()),
                    ) || !self::isContainedByAny(
                        $codebase,
                        $input_atomic_type,
                        array_values($own_bound->getAtomicTypes()),
                    ),
            )) {
                $rejecting_bound ??= $own_bound;
            }
        }

        return $rejecting_bound ?? $own_bound;
    }

    /**
     * What is known of the templates in a bound
     *
     * @psalm-capabilities read-props
     */
    private static function getResultForOwnBound(Union $bound, TemplateResult $template_result): TemplateResult
    {
        $bound_result = new TemplateResult([], []);

        foreach ($bound->getTemplateTypes() as $bound_template) {
            [$name, $class] = [$bound_template->param_name, $bound_template->defining_class];

            $bound_result->lower_bounds[$name][$class] = $template_result->lower_bounds[$name][$class]
                ?? [$template_result->upper_bounds[$name][$class]
                    ?? new TemplateBound($template_result->template_types[$name][$class] ?? $bound_template->as)];
        }

        return $bound_result;
    }

    /**
     * The types a callable accepts that a template bounded by itself can be, with its bound for them: `Version` and
     * `Comparable<Version>` of `Version|null` for `T of Comparable<T>`. All of them if it can be none, so that the callable is reported.
     *
     * @return array{Union, Union}
     */
    private static function getTypesOfOwnBound(
        Codebase $codebase,
        TTemplateParam $template,
        Union $bound,
        TemplateResult $template_result,
        Union $input_type,
    ): array {
        $bound_result = self::getResultForOwnBound($bound, $template_result);
        $types = [];
        $own_bounds = null;
        $own_bound = $bound;

        foreach ($input_type->getAtomicTypes() as $input_atomic_type) {
            $input_part = new Union([$input_atomic_type]);

            // a covariant bound may hold the whole input
            foreach ([$input_part, $input_type] as $candidate_type) {
                $bound_result->lower_bounds[$template->param_name][$template->defining_class] = [
                    new TemplateBound($candidate_type),
                ];

                $own_bound = TemplateInferredTypeReplacer::replace($bound, $bound_result, $codebase);

                if (UnionTypeComparator::canBeContainedBy($codebase, $input_part, $own_bound)) {
                    $types[] = $input_atomic_type;
                    $own_bounds = Type::combineUnionTypes($own_bounds, $own_bound, $codebase);
                    break;
                }
            }
        }

        return $types !== [] ? [new Union($types), $own_bounds ?? $own_bound] : [$input_type, $own_bound];
    }

    /**
     * Whether a bound names another template of the call: `E` of `N of Node<E>`
     *
     * @psalm-capabilities read-props
     */
    private static function namesAnotherTemplate(
        Union $bound,
        TTemplateParam $template,
        TemplateResult $template_result,
    ): bool {
        return array_any(
            $bound->getTemplateTypes(),
            static fn(TTemplateParam $bound_template): bool
                => isset($template_result->template_types[$bound_template->param_name][$bound_template->defining_class])
                && ($bound_template->param_name !== $template->param_name
                    || $bound_template->defining_class !== $template->defining_class),
        );
    }

    /**
     * @param array<string, true> $visited
     * @psalm-capabilities read-props
     */
    private static function isBoundedByItself(
        TTemplateParam $template,
        Union $bound,
        TemplateResult $template_result,
        array $visited = [],
    ): bool {
        foreach ($bound->getTemplateTypes() as $bound_template) {
            $name = $bound_template->param_name;
            $class = $bound_template->defining_class;

            if ($name === $template->param_name && $class === $template->defining_class) {
                return true;
            }

            if (isset($template_result->template_types[$name][$class])
                && !isset($visited[$class . ':' . $name])
                && self::isBoundedByItself(
                    $template,
                    $template_result->template_types[$name][$class],
                    $template_result,
                    [...$visited, $class . ':' . $name => true],
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Atomic>
     */
    private static function handleTemplateParamStandin(
        TTemplateParam $atomic_type,
        string $key,
        ?Union $input_type,
        ?int $input_arg_offset,
        ?string $calling_class,
        ?string $calling_function,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        bool $replace,
        bool $add_lower_bound,
        ?string $bound_equality_classlike,
        int $depth,
        bool $was_single,
        bool &$had_template,
        bool $by_ref,
        bool $from_replaceable_value,
    ): array {
        // the templates of the class being analysed are the types of the object the code runs for, unless the
        // result is for another object: the receiver of a call (`$other->add()` inside the class of `$other`) or
        // the object a `new` constructs
        if ($atomic_type->defining_class === $calling_class
            && !$template_result->isForAnotherObject($calling_class)
        ) {
            return [$atomic_type];
        }

        $template_type = $template_result->boundHasReceiverBindings($atomic_type)
            ? $template_result->bindReceiverTemplates($atomic_type->as, $codebase)
            : $template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class];

        $extra_types = [];

        foreach ($atomic_type->extra_types as $extra_type) {
            $extra_type = self::replace(
                new Union([$extra_type]),
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                $bound_equality_classlike,
                $depth + 1,
            );

            if ($extra_type->isSingleAtomic()) {
                $extra_type = $extra_type->getSingleAtomic();

                if ($extra_type instanceof TNamedObject
                    || $extra_type instanceof TTemplateParam
                    || $extra_type instanceof TIterable
                    || $extra_type instanceof TObjectWithProperties
                ) {
                    $extra_types[$extra_type->getKey()] = $extra_type;
                }
            }
        }

        if ($replace) {
            $atomic_types = [];

            if ($template_type->hasMixed()
                && !$atomic_type->as->hasMixed()
            ) {
                foreach ($atomic_type->as->getAtomicTypes() as $as_atomic_type) {
                    // a class template the receiver binds to mixed
                    $atomic_types = $as_atomic_type instanceof TTemplateParam
                        && !isset(
                            $template_result->template_types[$as_atomic_type->param_name]
                                [$as_atomic_type->defining_class],
                        )
                        && self::isOutOfScope(
                            $as_atomic_type,
                            $calling_class,
                            $calling_function,
                            $statements_analyzer,
                        )
                        ? [...$atomic_types, ...array_values($as_atomic_type->as->getAtomicTypes())]
                        : [...$atomic_types, $as_atomic_type];
                }
            } else {
                $replacement_type = self::expandBound($codebase, $template_type, $template_result, $calling_class);

                // the receiver's type arguments are in the caller's terms already: their templates are the caller's
                if ($depth < 10 && !$template_result->of_receiver) {
                    $replacement_type = self::replace(
                        $replacement_type,
                        $template_result,
                        $codebase,
                        $statements_analyzer,
                        $input_type,
                        $input_arg_offset,
                        $calling_class,
                        $calling_function,
                        true,
                        $add_lower_bound,
                        $bound_equality_classlike,
                        $depth + 1,
                        $by_ref,
                    );
                }

                foreach ($replacement_type->getAtomicTypes() as $replacement_atomic_type) {
                    $replacements_found = false;

                    // @codingStandardsIgnoreStart
                    if ($replacement_atomic_type instanceof TTemplateKeyOf
                        && isset($template_result->template_types[$replacement_atomic_type->param_name][$replacement_atomic_type->defining_class])
                        && isset($template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class])
                        && count($template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class])
                            === 1
                    ) {
                        $keyed_template = $template_result->template_types[$replacement_atomic_type->param_name][$replacement_atomic_type->defining_class];

                        if ($keyed_template->isSingleAtomic()) {
                            $keyed_template = $keyed_template->getSingleAtomic();
                        }

                        if ($keyed_template instanceof TKeyedArray
                            || $keyed_template instanceof TArray
                        ) {
                            if ($keyed_template instanceof TKeyedArray) {
                                $key_type = $keyed_template->getGenericKeyType();
                            } else {
                                $key_type = $keyed_template->type_params[0];
                            }

                            $replacements_found = true;

                            foreach ($key_type->getAtomicTypes() as $key_type_atomic) {
                                $atomic_types[] = $key_type_atomic;
                            }

                            $existing_lower_bound = reset($template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class]);

                            $existing_lower_bound->type = $key_type;
                        }
                    }

                    if ($replacement_atomic_type instanceof TTemplateParam
                        && self::isOutOfScope(
                            $replacement_atomic_type,
                            $calling_class,
                            $calling_function,
                            $statements_analyzer,
                        )
                    ) {
                        foreach ($replacement_atomic_type->as->getAtomicTypes() as $nested_type_atomic) {
                            $replacements_found = true;
                            $atomic_types[] = $nested_type_atomic;
                        }
                    }
                    // @codingStandardsIgnoreEnd

                    if (!$replacements_found) {
                        $atomic_types[] = $replacement_atomic_type;
                    }

                    // a binding that is only read (class templates fixed by the receiver) is the actual
                    // type, not a stand-in for what the arguments may still infer, unless the receiver
                    // left the template to its bound and it is the whole type (other members stay required)
                    if (!$template_result->readonly
                        || ($was_single && PurityArguments::isOmittedArgument($template_type))
                    ) {
                        $had_template = true;
                    }
                }
            }

            $matching_input_keys = [];

            $as = self::expandBound($codebase, $atomic_type->as, $template_result, $calling_class);

            $as = self::replace(
                $as,
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                true,
                $add_lower_bound,
                $bound_equality_classlike,
                $depth + 1,
                $by_ref,
            );

            // the template inside its own bound is declared without one: it takes the input as it is
            if ($input_type
                && !$atomic_type->as->isMixed()
                && !$template_result->readonly
                && !$template_result->of_receiver
                && self::isBoundedByItself($atomic_type, $template_type, $template_result)
                && !($add_lower_bound && self::namesAnotherTemplate($template_type, $atomic_type, $template_result))
            ) {
                $template_bound = self::expandBound($codebase, $template_type, $template_result, $calling_class);

                if ($add_lower_bound) {
                    [$input_type, $as] = self::getTypesOfOwnBound(
                        $codebase,
                        $atomic_type,
                        $template_bound,
                        $template_result,
                        $input_type,
                    );
                } else {
                    $as = self::replaceInOwnBound(
                        $codebase,
                        $atomic_type,
                        $template_bound,
                        $template_result,
                        $input_type,
                        $depth,
                        $input_arg_offset,
                    );
                }

                $atomic_types = array_values($as->getAtomicTypes());
            }

            // a type variable in the template's bound resolves to its
            // construction-site inference: whether an input can bind the
            // template is a structural question this gate has to answer now,
            // not a constraint that can wait for reconciliation
            if (!LeafTypes::isLeafUnion($as)) {
                $as_resolver = new TypeVariableResolver($codebase);
                $as_resolver->traverse($as);
            }

            $atomic_type = $atomic_type->replaceAs($as);

            // Use the converted argument only for the template tested by the return condition.
            if ($input_type !== null
                && $input_arg_offset !== null
                && $depth === 1
                && !$add_lower_bound
                && !$template_result->readonly
                && $as->hasString()
                && $template_result->conditional_return_context !== null
                && ConditionalTemplateVisitor::contains($template_result->conditional_return_context, $atomic_type)
            ) {
                $input_type = self::normalizeStringInput($input_type, $as, $codebase);
            }

            $generic_param = null;

            // an atom that cannot be `T&Foo` (`null`, `int`) is not a lower bound of `T`
            if ($input_type && !$add_lower_bound && $atomic_type->extra_types) {
                $input_type = self::withoutAtomsOutsideIntersection(
                    $codebase,
                    $input_type,
                    $atomic_type->extra_types,
                );
            }

            if ($input_type && !$template_result->readonly) {
                $generic_param = $input_type->getBuilder();
                $compared_input_type = $atomic_type->as->isMixed()
                    ? $input_type
                    : UnionTypeComparator::getComparedInputType($codebase, $input_type);

                if ($atomic_type->as->isMixed()
                    || UnionTypeComparator::canBeContainedBy(
                        $codebase,
                        $compared_input_type,
                        $atomic_type->as,
                        false,
                        false,
                        $matching_input_keys,
                        input_is_expanded: true,
                    )
                ) {
                    if ($matching_input_keys !== []) {
                        if ($compared_input_type !== $input_type) {
                            $generic_param = $compared_input_type->getBuilder();
                        }

                        if (self::keepMatchingInputTypes($codebase, $generic_param, $matching_input_keys, $atomic_type->as)) {
                            $generic_param = null;
                        }
                    }
                } elseif ($input_type->hasTemplate()) {
                    // a template stands for values not known yet, none of which may be in the parts it contains
                    $generic_param = null;
                } else {
                    // no part is of the bound: the input stands for the parts of the bound it contains, if any (a
                    // string for a non-empty-string)
                    self::keepMatchingInputTypes($codebase, $generic_param, [], $atomic_type->as);

                    if ($generic_param->isUnionEmpty() || $generic_param->getTemplateTypes() !== []) {
                        $generic_param = null;
                    }
                }
            }

            if ($generic_param !== null) {
                if ($add_lower_bound) {
                    return array_values($generic_param->getAtomicTypes());
                }

                $generic_param->possibly_undefined = false;
                // setFromDocblock() forgets that only a docblock says there is no value
                $is_never_from_docblock = $generic_param->isNever() && $generic_param->kind_from_docblock;
                $generic_param = $generic_param->setFromDocblock();
                $generic_param->kind_from_docblock = $is_never_from_docblock;
                $generic_param = $generic_param->freeze();

                // read back by the template name, and also under `T&Foo`, where the upper bound is compared
                $lower_bound_keys = [$atomic_type->param_name];

                if (str_contains($key, '&')) {
                    $lower_bound_keys[] = $key;
                }

                foreach ($lower_bound_keys as $lower_bound_key) {
                    $lower_bound = new TemplateBound(
                        $generic_param,
                        $depth,
                        $input_arg_offset,
                        $bound_equality_classlike,
                    );
                    $lower_bound->from_replaceable_value = $from_replaceable_value;

                    self::addLowerBound(
                        $template_result,
                        $lower_bound_key,
                        $atomic_type->defining_class,
                        $lower_bound,
                    );
                }
            }

            // a type variable standing in for the template itself keeps
            // recording bounds, but one nested inside the replacement is
            // structural: it resolves to its construction-site inference,
            // unless a call returned it (`Coll<Coll<`_0>>`): it can be widened
            $resolved_atomic_types = [];

            foreach ($atomic_types as $candidate_atomic_type) {
                if ($candidate_atomic_type instanceof TTypeVariable
                    || isset(LeafTypes::LEAF_CLASSES[$candidate_atomic_type::class])
                ) {
                    $resolved_atomic_types[] = $candidate_atomic_type;
                    continue;
                }

                $candidate_union = new Union([$candidate_atomic_type]);
                $candidate_resolver = new TypeVariableResolver($codebase, from_call: false);
                $candidate_resolver->traverse($candidate_union);

                foreach ($candidate_union->getAtomicTypes() as $resolved_atomic_type) {
                    $resolved_atomic_types[] = $resolved_atomic_type;
                }
            }

            $atomic_types = $resolved_atomic_types;

            foreach ($atomic_types as &$t) {
                if ($t instanceof TNamedObject
                    || $t instanceof TTemplateParam
                    || $t instanceof TIterable
                    || $t instanceof TObjectWithProperties
                ) {
                    if ($extra_types !== []) {
                        $t = $t->setIntersectionTypes([...$t->getIntersectionTypes(), ...$extra_types]);
                    }
                } elseif ($extra_types
                    && ($t instanceof TObject || self::canOnlyBeIntersectedWithAnObject($t, $extra_types))
                ) {
                    $t = reset($extra_types)->setIntersectionTypes(array_slice($extra_types, 1));
                }
            }
            unset($t);

            return $atomic_types;
        }

        if ($add_lower_bound && $input_type && !$template_result->readonly) {
            self::addUpperBound(
                $atomic_type,
                $key,
                $template_type,
                $input_type,
                $calling_class,
                $template_result,
                $codebase,
                $was_single,
            );
        }

        return [$atomic_type];
    }

    /**
     * Records a lower bound of a template, in place of a mere constraint fallback, unless it is already known
     */
    private static function addLowerBound(
        TemplateResult $template_result,
        string $template_key,
        string $defining_class,
        TemplateBound $lower_bound,
    ): void {
        $existing_lower_bounds = $template_result->lower_bounds[$template_key][$defining_class] ?? null;

        if ($existing_lower_bounds === null || self::isConstraintFallbackOnly($existing_lower_bounds)) {
            $template_result->lower_bounds[$template_key][$defining_class] = [$lower_bound];
            return;
        }

        foreach ($existing_lower_bounds as $existing_lower_bound) {
            if (!$existing_lower_bound->has_deeper_alternative
                && $existing_lower_bound->appearance_depth === $lower_bound->appearance_depth
                && ($existing_lower_bound->arg_offset ?? $lower_bound->arg_offset) === $lower_bound->arg_offset
                && $existing_lower_bound->type->getId() === $lower_bound->type->getId()
                // types that differ by a long literal string have the same id
                && $existing_lower_bound->type->equals($lower_bound->type, false, false, false)
                && $existing_lower_bound->equality_bound_classlike === $lower_bound->equality_bound_classlike
            ) {
                $template_result->repeated_lower_bounds[] = [$template_key, $defining_class, $existing_lower_bound];
                return;
            }
        }

        $template_result->lower_bounds[$template_key][$defining_class][] = $lower_bound;
    }

    /**
     * Records what the input lets the template be at most: the types a callable accepts
     *
     * @param Union $replacement_type what the template stands for
     */
    private static function addUpperBound(
        TTemplateParam $atomic_type,
        string $key,
        Union $replacement_type,
        Union $input_type,
        ?string $calling_class,
        TemplateResult $template_result,
        Codebase $codebase,
        bool $was_single,
    ): void {
        $matching_input_keys = [];

        // a class template already standing for a type variable (minted at
        // the construction site, e.g. `new Table($items)`) cannot answer
        // this structural question itself: it is resolved to every value
        // that flowed into it for the gate, while the upper bound recorded
        // below still reconciles against the variable's bounds
        $gate_replacement_type = $replacement_type;
        $is_type_variable = false;

        foreach ($replacement_type->getAtomicTypes() as $replacement_atomic_type) {
            if ($replacement_atomic_type instanceof TTypeVariable) {
                $gate_resolver = new TypeVariableResolver($codebase, construction_site_only: false);
                $gate_resolver->traverse($gate_replacement_type);
                $is_type_variable = true;
                break;
            }
        }

        $generic_param = $input_type->getBuilder();
        $bound_part_is_generic = false;

        if (self::isBoundedByItself($atomic_type, $replacement_type, $template_result)
            && !self::namesAnotherTemplate($replacement_type, $atomic_type, $template_result)
        ) {
            if ($input_type->isMixed()) {
                $generic_param = null;
            } else {
                [$generic_param] = self::getTypesOfOwnBound(
                    $codebase,
                    $atomic_type,
                    self::expandBound($codebase, $replacement_type, $template_result, $calling_class),
                    $template_result,
                    $input_type,
                );
                $generic_param = $generic_param->getBuilder();
            }
        } elseif (UnionTypeComparator::canBeContainedBy(
            $codebase,
            $compared_input_type = UnionTypeComparator::getComparedInputType($codebase, $input_type),
            $gate_replacement_type,
            false,
            false,
            $matching_input_keys,
            input_is_expanded: true,
        )) {
            if ($matching_input_keys !== []) {
                if ($compared_input_type !== $input_type) {
                    $generic_param = $compared_input_type->getBuilder();
                }

                $bound_part_is_generic = self::keepMatchingInputTypes(
                    $codebase,
                    $generic_param,
                    $matching_input_keys,
                    $gate_replacement_type,
                );
            }
        } elseif ($is_type_variable || $input_type->hasTemplate()) {
            // a template input, whose values aren't known yet, and a value outside what a type variable has
            // received record no bound: the variable widens
            $generic_param = null;
        } else {
            // as for a lower bound, the parts of the bound the input contains, if any
            $bound_part_is_generic = self::keepMatchingInputTypes(
                $codebase,
                $generic_param,
                [],
                $gate_replacement_type,
            );
        }

        // the parts of a bound that is generic in other templates are not known yet
        if ($generic_param !== null && !$bound_part_is_generic && !$generic_param->isUnionEmpty()) {
            $generic_param = $generic_param->freeze();

            // limiting `T&Foo` does not limit `T`, so this upper bound stays under that key
            $upper_bound_key = strpos($key, '&') ? $key : $atomic_type->param_name;

            $upper_bound = $template_result->upper_bounds
                [$upper_bound_key]
                [$atomic_type->defining_class] ?? null;

            if ($upper_bound) {
                // the type of the bound that isn't on a part of a union, when only one of them is
                $whole_type = match (true) {
                    $upper_bound->from_union_part === !$was_single => null,
                    $was_single => $generic_param,
                    default => $upper_bound->type,
                };

                if (!UnionTypeComparator::isContainedBy(
                    $codebase,
                    $upper_bound->type,
                    $generic_param,
                ) || !UnionTypeComparator::isContainedBy(
                    $codebase,
                    $generic_param,
                    $upper_bound->type,
                )) {
                    $intersection_type = Type::intersectUnionTypes(
                        $upper_bound->type,
                        $generic_param,
                        $codebase,
                    );
                } else {
                    $intersection_type = $generic_param;
                }

                if ($intersection_type) {
                    $upper_bound->type = $intersection_type;
                } else {
                    $template_result->upper_bounds_unintersectable_types[] = $upper_bound->type;
                    $template_result->upper_bounds_unintersectable_types[] = $generic_param;

                    $upper_bound->type = Type::getMixed();
                }

                if ($whole_type !== null) {
                    $upper_bound->from_union_part = !$whole_type->equals($upper_bound->type);
                }
            } else {
                $upper_bound = new TemplateBound($generic_param);
                $upper_bound->from_union_part = !$was_single;

                $template_result->upper_bounds[$upper_bound_key][$atomic_type->defining_class] = $upper_bound;
            }
        }
    }

    /**
     * A class-string can't name a type variable: it names the narrowest upper bound of the variable, which its values
     * never exceed (the class a `class-string<T>` argument of `new` pinned it to)
     */
    private static function getClassStringOfTypeVariable(
        Codebase $codebase,
        TTypeVariable $type_variable,
        TTemplateParamClass $kind,
    ): ?TClassString {
        $narrowest_upper_bound = null;

        foreach ($type_variable->bounds->upper_bounds ?? [] as $upper_bound) {
            if ($narrowest_upper_bound === null
                || UnionTypeComparator::isContainedBy(
                    $codebase,
                    $upper_bound->type,
                    $narrowest_upper_bound,
                )
            ) {
                $narrowest_upper_bound = $upper_bound->type;
            }
        }

        $named_object = $narrowest_upper_bound?->isSingleAtomic()
            ? $narrowest_upper_bound->getSingleAtomic()
            : null;

        return $named_object instanceof TNamedObject
            ? self::getClassStringOf($named_object, $kind)
            : null;
    }

    /**
     * The types of the argument of a class-string parameter. A template bounded by a class-string (the one generated
     * for a parameter used in a conditional return type) is as good as its bound.
     *
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getClassStringInputs(Union $input_type): array
    {
        $input_atomic_types = [];

        foreach ($input_type->getAtomicTypes() as $input_atomic_type) {
            if ($input_atomic_type instanceof TTemplateParam) {
                foreach ($input_atomic_type->as->getAtomicTypes() as $bound_atomic_type) {
                    $input_atomic_types[] = $bound_atomic_type;
                }
            } else {
                $input_atomic_types[] = $input_atomic_type;
            }
        }

        return $input_atomic_types;
    }

    /**
     * Whether the types of the argument of a class-string parameter name one class: a literal class-string, or the
     * class-string of a final class or an enum
     *
     * @param list<Atomic> $input_atomic_types
     * @psalm-capabilities read-props
     */
    private static function namesOneClass(Codebase $codebase, array $input_atomic_types): bool
    {
        if (count($input_atomic_types) !== 1) {
            return false;
        }

        $input_atomic_type = $input_atomic_types[0];

        if ($input_atomic_type instanceof TLiteralClassString) {
            return true;
        }

        if ($input_atomic_type instanceof TClassString) {
            $class_type = $input_atomic_type->as_type;
        } elseif ($input_atomic_type instanceof TDependentGetClass && $input_atomic_type->as_type->isSingleAtomic()) {
            $class_type = $input_atomic_type->as_type->getSingleAtomic();
        } else {
            return false;
        }

        return $class_type instanceof TNamedObject
            && $codebase->classlike_storage_provider->has($class_type->value)
            && $codebase->classlike_storage_provider->get($class_type->value)->final;
    }

    /**
     * @return non-empty-list<TClassString>
     */
    private static function handleTemplateParamClassStandin(
        TTemplateParamClass $atomic_type,
        ?Union $input_type,
        ?int $input_arg_offset,
        ?string $calling_class,
        ?string $calling_function,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        bool $add_lower_bound,
        ?string $bound_equality_classlike,
        int $depth,
        bool $was_single,
    ): array {
        // as for a template param: the templates of the class being analysed are those of the object the code runs
        // for, unless the result is for another object
        if ($atomic_type->defining_class === $calling_class
            && !$template_result->isForAnotherObject($calling_class)
        ) {
            return [$atomic_type];
        }

        $atomic_types = [];

        $as_type = $atomic_type->as_type;
        if ($input_type && !$template_result->readonly) {
            $input_atomic_types = self::getClassStringInputs($input_type);
            $generic_param = self::getObjectOfClassStringInput($input_atomic_types, $was_single);

            // the template this one is bounded by (`@template C of U`) takes the class too
            if ($atomic_type->template_bound !== null && $generic_param !== null) {
                self::replace(
                    new Union([$atomic_type->template_bound]),
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $generic_param,
                    $input_arg_offset,
                    $calling_class,
                    $calling_function,
                    true,
                    $add_lower_bound,
                    $bound_equality_classlike,
                    $depth + 1,
                );
            }

            if ($as_type) {
                // sometimes templated class-strings can contain nested templates
                // in the as type that need to be resolved as well.
                $as_type_union = self::replace(
                    new Union([$as_type]),
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $generic_param,
                    $input_arg_offset,
                    $calling_class,
                    $calling_function,
                    true,
                    $add_lower_bound,
                    $bound_equality_classlike,
                    $depth + 1,
                );

                $first = $as_type_union->getSingleAtomic();

                if (count($as_type_union->getAtomicTypes()) === 1 && $first instanceof TNamedObject) {
                    $as_type = $first;
                } else {
                    $as_type = null;
                }
            }

            if ($generic_param) {
                // the class-strings a callable parameter accepts are not a class the callee checks
                if (!$add_lower_bound && !self::namesOneClass($codebase, $input_atomic_types)) {
                    $template_result->markUnknownClassBinding($atomic_type, $input_atomic_types);
                }

                $atomic_types = $add_lower_bound ? [] : self::getClassStringsOfOwnBound(
                    $codebase,
                    $atomic_type,
                    $template_result,
                    $generic_param,
                    $calling_class,
                    $depth,
                    $input_arg_offset,
                );

                if (isset($template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class])
                    && !self::isConstraintFallbackOnly(
                        $template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class],
                    )
                ) {
                    $template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class] = [
                        new TemplateBound(
                            Type::combineUnionTypes(
                                $generic_param,
                                self::getMostSpecificTypeFromBounds(
                                    $template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class],
                                    $codebase,
                                ),
                            ),
                            $depth,
                        ),
                    ];
                } else {
                    $template_result->lower_bounds[$atomic_type->param_name][$atomic_type->defining_class] = [
                        new TemplateBound(
                            $generic_param,
                            $depth,
                            $input_arg_offset,
                        ),
                    ];
                }
            }
        } else {
            $atomic_types = self::getClassStringsOfTemplateType(
                $codebase,
                $atomic_type,
                $template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class],
            );
        }

        if (!$atomic_types
            && $as_type
            && $atomic_type->as_type
            && $as_type->equals($atomic_type->as_type, false)
        ) {
            $bound_classes = self::getClassesOfBound(
                $template_result->template_types[$atomic_type->param_name][$atomic_type->defining_class] ?? null,
                $atomic_type->as_type,
            );

            if ($bound_classes) {
                $atomic_types = self::getClassStringsOfClasses($bound_classes, $atomic_type);
            }
        } elseif (!$atomic_types && $atomic_type->union_bound !== null) {
            $atomic_types = self::getBoundClassStrings($atomic_type, $template_result)
                ?? ClassLikeStringComparator::expandUnionBound($atomic_type);
        }

        if ($atomic_types === []) {
            $atomic_types[] = new TClassString(
                $atomic_type->as,
                $as_type,
                is_interface: $atomic_type->is_interface,
                is_enum: $atomic_type->is_enum,
            );
        }

        return $atomic_types;
    }

    /**
     * The type of an object of a class the class-strings of the input hold, mixed for a single atomic input that names
     * none and null for another input that names none
     *
     * @param list<Atomic> $input_atomic_types
     * @psalm-pure
     */
    private static function getObjectOfClassStringInput(array $input_atomic_types, bool $was_single): ?Union
    {
        $valid_input_atomic_types = [];

        foreach ($input_atomic_types as $input_atomic_type) {
            if ($input_atomic_type instanceof TLiteralClassString) {
                $valid_input_atomic_types[] = new TNamedObject(
                    $input_atomic_type->value,
                    false,
                    false,
                    [],
                    true,
                );
            } elseif ($input_atomic_type instanceof TTemplateParamClass) {
                $valid_input_atomic_types[] = self::getObjectOfTemplateClassString($input_atomic_type);
            } elseif ($input_atomic_type instanceof TClassString) {
                if ($input_atomic_type->as_type) {
                    $valid_input_atomic_types[] = $input_atomic_type->as_type->setFromDocblock(true);
                } elseif ($input_atomic_type->as !== 'object') {
                    $valid_input_atomic_types[] = new TNamedObject(
                        $input_atomic_type->as,
                        false,
                        false,
                        [],
                        true,
                    );
                } else {
                    $valid_input_atomic_types[] = new TObject(true);
                }
            } elseif ($input_atomic_type instanceof TDependentGetClass) {
                // what get_class($x) is known to be: the class of $x, or any object if that is not known
                if ($input_atomic_type->as_type->isMixed() || $input_atomic_type->as_type->hasObject()) {
                    $valid_input_atomic_types[] = new TObject(true);
                } else {
                    foreach ($input_atomic_type->as_type->getAtomicTypes() as $as_atomic_type) {
                        $valid_input_atomic_types[] = $as_atomic_type;
                    }
                }
            }
        }

        $generic_param = null;

        if ($valid_input_atomic_types !== []) {
            $generic_param = new Union($valid_input_atomic_types);
        } elseif ($was_single) {
            $generic_param = Type::getMixed();
        }

        return $generic_param;
    }

    /**
     * The type of an object of the class a class-string of a template holds
     *
     * @psalm-pure
     */
    private static function getObjectOfTemplateClassString(TTemplateParamClass $class_string): TTemplateParam
    {
        return new TTemplateParam(
            $class_string->param_name,
            match (true) {
                $class_string->template_bound !== null => new Union([$class_string->template_bound]),
                $class_string->union_bound !== null => $class_string->union_bound,
                $class_string->as_type !== null => new Union([$class_string->as_type]),
                $class_string->as === 'object' => Type::getObject(),
                default => Type::getMixed(),
            },
            $class_string->defining_class,
            [],
            true,
        );
    }

    /**
     * The class-string of a template that is not replaced, with the template it is bounded by replaced
     * (`@template C of T`, T of the receiver)
     *
     * @return non-empty-list<TClassString>|null
     */
    private static function replaceTemplateBound(
        TTemplateParamClass $atomic_type,
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer,
        ?int $input_arg_offset,
        ?string $calling_class,
        ?string $calling_function,
        ?string $bound_equality_classlike,
        int $depth,
    ): ?array {
        $template_bound = $atomic_type->template_bound;

        if ($template_bound === null
            || !isset($template_result->template_types[$template_bound->param_name][$template_bound->defining_class])
        ) {
            return null;
        }

        $bound = self::replace(
            new Union([$template_bound]),
            $template_result,
            $codebase,
            $statements_analyzer,
            null,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            true,
            false,
            $bound_equality_classlike,
            $depth + 1,
        );

        if ($bound->isSingleAtomic()) {
            return [$atomic_type->replaceTemplateBound($bound)];
        }

        // a template can't be bounded by several classes: the class-string is then one of those of the bound
        $class_strings = TypeLocalizer::getClassStringsOf($bound->getAtomicTypes(), $atomic_type);

        return $class_strings === [] ? null : $class_strings;
    }

    /**
     * The class-strings, of the kind of `class-string<T>`, of what `T` stands for
     *
     * @return list<TClassString>
     */
    private static function getClassStringsOfTemplateType(
        Codebase $codebase,
        TTemplateParamClass $atomic_type,
        Union $template_type,
    ): array {
        $class_strings = [];

        foreach ($template_type->getAtomicTypes() as $template_atomic_type) {
            if ($template_atomic_type instanceof TNamedObject) {
                $class_strings[] = self::getClassStringOf($template_atomic_type, $atomic_type);
            } elseif ($template_atomic_type instanceof TObject) {
                $class_strings[] = new TClassString(
                    is_interface: $atomic_type->is_interface,
                    is_enum: $atomic_type->is_enum,
                );
            } elseif ($template_atomic_type instanceof TTypeVariable) {
                $type_variable_class_string = self::getClassStringOfTypeVariable(
                    $codebase,
                    $template_atomic_type,
                    $atomic_type,
                );

                if ($type_variable_class_string) {
                    $class_strings[] = $type_variable_class_string;
                }
            } elseif ($template_atomic_type instanceof TTemplateParam) {
                // bound to a template (`T` on `$this`, the caller's `T` on a `Factory<T>`): the class-string of
                // that template, as TemplateInferredTypeReplacer gives it
                $first_atomic_type = $template_atomic_type->as->getSingleAtomic();

                $class_strings[] = TTemplateParamClass::ofTemplateBoundedByTemplate(
                    $template_atomic_type,
                    false,
                    $atomic_type->is_interface,
                    $atomic_type->is_enum,
                )
                    ?? new TTemplateParamClass(
                        $template_atomic_type->param_name,
                        $template_atomic_type->as->hasMixed() ? 'object' : $template_atomic_type->as->getId(),
                        $first_atomic_type instanceof TNamedObject ? $first_atomic_type : null,
                        $template_atomic_type->defining_class,
                        is_interface: $atomic_type->is_interface,
                        is_enum: $atomic_type->is_enum,
                    );
            }
        }

        return $class_strings;
    }

    /**
     * The class-strings `class-string<T>` takes when `T` is bounded by itself and stands for the given type, or none
     * for any other bound, see replaceInOwnBound()
     *
     * @return list<TClassString>
     */
    private static function getClassStringsOfOwnBound(
        Codebase $codebase,
        TTemplateParamClass $template_class,
        TemplateResult $template_result,
        Union $type,
        ?string $calling_class,
        int $depth,
        ?int $input_arg_offset,
    ): array {
        $bound = $template_result->template_types[$template_class->param_name][$template_class->defining_class];

        $template = new TTemplateParam($template_class->param_name, $bound, $template_class->defining_class);

        if (!self::isBoundedByItself($template, $bound, $template_result)) {
            return [];
        }

        return self::getClassStringsOfClasses(self::replaceInOwnBound(
            $codebase,
            $template,
            self::expandBound($codebase, $bound, $template_result, $calling_class),
            $template_result,
            $type,
            $depth,
            $input_arg_offset,
        ), $template_class);
    }

    /**
     * The classes of a template's bound a class-string of it names: a class-string<T> keeps only the first class of a
     * bound like `T as A|B` (or `A|B|null`), so take them from the declared bound. Null when that names only one.
     *
     * @psalm-pure
     */
    public static function getClassesOfBound(?Union $bound, TNamedObject $kept_class): ?Union
    {
        if ($bound === null) {
            return null;
        }

        $classes = [];
        $has_kept_class = false;

        foreach ($bound->getAtomicTypes() as $bound_atomic_type) {
            if ($bound_atomic_type instanceof TNamedObject) {
                $classes[] = $bound_atomic_type;
                $has_kept_class = $has_kept_class
                    || strtolower($bound_atomic_type->value) === strtolower($kept_class->value);
            }
        }

        return $has_kept_class && count($classes) > 1 ? new Union($classes) : null;
    }

    /**
     * @psalm-pure
     */
    private static function getClassStringOf(TNamedObject $object, TClassString $kind): TClassString
    {
        return new TClassString(
            $object->value,
            $object,
            is_interface: $kind->is_interface,
            is_enum: $kind->is_enum,
        );
    }

    /**
     * @return list<TClassString> none if the type is not only made of classes, of the kind of the given class-string
     * @psalm-pure
     */
    private static function getClassStringsOfClasses(Union $type, TClassString $kind): array
    {
        $class_strings = [];

        foreach ($type->getAtomicTypes() as $bound_atomic_type) {
            if (!$bound_atomic_type instanceof TNamedObject) {
                return [];
            }

            $class_strings[] = self::getClassStringOf($bound_atomic_type, $kind);
        }

        return $class_strings;
    }

    /**
     * @param array<string, array<string, non-empty-list<TemplateBound>>>  $template_types
     * @psalm-external-mutation-free
     */
    public static function getRootTemplateType(
        array $template_types,
        string $param_name,
        string $defining_class,
        array $visited_classes,
        ?Codebase $codebase,
    ): ?Union {
        if (isset($visited_classes[$defining_class])) {
            return null;
        }

        if (isset($template_types[$param_name][$defining_class])) {
            $mapped_type = self::getMostSpecificTypeFromBounds(
                $template_types[$param_name][$defining_class],
                $codebase,
            );

            // an alias can't hold a template
            if ($mapped_type->getRecursiveParts() !== null) {
                return $mapped_type;
            }

            $mapped_type_atomic_types = array_values($mapped_type->getAtomicTypes());

            if (count($mapped_type_atomic_types) > 1
                || !$mapped_type_atomic_types[0] instanceof TTemplateParam
            ) {
                return $mapped_type;
            }

            $first_template = $mapped_type_atomic_types[0];

            // a template an argument gave is the caller's own when the receiver already bound the one it is named like
            if (self::isFromArgumentsOnly($template_types[$param_name][$defining_class])
                && isset($template_types[$first_template->param_name][$first_template->defining_class])
                && self::isFromReceiverOnly(
                    $template_types[$first_template->param_name][$first_template->defining_class],
                )
            ) {
                return $mapped_type;
            }

            $root_type = self::getRootTemplateType(
                $template_types,
                $first_template->param_name,
                $first_template->defining_class,
                $visited_classes + [$defining_class => true],
                $codebase,
            );

            if ($root_type === null) {
                return $mapped_type;
            }

            // a template bound to itself, as in a call through `static::`, keeps what it is intersected with
            if ($first_template->extra_types !== [] && $root_type->isSingleAtomic()) {
                $root_template = $root_type->getSingleAtomic();

                if ($root_template instanceof TTemplateParam
                    && $root_template->param_name === $first_template->param_name
                    && $root_template->defining_class === $first_template->defining_class
                ) {
                    return $mapped_type;
                }
            }

            return $root_type;
        }

        return null;
    }

    /**
     * @param non-empty-list<TemplateBound> $lower_bounds
     * @psalm-capabilities read-props
     */
    private static function isFromArgumentsOnly(array $lower_bounds): bool
    {
        return array_all($lower_bounds, static fn(TemplateBound $bound): bool => $bound->arg_offset !== null);
    }

    /**
     * @param non-empty-list<TemplateBound> $lower_bounds
     * @psalm-capabilities read-props
     */
    private static function isFromReceiverOnly(array $lower_bounds): bool
    {
        return array_all($lower_bounds, static fn(TemplateBound $bound): bool => $bound->arg_offset === null);
    }

    /**
     * A placeholder written after an argument that bound nothing must be
     * replaced, not merged, by a real bound.
     *
     * @param non-empty-list<TemplateBound> $lower_bounds
     * @psalm-capabilities read-props
     */
    private static function isConstraintFallbackOnly(array $lower_bounds): bool
    {
        return array_all(
            $lower_bounds,
            static fn(TemplateBound $lower_bound): bool => $lower_bound->from_constraint_fallback,
        );
    }

    /**
     * The type a template stands for where it is read (`class-string<T>`, `key-of<T>`, `T[K]`): a type variable
     * minted for it at construction is resolved through every value that flowed into it
     *
     * @param non-empty-list<TemplateBound> $lower_bounds
     * @psalm-external-mutation-free
     */
    public static function getReadTypeFromBounds(array $lower_bounds, ?Codebase $codebase): Union
    {
        return TypeVariableResolver::resolveTopLevel(
            self::getMostSpecificTypeFromBounds($lower_bounds, $codebase),
            $codebase,
        );
    }

    /**
     * Whether the intersection of a type that is not an object with the given types leaves only them:
     * `T&Countable` where `T` is `int` or `mixed` can only be a `Countable`
     *
     * @param array<Atomic> $extra_types
     * @psalm-pure
     */
    public static function canOnlyBeIntersectedWithAnObject(Atomic $type, array $extra_types): bool
    {
        if ($type instanceof TNamedObject
            || $type instanceof TObject
            || $type instanceof TTemplateParam
            || $type instanceof TIterable
            || $type instanceof TObjectWithProperties
            || $type instanceof TNever
            || $type instanceof TTypeVariable
        ) {
            return false;
        }

        return array_all(
            $extra_types,
            static fn(Atomic $extra_type): bool => $extra_type instanceof TNamedObject
                || $extra_type instanceof TObjectWithProperties,
        );
    }

    /**
     * This takes a list of lower bounds and returns the most general type.
     *
     * If given a single bound that's just the type of that bound.
     *
     * If instead given a collection of lower bounds it normally returns a union of those
     * bound types.
     *
     * @param non-empty-list<TemplateBound>  $lower_bounds
     * @psalm-external-mutation-free
     */
    public static function getMostSpecificTypeFromBounds(array $lower_bounds, ?Codebase $codebase): Union
    {
        if (count($lower_bounds) === 1) {
            return reset($lower_bounds)->type;
        }

        $current_type = null;

        foreach (self::getMostSpecificBounds($lower_bounds) as $template_bound) {
            $current_type = Type::combineUnionTypes(
                $current_type,
                $template_bound->type,
                $codebase,
            );
        }

        return $current_type;
    }

    /**
     * The bounds the most specific type is made of: those of every argument, without the ones a deeper alternative
     * replaces (`1` rather than `list{1}` for `T|iterable<T>`), unless that one is never and `$keep_never` is false. Of
     * the bounds that come from no argument, only the deepest are taken. A replaceable value is only taken if the
     * other bounds are never
     *
     * @param non-empty-list<TemplateBound> $lower_bounds
     * @return non-empty-list<TemplateBound>
     * @psalm-capabilities read-props
     */
    public static function getMostSpecificBounds(array $lower_bounds, bool $keep_never = false): array
    {
        // a purity template must allow everything each position it was inferred from requires, however deep
        if (self::areAllPurityBounds($lower_bounds)) {
            return $lower_bounds;
        }

        if (array_any($lower_bounds, static fn(TemplateBound $bound): bool => $bound->from_replaceable_value)) {
            $other_bounds = array_filter(
                $lower_bounds,
                static fn(TemplateBound $bound): bool => !$bound->from_replaceable_value,
            );

            if ($other_bounds !== []
                && array_any($other_bounds, static fn(TemplateBound $bound): bool => !$bound->type->isNever())
            ) {
                $lower_bounds = $other_bounds;
            }
        }

        usort(
            $lower_bounds,
            // at the same depth, the types that would replace a shallower alternative come before it
            static fn(TemplateBound $bound_a, TemplateBound $bound_b): int
                => $bound_b->appearance_depth <=> $bound_a->appearance_depth
                    ?: $bound_a->has_deeper_alternative <=> $bound_b->has_deeper_alternative,
        );

        $current_depth = null;
        $had_invariant = false;
        $only_never = true;
        $argument_depths = [];
        $arguments_with_type = [];
        $most_specific_bounds = [];

        foreach ($lower_bounds as $template_bound) {
            $depth = $template_bound->appearance_depth;

            // a bound of an invariant generic param pins the template: shallower bounds are not taken
            if ($had_invariant && $depth !== $current_depth && !$only_never) {
                break;
            }

            $argument = $template_bound->arg_offset ?? -1;

            if (isset($argument_depths[$argument])
                && ($template_bound->has_deeper_alternative
                    || ($template_bound->arg_offset === null && $argument_depths[$argument] !== $depth))
                && ($keep_never || isset($arguments_with_type[$argument]))
            ) {
                continue;
            }

            $argument_depths[$argument] = $depth;

            if (!$template_bound->type->isNever()) {
                $arguments_with_type[$argument] = true;
                $only_never = false;
            }

            $current_depth = $depth;
            $had_invariant = $had_invariant ?: $template_bound->equality_bound_classlike !== null;

            $most_specific_bounds[] = $template_bound;
        }

        // the first bound is always taken
        return $most_specific_bounds ?: $lower_bounds;
    }

    /**
     * Whether the bounds are all capability sets (or purity templates), i.e. those of a purity template
     *
     * @param non-empty-list<TemplateBound> $lower_bounds
     * @psalm-mutation-free
     */
    private static function areAllPurityBounds(array $lower_bounds): bool
    {
        return array_all(
            $lower_bounds,
            static fn(TemplateBound $template_bound): bool => Capabilities::isPurityArgument($template_bound->type),
        );
    }

    /**
     * The input with the atoms that cannot be every intersected type removed (`null` and `int` for `T&Countable`).
     * An atom that might still be one of them (`object`, `mixed`) stays.
     *
     * @param non-empty-array<array-key, Atomic> $extra_types
     */
    private static function withoutAtomsOutsideIntersection(
        Codebase $codebase,
        Union $input_type,
        array $extra_types,
    ): ?Union {
        return self::withoutAtomicTypes(
            $input_type,
            static fn(Atomic $input_atomic_type): bool => array_any(
                $extra_types,
                static function (Atomic $extra_type) use ($codebase, $input_atomic_type): bool {
                    $comparison = new TypeComparisonResult();

                    return !AtomicTypeComparator::isContainedBy(
                        $codebase,
                        $input_atomic_type,
                        $extra_type,
                        false,
                        false,
                        $comparison,
                    ) && !$comparison->type_coerced && !$comparison->type_coerced_from_mixed;
                },
            ),
        );
    }

    /**
     * Keeps the parts of the input that can be of the bound: a part only coerced to it is narrowed to the parts
     * of the bound it contains, e.g. a scalar for a string|array bound to a string.
     *
     * @param array<array-key, mixed> $matching_input_keys
     * @return bool whether a part taken from the bound is generic in other templates, which are not known yet
     */
    private static function keepMatchingInputTypes(
        Codebase $codebase,
        MutableUnion $input_type,
        array $matching_input_keys,
        Union $bound,
    ): bool {
        $bounded_input_types = [];

        foreach ($input_type->getAtomicTypes() as $atomic_key => $input_atomic_type) {
            if (isset($matching_input_keys[$atomic_key])) {
                continue;
            }

            $input_type->removeType($atomic_key);

            foreach ($bound->getAtomicTypes() as $bound_atomic_type) {
                if (AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $bound_atomic_type,
                    $input_atomic_type,
                    false,
                    false,
                )) {
                    $bounded_input_types[] = $bound_atomic_type;
                }
            }
        }

        $has_template = false;

        foreach ($bounded_input_types as $bounded_input_type) {
            if (!$input_type->hasType($bounded_input_type->getKey())) {
                $input_type->addType($bounded_input_type);

                $has_template = $has_template || self::holdsATemplate([$bounded_input_type]);
            }
        }

        return $has_template;
    }

    /**
     * The object as the base it is matched against, if its class extends it: with the params that the templates of
     * the base map to for this object, an object without type params leaving them at those of its class.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function getObjectMatchingBase(
        Codebase $codebase,
        TNamedObject $atomic_input_type,
        TNamedObject $base_type,
    ): ?TNamedObject {
        try {
            $classlike_storage = $codebase->classlike_storage_provider->get($atomic_input_type->value);

            if ($atomic_input_type instanceof TGenericObject
                && isset($classlike_storage->template_extended_params[$base_type->value])
            ) {
                return $atomic_input_type;
            }

            if (!empty($classlike_storage->template_extended_params[$base_type->value])) {
                $input_unbound_offsets = [];
                /** @var non-empty-list<Union> $params */
                $params = self::getMappedGenericTypeParams(
                    $codebase,
                    $atomic_input_type,
                    $base_type,
                    input_unbound_offsets: $input_unbound_offsets,
                );

                return $input_unbound_offsets === []
                    ? new TGenericObject($base_type->value, $params)
                    : $atomic_input_type;
            }

            if ($base_type->value === 'Iterator'
                && in_array('Traversable', $classlike_storage->class_implements, true)
            ) {
                return $atomic_input_type;
            }
        } catch (InvalidArgumentException) {
            // do nothing
        }

        return null;
    }

    /**
     * `static` at any depth of a type replaced by the object it stands for
     *
     * @psalm-capabilities read-props
     */
    private static function replaceStatic(Union $type, TNamedObject $object): Union
    {
        // a recursive alias has no `static`
        if ($type->getRecursiveParts() !== null) {
            return $type;
        }

        $atomic_types = [];
        $changed = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $original = $atomic_type;

            if ($atomic_type instanceof TNamedObject && ($atomic_type->is_static || $atomic_type->value === 'static')) {
                $atomic_type = $object;
            } elseif ($atomic_type instanceof TClosure || $atomic_type instanceof TCallable) {
                $atomic_type = $atomic_type->replace(
                    $atomic_type->params === null ? null : array_map(
                        static fn(FunctionLikeParameter $param): FunctionLikeParameter => $param->type
                            ? $param->setType(self::replaceStatic($param->type, $object))
                            : $param,
                        $atomic_type->params,
                    ),
                    $atomic_type->return_type ? self::replaceStatic($atomic_type->return_type, $object) : null,
                );
            } elseif ($atomic_type instanceof TObjectWithProperties) {
                $atomic_type = $atomic_type->setProperties(array_map(
                    static fn(Union $property): Union => self::replaceStatic($property, $object),
                    $atomic_type->properties,
                ));
            } elseif ($atomic_type instanceof TClassString
                && $atomic_type->as_type
                && ($atomic_type->as_type->is_static || $atomic_type->as_type->value === 'static')
            ) {
                $atomic_type = new TClassString(
                    $object->value,
                    $object,
                    $atomic_type->is_loaded,
                    $atomic_type->is_interface,
                    $atomic_type->is_enum,
                    $atomic_type->from_docblock,
                );
            } elseif ($atomic_type instanceof TGenericObject) {
                $atomic_type = $atomic_type->setTypeParams(array_map(
                    static fn(Union $type_param): Union => self::replaceStatic($type_param, $object),
                    $atomic_type->type_params,
                ));
            } elseif ($atomic_type instanceof TArray || $atomic_type instanceof TIterable) {
                $atomic_type = $atomic_type->setTypeParams([
                    self::replaceStatic($atomic_type->type_params[0], $object),
                    self::replaceStatic($atomic_type->type_params[1], $object),
                ]);
            } elseif ($atomic_type instanceof TKeyedArray && !$atomic_type->is_callable) {
                $atomic_type = self::replaceStaticInShape($atomic_type, $object);
            }

            if ($atomic_type !== $original) {
                $changed = true;
            }

            $atomic_types[] = $atomic_type;
        }

        return $changed ? $type->setTypes($atomic_types) : $type;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function replaceStaticInShape(TKeyedArray $shape, TNamedObject $object): TKeyedArray
    {
        $properties = array_map(
            static fn(Union $property): Union => self::replaceStatic($property, $object),
            $shape->properties,
        );
        $fallback_params = $shape->fallback_params === null ? null : [
            $shape->fallback_params[0],
            self::replaceStatic($shape->fallback_params[1], $object),
        ];

        $replaced = $shape->withItems($properties, $fallback_params);

        if ($replaced === $shape) {
            return $shape;
        }

        // withItems() only gives a TArray for a lone `never`, which has no `static` to replace
        assert($replaced instanceof TKeyedArray);
        $replace_shape = static fn(TKeyedArray $member): TKeyedArray => self::replaceStaticInShape($member, $object);

        if ($shape->disjoint_shapes !== null) {
            return $replaced->setDisjointShapes(array_map($replace_shape, $shape->disjoint_shapes));
        }

        if ($shape->disjoint_shapes_beside_empty !== null) {
            return $replaced->setDisjointShapesBesideEmpty(
                array_map($replace_shape, $shape->disjoint_shapes_beside_empty),
            );
        }

        return $replaced;
    }

    /**
     * The type arguments of an object as a value of it gives them: the TReturn of a generator declared `void` is the
     * null that `getReturn()` gives (see GeneratorGetReturnReturnTypeProvider)
     *
     * @param list<Union> $type_params
     * @return list<Union>
     * @psalm-pure
     */
    public static function readGeneratorReturn(string $class_name, array $type_params): array
    {
        if (isset($type_params[3]) && $type_params[3]->isVoid() && strtolower($class_name) === 'generator') {
            $type_params[3] = Type::getNull();
        }

        return $type_params;
    }

    /**
     * Whether a type param is a template of the class itself, as in `Collection<TKey, TValue>` inside `Collection`
     *
     * @param array<array-key, Union> $type_params
     * @psalm-pure
     */
    private static function holdsTemplatesOfClass(array $type_params, string $class_name): bool
    {
        foreach ($type_params as $type_param) {
            foreach ($type_param->getTemplateTypes() as $template) {
                if (strtolower($template->defining_class) === strtolower($class_name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param TGenericObject|TNamedObject|TIterable $input_type_part
     * @param TGenericObject|TNamedObject|TIterable $container_type_part
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     * @param-out array<int, TypeArgumentProjection> $input_star_offsets the offsets of the returned params that are
     *                                                a `*`, a `covariant` or a `contravariant` argument
     * @param-out array<int, bool>|null $container_type_params_covariant
     * @param-out array<int, true>|null $container_type_params_contravariant
     * @param-out array<int, true> $input_unbound_offsets the offsets of the returned params that hold a template of
     *                                                    an input without type params (`Impl` for `Sink<T>`): an
     *                                                    unknown type, not the bound the template stands for
     * @param-out array<int, int> $input_offsets the offset of the type argument of the input that each returned param
     *                                           stands for, left out for one that isn't exactly a type argument
     * @return list<Union>
     */
    public static function getMappedGenericTypeParams(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        ?array &$container_type_params_covariant = null,
        ?array &$input_star_offsets = null,
        ?array &$container_type_params_contravariant = null,
        ?array &$input_unbound_offsets = null,
        ?array &$input_offsets = null,
    ): array {
        $input_unbound_offsets = [];

        $input_class_storage = $codebase->classlike_storage_provider->has($input_type_part->value)
            ? $codebase->classlike_storage_provider->get($input_type_part->value)
            : null;

        if ($input_type_part instanceof TGenericObject || $input_type_part instanceof TIterable) {
            $input_type_params = $input_type_part instanceof TGenericObject
                ? self::readGeneratorReturn($input_type_part->value, $input_type_part->type_params)
                : $input_type_part->type_params;

            // left-out templates (`Foo<A>`, purity ones of `Iterator<int, int>`) take their default, never mixed
            if ($input_type_part instanceof TGenericObject && $input_class_storage !== null) {
                $input_type_params = TemplateDefaults::fillTypeArguments(
                    $input_type_params,
                    $input_class_storage,
                    $codebase,
                    $input_type_part->from_docblock,
                );

                foreach (array_keys($input_class_storage->template_types ?? []) as $i => $template_name) {
                    if ($i >= count($input_type_params)
                        && isset($input_class_storage->purity_templates[$template_name])
                        && isset($input_class_storage->template_defaults[$template_name])
                    ) {
                        $input_type_params[] = $input_class_storage->template_defaults[$template_name];
                    }
                }
            }
        } elseif ($input_class_storage !== null) {
            $class_storage = $input_class_storage;
            $container_class = $container_type_part->value;

            if (strtolower($input_type_part->value) === strtolower($container_type_part->value)) {
                $input_type_params = $class_storage->getClassTemplateTypes();
                $input_unbound_offsets = array_fill(0, count($input_type_params), true);
            } elseif (!empty($class_storage->template_extended_params[$container_class])) {
                // the params of the container are mapped below from those of the class, which an
                // object without type params leaves at its templates
                $input_type_params = $class_storage->template_types !== null && $class_storage->template_types !== []
                    ? self::getOwnTemplateParams($class_storage->template_types)
                    : array_values($class_storage->template_extended_params[$container_class]);
            } else {
                $input_type_params = array_fill(0, count($class_storage->template_types ?? []), Type::getMixed());
            }
        } else {
            $input_type_params = [];
        }

        $input_projections = $input_type_part instanceof TGenericObject ? $input_type_part->getProjections() : [];
        $input_star_offsets = [];

        foreach ($input_projections as $offset => $projection) {
            if ($projection->isUnknown()) {
                $input_star_offsets[$offset] = $projection;
            }
        }

        $input_offsets = array_keys($input_type_params);

        $container_class_storage = $codebase->classlike_storage_provider->has($container_type_part->value)
            ? $codebase->classlike_storage_provider->get($container_type_part->value)
            : null;

        $container_type_params_covariant = $container_class_storage?->template_covariants;
        $container_type_params_contravariant = $container_class_storage?->template_contravariants;

        // a `covariant` or `contravariant` argument of the container is compared as that of a template declared so
        if ($container_type_part instanceof TGenericObject) {
            foreach ($container_type_part->getProjections() as $offset => $projection) {
                if ($projection === TypeArgumentProjection::Covariant) {
                    $container_type_params_covariant[$offset] = true;
                    unset($container_type_params_contravariant[$offset]);
                } elseif ($projection === TypeArgumentProjection::Contravariant) {
                    $container_type_params_contravariant[$offset] = true;
                    unset($container_type_params_covariant[$offset]);
                }
            }
        }

        // what is read from a `contravariant X` argument is the bound of its template: what a covariant argument of the
        // container, or an argument wrapping the template, holds, as for a `*`
        $read_type_params = $input_type_part instanceof TGenericObject && $input_class_storage !== null
            ? StarProjection::readTypeParams($input_type_part, $input_type_params, $input_class_storage, $codebase)
            : $input_type_params;

        if ($read_type_params !== $input_type_params && $input_type_part->value === $container_type_part->value) {
            foreach ($input_type_params as $offset => $_) {
                if (($input_star_offsets[$offset] ?? null) === TypeArgumentProjection::Contravariant
                    && ($container_type_params_covariant[$offset] ?? false)
                    && isset($read_type_params[$offset])
                ) {
                    $input_type_params[$offset] = $read_type_params[$offset];
                    $input_star_offsets[$offset] = TypeArgumentProjection::Star;
                }
            }
        }

        if ($input_type_part->value !== $container_type_part->value
            && $input_class_storage
        ) {
            $input_template_types = $input_class_storage->template_types;
            $i = 0;

            $replacement_templates = [];
            $star_templates = [];

            if ($input_template_types
                && (!$container_type_part instanceof TGenericObject
                    || !$container_type_part->remapped_params
                    || !self::holdsTemplatesOfClass($read_type_params, $input_type_part->value))
            ) {
                foreach ($input_template_types as $template_name => $_) {
                    if (!isset($read_type_params[$i])) {
                        break;
                    }

                    $replacement_templates[$template_name][$input_type_part->value] = $read_type_params[$i];

                    $input_projection = $input_projections[$i] ?? null;

                    if ($input_projection?->isUnknown()) {
                        // `Box<T>` of the `@implements Getter<Box<T>>` of a `Box<*>` is as unknown as the receiver
                        $star_templates[$template_name][$input_type_part->value]
                            = $input_projection === TypeArgumentProjection::Covariant ? $input_projection : true;
                    }

                    $i++;
                }
            }

            $replacement_result = new TemplateResult([], $replacement_templates);
            $replacement_result->markStarBindings($star_templates);

            $template_extends = $input_class_storage->template_extended_params;

            $container_type_part_value = $container_type_part->value === 'iterable'
                ? 'Traversable'
                : $container_type_part->value;

            if (isset($template_extends[$container_type_part_value])) {
                $params = $template_extends[$container_type_part_value];

                $new_input_params = [];
                $mapped_star_offsets = [];
                $mapped_offsets = [];
                $template_offsets = array_flip(array_keys($input_template_types ?? []));

                foreach ($params as $extended_input_param_type) {
                    $new_input_param = null;
                    $candidate_offsets = [];

                    // `static` in `@implements Wrapper<static>` is the object the params are read from
                    if ($input_type_part instanceof TNamedObject) {
                        $extended_input_param_type = self::replaceStatic($extended_input_param_type, $input_type_part);
                    }

                    foreach ($extended_input_param_type->getAtomicTypes() as $extended_template) {
                        $extended_templates = $extended_template instanceof TTemplateParam
                            ? array_values(
                                array_filter(
                                    Methods::getExtendedTemplatedTypes($extended_template, $template_extends),
                                    static fn(Atomic $a): bool => $a instanceof TTemplateParam,
                                ),
                            )
                            : [];

                        $candidate_param_types = [];

                        foreach ($extended_templates as $template) {
                            if (!isset(
                                $input_class_storage->template_types
                                    [$template->param_name]
                                    [$template->defining_class],
                            )) {
                                continue;
                            }

                            $old_params_offset = $template_offsets[$template->param_name];

                            $candidate_offsets[] = $old_params_offset;
                            // an argument the input gives is compared as given, `mixed` included
                            $candidate_param_types[] = $read_type_params[$old_params_offset]
                                ?? Type::getMixed()->setProperties(['from_template_default' => true]);
                        }

                        $new_input_param = Type::combineUnionTypes(
                            $new_input_param,
                            // a type argument may name the template it is given for (`Node<Node<T>>`)
                            $candidate_param_types !== []
                                ? Type::combineUnionTypeArray($candidate_param_types, $codebase)
                                : TemplateInferredTypeReplacer::replace(
                                    new Union([$extended_template], ['from_template_default' => true]),
                                    $replacement_result,
                                    $codebase,
                                ),
                        );
                    }

                    // a `*`, `covariant` or `contravariant` argument of the input is one of the container when the
                    // container's template stands for exactly the template that holds it
                    if (count($candidate_offsets) === 1
                        && $extended_input_param_type->isSingleAtomic()
                        && ($projection = $input_projections[$candidate_offsets[0]] ?? null)?->isUnknown()
                    ) {
                        // a covariant argument of the container reads the bound of a `contravariant X`, which
                        // $new_input_param holds, as a `*`; another one compares the `X`
                        if ($projection === TypeArgumentProjection::Contravariant) {
                            if ($container_type_params_covariant[count($new_input_params)] ?? false) {
                                $projection = TypeArgumentProjection::Star;
                            } else {
                                $new_input_param = $input_type_params[$candidate_offsets[0]];
                            }
                        }

                        $mapped_star_offsets[count($new_input_params)] = $projection;
                    } elseif ($star_templates !== []) {
                        // an argument that wraps the template (`list<T>`) holds a `*` as unknown as it is
                        if (self::holdsTemplateOf($extended_input_param_type, $star_templates)) {
                            $mapped_star_offsets[count($new_input_params)] = TypeArgumentProjection::Star;
                        }
                    }

                    if (count($candidate_offsets) === 1 && $extended_input_param_type->isSingleAtomic()) {
                        $mapped_offsets[count($new_input_params)] = $candidate_offsets[0];
                    }

                    // a class that extends a generic one without type arguments leaves its template unbound
                    if (($candidate_offsets === [] && $extended_input_param_type->hasTemplate())
                        || (!$input_type_part instanceof TGenericObject
                            && !$input_type_part instanceof TIterable
                            && $input_template_types !== null
                            && $input_template_types !== []
                            && ($candidate_offsets !== []
                                || self::holdsTemplateOf($extended_input_param_type, $input_template_types)))
                    ) {
                        $input_unbound_offsets[count($new_input_params)] = true;
                    }

                    $new_input_params[] = $new_input_param;
                }

                $input_type_params = $new_input_params;
                $input_star_offsets = $mapped_star_offsets;
                $input_offsets = $mapped_offsets;
            }
        }

        return $input_type_params;
    }

    /**
     * The templates of a class as its type params: what an object of the class without type params
     * has them bound to.
     *
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @return list<Union>
     * @psalm-pure
     */
    public static function getOwnTemplateParams(array $template_types): array
    {
        $params = [];

        foreach ($template_types as $template_name => $type_map) {
            foreach ($type_map as $defining_class => $bound) {
                $params[] = new Union([new TTemplateParam($template_name, $bound, $defining_class)]);
                break;
            }
        }

        return $params;
    }

    /**
     * Whether the type holds one of the templates, nested ones included (`list<T>`).
     *
     * @param array<string, non-empty-array<string, mixed>> $template_types
     * @psalm-pure
     */
    private static function holdsTemplateOf(Union $type, array $template_types): bool
    {
        $template_collector = new TemplateTypeCollector(true);
        $template_collector->traverseArray($type->getAtomicTypes());

        foreach ($template_collector->getTemplateTypes() as $template) {
            if (isset($template_types[$template->param_name][$template->defining_class])) {
                return true;
            }
        }

        return false;
    }
}
