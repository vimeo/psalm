<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\MethodIdentifier;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TUnknownClassString;
use Psalm\Type\Union;

use function ltrim;

/**
 * @internal
 */
final class ClassLikeStringComparator
{
    /**
     * A literal string is a valid stand-in only when the class exists and satisfies the bound.
     * This must not make arbitrary text into a class-string in other contexts.
     */
    public static function canLiteralNameBeClassString(
        Codebase $codebase,
        TLiteralString $literal,
        TClassString|TDependentGetClass $class_string,
        bool $allow_interface_equality,
    ): bool {
        $class_name = ltrim($literal->value, '\\');

        if (!$codebase->classlike_storage_provider->has($class_name)
            || $codebase->classlike_storage_provider->get($class_name)->name !== $class_name
        ) {
            return false;
        }

        if ($class_string instanceof TDependentGetClass) {
            // get_class() returns the canonical class name, without a leading backslash.
            if ($literal->value !== $class_name) {
                return false;
            }

            foreach ($class_string->as_type->getAtomicTypes() as $bound) {
                if (self::classSatisfiesBound($codebase, $class_name, $bound, $allow_interface_equality)) {
                    return true;
                }
            }

            return false;
        }

        if ($class_string instanceof TUnknownClassString && $class_string->as_unknown_type !== null) {
            return self::classSatisfiesBound(
                $codebase,
                $class_name,
                $class_string->as_unknown_type,
                $allow_interface_equality,
            );
        }

        return self::isContainedBy(
            $codebase,
            new TLiteralClassString($class_name),
            $class_string,
            $allow_interface_equality,
        );
    }

    private static function classSatisfiesBound(
        Codebase $codebase,
        string $class_name,
        Atomic $bound,
        bool $allow_interface_equality,
    ): bool {
        if ($bound instanceof TCallableObject) {
            return $codebase->methodExists(new MethodIdentifier($class_name, '__invoke'));
        }

        if ($bound instanceof TObject) {
            return true;
        }

        if ($bound instanceof TNamedObject) {
            return AtomicTypeComparator::isContainedBy(
                $codebase,
                new TNamedObject($class_name),
                $bound,
                $allow_interface_equality,
            );
        }

        // A template or an anonymous structural bound cannot be established from a name alone.
        return false;
    }

    /**
     * @return list<TClassString>
     * @psalm-pure
     */
    public static function expandUnionBound(TTemplateParamClass $class_string): array
    {
        if ($class_string->union_bound === null) {
            return [];
        }

        $bound_class_strings = [];

        foreach ($class_string->union_bound->getAtomicTypes() as $bound_part) {
            if ($bound_part instanceof TNamedObject) {
                $bound_class_strings[] = new TClassString(
                    $bound_part->value,
                    $bound_part,
                    false,
                    $class_string->is_interface,
                    $class_string->is_enum,
                    $class_string->from_docblock,
                );
            } elseif ($bound_part instanceof TTemplateParam) {
                $inner_bound = $bound_part->as->isSingleAtomic() ? $bound_part->as->getSingleAtomic() : null;
                $bound_class_strings[] = TTemplateParamClass::ofTemplateBoundedByTemplate(
                    $bound_part,
                    $class_string->from_docblock,
                    $class_string->is_interface,
                    $class_string->is_enum,
                ) ?? new TTemplateParamClass(
                    $bound_part->param_name,
                    $inner_bound instanceof TNamedObject ? $inner_bound->value : 'object',
                    $inner_bound instanceof TNamedObject ? $inner_bound : null,
                    $bound_part->defining_class,
                    $class_string->from_docblock,
                    $class_string->is_interface,
                    $class_string->is_enum,
                );
            }
        }

        return $bound_class_strings;
    }

    /**
     * @param TClassString|TLiteralClassString $input_type_part
     * @param TClassString|TLiteralClassString $container_type_part
     */
    public static function isContainedBy(
        Codebase $codebase,
        Scalar $input_type_part,
        Scalar $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result = null,
    ): bool {
        if ($container_type_part instanceof TLiteralClassString
            && $input_type_part instanceof TLiteralClassString
        ) {
            return $container_type_part->value === $input_type_part->value;
        }

        if ($container_type_part instanceof TTemplateParamClass
            && $input_type_part::class === TClassString::class
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        // a class-string of a template is one of the template whatever an assertion narrowed it to: the class of the
        // bound it is named after (`as`) is only the first of the bound when that has several (`T of A|B`)
        if ($container_type_part instanceof TTemplateParamClass
            && $input_type_part instanceof TTemplateParamClass
            && $container_type_part->narrowed_bounds === null
            && $container_type_part->template_bound === null
            && $input_type_part->template_bound === null
            && $input_type_part->param_name === $container_type_part->param_name
            && $input_type_part->defining_class === $container_type_part->defining_class
            // each class-string-map declares its own template, whatever it is named
            && $input_type_part->defining_class !== 'class-string-map'
        ) {
            return true;
        }

        // the class-string of a template is that of another one only if an object of the template is one of the other
        if ($container_type_part instanceof TTemplateParamClass
            && $input_type_part instanceof TTemplateParamClass
            && !AtomicTypeComparator::isContainedBy(
                $codebase,
                $input_type_part->getTemplateParam(),
                $container_type_part->getTemplateParam(),
                $allow_interface_equality,
            )
        ) {
            return false;
        }

        $is_unbounded = $container_type_part instanceof TClassString
            && $container_type_part->as === 'object'
            && !$container_type_part->as_type
            && !($container_type_part instanceof TTemplateParamClass && $container_type_part->union_bound !== null);

        // a class name is not the name of an enum, nor of an interface
        if ($container_type_part instanceof TClassString
            && $input_type_part instanceof TLiteralClassString
            && (($container_type_part->is_enum
                    && !$codebase->classlikes->enumExists($input_type_part->value))
                || ($container_type_part->is_interface
                    && !$codebase->classlikes->interfaceExists($input_type_part->value)))
        ) {
            return false;
        }

        if ($is_unbounded) {
            return true;
        }

        if ($input_type_part instanceof TClassString
            && $input_type_part->as === 'object'
            && !$input_type_part->as_type
            && !($input_type_part instanceof TTemplateParamClass && $input_type_part->union_bound !== null)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_scalar = true;
            }

            return false;
        }

        $container_union_bound = $container_type_part instanceof TTemplateParamClass
            ? $container_type_part->union_bound
            : null;
        $input_union_bound = $input_type_part instanceof TTemplateParamClass
            ? $input_type_part->union_bound
            : null;

        if ($container_union_bound !== null || $input_union_bound !== null) {
            $fake_container_union = $container_union_bound ?? new Union([
                $container_type_part instanceof TClassString && $container_type_part->as_type
                    ? $container_type_part->as_type
                    : new TNamedObject(
                        $container_type_part instanceof TClassString
                            ? $container_type_part->as
                            : $container_type_part->value,
                    ),
            ]);

            $fake_input_union = $input_union_bound ?? new Union([
                $input_type_part instanceof TClassString && $input_type_part->as_type
                    ? $input_type_part->as_type
                    : new TNamedObject(
                        $input_type_part instanceof TClassString
                            ? $input_type_part->as
                            : $input_type_part->value,
                    ),
            ]);

            return UnionTypeComparator::isContainedBy(
                $codebase,
                $fake_input_union,
                $fake_container_union,
                false,
                false,
                $atomic_comparison_result,
                $allow_interface_equality,
            );
        }

        $fake_container_object = $container_type_part instanceof TClassString
            && $container_type_part->as_type
            ? $container_type_part->as_type
            : new TNamedObject(
                $container_type_part instanceof TClassString
                    ? $container_type_part->as
                    : $container_type_part->value,
            );

        $fake_input_object = $input_type_part instanceof TClassString
            && $input_type_part->as_type
            ? $input_type_part->as_type
            : new TNamedObject(
                $input_type_part instanceof TClassString
                    ? $input_type_part->as
                    : $input_type_part->value,
            );

        $isContainedBy = AtomicTypeComparator::isContainedBy(
            $codebase,
            $fake_input_object,
            $fake_container_object,
            $allow_interface_equality,
            false,
            $atomic_comparison_result,
        );

        if ($atomic_comparison_result
            && $atomic_comparison_result->replacement_atomic_type instanceof TNamedObject
        ) {
            $atomic_comparison_result->replacement_atomic_type = new TClassString(
                'object',
                $atomic_comparison_result->replacement_atomic_type,
            );
        }

        return $isContainedBy;
    }
}
