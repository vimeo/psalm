<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Type\StarProjection;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;

use function array_diff_key;
use function count;
use function strtolower;

/**
 * @internal
 */
final class GenericTypeComparator
{
    /**
     * @param TGenericObject|TIterable $container_type_part
     */
    public static function isContainedBy(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        bool $allow_interface_equality = false,
        ?TypeComparisonResult $atomic_comparison_result = null,
        bool $allow_float_int_equality = true,
    ): bool {
        if (!$input_type_part instanceof TNamedObject && !$input_type_part instanceof TIterable) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_mixed = true;
            }

            return false;
        }

        $container_was_iterable = false;

        if ($container_type_part instanceof TIterable
            && !$container_type_part->extra_types
            && !$input_type_part instanceof TIterable
        ) {
            // the purity of the iterable is the last template of Traversable
            $container_type_part = new TGenericObject(
                'Traversable',
                [...$container_type_part->type_params, $container_type_part->purity],
            );

            $container_was_iterable = true;
        }

        $container_type_params_covariant = [];
        $input_star_offsets = [];
        $container_type_params_contravariant = null;
        $input_unbound_offsets = [];
        $input_offsets = [];

        $input_type_params = TemplateStandinTypeReplacer::getMappedGenericTypeParams(
            $codebase,
            $input_type_part,
            $container_type_part,
            $container_type_params_covariant,
            $input_star_offsets,
            $container_type_params_contravariant,
            $input_unbound_offsets,
            $input_offsets,
        );

        $replacement = null;
        if ($atomic_comparison_result) {
            $atomic_comparison_result->replacement_atomic_type ??= $input_type_part;

            if ($atomic_comparison_result->replacement_atomic_type instanceof TGenericObject) {
                $replacement = $atomic_comparison_result->replacement_atomic_type;
            }
        }

        $replacement_type_params = $replacement?->type_params;
        $settled_offsets = [];
        $all_types_contain = true;
        $casts_to_string = false;

        foreach ($input_type_params as $i => $input_param) {
            if (!isset($container_type_part->type_params[$i])) {
                break;
            }

            $input_offset = $input_offsets[$i] ?? null;

            $container_param = $container_type_part->type_params[$i];
            $container_projection = $container_type_part instanceof TGenericObject
                ? $container_type_part->getProjection($i)
                : null;

            // a `*` holds any argument
            if ($container_projection === TypeArgumentProjection::Star) {
                continue;
            }

            $input_projection = $input_star_offsets[$i] ?? null;
            $input_is_star = $input_projection === TypeArgumentProjection::Star;
            $container_is_covariant = $container_type_params_covariant[$i] ?? false;
            $container_is_contravariant = isset($container_type_params_contravariant[$i]);

            // a `covariant X` or `contravariant X` input fits only an argument of the same variance, compared below
            if (($input_projection === TypeArgumentProjection::Covariant && !$container_is_covariant)
                || ($input_projection === TypeArgumentProjection::Contravariant && !$container_is_contravariant)
            ) {
                // a left out argument holds any, as does `contravariant never`: each type is a supertype of never
                if ($container_projection !== TypeArgumentProjection::Omitted
                    && !($container_is_contravariant && $container_param->isNever())
                ) {
                    $all_types_contain = false;

                    $atomic_comparison_result?->mergeFailedPart(self::compareWithOtherVariance(
                        $codebase,
                        $input_param,
                        $container_param,
                        $input_projection,
                        $container_is_covariant || $container_is_contravariant,
                    ));
                }

                continue;
            }

            $contravariant = false;

            if (isset($input_unbound_offsets[$i])) {
                $fits_unbound_templates = self::fitsUnboundTemplates(
                    $codebase,
                    $input_type_part,
                    $input_param,
                    $container_param,
                    $container_is_covariant,
                    $container_is_contravariant && !$input_is_star,
                    $atomic_comparison_result,
                );

                if ($fits_unbound_templates !== null) {
                    $all_types_contain = $all_types_contain && $fits_unbound_templates;

                    continue;
                }
            } elseif ($container_is_contravariant) {
                if (!$input_is_star) {
                    // a contravariant param holds the params it fits, so the two are compared the other way round
                    [$input_param, $container_param] = [$container_param, $input_param];
                    $contravariant = true;
                } elseif ($container_param->isNever()) {
                    // a `*` is one unknown type, compared as for an invariant param, but whatever it is fits `never`
                    continue;
                }
            }

            // a param standing for `never` (an empty construction's type
            // variable included) is widened to the container's param: the
            // value is being handed to code that sees it as the wider type.
            // Swapped, it is the container's, and its variable must record
            // the bound the comparison below gives it
            $input_variable = $input_param->isSingleAtomic() ? $input_param->getSingleAtomic() : null;

            if (!$contravariant
                && ($input_param->isNever()
                    || ($input_variable instanceof TTypeVariable && $input_variable->isNeverBound()))
            ) {
                if ($replacement_type_params !== null && $input_offset !== null) {
                    $replacement_type_params[$input_offset] = $container_param;
                }

                if ($atomic_comparison_result && $input_variable instanceof TTypeVariable && !$container_is_covariant) {
                    $atomic_comparison_result->empty_construction_types[$input_variable->name] = $container_param;
                }

                continue;
            }

            // a generator that ends without a value returns null, whether its TReturn is written void or null
            if ($i === 3
                && $container_type_part->value === 'Generator'
                && ($container_param->hasType('void') || $container_param->hasType('null'))
            ) {
                $container_param = $container_param->getBuilder()
                    ->addType(new TVoid())
                    ->addType(new TNull())
                    ->freeze();
            }

            $param_comparison_result = new TypeComparisonResult();

            $fits = UnionTypeComparator::isContainedBy(
                $codebase,
                $input_param,
                $container_param,
                ($input_param->flags & Union::IGNORE_NULLABLE_ISSUES) !== 0,
                ($input_param->flags & Union::IGNORE_FALSABLE_ISSUES) !== 0,
                $param_comparison_result,
                $allow_interface_equality,
                $allow_float_int_equality,
            );

            // a `mixed` argument is only what its template allows, but another one wider than the bound is a mismatch
            if (!$fits && !$input_is_star && ($contravariant || $input_param->hasMixed())) {
                $narrowed_param = self::narrowToBound(
                    $codebase,
                    $container_type_part,
                    $contravariant ? $container_type_part->type_params : $input_type_params,
                    $i,
                );
                $narrowed_comparison_result = new TypeComparisonResult();

                if ($narrowed_param !== $input_param
                    && UnionTypeComparator::isContainedBy(
                        $codebase,
                        $narrowed_param,
                        $container_param,
                        false,
                        false,
                        $narrowed_comparison_result,
                        $allow_interface_equality,
                        $allow_float_int_equality,
                    )
                ) {
                    $fits = true;
                    $input_param = $narrowed_param;
                    $param_comparison_result = $narrowed_comparison_result;
                }
            }

            if (!$fits) {
                if ($contravariant) {
                    // what is mixed is the param the container asks for, not the value given
                    $param_comparison_result->type_coerced_from_mixed = false;
                }

                if ($input_type_part->value === 'Generator'
                    && $i === 2
                    && $param_comparison_result->type_coerced_from_mixed
                ) {
                    continue;
                }

                // a `*` is one unknown type, not a mixed value: `U<*>` is a parent type of each `U<X>` whose `X` it
                // may be, whatever the bound, also where the bound is the `mixed` of an unbound template
                if ($input_is_star) {
                    $param_comparison_result->type_coerced = UnionTypeComparator::isContainedBy(
                        $codebase,
                        $container_param,
                        $input_param,
                    );
                    $param_comparison_result->type_coerced_from_mixed = false;
                }

                // if the container was an iterable then there was no mapping
                // from a template type
                if ($contravariant || $input_is_star || $container_was_iterable) {
                    $param_comparison_result->type_coerced_from_as_mixed = false;
                }

                if ($atomic_comparison_result) {
                    $atomic_comparison_result->mergeFailedPart($param_comparison_result);

                    $atomic_comparison_result->to_string_cast
                        = $param_comparison_result->to_string_cast === true
                            && $atomic_comparison_result->to_string_cast !== false;
                }

                if (!$param_comparison_result->type_coerced_from_as_mixed) {
                    $all_types_contain = false;
                }
            } elseif ($input_is_star) {
                // `*` stands for one unknown type: an invariant or contravariant argument holds it only when it is `*`
                // too, or left out
                if (!$container_is_covariant && $container_projection !== TypeArgumentProjection::Omitted) {
                    $all_types_contain = false;

                    $star_comparison_result = new TypeComparisonResult();
                    $star_comparison_result->type_coerced = true;
                    $atomic_comparison_result?->mergeFailedPart($star_comparison_result);
                }
            } else {
                $casts_to_string = $casts_to_string || $param_comparison_result->to_string_cast === true;

                if (!$container_is_covariant
                    && !$contravariant
                    && !$input_type_part instanceof TIterable
                    // the own template of an input without type arguments is an unknown type, not one that has to match
                    && !(isset($input_unbound_offsets[$i]) && $input_param->hasTemplate())
                    && !self::fitsInvariantParam(
                        $codebase,
                        $input_type_part,
                        $container_type_part,
                        $i,
                        $input_offset,
                        $input_param,
                        $container_param,
                        $param_comparison_result,
                        $replacement_type_params,
                        $settled_offsets,
                        $allow_interface_equality,
                        $allow_float_int_equality,
                    )
                ) {
                    $all_types_contain = false;
                    $atomic_comparison_result?->mergeFailedPart(new TypeComparisonResult());
                }
            }

            // generic params constrain a type variable appearing in them:
            // an invariant param's reverse ("basically the same") check
            // has already recorded the container param as a lower bound,
            // so the bounds can be passed up as they were recorded
            $atomic_comparison_result?->addTypeVariableBounds($param_comparison_result);
        }

        // what iterating over the input may do must be allowed by the container
        if ($input_type_part instanceof TIterable
            && $container_type_part instanceof TIterable
            && !UnionTypeComparator::isContainedBy(
                $codebase,
                $input_type_part->purity,
                $container_type_part->purity,
            )
        ) {
            $all_types_contain = false;
        }

        if ($atomic_comparison_result
            && $replacement
            && $replacement_type_params !== null
            && $replacement_type_params !== []
        ) {
            /** @psalm-suppress ArgumentTypeCoercion Psalm bug */
            $atomic_comparison_result->replacement_atomic_type = $replacement
                ->setProjections(array_diff_key($replacement->getProjections(), $settled_offsets))
                ->setTypeParams($replacement_type_params);
        }

        if ($all_types_contain && $atomic_comparison_result) {
            $atomic_comparison_result->to_string_cast = $casts_to_string;
        }

        return $all_types_contain;
    }

    /**
     * The failed comparison of a `covariant X` or `contravariant X` argument with one of another variance: an
     * invariant `Foo<Y>` is one of the input's types, so a coercion when `Y` is within `X` (for `covariant X`) or
     * around it (for `contravariant X`)
     */
    private static function compareWithOtherVariance(
        Codebase $codebase,
        Union $input_param,
        Union $container_param,
        TypeArgumentProjection $input_projection,
        bool $container_has_variance,
    ): TypeComparisonResult {
        $param_comparison_result = new TypeComparisonResult();
        $param_comparison_result->type_coerced = !$container_has_variance
            && ($input_projection === TypeArgumentProjection::Covariant
                ? UnionTypeComparator::isContainedBy($codebase, $container_param, $input_param)
                : UnionTypeComparator::isContainedBy($codebase, $input_param, $container_param));

        return $param_comparison_result;
    }

    /**
     * Whether a param of the input that is within the invariant one of the container fits it: it is the same type, or
     * the object is then known by the container's argument
     *
     * @param TNamedObject $input_type_part
     * @param TGenericObject|TIterable $container_type_part
     * @param int<0, max> $offset
     * @param array<int, Union>|null $replacement_type_params
     * @param array<int, true> $settled_offsets
     * @param-out array<int, Union>|null $replacement_type_params
     * @param-out array<int, true> $settled_offsets
     */
    private static function fitsInvariantParam(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        int $offset,
        ?int $input_offset,
        Union $input_param,
        Union $container_param,
        TypeComparisonResult $param_comparison_result,
        ?array &$replacement_type_params,
        array &$settled_offsets,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        // the types a class extends or implements with are as written: `value-of<Suit>` stands for literals
        $input_param = TypeExpander::expandUnion($codebase, $input_param, null, null, null);
        $is_literal = self::isKnownByLiterals($codebase, $input_param, $container_param);

        if (!$is_literal && ($container_param->flags & Union::HAD_TEMPLATE) !== 0) {
            return true;
        }

        $is_inferred = $input_offset !== null
            && $input_type_part instanceof TGenericObject
            && $input_type_part->getProjection($input_offset) === TypeArgumentProjection::Inferred;

        // the receiver may give a mutable object any value of the container's argument, so the object is then known by
        // that argument; an immutable object keeps its own
        $is_settled = $input_offset !== null
            && ($is_literal || $is_inferred)
            && !self::isMutationFree($codebase, $input_type_part);

        if ($is_settled) {
            $settled_offsets[$input_offset] = true;
        }

        if (!$is_literal && self::areInvariantParamsTheSame(
            $codebase,
            $container_type_part,
            $offset,
            $container_param,
            $input_param,
            $param_comparison_result,
            $allow_interface_equality,
            $allow_float_int_equality,
        )) {
            return true;
        }

        if (!$is_literal && $container_param->isStaticObject() && $input_param->isStaticObject()) {
            return true;
        }

        if ($is_settled && $replacement_type_params !== null) {
            $replacement_type_params[$input_offset] = $container_param;
        }

        return $is_literal || $is_inferred;
    }

    /**
     * Whether an invariant param of the input, which fits the one of the container, is basically the same type
     *
     * @param TGenericObject|TIterable $container_type_part
     * @param int<0, max> $offset
     */
    private static function areInvariantParamsTheSame(
        Codebase $codebase,
        Atomic $container_type_part,
        int $offset,
        Union $container_param,
        Union $input_param,
        TypeComparisonResult $param_comparison_result,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        foreach ($param_comparison_result->type_variable_upper_bounds as [$_, $upper_bound]) {
            $upper_bound->from_invariant_argument = !$upper_bound->from_union_part;
        }

        $forward_coerced = $param_comparison_result->type_coerced;
        $lower_bounds_before = count($param_comparison_result->type_variable_lower_bounds);

        $contained = UnionTypeComparator::isContainedBy(
            $codebase,
            $container_param,
            $input_param,
            ($container_param->flags & Union::IGNORE_NULLABLE_ISSUES) !== 0,
            ($container_param->flags & Union::IGNORE_FALSABLE_ISSUES) !== 0,
            $param_comparison_result,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        if (!$contained) {
            $narrowed_param = self::narrowToBound(
                $codebase,
                $container_type_part,
                $container_type_part->type_params,
                $offset,
            );

            if ($narrowed_param !== $container_type_part->type_params[$offset]) {
                $param_comparison_result->type_coerced = $forward_coerced;
                $contained = UnionTypeComparator::isContainedBy(
                    $codebase,
                    $narrowed_param,
                    $input_param,
                    false,
                    false,
                    $param_comparison_result,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                );
            }
        }

        // lower bounds this reverse check recorded are mirrors
        // of the container param, not values the variable holds
        $lower_bounds_count = count($param_comparison_result->type_variable_lower_bounds);
        for ($mirror_i = $lower_bounds_before; $mirror_i < $lower_bounds_count; $mirror_i++) {
            $param_comparison_result->type_variable_lower_bounds[$mirror_i][1]->from_invariant_argument_mirror = true;
        }

        return $contained
            && !$param_comparison_result->type_coerced
            // mixed is accepted where a template without a bound is expected, but is not that template
            && !($container_param->isVanillaMixed() && $input_param->hasTemplate())
            && self::fitsLimitsOfCall($codebase, $container_param, $input_param);
    }

    /**
     * The argument at $offset of $type_params, or the bound of its template in the class of $type if it is wider: no
     * `ArrayObject` has other keys than `array-key`, so `ArrayObject<mixed, mixed>` is `ArrayObject<array-key, mixed>`
     *
     * @param TGenericObject|TIterable $type
     * @param non-empty-list<Union> $type_params
     * @param int<0, max> $offset
     */
    private static function narrowToBound(Codebase $codebase, Atomic $type, array $type_params, int $offset): Union
    {
        if ($type instanceof TGenericObject && $codebase->classlike_storage_provider->has($type->value)) {
            $storage = $codebase->classlike_storage_provider->get($type->value);

            // the bound may name the templates before it, narrowed first
            for ($i = 0; $i <= $offset; $i++) {
                $bounds = StarProjection::boundStars($type, $type_params, $storage, $codebase, [$i]);

                // nothing is wider than mixed, which fits a template without a bound (`T|int`)
                if (!$bounds[$i]->isMixed()
                    && UnionTypeComparator::isContainedBy($codebase, $bounds[$i], $type_params[$i])
                ) {
                    $type_params[$i] = $bounds[$i];
                }
            }
        }

        return $type_params[$offset];
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isMutationFree(Codebase $codebase, Atomic $type): bool
    {
        return $type instanceof TNamedObject
            && $codebase->classlike_storage_provider->has($type->value)
            && $codebase->classlike_storage_provider->get($type->value)->isMutationFree();
    }

    /**
     * Whether a param of an input without type arguments fits, or null if its own templates don't tell: it is then
     * compared as any other param
     */
    private static function fitsUnboundTemplates(
        Codebase $codebase,
        Atomic $input_type_part,
        Union $input_param,
        Union $container_param,
        bool $container_is_covariant,
        bool $container_is_contravariant,
        ?TypeComparisonResult $atomic_comparison_result,
    ): ?bool {
        if (self::fitsWithBoundsOfUnboundTemplates(
            $codebase,
            $input_type_part,
            $input_param,
            $container_param,
            $container_is_covariant,
            $atomic_comparison_result,
        )) {
            return true;
        }

        if (!$container_is_contravariant) {
            return null;
        }

        // a param that is one of the templates (`Sink` or `Impl` for `Sink<T>`) is unknown, a coercion from mixed as
        // for the other variances, not the bound it stands for, which a contravariant param would fit
        if (self::fitsForEveryUnboundTemplate(
            $codebase,
            $input_type_part,
            $input_param,
            $container_param,
            $atomic_comparison_result,
        )) {
            return true;
        }

        if (!self::fitsForSomeUnboundTemplate($codebase, $input_type_part, $input_param, $container_param)) {
            return null;
        }

        // some type of the input's templates fits: as for an input whose param is the template alone, the argument
        // given is not known to fit
        if ($atomic_comparison_result) {
            $some_comparison_result = new TypeComparisonResult();
            $some_comparison_result->type_coerced = true;
            $some_comparison_result->type_coerced_from_mixed = true;
            $atomic_comparison_result->mergeFailedPart($some_comparison_result);
        }

        return false;
    }

    /**
     * Whether a param of an input without type arguments (`Impl` for `@implements Sink<T|int>`) fits a contravariant
     * param for every type of the input's own templates: it does when it fits an arm of the input's param that
     * names none of them (`int`), as that arm is part of the param whatever they are
     */
    private static function fitsForEveryUnboundTemplate(
        Codebase $codebase,
        Atomic $input_type_part,
        Union $input_param,
        Union $container_param,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        if (self::getOwnTemplates($codebase, $input_type_part, $input_param) === []) {
            return false;
        }

        $arms = [];

        foreach ($input_param->getAtomicTypes() as $arm) {
            if (self::getOwnTemplates($codebase, $input_type_part, new Union([$arm])) === []) {
                $arms[] = $arm;
            }
        }

        if ($arms === []) {
            return false;
        }

        $arms_comparison_result = new TypeComparisonResult();

        if (!UnionTypeComparator::isContainedBy(
            $codebase,
            $container_param,
            new Union($arms),
            false,
            false,
            $arms_comparison_result,
        )) {
            return false;
        }

        $atomic_comparison_result?->addTypeVariableBounds($arms_comparison_result);

        return true;
    }

    /**
     * Whether a param of an input without type arguments (`Impl` for `@implements Sink<T|int>`) fits a contravariant
     * param for some type of the input's own templates: the container's param is a type one of them may be
     */
    private static function fitsForSomeUnboundTemplate(
        Codebase $codebase,
        Atomic $input_type_part,
        Union $input_param,
        Union $container_param,
    ): bool {
        foreach ($input_param->getAtomicTypes() as $arm) {
            if ($arm instanceof TTemplateParam
                && self::getOwnTemplates($codebase, $input_type_part, new Union([$arm])) !== []
                && UnionTypeComparator::isContainedBy($codebase, $container_param, $arm->as)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a param that holds the own templates of an input without type arguments (`Impl` for
     * `@extends Handler<Envelope<T>>`) fits when they are their bounds: `Impl` is a `Handler<Envelope<Foo>>` if `T` is
     * bounded by `Foo`
     */
    private static function fitsWithBoundsOfUnboundTemplates(
        Codebase $codebase,
        Atomic $input_type_part,
        Union $input_param,
        Union $container_param,
        bool $container_is_covariant,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        // a param that is one of the templates is compared as an unknown type
        if ($input_param->hasTemplate()) {
            return false;
        }

        $bounds = [];

        foreach (self::getOwnTemplates($codebase, $input_type_part, $input_param) as $template) {
            $bounds[$template->param_name][$template->defining_class] = $template->as;
        }

        if ($bounds === []) {
            return false;
        }

        $input_param = TemplateInferredTypeReplacer::replace(
            $input_param,
            new TemplateResult([], $bounds),
            $codebase,
        );

        $bounds_comparison_result = new TypeComparisonResult();

        // a contravariant param is compared both ways too: the templates may be narrower than their bounds
        if (!UnionTypeComparator::isContainedBy(
            $codebase,
            $input_param,
            $container_param,
            false,
            false,
            $bounds_comparison_result,
        ) || (!$container_is_covariant && !UnionTypeComparator::isContainedBy(
            $codebase,
            $container_param,
            $input_param,
            false,
            false,
            $bounds_comparison_result,
        ))) {
            return false;
        }

        $atomic_comparison_result?->addTypeVariableBounds($bounds_comparison_result);

        return true;
    }

    /**
     * Whether the type variable of a call can be widened to what an invariant param requires: a `callable(R)` given a
     * `fn(Dog $d)` limits `R` to `Dog`
     */
    private static function fitsLimitsOfCall(Codebase $codebase, Union $required_type, Union $input_param): bool
    {
        $variable = $input_param->isSingleAtomic() ? $input_param->getSingleAtomic() : null;

        if (!$variable instanceof TTypeVariable || !$variable->bounds?->from_call) {
            return true;
        }

        foreach ($variable->bounds->upper_bounds as $limit) {
            // as for a declared type, `Box<1|2>` is accepted as a `Box<int>`
            if ($limit->from_constructor_argument
                && !$limit->type->containsAnyLiteral()
                && !UnionTypeComparator::isContainedBy($codebase, $required_type, $limit->type)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The templates of the class of the input that $param names
     *
     * @return list<TTemplateParam>
     * @psalm-capabilities read-props
     */
    private static function getOwnTemplates(Codebase $codebase, Atomic $input_type_part, Union $param): array
    {
        if (!$input_type_part instanceof TNamedObject
            || !$codebase->classlike_storage_provider->has($input_type_part->value)
        ) {
            return [];
        }

        $template_types = $codebase->classlike_storage_provider->get($input_type_part->value)->template_types;
        $own = [];

        foreach ($param->getTemplateTypes() as $template_type) {
            if (isset($template_types[$template_type->param_name][$template_type->defining_class])) {
                $own[] = $template_type;
            }
        }

        return $own;
    }

    /**
     * Whether the input fits an invariant param by its literals, which stand for their type: `Box<'a'|int>` is a
     * `Box<string|int>`, and `Box<Suit::Hearts>` a `Box<Suit>`, but not a `Box<Suit::Hearts|Suit::Spades>`. The parts
     * without a literal have to match: `Box<Dog|false>` is no `Box<Animal|false>`. A part holding one deeper
     * (`array{a: 1, b: Dog}`) counts as a literal. A literal within the lower bound of a template is not the template
     */
    private static function isKnownByLiterals(Codebase $codebase, Union $input_param, Union $container_param): bool
    {
        if ($container_param->isSingleAtomic() && $container_param->getSingleAtomic() instanceof TTemplateParam) {
            return false;
        }

        $enum_names = [];
        foreach ($container_param->getAtomicTypes() as $container_atomic) {
            if ($container_atomic::class === TNamedObject::class && !$container_atomic->extra_types) {
                $enum_names[strtolower($container_atomic->value)] = true;
            }
        }

        $literals = [];
        $has_other_parts = false;

        foreach ($input_param->getAtomicTypes() as $input_atomic) {
            $input_part = new Union([$input_atomic]);

            if ($input_atomic instanceof TEnumCase
                ? isset($enum_names[strtolower($input_atomic->value)])
                : $input_part->containsAnyLiteral()
            ) {
                $literals[] = $input_part;
            } else {
                $has_other_parts = true;
            }
        }

        if ($literals === [] || !$has_other_parts) {
            return $literals !== [];
        }

        // it holds the literals, but is the type of none
        if ($container_param->isMixed()) {
            return false;
        }

        $input_atomics = $input_param->getAtomicTypes();

        foreach ($container_param->getAtomicTypes() as $key => $container_atomic) {
            if (isset($input_atomics[$key]) && $input_atomics[$key]->getId() === $container_atomic->getId()) {
                continue;
            }

            $container_part = new Union([$container_atomic]);

            foreach ($literals as $literal) {
                if (UnionTypeComparator::isContainedBy($codebase, $literal, $container_part)) {
                    continue 2;
                }
            }

            if (!UnionTypeComparator::isContainedBy($codebase, $container_part, $input_param)) {
                return false;
            }
        }

        return true;
    }
}
