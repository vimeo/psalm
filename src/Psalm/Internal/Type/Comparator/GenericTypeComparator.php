<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;

use function array_keys;
use function count;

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
    ): bool {
        $all_types_contain = true;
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

        if (!$input_type_part instanceof TNamedObject && !$input_type_part instanceof TIterable) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_mixed = true;
            }

            return false;
        }

        $container_type_params_covariant = [];
        $input_star_offsets = [];
        $container_type_params_contravariant = null;
        $input_unbound_offsets = [];

        $input_type_params = TemplateStandinTypeReplacer::getMappedGenericTypeParams(
            $codebase,
            $input_type_part,
            $container_type_part,
            $container_type_params_covariant,
            $input_star_offsets,
            $container_type_params_contravariant,
            $input_unbound_offsets,
        );

        $atomic_comparison_result_type_params = null;
        if ($atomic_comparison_result) {
            if (!$atomic_comparison_result->replacement_atomic_type) {
                $atomic_comparison_result->replacement_atomic_type = $input_type_part;
            }

            if ($atomic_comparison_result->replacement_atomic_type instanceof TGenericObject) {
                $atomic_comparison_result_type_params = $atomic_comparison_result->replacement_atomic_type->type_params;
            }
        }
        foreach ($input_type_params as $i => $input_param) {
            if (!isset($container_type_part->type_params[$i])) {
                break;
            }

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
                if ($container_projection === TypeArgumentProjection::Omitted
                    || ($container_is_contravariant && $container_param->isNever())
                ) {
                    continue;
                }

                $all_types_contain = false;

                if ($atomic_comparison_result) {
                    // an invariant `Foo<Y>` is one of the input's types: a coercion when `Y` is within `X` (for
                    // `covariant X`) or around it (for `contravariant X`)
                    $param_comparison_result = new TypeComparisonResult();
                    $param_comparison_result->type_coerced = !$container_is_covariant
                        && !$container_is_contravariant
                        && ($input_projection === TypeArgumentProjection::Covariant
                            ? UnionTypeComparator::isContainedBy($codebase, $container_param, $input_param)
                            : UnionTypeComparator::isContainedBy($codebase, $input_param, $container_param));
                    $atomic_comparison_result->mergeFailedPart($param_comparison_result);
                }

                continue;
            }

            $contravariant = false;

            // a param of an input without type arguments (`Sink` or `Impl` for `Sink<T>`) is unknown, a coercion from
            // mixed as for the other variances, not the bound it stands for, which a contravariant param would fit
            if (isset($container_type_params_contravariant[$i]) && !isset($input_unbound_offsets[$i])) {
                if (!$input_is_star) {
                    // a contravariant param holds the params it fits, so the two are compared the other way round
                    [$input_param, $container_param] = [$container_param, $input_param];
                    $contravariant = true;
                } elseif ($container_param->isNever()) {
                    // a `*` is one unknown type, compared as for an invariant param, but whatever it is fits `never`
                    continue;
                }
            } elseif (isset($container_type_params_contravariant[$i]) && !$input_is_star) {
                if (self::fitsForEveryUnboundTemplate(
                    $codebase,
                    $input_type_part,
                    $input_param,
                    $container_param,
                    $atomic_comparison_result,
                )) {
                    continue;
                }

                // some type of the input's templates fits: as for an input whose param is the template alone, the
                // argument given is not known to fit
                if (self::fitsForSomeUnboundTemplate($codebase, $input_type_part, $input_param, $container_param)) {
                    $all_types_contain = false;

                    if ($atomic_comparison_result) {
                        $some_comparison_result = new TypeComparisonResult();
                        $some_comparison_result->type_coerced = true;
                        $some_comparison_result->type_coerced_from_mixed = true;
                        $atomic_comparison_result->mergeFailedPart($some_comparison_result);
                    }

                    continue;
                }
            }

            // a param standing for `never` (an empty construction's type
            // variable included) is widened to the container's param: the
            // value is being handed to code that sees it as the wider type.
            // Swapped, it is the container's, and its variable must record
            // the bound the comparison below gives it
            if (!$contravariant
                && ($input_param->isNever()
                    || ($input_param->isSingleAtomic()
                        && ($input_variable = $input_param->getSingleAtomic()) instanceof TTypeVariable
                        && $input_variable->isNeverBound()))
            ) {
                if ($atomic_comparison_result_type_params !== null) {
                    $atomic_comparison_result_type_params[$i] = $container_param;
                }

                continue;
            }

            // a generator that ends without a value returns null, whether its TReturn is written void or null
            if ($i === 3
                && $container_type_part instanceof TGenericObject
                && $container_type_part->value === 'Generator'
                && ($container_param->hasType('void') || $container_param->hasType('null'))
            ) {
                $container_param = $container_param->getBuilder()
                    ->addType(new TVoid())
                    ->addType(new TNull())
                    ->freeze();
            }

            $param_comparison_result = new TypeComparisonResult();

            if (!UnionTypeComparator::isContainedBy(
                $codebase,
                $input_param,
                $container_param,
                $input_param->ignore_nullable_issues,
                $input_param->ignore_falsable_issues,
                $param_comparison_result,
                $allow_interface_equality,
            )) {
                if ($contravariant) {
                    // what is mixed is the param the container asks for, not the value given
                    $param_comparison_result->type_coerced_from_mixed = false;
                    $param_comparison_result->type_coerced_from_as_mixed = false;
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
                    $param_comparison_result->type_coerced_from_as_mixed = false;
                }

                if ($atomic_comparison_result) {
                    $atomic_comparison_result->mergeFailedPart(
                        $param_comparison_result,
                        // a `*` is no type to name, and a param whose failure doesn't count is no reason
                        $atomic_comparison_result->mismatch_reasons !== null
                            && !$atomic_comparison_result->recordsKeysOnly()
                            && !$input_is_star
                            && ($container_was_iterable || !$param_comparison_result->type_coerced_from_as_mixed)
                            ? self::getParamReason(
                                $codebase,
                                $container_type_part,
                                $container_was_iterable,
                                $i,
                                $contravariant ? MismatchKind::NotAccepted : MismatchKind::NotContained,
                                // compared the other way round for a contravariant param, and the declared param
                                // of a generator's return as it is written
                                $contravariant ? $input_param : $container_type_part->type_params[$i],
                                $contravariant ? $container_param : $input_param,
                            )
                            : null,
                    );

                    if ($container_was_iterable) {
                        $atomic_comparison_result->type_coerced_from_as_mixed = false;
                    }

                    $atomic_comparison_result->to_string_cast
                        = $param_comparison_result->to_string_cast === true
                            && $atomic_comparison_result->to_string_cast !== false;
                }

                // if the container was an iterable then there was no mapping
                // from a template type
                if ($container_was_iterable || !$param_comparison_result->type_coerced_from_as_mixed) {
                    $all_types_contain = false;
                }
            } elseif ($input_is_star) {
                // `*` stands for one unknown type: an invariant or contravariant argument holds it only when it is `*`
                // too, or left out
                if (!$input_type_part instanceof TIterable
                    && !$container_type_part instanceof TIterable
                    && (isset($container_type_params_contravariant[$i])
                        || !($container_type_params_covariant[$i] ?? false))
                    && $container_projection !== TypeArgumentProjection::Omitted
                ) {
                    $all_types_contain = false;

                    if ($atomic_comparison_result) {
                        $atomic_comparison_result->type_coerced = $atomic_comparison_result->type_coerced !== false;

                        if ($atomic_comparison_result->mismatch_reasons !== null
                            && !$atomic_comparison_result->recordsKeysOnly()
                        ) {
                            $atomic_comparison_result->stopRecordingReasons();
                        }
                    }
                }
            } elseif (!$input_type_part instanceof TIterable
                && !$container_type_part instanceof TIterable
                && !$container_param->hasTemplate()
                && !$input_param->hasTemplate()
            ) {
                if ($input_param->containsAnyLiteral()) {
                    if ($atomic_comparison_result_type_params !== null) {
                        $atomic_comparison_result_type_params[$i] = $container_param;
                    }
                } else {
                    if (!($container_type_params_covariant[$i] ?? false)
                        && !$contravariant
                        && !$container_param->had_template
                    ) {
                        $lower_bounds_before = count($param_comparison_result->type_variable_lower_bounds);

                        // Make sure types are basically the same
                        $reverse_contained = UnionTypeComparator::isContainedBy(
                            $codebase,
                            $container_param,
                            $input_param,
                            $container_param->ignore_nullable_issues,
                            $container_param->ignore_falsable_issues,
                            $param_comparison_result,
                            $allow_interface_equality,
                        );

                        // lower bounds this reverse check recorded are mirrors
                        // of the container param, not values the variable holds
                        $lower_bounds_count = count($param_comparison_result->type_variable_lower_bounds);
                        for ($mirror_i = $lower_bounds_before; $mirror_i < $lower_bounds_count; $mirror_i++) {
                            $param_comparison_result
                                ->type_variable_lower_bounds[$mirror_i][1]
                                ->from_invariant_argument_mirror = true;
                        }

                        if (!$reverse_contained || $param_comparison_result->type_coerced) {
                            if ($container_param->hasStaticObject()
                                && $input_param->isStaticObject()
                            ) {
                                // do nothing
                            } else {
                                $all_types_contain = false;

                                if ($atomic_comparison_result) {
                                    $atomic_comparison_result->type_coerced = false;

                                    if ($atomic_comparison_result->mismatch_reasons !== null
                                        && !$atomic_comparison_result->recordsKeysOnly()
                                    ) {
                                        $reason = self::getParamReason(
                                            $codebase,
                                            $container_type_part,
                                            $container_was_iterable,
                                            $i,
                                            MismatchKind::NotIdentical,
                                            $container_param,
                                            $input_param,
                                        );

                                        if ($reason === null) {
                                            $atomic_comparison_result->stopRecordingReasons();
                                        } else {
                                            $atomic_comparison_result->mismatch_reasons[] = $reason;
                                        }
                                    }
                                }
                            }
                        }
                    }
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

            if ($atomic_comparison_result?->mismatch_reasons !== null
                && !$atomic_comparison_result->recordsKeysOnly()
            ) {
                $atomic_comparison_result->stopRecordingReasons();
            }
        }

        if ($atomic_comparison_result
            && $atomic_comparison_result->replacement_atomic_type instanceof TGenericObject
            && $atomic_comparison_result_type_params
        ) {
            /** @psalm-suppress ArgumentTypeCoercion Psalm bug */
            $atomic_comparison_result->replacement_atomic_type =
                $atomic_comparison_result->replacement_atomic_type
                    ->setTypeParams($atomic_comparison_result_type_params);
        }

        if ($all_types_contain) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->to_string_cast = false;
            }

            return true;
        }

        return false;
    }

    /**
     * The reason a type param does not fit, named by the template of the container's class at its offset, or as the
     * keys or the values of an iterable; null when there is no name to give it
     *
     * @param TGenericObject|TIterable $container_type_part
     * @psalm-capabilities read-props
     */
    private static function getParamReason(
        Codebase $codebase,
        Atomic $container_type_part,
        bool $container_was_iterable,
        int $offset,
        MismatchKind $kind,
        Union $expected,
        Union $provided,
    ): ?MismatchReason {
        if ($container_was_iterable || $container_type_part instanceof TIterable) {
            // the last param of the Traversable an iterable stands for is its purity
            return $offset < 2
                ? MismatchReason::ofKeysOrValues($offset, $container_type_part, $expected, $provided)
                : null;
        }

        $name = $codebase->classlike_storage_provider->has($container_type_part->value)
            ? array_keys($codebase->classlike_storage_provider->get($container_type_part->value)->template_types
                ?? [])[$offset] ?? null
            : null;

        return $name === null
            ? null
            : new MismatchReason(
                $kind,
                $name,
                $container_type_part,
                $expected,
                $provided,
                null,
                false,
                MismatchPart::TemplateParam,
            );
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
}
