<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonFalsyLowercaseString;
use Psalm\Type\Atomic\TSingleLetter;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTraitString;

use function strlen;

/**
 * Compares two string types. Those made of refinements (`non-empty-string`, `lowercase-string`...) all follow one rule:
 * the input has to have every refinement of the container. The others have a rule per container.
 *
 * @internal
 */
final class StringTypeComparator
{
    public static function isContainedBy(
        Codebase $codebase,
        TString $input,
        TString $container,
        bool $allow_interface_equality,
        ?TypeComparisonResult $result,
    ): bool {
        if ($container instanceof TDependentGetDebugType) {
            return true;
        }

        if ($container instanceof TDependentGetType) {
            return !$input instanceof TLiteralString || isset(ClassLikeAnalyzer::GETTYPE_TYPES[$input->value]);
        }

        if ($container instanceof TDependentGetClass) {
            // get_class() of a union of classes is the name of any of them
            if (!$container->as_type->isSingleAtomic()) {
                foreach ($container->as_type->getAtomicTypes() as $class_type) {
                    if (self::isContainedBy(
                        $codebase,
                        $input,
                        new TClassString('object', $class_type instanceof TNamedObject ? $class_type : null),
                        $allow_interface_equality,
                        null,
                    )) {
                        return true;
                    }
                }

                return false;
            }

            $class_type = $container->as_type->getSingleAtomic();
            $container = new TClassString('object', $class_type instanceof TNamedObject ? $class_type : null);
        }

        // a class name is taken not to be lowercase: `trim()` of a lowercase-string would no longer be one otherwise
        if ($input instanceof TClassString
            && ($container instanceof TLowercaseString
                || $container instanceof TNonEmptyLowercaseString
                || $container instanceof TNonFalsyLowercaseString)
        ) {
            return false;
        }

        if ($input instanceof TDependentGetClass) {
            $input = self::getClassStringOf($input);
        } elseif ($input instanceof TDependentGetType || $input instanceof TDependentGetDebugType) {
            if ($input instanceof TDependentGetType && $container instanceof TLiteralString) {
                return isset(ClassLikeAnalyzer::GETTYPE_TYPES[$container->value]);
            }

            // gettype() and get_debug_type() never return an empty or falsy string
            $input = $input->getReplacement();
        }

        if ($container instanceof TLiteralString) {
            return self::isContainedByLiteral($codebase, $input, $container, $allow_interface_equality, $result);
        }

        if ($container instanceof TSingleLetter) {
            if ($input instanceof TLiteralString) {
                return strlen($input->value) === 1;
            }

            if ($input instanceof TSingleLetter) {
                return true;
            }

            self::coerce($result);

            return false;
        }

        if ($container instanceof TDecimalIntString || $container instanceof TNonDecimalIntString) {
            if ($input instanceof TLiteralString) {
                return self::isLiteralIn($input, $container);
            }

            if ($input instanceof TDecimalIntString || $input instanceof TNonDecimalIntString) {
                return $input::class === $container::class;
            }

            // no class, function or trait name is a decimal int
            if ($container instanceof TNonDecimalIntString && StringRefinement::isNameString($input)) {
                return true;
            }

            self::coerce($result);

            return false;
        }

        if (StringRefinement::isNameString($container)) {
            return self::isContainedByName($codebase, $input, $container, $allow_interface_equality, $result);
        }

        $missing_refinements = (int) StringRefinement::get($container) & ~self::getRefinements($input);

        if ($missing_refinements === 0) {
            return true;
        }

        if (!$input instanceof TLiteralString && !self::isNameAndNumeric($input, $missing_refinements)) {
            self::coerce($result);
        }

        return false;
    }

    /**
     * Compares a string type with a literal: another type than a literal is never contained, but it is coerced when it
     * may have the value of the literal
     */
    private static function isContainedByLiteral(
        Codebase $codebase,
        TString $input,
        TLiteralString $container,
        bool $allow_interface_equality,
        ?TypeComparisonResult $result,
    ): bool {
        if ($input instanceof TLiteralString) {
            if ($input->value !== $container->value) {
                return false;
            }

            if ($container instanceof TLiteralClassString
                && !$input instanceof TLiteralClassString
                && !$codebase->config->allow_string_standin_for_class
            ) {
                self::coerce($result);

                return false;
            }

            return true;
        }

        if ($input instanceof TClassString && $container instanceof TLiteralClassString) {
            return ClassLikeStringComparator::isContainedBy(
                $codebase,
                $input,
                $container,
                $allow_interface_equality,
                $result,
            );
        }

        $literal_refinements = StringRefinement::getOfValue($container->value);

        if ($input instanceof TTraitString) {
            return !self::isNameAndNumeric($input, $literal_refinements);
        }

        $may_be_the_literal = $input instanceof TDecimalIntString || $input instanceof TNonDecimalIntString
            ? self::isLiteralIn($container, $input)
            : (self::getRefinements($input) & ~$literal_refinements) === 0
                && !self::isNameAndNumeric($input, $literal_refinements);

        if ($result && $may_be_the_literal) {
            $result->type_coerced = true;
            $result->type_coerced_from_scalar = true;
        }

        return false;
    }

    /**
     * Compares a string type with the name of a class, a trait or a callable
     */
    private static function isContainedByName(
        Codebase $codebase,
        TString $input,
        TString $container,
        bool $allow_interface_equality,
        ?TypeComparisonResult $result,
    ): bool {
        if ($input instanceof TTraitString) {
            return true;
        }

        if ($container instanceof TCallableString) {
            if ($input instanceof TCallableString) {
                return true;
            }

            if ($input instanceof TLiteralString) {
                // a callable-string has no signature to compare: the literal only has to name a callable
                return CallableTypeComparator::getCallableFromAtomic($codebase, $input) !== null;
            }
        } elseif ($container instanceof TClassString) {
            if ($input instanceof TClassString || $input instanceof TLiteralClassString) {
                return ClassLikeStringComparator::isContainedBy(
                    $codebase,
                    $input,
                    $container,
                    $allow_interface_equality,
                    $result,
                );
            }

            if ($input instanceof TLiteralString) {
                if ($codebase->config->allow_string_standin_for_class && !$container instanceof TTemplateParamClass) {
                    return ClassLikeStringComparator::canLiteralNameBeClassString(
                        $codebase,
                        $input,
                        $container,
                        $allow_interface_equality,
                    );
                }

                self::coerce($result);

                return false;
            }
        } elseif ($input instanceof TLiteralString || $input instanceof TClassString) {
            return $input instanceof TLiteralClassString && $codebase->classlikes->traitExists($input->value);
        }

        if (!StringRefinement::isNumeric($input)) {
            self::coerce($result);
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function getClassStringOf(TDependentGetClass $type): TClassString
    {
        $class_type = $type->as_type->getSingleAtomic();

        if (!$class_type instanceof TTemplateParam) {
            return new TClassString('object', $class_type instanceof TNamedObject ? $class_type : null);
        }

        $object_type = $class_type->as->getSingleAtomic();

        return TTemplateParamClass::ofTemplateBoundedByTemplate($class_type)
            ?? new TTemplateParamClass(
                $class_type->param_name,
                $class_type->as->getId(),
                $object_type instanceof TNamedObject ? $object_type : null,
                $class_type->defining_class,
            );
    }

    /**
     * The refinements every string of the type has: the name of a class, a trait or a callable is never falsy
     *
     * @psalm-pure
     */
    private static function getRefinements(TString $type): int
    {
        return StringRefinement::isNameString($type)
            ? StringRefinement::NON_EMPTY | StringRefinement::NON_FALSY
            : StringRefinement::getImplied($type);
    }

    /**
     * The name of a class, a trait or a callable is never numeric
     *
     * @psalm-pure
     */
    private static function isNameAndNumeric(TString $input, int $container_refinements): bool
    {
        return ($container_refinements & StringRefinement::NUMERIC) !== 0 && StringRefinement::isNameString($input);
    }

    /**
     * @psalm-pure
     */
    private static function isLiteralIn(TLiteralString $literal, TDecimalIntString|TNonDecimalIntString $type): bool
    {
        return (ArrayAnalyzer::getLiteralArrayKeyInt($literal->value) !== false) === $type instanceof TDecimalIntString;
    }

    /**
     * @psalm-capabilities write-props
     */
    private static function coerce(?TypeComparisonResult $result): void
    {
        if ($result) {
            $result->type_coerced = true;
        }
    }
}
