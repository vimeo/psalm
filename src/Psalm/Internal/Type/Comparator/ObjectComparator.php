<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_keys;
use function count;
use function in_array;
use function str_ends_with;
use function str_starts_with;
use function strtolower;

/**
 * @internal
 */
final class ObjectComparator
{
    /**
     * @param  TNamedObject|TTemplateParam|TIterable  $input_type_part
     * @param  TNamedObject|TTemplateParam|TIterable  $container_type_part
     */
    public static function isShallowlyContainedBy(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        if ($container_type_part instanceof TTemplateParam
            && $input_type_part instanceof TTemplateParam
            && $container_type_part->defining_class !== $input_type_part->defining_class
            && 1 === count($container_type_part->as->getAtomicTypes())
            && 1 === count($input_type_part->as->getAtomicTypes())
            // FIXME Missing analysis for additional cases, for example :
            // - input from a parameter in a static function that is defined in the container class
            // - input and container are both defined on function parameters
            && !str_starts_with($container_type_part->defining_class, 'fn-')
            // a template of a callable type or of a closure literal is no template of a function this reads
            && !self::isTemplateOfACallable($input_type_part->defining_class)
            // nor is the template of a method compared by its bound with one of the class of the method
            && !str_starts_with(
                strtolower($input_type_part->defining_class),
                'fn-' . strtolower($container_type_part->defining_class) . '::',
            )
        ) {
            $container_as = $container_type_part->as->getSingleAtomic();
            $input_as = $input_type_part->as->getSingleAtomic();

            if ($container_as instanceof TNamedObject && $input_as instanceof TNamedObject) {
                return self::isShallowlyContainedBy(
                    $codebase,
                    $input_as,
                    $container_as,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                );
            }

            if ($container_as instanceof TMixed && $input_as instanceof TMixed) {
                return true;
            }
        }

        $intersection_input_types = self::getIntersectionTypesWithBounds($input_type_part);
        $intersection_container_types = self::getIntersectionTypes($container_type_part);
        $fails_on_an_unknown_class = false;

        foreach ($intersection_container_types as $intersection_container_type) {
            $container_was_static = $intersection_container_type instanceof TNamedObject
                && $intersection_container_type->is_static;
            $intersection_container_type_lower = $intersection_container_type instanceof TTemplateParam
                ? null
                : self::getComparedNameLc($codebase, $intersection_container_type);

            $any_inputs_contained = false;
            $lacks_static = false;

            $container_type_is_interface = $allow_interface_equality
                && $intersection_container_type_lower
                && $codebase->interfaceExists($intersection_container_type_lower);

            foreach ($intersection_input_types as $input_type_key => $intersection_input_type) {
                if (($container_type_is_interface
                        && !isset($intersection_container_types[$input_type_key]))
                    || self::isIntersectionShallowlyContainedBy(
                        $codebase,
                        $intersection_input_type,
                        $intersection_container_type,
                        $intersection_container_type_lower,
                        $allow_interface_equality,
                        $atomic_comparison_result,
                    )
                ) {
                    if ($container_was_static
                        && $intersection_input_type instanceof TNamedObject
                        && !$intersection_input_type->is_static
                    ) {
                        $lacks_static = true;
                    } else {
                        $any_inputs_contained = true;
                    }
                }
            }

            if (!$any_inputs_contained && $intersection_container_type instanceof TObjectWithProperties) {
                $any_inputs_contained = self::hasMembersOfShape(
                    $codebase,
                    $input_type_part,
                    $intersection_input_types,
                    $intersection_container_type,
                    $allow_interface_equality,
                    $atomic_comparison_result?->stopRecordingReasons(),
                );
            }

            if (!$any_inputs_contained) {
                if ($lacks_static && $atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }

                // a class Psalm doesn't know may be any class, but the other types of an intersection are checked. A
                // template is chosen by the caller, so no class is sure to be of it
                if ($atomic_comparison_result
                    && !$lacks_static
                    && !$intersection_container_type instanceof TTemplateParam
                    && (self::isOfAnUnknownClass($codebase, $intersection_container_type)
                        || array_any(
                            $intersection_input_types,
                            static fn(Atomic $type): bool => self::isOfAnUnknownClass($codebase, $type),
                        ))
                ) {
                    $fails_on_an_unknown_class = true;

                    continue;
                }

                return false;
            }
        }

        if ($fails_on_an_unknown_class && $atomic_comparison_result) {
            $atomic_comparison_result->fails_on_an_unknown_class = true;

            return false;
        }

        return true;
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function isOfAnUnknownClass(Codebase $codebase, Atomic $type): bool
    {
        return $type instanceof TNamedObject
            && !$codebase->classlike_storage_provider->has($codebase->classlikes->getUnAliasedNameLc($type->value));
    }

    /**
     * Whether an object has the methods and the properties of a shape, each given by any type of its intersection
     *
     * @param TNamedObject|TTemplateParam|TIterable $input_type_part
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $input_types
     */
    private static function hasMembersOfShape(
        Codebase $codebase,
        Atomic $input_type_part,
        array $input_types,
        TObjectWithProperties $shape,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        if ($shape->is_stringable_object_only) {
            return AtomicTypeComparator::isContainedBy(
                $codebase,
                $input_type_part,
                $shape,
                $allow_interface_equality,
                true,
                $atomic_comparison_result,
            );
        }

        $has_methods = array_all(
            array_keys($shape->methods),
            static fn(string $method_name): bool => array_any(
                $input_types,
                static fn(Atomic $input_type): bool => $input_type instanceof TObjectWithProperties
                    ? isset($input_type->methods[$method_name])
                    : $input_type instanceof TNamedObject
                        && $codebase->methodExists(new MethodIdentifier($input_type->value, $method_name)),
            ),
        );

        return $has_methods && KeyedArrayComparator::isContainedByObjectWithProperties(
            $codebase,
            $input_type_part,
            $shape,
            $allow_interface_equality,
            $atomic_comparison_result,
            true,
        );
    }

    /**
     * @param TNamedObject|TTemplateParam|TIterable  $type_part
     * @return non-empty-array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject>
     * @psalm-mutation-free
     */
    private static function getIntersectionTypes(Atomic $type_part): array
    {
        if (!$type_part->extra_types) {
            return [$type_part->getKey() => $type_part];
        }

        $intersection_types = $type_part->extra_types;
        $type_part = $type_part->setIntersectionTypes([]);
        $intersection_types[$type_part->getKey()] = $type_part;

        return $intersection_types;
    }

    /**
     * The types of an intersection, where T1 as T2 as object is (T1 as object) & (T2 as object)
     *
     * @param TNamedObject|TTemplateParam|TIterable  $type_part
     * @param bool $is_intersected whether the type is a part, or in the bound of a part, of an intersection
     * @return non-empty-array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject>
     * @psalm-mutation-free
     */
    private static function getIntersectionTypesWithBounds(Atomic $type_part, bool $is_intersected = false): array
    {
        $is_intersected = $is_intersected || $type_part->extra_types;
        $intersection_types = self::getIntersectionTypes($type_part);

        foreach ($intersection_types as $key => $type) {
            // in an intersection, a template that is only a part of the bound is not one of its types
            if (!$type instanceof TTemplateParam || ($is_intersected && !$type->as->isSingleAtomic())) {
                continue;
            }

            foreach ($type->as->getAtomicTypes() as $as_atomic_type) {
                if ($as_atomic_type instanceof TTemplateParam) {
                    $intersection_types[$key] = $type->replaceAs($as_atomic_type->as);
                    $intersection_types += self::getIntersectionTypesWithBounds($as_atomic_type, $is_intersected);

                    break;
                }
            }
        }

        return $intersection_types;
    }

    /**
     * The name a type of an intersection that is no template is compared by
     *
     * @psalm-mutation-free
     */
    private static function getComparedNameLc(
        Codebase $codebase,
        TNamedObject|TIterable|TObjectWithProperties|TCallableObject $type,
    ): string {
        return match (true) {
            $type instanceof TNamedObject => $codebase->classlikes->getUnAliasedNameLc($type->value),
            $type instanceof TIterable => 'iterable',
            $type instanceof TObjectWithProperties => 'object',
            $type instanceof TCallableObject => 'callable-object',
        };
    }

    /**
     * @param  TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject  $intersection_input_type
     * @param  TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject  $intersection_container_type
     */
    private static function isIntersectionShallowlyContainedBy(
        Codebase $codebase,
        Atomic $intersection_input_type,
        Atomic $intersection_container_type,
        ?string $intersection_container_type_lower,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        if ($intersection_container_type instanceof TTemplateParam
            && $intersection_input_type instanceof TTemplateParam
        ) {
            $input_owner = $intersection_input_type->defining_class;
            $container_owner = $intersection_container_type->defining_class;

            if ($container_owner === $input_owner
                && $intersection_container_type->param_name === $intersection_input_type->param_name
            ) {
                return true;
            }

            // a rigid template of a callable type is only itself
            if ($container_owner === CallableTemplates::RIGID_OWNER
                || $input_owner === CallableTemplates::RIGID_OWNER
            ) {
                return false;
            }

            $input_is_of_function = str_starts_with($input_owner, 'fn-');
            $container_is_of_function = str_starts_with($container_owner, 'fn-');

            if ($input_is_of_function || $container_is_of_function) {
                if ($allow_interface_equality) {
                    return false;
                }

                return ($input_is_of_function && $container_is_of_function && $input_owner !== $container_owner)
                    || array_any(
                        $intersection_input_type->as->getAtomicTypes(),
                        static fn(Atomic $input_as_atomic): bool
                            => $input_as_atomic->equals($intersection_container_type, false),
                    );
            }

            // the template of a class-string-map belongs to no class
            return $input_owner !== 'class-string-map'
                && isset($codebase->classlike_storage_provider->get($input_owner)
                    ->template_extended_params[$container_owner][$intersection_container_type->param_name]);
        }

        if ($intersection_container_type instanceof TTemplateParam
            || $intersection_container_type_lower === null
        ) {
            return false;
        }

        if ($intersection_input_type instanceof TTemplateParam) {
            if ($intersection_container_type instanceof TNamedObject && $intersection_container_type->is_static) {
                // a template is accepted for the static of its bound
                $intersection_container_type = new TNamedObject(
                    $intersection_container_type->value,
                    false,
                    $intersection_container_type->definite_class,
                    $intersection_container_type->extra_types,
                );
            }

            return UnionTypeComparator::isContainedBy(
                $codebase,
                $intersection_input_type->as,
                new Union([$intersection_container_type]),
                false,
                false,
                $atomic_comparison_result?->stopRecordingReasons(),
                $allow_interface_equality,
            );
        }

        $intersection_input_type_lower = self::getComparedNameLc($codebase, $intersection_input_type);

        // an object with __invoke() is a callable-object, of the signature of its __invoke()
        if ($intersection_container_type instanceof TCallableObject
            && $intersection_input_type instanceof TNamedObject
            && CallableTypeComparator::getInvokeMember($codebase, $intersection_input_type) !== null
        ) {
            return $intersection_container_type->callable === null
                || CallableTypeComparator::isNotExplicitlyCallableTypeCallable(
                    $codebase,
                    $intersection_input_type,
                    $intersection_container_type->callable,
                    $atomic_comparison_result,
                );
        }

        if ($intersection_container_type_lower === $intersection_input_type_lower) {
            if (!$allow_interface_equality) {
                // two object shapes have the same name whatever they hold: see hasMembersOfShape()
                if ($intersection_container_type instanceof TObjectWithProperties) {
                    return false;
                }

                // and so have two callable objects or closures
                if ($intersection_container_type instanceof TCallableObject
                    || $intersection_container_type instanceof TClosure
                ) {
                    return AtomicTypeComparator::isContainedBy(
                        $codebase,
                        $intersection_input_type,
                        $intersection_container_type,
                        false,
                        true,
                        $atomic_comparison_result?->stopRecordingReasons(),
                    );
                }
            }

            return true;
        }

        if ($intersection_input_type_lower === 'generator'
            && in_array($intersection_container_type_lower, ['iterator', 'traversable', 'iterable'], true)
        ) {
            return true;
        }

        if ($intersection_container_type_lower === 'iterable') {
            if ($intersection_input_type_lower === 'traversable'
                || ($codebase->classlikes->classExists($intersection_input_type_lower)
                    && $codebase->classlikes->classImplements(
                        $intersection_input_type_lower,
                        'Traversable',
                    ))
                || ($codebase->classlikes->interfaceExists($intersection_input_type_lower)
                    && $codebase->classlikes->interfaceExtends(
                        $intersection_input_type_lower,
                        'Traversable',
                    ))
            ) {
                return true;
            }
        }

        if ($allow_interface_equality
            && $codebase->interfaceExists($intersection_container_type_lower)
            && $codebase->interfaceExists($intersection_input_type_lower)
        ) {
            return true;
        }

        if ($codebase->classExists($intersection_input_type_lower)
            || $codebase->classlikes->enumExists($intersection_input_type_lower)
        ) {
            $is_child = $codebase->classOrInterfaceExists($intersection_container_type_lower)
                && $codebase->classExtendsOrImplements(
                    $intersection_input_type_lower,
                    $intersection_container_type_lower,
                );
        } else {
            $is_child = $codebase->interfaceExists($intersection_input_type_lower)
                && $codebase->interfaceExtends($intersection_input_type_lower, $intersection_container_type_lower);
        }

        return $is_child || ExpressionAnalyzer::isMock($intersection_input_type_lower);
    }

    /** @psalm-pure */
    private static function isTemplateOfACallable(string $defining_class): bool
    {
        return CallableTemplates::isOwner($defining_class)
            || str_ends_with($defining_class, ':-:closure');
    }
}
