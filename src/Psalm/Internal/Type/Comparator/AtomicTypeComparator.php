<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Internal\Type\TemplateKeyOrValueOf;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ClassStringMapBoundReplacer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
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
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TUnknownClassString;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_shift;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function is_int;
use function min;
use function reset;
use function strtolower;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class AtomicTypeComparator
{
    /**
     * Does the input param atomic type match the given param atomic type
     */
    public static function isContainedBy(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        bool $allow_interface_equality = false,
        bool $allow_float_int_equality = true,
        ?TypeComparisonResult $atomic_comparison_result = null,
    ): bool {
        // `object{a: int}&T` is compared to a template or an intersection as `T&object{a: int}` is; a shape keeps
        // being compared as a shape, which has only the properties it lists
        if ($input_type_part instanceof TObjectWithProperties
            && $input_type_part->extra_types
            && ($container_type_part instanceof TTemplateParam
                || ($container_type_part instanceof TNamedObject && $container_type_part->extra_types))
        ) {
            $input_type_part = $input_type_part->getIntersectionWithClassFirst(allow_template: true)
                ?? $input_type_part;
        }

        // an object of the same class without intersections is contained, unless only the container is static
        if ($input_type_part::class === TNamedObject::class
            && $container_type_part::class === TNamedObject::class
            && $input_type_part->value === $container_type_part->value
            && !$input_type_part->extra_types
            && !$container_type_part->extra_types
            && ($input_type_part->is_static || !$container_type_part->is_static)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->to_string_cast = false;
            }

            return true;
        }

        // a rigid template of a callable type stands for any type its bound allows: it is contained by what contains
        // its whole bound or a type it is intersected with, and contains only itself (see ObjectComparator) and what
        // any type contains
        if ($input_type_part instanceof TTemplateParam
            && $input_type_part->defining_class === CallableTemplates::RIGID_OWNER
            && !$container_type_part instanceof TTemplateParam
        ) {
            foreach ($input_type_part->extra_types as $extra_type) {
                if (self::isContainedBy($codebase, $extra_type, $container_type_part)) {
                    return true;
                }
            }

            return UnionTypeComparator::isContainedBy(
                $codebase,
                $input_type_part->as,
                new Union([$container_type_part]),
            );
        }

        if ((($container_type_part instanceof TTemplateParam
                    && !$input_type_part instanceof TTemplateParam)
                || ($container_type_part instanceof TTemplateParamClass
                    && !$input_type_part instanceof TTemplateParamClass))
            && $container_type_part->defining_class === CallableTemplates::RIGID_OWNER
            && !$input_type_part instanceof TMixed
            && !$input_type_part instanceof TNever
        ) {
            return false;
        }

        // a rigid template is itself only: the class-string of another template of the same bound is another type
        if ($container_type_part instanceof TTemplateParamClass
            && $input_type_part instanceof TTemplateParamClass
            && ($container_type_part->defining_class === CallableTemplates::RIGID_OWNER
                || $input_type_part->defining_class === CallableTemplates::RIGID_OWNER)
        ) {
            return $container_type_part->param_name === $input_type_part->param_name
                && $container_type_part->defining_class === $input_type_part->defining_class;
        }

        if ($container_type_part instanceof TTemplateParam) {
            // a value of its lower bound fits a template; in a lower bound proof a template contains only that and
            // itself (whatever type it stands for, not what its upper bound allows)
            if (self::isContainedByLowerBound($codebase, $input_type_part, $container_type_part)) {
                return true;
            }

            if (LowerBoundProof::isRunning()) {
                return $input_type_part instanceof TTemplateParam
                    && self::isTemplateWithinTemplate($codebase, $input_type_part, $container_type_part);
            }
        } elseif ($container_type_part instanceof TTemplateParamClass) {
            if (self::isClassStringContainedByLowerBound($codebase, $input_type_part, $container_type_part)) {
                return true;
            }

            if (LowerBoundProof::isRunning()) {
                return $input_type_part instanceof TTemplateParamClass
                    && (!$container_type_part->is_interface || $input_type_part->is_interface)
                    && (!$container_type_part->is_enum || $input_type_part->is_enum)
                    && self::isTemplateWithinTemplate(
                        $codebase,
                        $input_type_part->getTemplateParam(),
                        $container_type_part->getTemplateParam(),
                    );
            }
        }

        // like key-of<T> (see below): what the properties of a template are is known once the template is
        if (($container_type_part instanceof TKeyOf || $container_type_part instanceof TValueOf)
            && TemplateKeyOrValueOf::holdsPropertiesOfATemplate($container_type_part->type)
        ) {
            return ($container_type_part instanceof TKeyOf
                    ? $input_type_part instanceof TKeyOf
                    : $input_type_part instanceof TValueOf)
                && UnionTypeComparator::isContainedBy($codebase, $input_type_part->type, $container_type_part->type)
                && ($container_type_part->bound === null
                    || (($input_bound = TemplateKeyOrValueOf::getBound($input_type_part, $codebase))
                            !== null
                        && UnionTypeComparator::isContainedBy($codebase, $input_bound, $container_type_part->bound)));
        }

        if (($input_type_part instanceof TKeyOf || $input_type_part instanceof TValueOf)
            && ($bound = TemplateKeyOrValueOf::getBound($input_type_part, $codebase)) !== null
        ) {
            return self::isEveryContainedBy(
                $codebase,
                $bound->getAtomicTypes(),
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result?->stopRecordingReasons(),
            );
        }

        if ($input_type_part instanceof Scalar && $container_type_part instanceof Scalar) {
            return ScalarTypeComparator::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result,
            );
        }

        if (($container_type_part instanceof TTemplateParam
                || ($container_type_part instanceof TNamedObject
                    && $container_type_part->extra_types))
            && ($input_type_part instanceof TTemplateParam
                || ($input_type_part instanceof TNamedObject
                    && $input_type_part->extra_types))
        ) {
            return ObjectComparator::isShallowlyContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
            ) && self::areTypeParamsContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );
        }

        if ($container_type_part instanceof TIntersection) {
            // the input has all the types of the intersection, the keys of an array shape being some of its keys
            $input_type = new Union([$input_type_part]);

            return array_all(
                $container_type_part->types,
                static fn(Union $type): bool => UnionTypeComparator::isContainedBy(
                    $codebase,
                    $input_type,
                    self::getUnsealedShape($type),
                    false,
                    false,
                    null,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                ),
            );
        }

        if (($container_type_part instanceof TIterable || $container_type_part instanceof TObjectWithProperties)
            && $container_type_part->extra_types
        ) {
            // the input is contained by each type of the intersection
            foreach ($container_type_part->extra_types as $extra_type) {
                if (!self::isContainedBy(
                    $codebase,
                    $input_type_part,
                    $extra_type,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                    $atomic_comparison_result?->stopRecordingReasons(),
                )) {
                    return false;
                }
            }

            return self::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part->setIntersectionTypes([]),
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result?->stopRecordingReasons(),
            );
        }

        if ($input_type_part instanceof TIntersection) {
            // any type of the intersection contains all of its values
            $container_type = new Union([$container_type_part]);

            return array_any(
                $input_type_part->types,
                static fn(Union $type): bool => UnionTypeComparator::isContainedBy(
                    $codebase,
                    $type,
                    $container_type,
                    false,
                    false,
                    null,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                ),
            );
        }

        if ($input_type_part instanceof TValueOf) {
            if ($container_type_part instanceof TValueOf) {
                return UnionTypeComparator::isContainedBy(
                    $codebase,
                    $input_type_part->type,
                    $container_type_part->type,
                    false,
                    false,
                    null,
                    false,
                    false,
                );
            }

            if ($container_type_part instanceof Scalar) {
                return UnionTypeComparator::isContainedBy(
                    $codebase,
                    TValueOf::getValueType($input_type_part->type, $codebase) ?? $input_type_part->type,
                    new Union([$container_type_part]),
                    false,
                    false,
                    null,
                    false,
                    false,
                );
            }
        }

        if ($container_type_part instanceof TMixed
            || ($container_type_part instanceof TTemplateParam
                && $container_type_part->as->isMixed()
                && !$container_type_part->extra_types
                && $input_type_part instanceof TMixed)
        ) {
            if ($input_type_part::class === TMixed::class
                && (
                    $container_type_part::class === TEmptyMixed::class
                    || $container_type_part::class === TNonEmptyMixed::class
                )
            ) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                    $atomic_comparison_result->type_coerced_from_mixed = true;
                }

                return false;
            }

            // a non-empty mixed holds no falsy value, nor an empty mixed a truthy one
            if (($container_type_part::class === TNonEmptyMixed::class && $input_type_part->isFalsy())
                || ($container_type_part::class === TEmptyMixed::class && $input_type_part->isTruthy())
            ) {
                return false;
            }

            return true;
        }

        if ($input_type_part instanceof TNever) {
            return true;
        }

        if ($input_type_part instanceof TCapabilities || $container_type_part instanceof TCapabilities) {
            // a purity template fits wherever its bound does
            if ($input_type_part instanceof TTemplateParam) {
                return self::isEveryContainedBy(
                    $codebase,
                    $input_type_part->as->getAtomicTypes(),
                    $container_type_part,
                );
            }

            // a conditional purity argument (`[$param is array ? pure : P]`) fits if both branches do
            if ($input_type_part instanceof TConditional) {
                return self::isEveryContainedBy(
                    $codebase,
                    self::getBranchTypes($input_type_part),
                    $container_type_part,
                );
            }

            // a capability set fits a purity template if every value of the template allows it,
            // i.e. its lower bound does: `pure` fits `Closure[P]` for any P
            if ($input_type_part instanceof TCapabilities
                && $container_type_part instanceof TTemplateParam
                && Capabilities::isPurityType($container_type_part->as)
            ) {
                return Capabilities::allowsAnyOf(
                    self::getPurityTemplateLowerBound($codebase, $container_type_part),
                    $input_type_part->capabilities,
                );
            }

            // a capability set is a subtype of every superset: pure fits anywhere, impure only in impure
            return $input_type_part instanceof TCapabilities
                && $container_type_part instanceof TCapabilities
                && Capabilities::allowsAnyOf($container_type_part->capabilities, $input_type_part->capabilities);
        }

        if ($input_type_part instanceof TMixed
            || ($input_type_part instanceof TTemplateParam
                && $input_type_part->as->isMixed()
                && !$input_type_part->extra_types)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_mixed = true;
            }

            return false;
        }

        // null is compared with the types a conditional type stands for below, like other types are
        if ($input_type_part instanceof TNull && !$container_type_part instanceof TConditional) {
            if ($container_type_part instanceof TNull) {
                return true;
            }

            if ($container_type_part instanceof TTemplateParam && $container_type_part->canBeNull()) {
                return true;
            }

            if ($container_type_part instanceof TTemplateValueOf
                && ($value_type = TValueOf::getValueType($container_type_part->as, $codebase))
                && ($value_type->isNullable() || $value_type->isMixed())
            ) {
                return true;
            }

            return false;
        }

        if ($container_type_part instanceof TNull && !$input_type_part instanceof TConditional) {
            return false;
        }

        if ($container_type_part instanceof TCallable
            && $input_type_part instanceof TObjectWithProperties
            && ($called_member = CallableTypeComparator::getCalledMember($codebase, $input_type_part)) !== null
        ) {
            return self::isContainedBy(
                $codebase,
                $called_member,
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result,
            );
        }

        if (($container_type_part instanceof TCallable
            && $input_type_part->isCallableType()
            )
            || ($container_type_part instanceof TClosure
                && $input_type_part instanceof TClosure)
        ) {
            return CallableTypeComparator::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $atomic_comparison_result,
            );
        }

        if ($container_type_part instanceof TClosure) {
            $callable = $input_type_part instanceof TCallableObject ? $input_type_part->callable : $input_type_part;

            if ($callable instanceof TCallable) {
                if (CallableTypeComparator::isContainedBy(
                    $codebase,
                    $callable,
                    $container_type_part,
                    $atomic_comparison_result,
                ) && $atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }

                return false;
            }

            // a closure of unknown signature (narrowed by an assertion) is any closure
            if ($input_type_part instanceof TNamedObject
                && !$input_type_part instanceof TClosure
                && strtolower($input_type_part->value) === 'closure'
            ) {
                return CallableTypeComparator::isContainedBy(
                    $codebase,
                    new TClosure(),
                    $container_type_part,
                    $atomic_comparison_result,
                );
            }

            // any object may be a closure, as it may be of any class
            if ($atomic_comparison_result
                && $input_type_part instanceof TObject
                && !$input_type_part instanceof TObjectWithProperties
            ) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($input_type_part instanceof TNamedObject &&
            $input_type_part->value === 'Closure' &&
            $container_type_part instanceof TCallable
        ) {
            return true;
        }

        if ($input_type_part instanceof TObject &&
            $container_type_part instanceof TCallable
        ) {
            return true;
        }

        // a string may name a function, which is never numeric
        if ($container_type_part instanceof TCallable
            && $input_type_part instanceof TString
            && !$input_type_part instanceof TLiteralString
            && !StringRefinement::isNumeric($input_type_part)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($input_type_part instanceof TCallableObject &&
            $container_type_part instanceof TObject &&
            !$container_type_part instanceof TObjectWithProperties
        ) {
            if ($container_type_part instanceof TCallableObject && $container_type_part->callable !== null) {
                // a callable object must also fit the signature of the callable object it is passed as
                return CallableTypeComparator::isContainedBy(
                    $codebase,
                    $input_type_part->callable ?? new TCallable(),
                    $container_type_part->callable,
                    $atomic_comparison_result,
                );
            }

            return true;
        }

        if ($container_type_part instanceof TObjectWithProperties
            && $container_type_part->is_stringable_object_only
        ) {
            return self::getToStringReturnTypes($codebase, $input_type_part) !== [];
        }

        if ($container_type_part instanceof TNamedObject
            && $container_type_part->value === 'Stringable'
            && $codebase->analysis_php_version_id >= 8_00_00
            && $input_type_part instanceof TObjectWithProperties
            && $input_type_part->is_stringable_object_only
        ) {
            return true;
        }

        if ($container_type_part instanceof TObjectWithProperties
            && $input_type_part instanceof TObjectWithProperties
        ) {
            return KeyedArrayComparator::isContainedByObjectWithProperties(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );
        }

        if ($container_type_part instanceof TKeyedArray && $input_type_part instanceof TKeyedArray) {
            return KeyedArrayComparator::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );
        }

        if ($container_type_part instanceof TObjectWithProperties
            && $input_type_part instanceof TObject
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }
            return false;
        }

        if (($input_type_part instanceof TArray
                || $input_type_part instanceof TKeyedArray
                || $input_type_part instanceof TClassStringMap)
            && ($container_type_part instanceof TArray
                || $container_type_part instanceof TKeyedArray
                || $container_type_part instanceof TClassStringMap)
        ) {
            return ArrayTypeComparator::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );
        }

        if ($container_type_part::class === TNamedObject::class
            && $input_type_part instanceof TEnumCase
            && $input_type_part->value === $container_type_part->value
        ) {
            return true;
        }

        if ($input_type_part::class === TNamedObject::class
            && $container_type_part instanceof TEnumCase
            && $input_type_part->value === $container_type_part->value
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        // an object with properties that is also an instance of a class is contained by that class, and by a callable
        // object if it is also one
        if ($input_type_part instanceof TObjectWithProperties
            && $input_type_part->extra_types
            && ($container_type_part instanceof TNamedObject || $container_type_part instanceof TCallableObject)
        ) {
            foreach ($input_type_part->extra_types as $extra_type) {
                if (($extra_type instanceof TNamedObject
                        || $extra_type instanceof TCallableObject
                        || $extra_type instanceof TTemplateParam)
                    && self::isContainedBy(
                        $codebase,
                        $extra_type,
                        $container_type_part,
                        $allow_interface_equality,
                        $allow_float_int_equality,
                        $atomic_comparison_result,
                    )
                ) {
                    return true;
                }
            }
        }

        if ($container_type_part instanceof TEnumCase
            && $input_type_part instanceof TEnumCase
        ) {
            return $container_type_part->value === $input_type_part->value
                && $container_type_part->case_name === $input_type_part->case_name;
        }

        if (($input_type_part instanceof TNamedObject
                || ($input_type_part instanceof TTemplateParam
                    && $input_type_part->as->hasObjectType())
                || $input_type_part instanceof TIterable)
            && ($container_type_part instanceof TNamedObject
                || ($container_type_part instanceof TTemplateParam
                    && $container_type_part->isObjectType())
                || $container_type_part instanceof TIterable)
            && ObjectComparator::isShallowlyContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
            )
        ) {
            $type_params_contained = self::areTypeParamsContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );

            if (!$type_params_contained
                || $container_type_part instanceof TGenericObject
                || $container_type_part instanceof TIterable
            ) {
                return $type_params_contained;
            }

            if ($atomic_comparison_result) {
                $atomic_comparison_result->to_string_cast = false;
            }

            return true;
        }

        if ($input_type_part::class === TObject::class
            && $container_type_part::class === TObject::class
        ) {
            return true;
        }

        if ($container_type_part instanceof TTemplateKeyOf) {
            if (!$input_type_part instanceof TTemplateKeyOf) {
                return false;
            }

            return UnionTypeComparator::isContainedBy(
                $codebase,
                $input_type_part->as,
                $container_type_part->as,
            );
        }

        if ($input_type_part instanceof TTemplateKeyOf) {
            $array_key_type = TKeyOf::getArrayKeyType($input_type_part->as);
            if ($array_key_type === null) {
                return false;
            }

            return self::isEveryContainedBy(
                $codebase,
                $array_key_type->getAtomicTypes(),
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result?->stopRecordingReasons(),
            );
        }

        // the properties of T are at most those of its bound: a T may be a subclass declaring more
        if ($input_type_part instanceof TTemplatePropertiesOf
            && !$container_type_part instanceof TTemplatePropertiesOf
        ) {
            return self::isEveryContainedBy(
                $codebase,
                self::getPropertiesOfBound($codebase, $input_type_part),
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result?->stopRecordingReasons(),
            );
        }

        // T[K] is one of the values of T, but only a T[K] is within T[K]
        if ($input_type_part instanceof TTemplateIndexedAccess
            && !$container_type_part instanceof TTemplateIndexedAccess
            && ($value_of = $input_type_part->getValueOf()) !== null
        ) {
            return self::isContainedBy(
                $codebase,
                $value_of,
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result,
            );
        }

        if ($container_type_part instanceof TTemplateValueOf) {
            if (!$input_type_part instanceof TTemplateValueOf) {
                return false;
            }

            return UnionTypeComparator::isContainedBy(
                $codebase,
                $input_type_part->as,
                $container_type_part->as,
            );
        }

        if ($input_type_part instanceof TTemplateValueOf) {
            $array_value_type = TValueOf::getValueType($input_type_part->as, $codebase);
            if ($array_value_type === null) {
                return false;
            }

            return self::isEveryContainedBy(
                $codebase,
                $array_value_type->getAtomicTypes(),
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result?->stopRecordingReasons(),
            );
        }

        if ($container_type_part instanceof TTemplateParam) {
            foreach ($container_type_part->as->getAtomicTypes() as $container_as_type_part) {
                if (self::isContainedBy(
                    $codebase,
                    $input_type_part,
                    $container_as_type_part,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                    $atomic_comparison_result?->stopRecordingReasons(),
                )) {
                    if ($allow_interface_equality) {
                        return true;
                    }
                }
            }

            return false;
        }

        if ($container_type_part instanceof TConditional) {
            // a match through a __toString() cast only counts if no alternative matches without one
            $matched_with_to_string_cast = false;
            $tried_to_string_cast = false;

            foreach (self::getBranchTypes($container_type_part) as $container_as_type_part) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->to_string_cast = null;
                }

                if (self::isContainedBy(
                    $codebase,
                    $input_type_part,
                    $container_as_type_part,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                    $atomic_comparison_result?->stopRecordingReasons(),
                )) {
                    if (!$atomic_comparison_result?->to_string_cast) {
                        return true;
                    }

                    $matched_with_to_string_cast = true;
                }

                $tried_to_string_cast = $tried_to_string_cast || $atomic_comparison_result?->to_string_cast;
            }

            if ($tried_to_string_cast && $atomic_comparison_result) {
                $atomic_comparison_result->to_string_cast = true;
            }

            return $matched_with_to_string_cast;
        }

        if ($input_type_part instanceof TTemplateParam) {
            return self::isAnyContainedBy(
                $codebase,
                [
                    ...array_values($input_type_part->extra_types),
                    ...array_values($input_type_part->as->getAtomicTypes()),
                ],
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result?->stopRecordingReasons(),
            );
        }

        if ($input_type_part instanceof TConditional) {
            return self::isAnyContainedBy(
                $codebase,
                self::getBranchTypes($input_type_part),
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result?->stopRecordingReasons(),
            );
        }

        if ($input_type_part instanceof TNamedObject
            && $input_type_part->value === 'static'
            && $container_type_part instanceof TNamedObject
            && strtolower($container_type_part->value) === 'self'
        ) {
            return true;
        }

        if ($container_type_part instanceof TIterable) {
            if ($input_type_part instanceof TArray
                || $input_type_part instanceof TKeyedArray
                || $input_type_part instanceof TClassStringMap
            ) {
                $input_values = null;

                if ($input_type_part instanceof TKeyedArray) {
                    // each value on its own, as for an array
                    if (ArrayTypeComparator::holdsAMixedNextToANullOrFalse($input_type_part)) {
                        $input_values = ArrayTypeComparator::getValues($input_type_part);
                    }

                    $input_type_part = $input_type_part->getGenericArrayType();
                } elseif ($input_type_part instanceof TClassStringMap) {
                    // the classes of the bound and their objects
                    $input_type_part = new TArray([
                        ClassStringMapBoundReplacer::getKeyType($input_type_part),
                        ClassStringMapBoundReplacer::getValueType($input_type_part),
                    ]);
                }

                $all_types_contain = true;
                $all_failures_coercible = true;
                $all_failures_from_scalar = true;
                $some_failure_from_mixed = false;

                foreach ($input_type_part->type_params as $i => $input_param) {
                    $container_param = $container_type_part->type_params[$i];

                    if ($i === 0
                        && $input_param->hasMixed()
                        && $container_param->hasString()
                        && $container_param->hasInt()
                    ) {
                        continue;
                    }

                    if ($input_param->isNever()) {
                        continue;
                    }

                    // a value that fails for good means the param is not coerced from a mixed in another value
                    $param_failures_from_mixed = null;

                    foreach ($i === 1 && $input_values !== null ? $input_values : [$input_param] as $input_part) {
                        $array_comparison_result = $atomic_comparison_result ? new TypeComparisonResult() : null;

                        if (!UnionTypeComparator::isContainedBy(
                            $codebase,
                            $input_part,
                            $container_param,
                            $input_part->ignore_nullable_issues,
                            $input_part->ignore_falsable_issues,
                            $array_comparison_result,
                            $allow_interface_equality,
                            $allow_float_int_equality,
                        )) {
                            $all_failures_coercible = $all_failures_coercible
                                && $array_comparison_result?->type_coerced === true;
                            $all_failures_from_scalar = $all_failures_from_scalar
                                && $array_comparison_result?->type_coerced_from_scalar === true;
                            $param_failures_from_mixed = $param_failures_from_mixed !== false
                                && $array_comparison_result?->type_coerced_from_mixed === true;
                            $all_types_contain = false;
                        } else {
                            if ($atomic_comparison_result && $array_comparison_result) {
                                $atomic_comparison_result->to_string_cast
                                    = $atomic_comparison_result->to_string_cast === true
                                        || $array_comparison_result->to_string_cast === true;
                            }
                        }

                        if ($atomic_comparison_result && $array_comparison_result) {
                            $atomic_comparison_result->addTypeVariableBounds($array_comparison_result);
                        }
                    }

                    $some_failure_from_mixed = $some_failure_from_mixed || $param_failures_from_mixed === true;
                }
                if ($atomic_comparison_result && !$all_types_contain) {
                    // A coercible parameter must not hide a hard mismatch in another parameter.
                    $atomic_comparison_result->type_coerced = $all_failures_coercible;
                    $atomic_comparison_result->type_coerced_from_scalar = $all_failures_from_scalar;
                    // Keep the mixed-parameter detail even when another parameter rules out coercion.
                    $atomic_comparison_result->type_coerced_from_mixed = $some_failure_from_mixed;
                    // the array may be meant for this iterable, whose failing params are not named
                    $atomic_comparison_result->mismatch_reasons = null;
                }
                return $all_types_contain;
            }

            if ($input_type_part->hasTraversableInterface($codebase)) {
                return true;
            }
        }

        if ($container_type_part instanceof TString || $container_type_part instanceof TScalar) {
            $to_string_types = self::getToStringReturnTypes($codebase, $input_type_part);

            if ($to_string_types !== []) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->to_string_cast = true;
                }

                if (!$container_type_part instanceof TString || $container_type_part::class === TString::class) {
                    return true;
                }

                $container_type = new Union([$container_type_part]);
                $type_coerced = false;

                foreach ($to_string_types as $to_string_type) {
                    $to_string_result = new TypeComparisonResult();

                    if (UnionTypeComparator::isContainedBy(
                        $codebase,
                        $to_string_type,
                        $container_type,
                        false,
                        false,
                        $to_string_result,
                    )) {
                        return true;
                    }

                    // the comparison of literals does not tell that one of them is expected where there are several
                    $type_coerced = $type_coerced
                        || $to_string_result->type_coerced
                        || UnionTypeComparator::isContainedBy($codebase, $container_type, $to_string_type);
                }

                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = $type_coerced;
                }

                return false;
            }
        }

        // an object `is_callable()` found callable, of a class or interface not declaring __invoke() itself
        if ($container_type_part instanceof TCallable
            && $input_type_part instanceof TNamedObject
            && $input_type_part->extra_types
            && CallableTypeComparator::getInvokeMember($codebase, $input_type_part) === null
        ) {
            foreach ($input_type_part->extra_types as $extra_type) {
                if ($extra_type instanceof TCallableObject) {
                    return CallableTypeComparator::isContainedBy(
                        $codebase,
                        $extra_type,
                        $container_type_part,
                        $atomic_comparison_result,
                    );
                }
            }
        }

        if ($container_type_part instanceof TCallable &&
            (
                $input_type_part instanceof TLiteralString
                || $input_type_part instanceof TArray
                || $input_type_part instanceof TKeyedArray
                || (
                    $input_type_part instanceof TNamedObject &&
                    CallableTypeComparator::getInvokeMember($codebase, $input_type_part) !== null
                )
            )
        ) {
            // an array may be meant for the callable, whose mismatch is not named
            return CallableTypeComparator::isNotExplicitlyCallableTypeCallable(
                $codebase,
                $input_type_part,
                $container_type_part,
                $atomic_comparison_result?->stopRecordingReasons(),
            );
        }

        // an object of a class is a callable object only through its __invoke(), like for a callable
        if ($container_type_part instanceof TCallableObject
            && $input_type_part instanceof TNamedObject
        ) {
            return self::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part->callable ?? new TCallable(),
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result,
            );
        }

        if ($container_type_part instanceof TObject
            && $input_type_part instanceof TNamedObject
        ) {
            if ($container_type_part instanceof TObjectWithProperties
                && $input_type_part->value !== 'stdClass'
            ) {
                return KeyedArrayComparator::isContainedByObjectWithProperties(
                    $codebase,
                    $input_type_part,
                    $container_type_part,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                    $allow_float_int_equality,
                );
            }

            return true;
        }

        if ($container_type_part instanceof TNamedObject
            && ($input_type_part instanceof TObject
                || ($input_type_part instanceof TNamedObject
                    && (($container_type_part->is_static && !$input_type_part->is_static)
                        || self::isChildOf($codebase, $container_type_part->value, $input_type_part->value))))
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        return $input_type_part->getKey() === $container_type_part->getKey();
    }

    /**
     * @param array<Atomic> $input_type_parts
     */
    private static function isEveryContainedBy(
        Codebase $codebase,
        array $input_type_parts,
        Atomic $container_type_part,
        bool $allow_interface_equality = false,
        bool $allow_float_int_equality = true,
        ?TypeComparisonResult $atomic_comparison_result = null,
    ): bool {
        foreach ($input_type_parts as $input_type_part) {
            if (!self::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result,
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<Atomic> $input_type_parts
     */
    private static function isAnyContainedBy(
        Codebase $codebase,
        array $input_type_parts,
        Atomic $container_type_part,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        foreach ($input_type_parts as $input_type_part) {
            if (self::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $allow_float_int_equality,
                $atomic_comparison_result,
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getBranchTypes(TConditional $conditional): array
    {
        return [
            ...array_values($conditional->if_type->getAtomicTypes()),
            ...array_values($conditional->else_type->getAtomicTypes()),
        ];
    }

    /**
     * Whether a class, an enum or an interface extends or implements $parent
     */
    public static function isChildOf(Codebase $codebase, string $child, string $parent): bool
    {
        // a class can exist without being scanned
        if (!$codebase->classOrInterfaceOrEnumExists($parent)
            || !$codebase->classlike_storage_provider->has($codebase->classlikes->getUnAliasedName($child))
        ) {
            return false;
        }

        if ($codebase->classExists($child) || $codebase->classlikes->enumExists($child)) {
            return $codebase->classExtendsOrImplements($child, $parent);
        }

        return $codebase->interfaceExists($child) && $codebase->interfaceExtends($child, $parent);
    }

    /**
     * What `__toString()` returns in each type of an object, an intersection or not, that has this method
     *
     * @return list<Union>
     */
    public static function getToStringReturnTypes(Codebase $codebase, Atomic $object): array
    {
        if (!$object instanceof TNamedObject
            && !$object instanceof TObjectWithProperties
            && !$object instanceof TCallableObject
            && !$object instanceof TTemplateParam
        ) {
            return [];
        }

        $return_types = [];

        foreach ([$object, ...array_values($object->extra_types)] as $part) {
            if ($part instanceof TObjectWithProperties) {
                if (isset($part->methods['__tostring'])) {
                    $return_types[] = Type::getString();
                }
            } elseif ($part instanceof TNamedObject) {
                $return_type = self::getToStringReturnTypeOfClass($codebase, $part);

                if ($return_type !== null) {
                    $return_types[] = $return_type;
                }
            } elseif ($part instanceof TTemplateParam) {
                $return_types = [...$return_types, ...self::getToStringReturnTypesOfBound($codebase, $part->as)];
            }
        }

        return $return_types;
    }

    /**
     * What `__toString()` returns if each type of the bound of a template has it: a type of an intersection for each
     * type of the bound
     *
     * @return list<Union>
     */
    private static function getToStringReturnTypesOfBound(Codebase $codebase, Union $bound): array
    {
        $bound_return_types = [null];

        foreach ($bound->getAtomicTypes() as $bound_part) {
            $combined_types = [];

            foreach (self::getToStringReturnTypes($codebase, $bound_part) as $return_type) {
                foreach ($bound_return_types as $bound_return_type) {
                    $combined_types[] = Type::combineUnionTypes($bound_return_type, $return_type, $codebase);
                }
            }

            $bound_return_types = $combined_types;
        }

        return $bound_return_types;
    }

    private static function getToStringReturnTypeOfClass(Codebase $codebase, TNamedObject $object): ?Union
    {
        if ($codebase->classOrInterfaceExists($object->value)) {
            $method_id = new MethodIdentifier($object->value, '__tostring');

            if ($codebase->methodExists($method_id)) {
                $self_class = $object->value;
                $return_type = $codebase->getMethodReturnType($method_id, $self_class);

                if ($return_type === null) {
                    return Type::getString();
                }

                return TypeExpander::expandUnion(
                    $codebase,
                    CallableTypeComparator::bindReceiverTemplates($codebase, $return_type, $object, $method_id),
                    $self_class,
                    $object,
                    $codebase->classlike_storage_provider->get(
                        $codebase->classlikes->getUnAliasedName($self_class ?? $object->value),
                    )->parent_class,
                );
            }

            if ($codebase->analysis_php_version_id >= 8_00_00
                && ($object->value === 'Stringable'
                    || self::isChildOf($codebase, $object->value, 'Stringable'))
            ) {
                return Type::getString();
            }
        }

        // PHP 5.6 doesn't support this natively, so this introduces a bug *just* when checking PHP 5.6 code
        return $object->value === 'ReflectionType' ? Type::getString() : null;
    }

    /**
     * @psalm-assert-if-true =TKeyedArray $array
     * @psalm-pure
     */
    public static function isLegacyTListLike(Atomic $array): bool
    {
        return $array instanceof TKeyedArray
            && $array->isGenericList()
            && $array->properties[0]->possibly_undefined;
    }

    /**
     * @psalm-assert-if-true =TKeyedArray $array
     * @psalm-pure
     */
    private static function isLegacyTNonEmptyListLike(Atomic $array): bool
    {
        return $array instanceof TKeyedArray
            && $array->is_list
            && $array->fallback_params
            && count($array->properties) === 1
            && !$array->properties[0]->possibly_undefined
            && $array->properties[0]->equals($array->fallback_params[1])
        ;
    }

    /**
     * The object half of an iterable is a Traversable, unless the other type is a class that cannot be one
     * or has template params of its own, which the generic comparison handles. Whether an iterable may be
     * that object is not a question of its purity.
     *
     * @psalm-capabilities read-props|write-props
     * @internal
     */
    public static function getTraversableHalf(
        Codebase $codebase,
        TIterable $iterable,
        TNamedObject $other,
        bool $keep_purity = true,
    ): ?TGenericObject {
        if ($other instanceof TGenericObject
            || $iterable->extra_types
            || (($codebase->classExists($other->value) || $codebase->classlikes->enumExists($other->value))
                && !$codebase->classImplements($other->value, 'Traversable')
                && ($codebase->classlike_storage_provider->get($other->value)->final
                    || $codebase->classlike_storage_provider->get($other->value)->is_enum))
        ) {
            return null;
        }

        // a generic class takes the key and the value of the iterable for the templates that stand for its own
        if ($codebase->classExists($other->value)) {
            $other_storage = $codebase->classlike_storage_provider->get($other->value);
            $extended_params = $other_storage->template_extended_params['Traversable'] ?? null;

            if ($other_storage->template_types !== null
                && $extended_params !== null
                && isset($extended_params['TKey'], $extended_params['TValue'])
                && isset($iterable->type_params[1])
            ) {
                $iterable_params = [
                    'TKey' => $iterable->type_params[0],
                    'TValue' => $iterable->type_params[1],
                ];
                $class_params = [];
                $found = [];

                foreach ($other_storage->template_types as $template_name => $bounds) {
                    $class_param = reset($bounds);

                    foreach ($iterable_params as $traversable_template => $iterable_param) {
                        $standing_for = $extended_params[$traversable_template];

                        if ($standing_for->isSingleAtomic()
                            && $standing_for->getSingleAtomic() instanceof TTemplateParam
                            && $standing_for->getSingleAtomic()->param_name === $template_name
                        ) {
                            $class_param = $iterable_param;
                            $found[$traversable_template] = true;
                        }
                    }

                    // only the purity template that stands for the one of Traversable is the iterable's
                    $purity_standing_for = $extended_params['TPurity'] ?? null;

                    if ($purity_standing_for !== null
                        && $purity_standing_for->isSingleAtomic()
                        && $purity_standing_for->getSingleAtomic() instanceof TTemplateParam
                        && $purity_standing_for->getSingleAtomic()->param_name === $template_name
                    ) {
                        $class_param = $iterable->purity;
                    }

                    $class_params[] = $class_param;
                }

                if ($class_params !== [] && count($found) === 2) {
                    return new TGenericObject($other->value, $class_params);
                }
            }
        }

        // the purity of the iterable is the last template of Traversable
        return new TGenericObject(
            'Traversable',
            $keep_purity ? [...$iterable->type_params, $iterable->purity] : $iterable->type_params,
        );
    }

    /**
     * Does the input param atomic type match the given param atomic type
     */
    public static function canBeIdentical(
        Codebase $codebase,
        Atomic $type1_part,
        Atomic $type2_part,
        bool $allow_interface_equality = true,
    ): bool {
        if ($type1_part instanceof TTypeVariable || $type2_part instanceof TTypeVariable) {
            // A type variable can be identical to anything; its constraints
            // are reconciled at the end of the surrounding function-like.
            return true;
        }

        // the name of a function is never numeric
        if (($type1_part instanceof TCallableString
                && $type2_part instanceof TString
                && (StringRefinement::getImplied($type2_part) & StringRefinement::NUMERIC) !== 0)
            || ($type2_part instanceof TCallableString
                && $type1_part instanceof TString
                && (StringRefinement::getImplied($type1_part) & StringRefinement::NUMERIC) !== 0)
        ) {
            return false;
        }

        // an interface or a class that isn't final can have a child or an implementation with __invoke(), or with the
        // properties of an object shape, and two arrays that can be empty can both be []
        if ($allow_interface_equality
            && (self::mayBeTheSameCallableObject($codebase, $type1_part, $type2_part)
                || self::mayBeTheSameCallableObject($codebase, $type2_part, $type1_part)
                || self::mayBeTheSameShapedObject($codebase, $type1_part, $type2_part)
                || self::mayBeTheSameShapedObject($codebase, $type2_part, $type1_part)
                || (self::canBeTheEmptyArray($type1_part) && self::canBeTheEmptyArray($type2_part)))
        ) {
            return true;
        }

        if ($type1_part instanceof TIterable && $type2_part instanceof TNamedObject) {
            $type1_part = self::getTraversableHalf($codebase, $type1_part, $type2_part, false) ?? $type1_part;
        } elseif ($type2_part instanceof TIterable && $type1_part instanceof TNamedObject) {
            $type2_part = self::getTraversableHalf($codebase, $type2_part, $type1_part, false) ?? $type2_part;
        }

        if ((self::isLegacyTListLike($type1_part)
                && self::isLegacyTNonEmptyListLike($type2_part))
            || (self::isLegacyTListLike($type2_part)
                && self::isLegacyTNonEmptyListLike($type1_part))
        ) {
            assert($type1_part->fallback_params !== null);
            assert($type2_part->fallback_params !== null);
            return UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                $type1_part->fallback_params[1],
                $type2_part->fallback_params[1],
            );
        }

        if ($type1_part instanceof TArray
            && $type2_part instanceof TArray
            && ($type1_part instanceof TNonEmptyArray || $type2_part instanceof TNonEmptyArray)
        ) {
            return UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                $type1_part->type_params[0],
                $type2_part->type_params[0],
            )
            && UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                $type1_part->type_params[1],
                $type2_part->type_params[1],
            );
        }

        // arrays of the same keys can be identical when every pair of their items can, as list{int|string} and
        // list{string|bool}: neither contains the other
        if ($type1_part instanceof TKeyedArray
            && $type2_part instanceof TKeyedArray
            && $type1_part->fallback_params === null
            && $type2_part->fallback_params === null
            && count($type1_part->properties) === count($type2_part->properties)
            && array_diff_key($type1_part->properties, $type2_part->properties) === []
        ) {
            $only_defined_items = true;

            foreach ($type1_part->properties as $key => $property_1) {
                $property_2 = $type2_part->properties[$key];

                if ($property_1->possibly_undefined || $property_2->possibly_undefined) {
                    $only_defined_items = false;
                    break;
                }

                if (!UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $property_1, $property_2)) {
                    return false;
                }
            }

            if ($only_defined_items) {
                return true;
            }
        }

        // Equality is a fact about PHP values, not a policy controlled by the config.
        // The strict policy emits InvalidStringClass at the comparison site instead.
        if ($type1_part instanceof TLiteralClassString && $type2_part::class === TLiteralString::class) {
            return $type1_part->value === $type2_part->value;
        }

        if ($type2_part instanceof TLiteralClassString && $type1_part::class === TLiteralString::class) {
            return $type1_part->value === $type2_part->value;
        }

        if (($type1_part instanceof TClassString || $type1_part instanceof TDependentGetClass)
            && $type2_part::class === TLiteralString::class
        ) {
            return ClassLikeStringComparator::canLiteralNameBeClassString(
                $codebase,
                $type2_part,
                $type1_part,
                $allow_interface_equality,
            );
        }

        if (($type2_part instanceof TClassString || $type2_part instanceof TDependentGetClass)
            && $type1_part::class === TLiteralString::class
        ) {
            return ClassLikeStringComparator::canLiteralNameBeClassString(
                $codebase,
                $type1_part,
                $type2_part,
                $allow_interface_equality,
            );
        }

        if (self::canTemplateBeIdentical($codebase, $type1_part, $type2_part, $allow_interface_equality)
            || self::canTemplateBeIdentical($codebase, $type2_part, $type1_part, $allow_interface_equality)
        ) {
            return true;
        }

        // an array whose keys could be 0 and 1 and whose values could be strings can be a callable array
        foreach ([[$type1_part, $type2_part], [$type2_part, $type1_part]] as [$array_part, $callable_part]) {
            if ($array_part instanceof TArray
                && $callable_part instanceof TCallable
                && ($array_part->type_params[1]->hasString() || $array_part->type_params[1]->hasMixed())
                && CallableTypeComparator::canKeysBeCallableArrayKeys($array_part)
            ) {
                return true;
            }
        }

        $first_comparison_result = new TypeComparisonResult();
        $second_comparison_result = new TypeComparisonResult();

        if ((self::isContainedBy(
            $codebase,
            $type1_part,
            $type2_part,
            $allow_interface_equality,
            false,
            $first_comparison_result,
        )
            && !$first_comparison_result->to_string_cast
        ) || (self::isContainedBy(
            $codebase,
            $type2_part,
            $type1_part,
            $allow_interface_equality,
            false,
            $second_comparison_result,
        )
            && !$second_comparison_result->to_string_cast
        ) || ($first_comparison_result->type_coerced
            && $second_comparison_result->type_coerced
        ) || self::canShapeBeIdenticalToArray($codebase, $type1_part, $type2_part, $allow_interface_equality)) {
            return true;
        }

        return self::canPartsBeIdentical($codebase, $type1_part, $type2_part, $allow_interface_equality);
    }

    /**
     * Objects of one generic class can be the same object when every pair of their type arguments can stand for the
     * same type, as Box<TFirst> and Box<TSecond>, and a template is among them
     */
    private static function canTypeArgumentsBeIdentical(
        Codebase $codebase,
        Atomic $type1_part,
        Atomic $type2_part,
        bool $allow_interface_equality,
    ): bool {
        if (!$type1_part instanceof TGenericObject
            || !$type2_part instanceof TGenericObject
            || strtolower($type1_part->value) !== strtolower($type2_part->value)
            || count($type1_part->type_params) !== count($type2_part->type_params)
        ) {
            return false;
        }

        $has_template = false;
        // a template that is an argument stands for one type: what it is compared with in each invariant position (a
        // covariant or contravariant one may hold a subtype or a supertype of it). Only a bare template is tracked, not
        // one in a union (`T|null`)
        $types_of_templates = [];
        $class_storage = $codebase->classlike_storage_provider->has($type1_part->value)
            ? $codebase->classlike_storage_provider->get($type1_part->value)
            : null;

        foreach ($type1_part->type_params as $i => $param) {
            $other_param = $type2_part->type_params[$i];
            $has_template = $has_template
                || $param->getTemplateTypes() !== []
                || $other_param->getTemplateTypes() !== [];

            if (!UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $param, $other_param)) {
                return false;
            }

            if ($class_storage !== null && $class_storage->getTemplateVariance($i) !== TemplateVariance::Invariant) {
                continue;
            }

            foreach ([[$param, $other_param], [$other_param, $param]] as [$template, $type]) {
                $template = $template->isSingleAtomic() ? $template->getSingleAtomic() : null;

                if ($template instanceof TTemplateParam) {
                    $types_of_templates[$template->param_name . ':' . $template->defining_class][] = $type;
                }
            }
        }

        foreach ($types_of_templates as $types) {
            foreach ($types as $i => $type) {
                foreach (array_slice($types, $i + 1) as $other_type) {
                    if (!UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $type, $other_type)) {
                        return false;
                    }
                }
            }
        }

        // the object is all the types it is intersected with
        foreach ($type1_part->extra_types as $extra_type) {
            foreach ($type2_part->extra_types as $other_extra_type) {
                if (!self::canBeIdentical($codebase, $extra_type, $other_extra_type, $allow_interface_equality)) {
                    return false;
                }
            }
        }

        // arguments without templates are narrowed by an assertion, not taken for the same type
        return $has_template;
    }

    /**
     * Whether $template is a template that can stand for the type of $other
     */
    private static function canTemplateBeIdentical(
        Codebase $codebase,
        Atomic $template,
        Atomic $other,
        bool $allow_interface_equality,
    ): bool {
        if ($template instanceof TTemplateParamClass && $other instanceof TTemplateParamClass) {
            $template = $template->getTemplateParam();
            $other = $other->getTemplateParam();
        } elseif ($template instanceof TTemplateParamClass
            && ($other instanceof TClassString || $other instanceof TLiteralClassString)
        ) {
            $bound_class_strings = ClassLikeStringComparator::expandUnionBound($template);

            if ($bound_class_strings !== []) {
                return UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    new Union($bound_class_strings),
                    new Union([$other]),
                    $allow_interface_equality,
                );
            }
        }

        if (!$template instanceof TTemplateParam) {
            return false;
        }

        if ($other instanceof TTemplateParam) {
            return self::canTemplatesBeIdentical($codebase, $template, $other, $allow_interface_equality);
        }

        // null is not contained by a template without a bound, but can be its value
        if ($template->as->isMixed()) {
            return $other instanceof TNull;
        }

        // a value of a template is a value of its bound: `T of numeric` can be a numeric string, and `T of key-of<U>`
        // a key of U's bound
        return UnionTypeComparator::canExpressionTypesBeIdentical(
            $codebase,
            $template->as,
            new Union([$other]),
            $allow_interface_equality,
        );
    }

    /**
     * Whether two templates can stand for the same type: their bounds and the types they are intersected with all have
     * something in common
     */
    private static function canTemplatesBeIdentical(
        Codebase $codebase,
        TTemplateParam $template1,
        TTemplateParam $template2,
        bool $allow_interface_equality,
    ): bool {
        $to_union = static fn(Atomic $type): Union => new Union([$type]);
        $template2_types = [$template2->as, ...array_map($to_union, array_values($template2->extra_types))];

        foreach ([$template1->as, ...array_map($to_union, array_values($template1->extra_types))] as $type1) {
            foreach ($template2_types as $type2) {
                if (!UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $type1,
                    $type2,
                    $allow_interface_equality,
                )) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether two types neither of which contains the other can be identical through their parts, or as a subclass
     * and its generic parent
     */
    private static function canPartsBeIdentical(
        Codebase $codebase,
        Atomic $type1_part,
        Atomic $type2_part,
        bool $allow_interface_equality,
    ): bool {
        $object1 = self::withoutPossibleMethods($codebase, $type1_part, $type2_part);
        $object2 = self::withoutPossibleMethods($codebase, $type2_part, $type1_part);

        if ($object1 !== $type1_part || $object2 !== $type2_part) {
            return self::canBeIdentical($codebase, $object1, $object2, $allow_interface_equality);
        }

        // e.g. callable and string can both be a callable-string
        $type1_parts = AtomicParts::split($type1_part, $type2_part, $codebase);
        $type2_parts = $type1_parts === null ? AtomicParts::split($type2_part, $type1_part, $codebase) : null;

        if ($type1_parts === null && $type2_parts === null) {
            // an object of a subclass can be an object of its generic parent when the type arguments it gives the
            // parent may be the parent's (`Kid&static` for `Par<'b'>`, where `Kid` gives its own template to `Par`)
            return self::canTypeArgumentsBeIdentical($codebase, $type1_part, $type2_part, $allow_interface_equality)
                || self::canSubclassBeOfGenericParent($codebase, $type1_part, $type2_part)
                || self::canSubclassBeOfGenericParent($codebase, $type2_part, $type1_part)
                || ($allow_interface_equality
                    && self::canUnrelatedObjectsShareAChild($codebase, $type1_part, $type2_part));
        }

        foreach ($type1_parts ?? [$type1_part] as $type1_part_part) {
            foreach ($type2_parts ?? [$type2_part] as $type2_part_part) {
                if (self::canBeIdentical($codebase, $type1_part_part, $type2_part_part, $allow_interface_equality)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether an object of the class of $subclass can be the generic $parent: the type arguments it gives the parent
     * can each be those of $parent
     */
    private static function canSubclassBeOfGenericParent(Codebase $codebase, Atomic $subclass, Atomic $parent): bool
    {
        if (!$subclass instanceof TNamedObject
            || !$parent instanceof TGenericObject
            || strtolower($subclass->value) === strtolower($parent->value)
            || !$codebase->classOrInterfaceExists($subclass->value)
            || !$codebase->classOrInterfaceExists($parent->value)
            || !$codebase->classExtendsOrImplements($subclass->value, $parent->value)
        ) {
            return false;
        }

        $mapped_type_params = TemplateStandinTypeReplacer::getMappedGenericTypeParams(
            $codebase,
            $subclass,
            $parent,
        );

        foreach ($parent->type_params as $offset => $parent_type_param) {
            if (isset($mapped_type_params[$offset])
                && !UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $mapped_type_params[$offset],
                    $parent_type_param,
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a class could be of every part of two intersections: the parts that no object is of both are unrelated
     * types that can share a child
     */
    public static function mayShareAChild(Codebase $codebase, TNamedObject $first, TNamedObject $second): bool
    {
        $second_parts = [$second->setIntersectionTypes([]), ...array_values($second->extra_types)];

        foreach ([$first->setIntersectionTypes([]), ...array_values($first->extra_types)] as $first_part) {
            foreach ($second_parts as $second_part) {
                if ($first_part instanceof TNamedObject
                    && $second_part instanceof TNamedObject
                    && !self::canBeIdentical($codebase, $first_part, $second_part, false)
                    && (!AssertionReconciler::canBeIntersected($codebase, $first_part, $second_part)
                        || self::isClosedToTheClass($codebase, $first_part, $second_part)
                        || self::isClosedToTheClass($codebase, $second_part, $first_part)
                        || !self::canUnrelatedObjectsShareAChild($codebase, $first_part, $second_part))
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether PHP keeps $interface for its own classes and their children, and $class is not one of them
     */
    private static function isClosedToTheClass(Codebase $codebase, TNamedObject $interface, TNamedObject $class): bool
    {
        if (!$codebase->interfaceExists($interface->value) || !$codebase->classExists($class->value)) {
            return false;
        }

        foreach (['DateTimeInterface', 'Throwable'] as $closed_interface) {
            if ((strtolower($interface->value) === strtolower($closed_interface)
                    || $codebase->interfaceExtends($interface->value, $closed_interface))
                && !$codebase->classImplements($class->value, $closed_interface)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a class could be both of two types neither of which extends the other, as `Producer<int>` and
     * `Consumer<string>`: one of them is an interface, the other one is not final, and the type arguments they give the
     * generic interfaces they both extend can be the same
     */
    private static function canUnrelatedObjectsShareAChild(Codebase $codebase, Atomic $first, Atomic $second): bool
    {
        if (!$first instanceof TNamedObject
            || !$second instanceof TNamedObject
            || $first->extra_types !== []
            || $second->extra_types !== []
        ) {
            return false;
        }

        $storage_provider = $codebase->classlike_storage_provider;

        if (!$storage_provider->has($first->value) || !$storage_provider->has($second->value)) {
            return false;
        }

        $first_storage = $storage_provider->get($first->value);
        $second_storage = $storage_provider->get($second->value);
        $first_ancestors = $first_storage->template_extended_params ?? [];
        $second_ancestors = $second_storage->template_extended_params ?? [];

        if ($first_storage === $second_storage
            || (!$first_storage->is_interface && !$second_storage->is_interface)
            || $first_storage->final
            || $second_storage->final
            || isset($first_ancestors[$second_storage->name])
            || isset($second_ancestors[$first_storage->name])
        ) {
            return false;
        }

        foreach (array_intersect_key($first_ancestors, $second_ancestors) as $ancestor => $_) {
            $ancestor = new TNamedObject($ancestor);
            $first_arguments = TemplateStandinTypeReplacer::getMappedGenericTypeParams($codebase, $first, $ancestor);
            $second_arguments = TemplateStandinTypeReplacer::getMappedGenericTypeParams($codebase, $second, $ancestor);

            foreach ($first_arguments as $offset => $argument) {
                if (isset($second_arguments[$offset])
                    && !UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        $argument,
                        $second_arguments[$offset],
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether a $callable (`callable`, `callable-object`) may be an $object: a child of its class, or an implementation
     * of its interface, may declare __invoke(), as may an object of a shape
     *
     * @psalm-assert-if-true TNamedObject|TObjectWithProperties $object
     * @psalm-capabilities read-props
     */
    public static function mayBeTheSameCallableObject(Codebase $codebase, Atomic $callable, Atomic $object): bool
    {
        return ($callable instanceof TCallableObject || $callable::class === TCallable::class)
            && ($object instanceof TObjectWithProperties
                || ($object instanceof TNamedObject
                    && $codebase->classlike_storage_provider->has($object->value)
                    && !$codebase->classlike_storage_provider->get($object->value)->final));
    }

    /**
     * Whether an object of a shape may be an $object: a child of its class may declare the properties, and a final
     * class may have them through __get()
     */
    private static function mayBeTheSameShapedObject(Codebase $codebase, Atomic $shape, Atomic $object): bool
    {
        return $shape instanceof TObjectWithProperties
            && $object instanceof TNamedObject
            && $codebase->classlike_storage_provider->has($object->value)
            && (!$codebase->classlike_storage_provider->get($object->value)->final
                || AssertionReconciler::getShapedObject($codebase, $shape, $object) !== null);
    }

    /**
     * The object without the methods `method_exists()` found (`A&object{foo()}`) if $other, or a child of it, may
     * have them
     */
    private static function withoutPossibleMethods(Codebase $codebase, Atomic $object, Atomic $other): Atomic
    {
        return $object instanceof TNamedObject
            && ($methods = AssertionReconciler::getCheckedMethods($object)) !== null
            && AssertionReconciler::getShapedObject($codebase, $methods, $other) !== null
                ? AssertionReconciler::withoutCheckedMethods($object)
                : $object;
    }

    /**
     * @psalm-mutation-free
     */
    public static function canBeTheEmptyArray(Atomic $type): bool
    {
        return $type::class === TArray::class
            || ($type instanceof TKeyedArray && !$type->isNonEmpty());
    }

    /**
     * Whether some array could have the shape of both: each key that one of them requires is allowed by the other
     * (as a key it declares, or by its fallback), and the values of such a key can be identical.
     */
    private static function canKeyedArraysBeIdentical(Codebase $codebase, TKeyedArray $first, TKeyedArray $second): bool
    {
        return self::keyedArrayRequirementsFit($codebase, $first, $second)
            && self::keyedArrayRequirementsFit($codebase, $second, $first)
            && self::listCanHaveTheRequiredKeysOf($codebase, $first, $second)
            && self::listCanHaveTheRequiredKeysOf($codebase, $second, $first);
    }

    /**
     * A list has every key below the highest it has, so it can only be identical to a shape that allows all the
     * keys below the highest int key the shape requires (`array{0: int, 2: int}` is not a list).
     *
     * @param bool $for_coercion whether the items the list declares are already compared, and the type of its other
     *                           items may also be coerced to the one the shape declares
     */
    public static function listCanHaveTheRequiredKeysOf(
        Codebase $codebase,
        TKeyedArray $list,
        TKeyedArray $other,
        bool $for_coercion = false,
    ): bool {
        if (!$list->is_list) {
            return true;
        }

        $highest_required_key = null;

        foreach ($other->properties as $key => $property) {
            if (!$property->possibly_undefined && is_int($key) && ($highest_required_key ?? $key) <= $key) {
                $highest_required_key = $key;
            }
        }

        // far-fetched keys are not worth checking one by one
        for ($key = 0; $key < min($highest_required_key ?? 0, 256); $key++) {
            // the list has the item, and so must the other one: of a type both can have
            $list_item = $list->properties[$key] ?? $list->fallback_params[1] ?? null;

            if (isset($other->properties[$key])) {
                $other_item = $other->properties[$key];
            } elseif ($other->fallback_params !== null
                && UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    new Union([new TLiteralInt($key)]),
                    $other->fallback_params[0],
                )
            ) {
                $other_item = $other->fallback_params[1];
            } else {
                return false;
            }

            if ($list_item !== null
                && !($for_coercion && isset($list->properties[$key]))
                && !UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $list_item, $other_item)
                && !($for_coercion && self::canBeCoerced($codebase, $list_item, $other_item))
            ) {
                return false;
            }
        }

        return true;
    }

    private static function canBeCoerced(Codebase $codebase, Union $input, Union $container): bool
    {
        $comparison_result = new TypeComparisonResult();

        return UnionTypeComparator::isContainedBy(
            $codebase,
            $input,
            $container,
            union_comparison_result: $comparison_result,
        )
            || $comparison_result->type_coerced === true;
    }

    private static function canShapeBeIdenticalToArray(
        Codebase $codebase,
        Atomic $first,
        Atomic $second,
        bool $allow_empty,
    ): bool {
        if ($first instanceof TKeyedArray && $second instanceof TKeyedArray) {
            return self::canKeyedArraysBeIdentical($codebase, $first, $second);
        }

        if ($first instanceof TKeyedArray && $second instanceof TArray) {
            return self::canKeyedArrayBeIdenticalToArray($codebase, $first, $second, $allow_empty);
        }

        return $second instanceof TKeyedArray
            && $first instanceof TArray
            && self::canKeyedArrayBeIdenticalToArray($codebase, $second, $first, $allow_empty);
    }

    /**
     * Whether some array of the shape could be one of the generic array: each key the shape requires can be a key of
     * the array, with a value both can have, and when the empty array is not what they share (one of them is not
     * empty, or `$allow_empty` is false), some item of the shape is an item of the array. A shape of disjoint shapes
     * is identical to the array when one of them is.
     */
    private static function canKeyedArrayBeIdenticalToArray(
        Codebase $codebase,
        TKeyedArray $shape,
        TArray $array,
        bool $allow_empty,
    ): bool {
        if ($shape->disjoint_shapes !== null || $shape->disjoint_shapes_beside_empty !== null) {
            foreach ($shape->getDisjointMembers() as $member) {
                if ($member instanceof TKeyedArray
                    ? self::canKeyedArrayBeIdenticalToArray($codebase, $member, $array, $allow_empty)
                    : $allow_empty && !$array instanceof TNonEmptyArray
                ) {
                    return true;
                }
            }

            return false;
        }

        if ($array->isEmptyArray()) {
            return $allow_empty && !$shape->isNonEmpty();
        }

        $has_required_key = false;

        foreach ($shape->properties as $key => $property) {
            if ($property->possibly_undefined) {
                continue;
            }

            $has_required_key = true;

            if (!self::canItemBeIn($codebase, $key, $property, $array->type_params)) {
                return false;
            }
        }

        if ($has_required_key
            || ($allow_empty && !$array instanceof TNonEmptyArray && !$shape->isNonEmpty())
        ) {
            return true;
        }

        // every array that has an item has the first one of a list
        $items = $shape->is_list
            ? [0 => $shape->properties[0] ?? ($shape->fallback_params[1] ?? null)]
            : $shape->properties;

        foreach ($items as $key => $property) {
            if ($property !== null && self::canItemBeIn($codebase, $key, $property, $array->type_params)) {
                return true;
            }
        }

        if ($shape->is_list || $shape->fallback_params === null) {
            return false;
        }

        // the rest of the shape has the keys it does not declare
        $undeclared_key_types = array_filter(
            $array->type_params[0]->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !($atomic instanceof TLiteralInt || $atomic instanceof TLiteralString)
                || !isset($shape->properties[$atomic->value]),
        );

        return $undeclared_key_types !== []
            && UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                $shape->fallback_params[0],
                new Union($undeclared_key_types),
            )
            && UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                $shape->fallback_params[1],
                $array->type_params[1],
            );
    }

    /**
     * Whether an array of these keys and values can have the item of a shape
     *
     * @param array{Union, Union} $type_params
     */
    private static function canItemBeIn(Codebase $codebase, int|string $key, Union $value, array $type_params): bool
    {
        $key_type = new Union([is_int($key) ? new TLiteralInt($key) : Type::getAtomicStringFromLiteral($key)]);

        return UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $key_type, $type_params[0])
            && UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $value, $type_params[1]);
    }

    private static function keyedArrayRequirementsFit(
        Codebase $codebase,
        TKeyedArray $required,
        TKeyedArray $other,
    ): bool {
        foreach ($required->properties as $key => $property) {
            if ($property->possibly_undefined) {
                continue;
            }

            if (isset($other->properties[$key])) {
                if (!UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $property,
                    $other->properties[$key],
                )) {
                    return false;
                }

                continue;
            }

            if ($other->fallback_params === null
                || !self::canItemBeIn($codebase, $key, $property, $other->fallback_params)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a template is within another whatever they stand for: it is the same one, no less narrowed, or its upper
     * bound is within the other (`B of A` is within `A`)
     */
    private static function isTemplateWithinTemplate(
        Codebase $codebase,
        TTemplateParam $input,
        TTemplateParam $container,
    ): bool {
        if ($input->param_name === $container->param_name && $input->defining_class === $container->defining_class) {
            return array_diff_key($container->extra_types, $input->extra_types) === []
                && ($container->as->isMixed()
                    || $container->as->getId() === $input->as->getId()
                    || LowerBoundProof::isContainedBy($codebase, $input->as, $container->as));
        }

        return !$input->as->isMixed()
            && LowerBoundProof::isContainedBy($codebase, $input->as, new Union([$container]));
    }

    /**
     * Whether every value of the input is a value of the template, whatever type the template stands for: the input
     * is within the lower bound of the template (`@template T super Cat`), within what the template is narrowed to
     * (`T as string`), and within the types it is intersected with
     */
    private static function isContainedByLowerBound(
        Codebase $codebase,
        Atomic $input_type_part,
        TTemplateParam $template,
    ): bool {
        $lower_bound = $template->super
            ?? $codebase->type_template_lower_bounds->get($template->defining_class, $template->param_name);

        if ($lower_bound === null) {
            return false;
        }

        $input_type = new Union([$input_type_part]);

        if (!LowerBoundProof::isContainedBy($codebase, $input_type, $lower_bound)
            || (!$template->as->isMixed() && !LowerBoundProof::isContainedBy($codebase, $input_type, $template->as))
        ) {
            return false;
        }

        foreach ($template->extra_types as $extra_type) {
            if (!self::isContainedBy($codebase, $input_type_part, $extra_type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a class-string input is within the class-string of a template via its lower bound
     * (`class-string<Cat>` fits `class-string<T>` when `@template T super Cat`)
     */
    private static function isClassStringContainedByLowerBound(
        Codebase $codebase,
        Atomic $input_type_part,
        TTemplateParamClass $container_type_part,
    ): bool {
        if ($codebase->type_template_lower_bounds->get(
            $container_type_part->defining_class,
            $container_type_part->param_name,
        ) === null) {
            return false;
        }

        $template = $container_type_part->getTemplateParam();

        if ($input_type_part instanceof TLiteralClassString) {
            if (($container_type_part->is_interface && !$codebase->classlikes->interfaceExists($input_type_part->value))
                || ($container_type_part->is_enum && !$codebase->classlikes->enumExists($input_type_part->value))
            ) {
                return false;
            }

            return self::isContainedByLowerBound($codebase, new TNamedObject($input_type_part->value), $template);
        }

        if ($input_type_part instanceof TDependentGetClass) {
            if ($container_type_part->is_interface || $container_type_part->is_enum) {
                return false;
            }

            return array_all(
                $input_type_part->as_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => self::isContainedByLowerBound($codebase, $atomic, $template),
            );
        }

        if ($input_type_part instanceof TClassString) {
            if (($container_type_part->is_interface && !$input_type_part->is_interface)
                || ($container_type_part->is_enum && !$input_type_part->is_enum)
            ) {
                return false;
            }

            if ($input_type_part instanceof TTemplateParamClass) {
                $input_object = $input_type_part->getTemplateParam();
            } elseif ($input_type_part instanceof TUnknownClassString) {
                $input_object = $input_type_part->as_unknown_type ?? new TObject();
            } else {
                $input_object = $input_type_part->as_type ?? new TObject();
            }

            return self::isContainedByLowerBound($codebase, $input_object, $template);
        }

        return false;
    }

    /**
     * The capabilities every value of a purity template has: its lower bound
     * (`@psalm-purity-template write-props <= C`), which only a class purity template can declare.
     *
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    private static function getPurityTemplateLowerBound(Codebase $codebase, TTemplateParam $template): int
    {
        if (!$codebase->classlike_storage_provider->has($template->defining_class)) {
            return Capabilities::NONE;
        }

        return $codebase->classlike_storage_provider->get($template->defining_class)
            ->template_lower_bounds[$template->param_name] ?? Capabilities::NONE;
    }

    /**
     * A member of an intersection such as `T&array{id: int}`: the other members can have other keys
     *
     * @psalm-pure
     */
    private static function getUnsealedShape(Union $type): Union
    {
        $shape = $type->isSingleAtomic() ? $type->getSingleAtomic() : null;

        if (!$shape instanceof TKeyedArray || $shape->fallback_params !== null || $shape->is_list) {
            return $type;
        }

        return new Union([
            TKeyedArray::make(
                $shape->properties,
                $shape->class_strings,
                [Type::getArrayKey(), Type::getMixed()],
                false,
                $shape->from_docblock,
            ),
        ]);
    }

    /**
     * Each generic part of the container, an intersection or not, holds the type params of a part of the input
     *
     * @param TNamedObject|TTemplateParam|TIterable $input_type_part
     * @param TNamedObject|TTemplateParam|TIterable $container_type_part
     */
    private static function areTypeParamsContainedBy(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        if (!$container_type_part->extra_types) {
            $container_is_generic = $container_type_part instanceof TGenericObject
                || $container_type_part instanceof TIterable;

            if (!$container_is_generic) {
                return true;
            }

            if (!$input_type_part->extra_types) {
                return GenericTypeComparator::isContainedBy(
                    $codebase,
                    $input_type_part,
                    $container_type_part,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                    $allow_float_int_equality,
                );
            }
        }

        $input_type_parts = [
            $input_type_part->setIntersectionTypes([]),
            ...array_values($input_type_part->extra_types),
        ];

        $container_type_parts = [
            $container_type_part->setIntersectionTypes([]),
            ...array_values($container_type_part->extra_types),
        ];

        $failed_result = null;
        $casts_to_string = false;

        foreach ($container_type_parts as $container_part) {
            if (!$container_part instanceof TGenericObject && !$container_part instanceof TIterable) {
                continue;
            }

            $part_failed_result = null;
            $matching_offset = null;
            $matching_result = null;

            foreach ($input_type_parts as $i => $input_part) {
                $part_comparison_result = new TypeComparisonResult();

                if ($input_part instanceof TTemplateParam) {
                    // a template whose bound holds the params proves the part, but its failure doesn't count
                    if (UnionTypeComparator::isContainedBy(
                        $codebase,
                        $input_part->as,
                        new Union([$container_part]),
                        false,
                        false,
                        $part_comparison_result,
                        $allow_interface_equality,
                    )) {
                        if (!$part_comparison_result->to_string_cast) {
                            $matching_offset = $i;
                            $matching_result = $part_comparison_result;

                            break;
                        }

                        $matching_offset ??= $i;
                        $matching_result ??= $part_comparison_result;
                    }

                    continue;
                }

                if ((!$input_part instanceof TNamedObject && !$input_part instanceof TIterable)
                    || !ObjectComparator::isShallowlyContainedBy(
                        $codebase,
                        $input_part,
                        $container_part,
                        false,
                        null,
                    )
                ) {
                    continue;
                }

                // the input is each of its parts: one holding the params is enough
                if (GenericTypeComparator::isContainedBy(
                    $codebase,
                    $input_part,
                    $container_part,
                    $allow_interface_equality,
                    $part_comparison_result,
                    $allow_float_int_equality,
                )) {
                    // a part that fits without a __toString() cast is preferred, whatever their order
                    if (!$part_comparison_result->to_string_cast) {
                        $matching_offset = $i;
                        $matching_result = $part_comparison_result;

                        break;
                    }

                    $matching_offset ??= $i;
                    $matching_result ??= $part_comparison_result;

                    continue;
                }

                $part_failed_result ??= new TypeComparisonResult();
                $part_failed_result->mergeFailedPart($part_comparison_result);
            }

            if ($matching_result !== null && $matching_offset !== null) {
                $casts_to_string = $casts_to_string || $matching_result->to_string_cast === true;

                if ($atomic_comparison_result) {
                    $atomic_comparison_result->addTypeVariableBounds($matching_result);

                    // the params the part is widened to, with the other parts kept
                    $replacement = $matching_result->replacement_atomic_type;

                    if (!$atomic_comparison_result->replacement_atomic_type
                        && ($replacement instanceof TNamedObject || $replacement instanceof TIterable)
                    ) {
                        $atomic_comparison_result->replacement_atomic_type = self::replaceIntersectionPart(
                            $input_type_parts,
                            $matching_offset,
                            $replacement,
                        );
                    }
                }

                continue;
            }

            if (!$part_failed_result) {
                continue;
            }

            // a coercion holds only if every failed part is one
            $failed_result ??= new TypeComparisonResult();
            $failed_result->mergeFailedPart($part_failed_result);
        }

        if ($failed_result) {
            $atomic_comparison_result?->mergeFailedPart($failed_result);

            return false;
        }

        // the comparison of the classes may have needed a cast in a part that another one makes useless
        if ($atomic_comparison_result) {
            $atomic_comparison_result->to_string_cast = $casts_to_string;
        }

        return true;
    }

    /**
     * @param non-empty-list<TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $parts
     * @return TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject
     * @psalm-mutation-free
     */
    private static function replaceIntersectionPart(
        array $parts,
        int $offset,
        TNamedObject|TIterable $replacement,
    ): Atomic {
        $parts[$offset] = $replacement;
        $primary = array_shift($parts);

        $extra_types = [];

        foreach ($parts as $part) {
            $extra_types[$part->getKey()] = $part;
        }

        return $primary->setIntersectionTypes($extra_types);
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private static function getPropertiesOfBound(Codebase $codebase, TTemplatePropertiesOf $properties_of): array
    {
        $atomics = [];

        foreach ($properties_of->as->as->getAtomicTypes() as $bound_atomic) {
            $expanded = [];

            if ($bound_atomic instanceof TNamedObject) {
                $bound_properties_of = new TPropertiesOf($bound_atomic, $properties_of->visibility_filter);
                $expanded = TypeExpander::expandAtomic($codebase, $bound_properties_of, null, null, null);
            }

            // an object of no known class, or of one not scanned yet, may have any property
            foreach ($expanded as $expanded_atomic) {
                if ($expanded_atomic instanceof TPropertiesOf) {
                    $expanded = [];
                    break;
                }
            }

            $atomics = [...$atomics, ...($expanded ?: [new TArray([Type::getString(), Type::getMixed()])])];
        }

        return $atomics;
    }
}
