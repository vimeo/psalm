<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_all;
use function array_keys;
use function count;
use function current;
use function in_array;
use function str_ends_with;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;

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
        // a template narrowed to a part of its bound is still the template: `T as int` is a `T of U|int`, which
        // getIntersectionTypes() would reduce to `U`
        if ($container_type_part instanceof TTemplateParam
            && $input_type_part instanceof TTemplateParam
            && !$container_type_part->extra_types
            && $container_type_part->param_name === $input_type_part->param_name
            && $container_type_part->defining_class === $input_type_part->defining_class
        ) {
            return true;
        }

        if ($container_type_part instanceof TTemplateParam
            && $input_type_part instanceof TTemplateParam
            && $container_type_part->defining_class !== $input_type_part->defining_class
            && 1 === count($container_type_part->as->getAtomicTypes())
            && 1 === count($input_type_part->as->getAtomicTypes())
            // a template of a callable type or of a closure literal is no template of a function this reads
            && !self::isTemplateOfACallable($container_type_part->defining_class)
            && !self::isTemplateOfACallable($input_type_part->defining_class)) {
            $containerDefinedInFunction = str_starts_with($container_type_part->defining_class, 'fn-');
            $inputDefinedInFunction = str_starts_with($input_type_part->defining_class, 'fn-');
            if ($inputDefinedInFunction) {
                $separatorPos = strpos($input_type_part->defining_class, '::');
                if ($separatorPos === false) {
                    // Is that possible ? Falling back to default definition.
                    $inputDefiningClass = $input_type_part->defining_class;
                } else {
                    $inputDefiningClass = substr($input_type_part->defining_class, 3, $separatorPos - 3);
                }
            } else {
                $inputDefiningClass = $input_type_part->defining_class;
            }

            // FIXME Missing analysis for additional cases, for example :
            // - input from a parameter in a static function that is defined in the container class
            // - input and container are both defined on function parameters
            if ((!$inputDefinedInFunction
                 && !$containerDefinedInFunction)
                || ($inputDefinedInFunction
                    && !$containerDefinedInFunction
                    && strtolower($inputDefiningClass) !== strtolower($container_type_part->defining_class))) {
                $containerAs = current($container_type_part->as->getAtomicTypes());
                $inputAs = current($input_type_part->as->getAtomicTypes());
                if ($containerAs instanceof TNamedObject && $inputAs instanceof TNamedObject) {
                    return self::isShallowlyContainedBy(
                        $codebase,
                        $inputAs,
                        $containerAs,
                        $allow_interface_equality,
                        $atomic_comparison_result,
                    );
                } elseif ($containerAs instanceof TMixed && $inputAs instanceof TMixed) {
                    return true;
                }
            }
        }

        $intersection_input_types = self::getIntersectionTypes($input_type_part);
        $intersection_container_types = self::getIntersectionTypes($container_type_part);

        foreach ($intersection_container_types as $intersection_container_type) {
            $container_was_static = false;

            if ($intersection_container_type instanceof TIterable) {
                $intersection_container_type_lower = 'iterable';
            } elseif ($intersection_container_type instanceof TObjectWithProperties) {
                $intersection_container_type_lower = 'object';
            } elseif ($intersection_container_type instanceof TTemplateParam) {
                $intersection_container_type_lower = null;
            } elseif ($intersection_container_type instanceof TCallableObject) {
                $intersection_container_type_lower = 'callable-object';
            } else {
                $container_was_static = $intersection_container_type->is_static;

                $intersection_container_type_lower = $codebase->classlikes->getUnAliasedNameLc(
                    $intersection_container_type->value,
                );
            }

            $any_inputs_contained = false;

            $container_type_is_interface = $allow_interface_equality
                && $intersection_container_type_lower
                && $codebase->interfaceExists($intersection_container_type_lower);

            foreach ($intersection_input_types as $input_type_key => $intersection_input_type) {
                if ($container_type_is_interface
                    && !isset($intersection_container_types[$input_type_key])
                ) {
                    $any_inputs_contained = true;
                } elseif (self::isIntersectionShallowlyContainedBy(
                    $codebase,
                    $intersection_input_type,
                    $intersection_container_type,
                    $intersection_container_type_lower,
                    $container_was_static,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                )) {
                    $any_inputs_contained = true;
                }
            }

            // a class that declares the methods method_exists() found
            if (!$any_inputs_contained
                && $intersection_container_type instanceof TObjectWithProperties
                && $input_type_part instanceof TNamedObject
                && $intersection_container_type->properties === []
                && $intersection_container_type->methods !== []
            ) {
                $any_inputs_contained = array_all(
                    array_keys($intersection_container_type->methods),
                    static fn(string $method_name): bool => $codebase->methodExists(
                        new MethodIdentifier($input_type_part->value, $method_name),
                    ),
                );
            }

            // a class with the properties of the shape, or the __toString() of a stringable-object, as when the
            // shape is alone
            if (!$any_inputs_contained
                && $intersection_container_type instanceof TObjectWithProperties
                && $input_type_part instanceof TNamedObject
                && $input_type_part->value !== 'stdClass'
                && ($intersection_container_type->methods === []
                    || $intersection_container_type->is_stringable_object_only)
            ) {
                $any_inputs_contained = AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $input_type_part,
                    $intersection_container_type,
                    $allow_interface_equality,
                    true,
                    $atomic_comparison_result?->stopRecordingReasons(),
                );
            }

            if (!$any_inputs_contained) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param TNamedObject|TTemplateParam|TIterable  $type_part
     * @return array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject>
     * @psalm-mutation-free
     */
    private static function getIntersectionTypes(Atomic $type_part): array
    {
        if (!$type_part->extra_types) {
            if ($type_part instanceof TTemplateParam) {
                $intersection_types = [];

                foreach ($type_part->as->getAtomicTypes() as $as_atomic_type) {
                    // T1 as T2 as object becomes (T1 as object) & (T2 as object)
                    if ($as_atomic_type instanceof TTemplateParam) {
                        $intersection_types += self::getIntersectionTypes($as_atomic_type);
                        $type_part = $type_part->replaceAs($as_atomic_type->as);
                        $intersection_types[$type_part->getKey()] = $type_part;

                        return $intersection_types;
                    }
                }
            }

            return [$type_part->getKey() => $type_part];
        }

        $extra_types = $type_part->extra_types;
        $type_part = $type_part->setIntersectionTypes([]);

        $extra_types[$type_part->getKey()] = $type_part;

        return $extra_types;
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
        bool $container_was_static,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        if ($intersection_container_type instanceof TTemplateParam
            && $intersection_input_type instanceof TTemplateParam
        ) {
            // a rigid template of a callable type is only itself
            if ($intersection_container_type->defining_class === CallableTemplates::RIGID_OWNER
                || $intersection_input_type->defining_class === CallableTemplates::RIGID_OWNER
            ) {
                return $intersection_container_type->param_name === $intersection_input_type->param_name
                    && $intersection_container_type->defining_class === $intersection_input_type->defining_class;
            }

            if (!$allow_interface_equality) {
                if (str_starts_with($intersection_container_type->defining_class, 'fn-')
                    || str_starts_with($intersection_input_type->defining_class, 'fn-')
                ) {
                    if (str_starts_with($intersection_input_type->defining_class, 'fn-')
                        && str_starts_with($intersection_container_type->defining_class, 'fn-')
                        && $intersection_input_type->defining_class
                            !== $intersection_container_type->defining_class
                    ) {
                        return true;
                    }

                    foreach ($intersection_input_type->as->getAtomicTypes() as $input_as_atomic) {
                        if ($input_as_atomic->equals($intersection_container_type, false)) {
                            return true;
                        }
                    }
                }
            }

            if ($intersection_container_type->param_name === $intersection_input_type->param_name
                && $intersection_container_type->defining_class === $intersection_input_type->defining_class
            ) {
                return true;
            }

            if ($intersection_container_type->param_name !== $intersection_input_type->param_name
                || ($intersection_container_type->defining_class
                    !== $intersection_input_type->defining_class
                    && !str_starts_with($intersection_input_type->defining_class, 'fn-')
                    && !str_starts_with($intersection_container_type->defining_class, 'fn-'))
            ) {
                if (str_starts_with($intersection_input_type->defining_class, 'fn-')
                    || str_starts_with($intersection_container_type->defining_class, 'fn-')
                ) {
                    return false;
                }

                // the template of a class-string-map belongs to no class
                if ($intersection_input_type->defining_class === 'class-string-map') {
                    return false;
                }

                $input_class_storage = $codebase->classlike_storage_provider->get(
                    $intersection_input_type->defining_class,
                );

                if (isset($input_class_storage->template_extended_params
                        [$intersection_container_type->defining_class]
                        [$intersection_container_type->param_name])
                ) {
                    return true;
                }
            }

            return false;
        }

        if ($intersection_container_type instanceof TTemplateParam
            || $intersection_container_type_lower === null
        ) {
            return false;
        }

        if ($intersection_input_type instanceof TTemplateParam) {
            if ($intersection_container_type instanceof TNamedObject && $intersection_container_type->is_static) {
                // this is extra check is redundant since we're comparing to a template as type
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

        $input_was_static = false;

        if ($intersection_input_type instanceof TIterable) {
            $intersection_input_type_lower = 'iterable';
        } elseif ($intersection_input_type instanceof TObjectWithProperties) {
            $intersection_input_type_lower = 'object';
        } elseif ($intersection_input_type instanceof TCallableObject) {
            $intersection_input_type_lower = 'callable-object';
        } else {
            $input_was_static = $intersection_input_type->is_static;

            $intersection_input_type_lower = $codebase->classlikes->getUnAliasedNameLc($intersection_input_type->value);
        }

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
            if ($container_was_static && !$input_was_static) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }

                return false;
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

        if (($codebase->classExists($intersection_input_type_lower)
                || $codebase->classlikes->enumExists($intersection_input_type_lower))
            && $codebase->classOrInterfaceExists($intersection_container_type_lower)
            && $codebase->classExtendsOrImplements(
                $intersection_input_type_lower,
                $intersection_container_type_lower,
            )
        ) {
            if ($container_was_static && !$input_was_static) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }

                return false;
            }

            return true;
        }

        if ($codebase->interfaceExists($intersection_input_type_lower)
            && $codebase->interfaceExtends(
                $intersection_input_type_lower,
                $intersection_container_type_lower,
            )
        ) {
            return true;
        }

        if (ExpressionAnalyzer::isMock($intersection_input_type_lower)) {
            return true;
        }

        return false;
    }

    /** @psalm-pure */
    private static function isTemplateOfACallable(string $defining_class): bool
    {
        return CallableTemplates::isOwner($defining_class)
            || str_ends_with($defining_class, ':-:closure');
    }
}
