<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TEmptyScalar;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyScalar;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TSingleLetter;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;

use function is_numeric;
use function strlen;
use function strtolower;

/**
 * @internal
 */
final class ScalarTypeComparator
{
    public static function isContainedBy(
        Codebase $codebase,
        Scalar $input_type_part,
        Scalar $container_type_part,
        bool $allow_interface_equality = false,
        bool $allow_float_int_equality = true,
        ?TypeComparisonResult $atomic_comparison_result = null,
    ): bool {
        // the same literal or boolean type, which the checks below accept
        if ($input_type_part::class === $container_type_part::class
            && ($input_type_part instanceof TBool
                || ($input_type_part instanceof TLiteralInt
                    && $container_type_part instanceof TLiteralInt
                    && $input_type_part->value === $container_type_part->value)
                || ($input_type_part::class === TLiteralString::class
                    && $container_type_part instanceof TLiteralString
                    && $input_type_part->value === $container_type_part->value))
        ) {
            return true;
        }

        if ($container_type_part::class === TString::class
            && $input_type_part instanceof TString
        ) {
            return true;
        }

        if ($container_type_part::class === TInt::class
            && $input_type_part instanceof TInt
        ) {
            return true;
        }

        if ($container_type_part::class === TFloat::class
            && $input_type_part instanceof TFloat
        ) {
            return true;
        }

        // -0.0 === 0.0
        if ($input_type_part instanceof TLiteralFloat && $container_type_part instanceof TLiteralFloat) {
            return $input_type_part->value === $container_type_part->value
                || $input_type_part->getKey() === $container_type_part->getKey();
        }

        if ($container_type_part instanceof TSingleLetter && $input_type_part instanceof TString) {
            if ($input_type_part instanceof TSingleLetter) {
                return true;
            }

            if ($input_type_part instanceof TLiteralString) {
                return strlen($input_type_part->value) === 1;
            }

            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        // the name of a function is never numeric
        if ($container_type_part instanceof TCallableString
            && $input_type_part instanceof TString
            && !$input_type_part instanceof TCallableString
            && StringRefinement::isNumeric($input_type_part)
        ) {
            return false;
        }

        if ($input_type_part instanceof TString
            && $container_type_part instanceof TString
            && (StringRefinement::isCombinedRefinement($input_type_part)
                || StringRefinement::isCombinedRefinement($container_type_part))
        ) {
            return self::isContainedByRefinedString(
                $input_type_part,
                $container_type_part,
                $atomic_comparison_result,
            );
        }

        if ($input_type_part instanceof TDecimalIntString
            || $input_type_part instanceof TNonDecimalIntString
            || $container_type_part instanceof TDecimalIntString
            || $container_type_part instanceof TNonDecimalIntString
        ) {
            $is_contained_by = self::isContainedByDecimalIntString(
                $input_type_part,
                $container_type_part,
                $atomic_comparison_result,
            );

            if ($is_contained_by !== null) {
                return $is_contained_by;
            }
        }

        if (($container_type_part instanceof TNonEmptyString
            || $container_type_part instanceof TNonEmptyNonspecificLiteralString)
            && ($input_type_part::class === TString::class
                || $input_type_part::class === TNonspecificLiteralString::class
                || $input_type_part::class === TLowercaseString::class)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($container_type_part instanceof TNonspecificLiteralString
            && ($input_type_part instanceof TLiteralString || $input_type_part instanceof TNonspecificLiteralString)
        ) {
            if ($container_type_part instanceof TNonEmptyNonspecificLiteralString) {
                return ($input_type_part instanceof TLiteralString && $input_type_part->value !== '')
                    || $input_type_part instanceof TNonEmptyNonspecificLiteralString;
            }

            return true;
        }

        if ($container_type_part instanceof TNonspecificLiteralString) {
            if ($input_type_part instanceof TString) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }
            }

            return false;
        }

        if ($container_type_part instanceof TNonspecificLiteralInt
            && ($input_type_part instanceof TLiteralInt
                || $input_type_part instanceof TNonspecificLiteralInt)
        ) {
            return true;
        }

        if ($container_type_part instanceof TNonspecificLiteralInt) {
            if ($input_type_part instanceof TInt) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }
            }

            return false;
        }

        if ($input_type_part instanceof TCallableString) {
            if ($container_type_part::class === TNonEmptyString::class
                || $container_type_part::class === TNonFalsyString::class
            ) {
                return true;
            }

            if ($container_type_part::class === TLowercaseString::class) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }
                return false;
            }
        }

        if (($container_type_part instanceof TLowercaseString
                || $container_type_part instanceof TNonEmptyLowercaseString)
            && $input_type_part instanceof TString
        ) {
            if (($input_type_part instanceof TLowercaseString
                    && $container_type_part instanceof TLowercaseString)
                || ($input_type_part instanceof TNonEmptyLowercaseString
                    && $container_type_part instanceof TNonEmptyLowercaseString)
            ) {
                return true;
            }

            if ($input_type_part instanceof TNonEmptyLowercaseString) {
                return true;
            }

            if ($input_type_part instanceof TLowercaseString) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }

                return false;
            }

            if ($input_type_part instanceof TLiteralString) {
                if (strtolower($input_type_part->value) === $input_type_part->value) {
                    return $input_type_part->value !== '' || $container_type_part instanceof TLowercaseString;
                }

                return false;
            }

            if ($input_type_part instanceof TClassString) {
                return false;
            }

            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        // get_class() of a union of classes is the name of any of them
        if ($container_type_part instanceof TDependentGetClass
            && !$container_type_part->as_type->isSingleAtomic()
        ) {
            foreach ($container_type_part->as_type->getAtomicTypes() as $class_type) {
                if (self::isContainedBy(
                    $codebase,
                    $input_type_part,
                    new TClassString('object', $class_type instanceof TNamedObject ? $class_type : null),
                    $allow_interface_equality,
                    $allow_float_int_equality,
                )) {
                    return true;
                }
            }

            return false;
        }

        if ($container_type_part instanceof TDependentGetClass) {
            $first_type = $container_type_part->as_type->getSingleAtomic();

            $container_type_part = new TClassString(
                'object',
                $first_type instanceof TNamedObject ? $first_type : null,
            );
        }

        if ($input_type_part instanceof TDependentGetClass) {
            $first_type = $input_type_part->as_type->getSingleAtomic();

            if ($first_type instanceof TTemplateParam) {
                $object_type = $first_type->as->getSingleAtomic();

                $input_type_part = TTemplateParamClass::ofTemplateBoundedByTemplate($first_type)
                    ?? new TTemplateParamClass(
                        $first_type->param_name,
                        $first_type->as->getId(),
                        $object_type instanceof TNamedObject ? $object_type : null,
                        $first_type->defining_class,
                    );
            } else {
                $input_type_part = new TClassString(
                    'object',
                    $first_type instanceof TNamedObject ? $first_type : null,
                );
            }
        }

        // gettype() and get_debug_type() never return an empty or falsy string
        if ($input_type_part instanceof TDependentGetType) {
            $input_type_part = new TNonFalsyString();

            if ($container_type_part instanceof TLiteralString) {
                return isset(ClassLikeAnalyzer::GETTYPE_TYPES[$container_type_part->value]);
            }
        }

        if ($container_type_part instanceof TDependentGetDebugType) {
            return $input_type_part instanceof TString;
        }

        if ($input_type_part instanceof TDependentGetDebugType) {
            $input_type_part = new TNonFalsyString();
        }

        if ($container_type_part instanceof TDependentGetType) {
            $container_type_part = new TString();

            if ($input_type_part instanceof TLiteralString) {
                return isset(ClassLikeAnalyzer::GETTYPE_TYPES[$input_type_part->value]);
            }
        }

        if ($input_type_part instanceof TFalse
            && $container_type_part instanceof TBool
            && !($container_type_part instanceof TTrue)
        ) {
            return true;
        }

        if ($input_type_part instanceof TTrue
            && $container_type_part instanceof TBool
            && !($container_type_part instanceof TFalse)
        ) {
            return true;
        }

        // from https://wiki.php.net/rfc/scalar_type_hints_v5:
        //
        // > int types can resolve a parameter type of float
        if ($input_type_part instanceof TInt
            && $container_type_part instanceof TFloat
            && !$container_type_part instanceof TLiteralFloat
            && $allow_float_int_equality
        ) {
            return true;
        }

        if ($container_type_part instanceof TArrayKey
            && ($input_type_part instanceof TInt
                || $input_type_part instanceof TString)
        ) {
            return true;
        }

        if ($input_type_part instanceof TArrayKey &&
            ($container_type_part instanceof TInt || $container_type_part instanceof TString)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_mixed = true;
                $atomic_comparison_result->scalar_type_match_found = !$container_type_part->from_docblock;
            }

            return false;
        }

        if ($container_type_part instanceof TEmptyScalar || $container_type_part instanceof TNonEmptyScalar) {
            $wants_empty = $container_type_part instanceof TEmptyScalar;

            if ($wants_empty ? $input_type_part->isFalsy() : $input_type_part->isTruthy()) {
                return true;
            }

            if ($atomic_comparison_result
                && !($wants_empty ? $input_type_part->isTruthy() : $input_type_part->isFalsy())
            ) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if (($input_type_part instanceof TEmptyScalar && $container_type_part->isTruthy())
            || ($input_type_part instanceof TNonEmptyScalar && $container_type_part->isFalsy())
        ) {
            return false;
        }

        if ($container_type_part instanceof TScalar) {
            return true;
        }

        if ($container_type_part::class === TFloat::class && $input_type_part instanceof TLiteralFloat) {
            return true;
        }

        if (($container_type_part::class === TNonEmptyString::class
                || $container_type_part::class === TNonEmptyNonspecificLiteralString::class)
            && $input_type_part instanceof TNonFalsyString
        ) {
            return true;
        }

        if ($container_type_part instanceof TNonFalsyString
            && $input_type_part instanceof TNonFalsyString
            && (!$container_type_part instanceof TCallableString || $input_type_part instanceof TCallableString)
        ) {
            return true;
        }

        if ($container_type_part instanceof TNonFalsyString
            && ($input_type_part instanceof TNonEmptyString
                || $input_type_part instanceof TNonEmptyNonspecificLiteralString)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if (($container_type_part instanceof TNonEmptyString
                || $container_type_part instanceof TNonEmptyNonspecificLiteralString)
            && $input_type_part instanceof TLiteralString
            && $input_type_part->value === ''
        ) {
            return false;
        }

        if ($container_type_part instanceof TNonFalsyString
            && $input_type_part instanceof TLiteralString
            && $input_type_part->value === '0'
        ) {
            return false;
        }

        if (($container_type_part::class === TNonEmptyString::class
                || $container_type_part::class === TNonFalsyString::class)
            && $input_type_part instanceof TLiteralString
        ) {
            return true;
        }

        if ($input_type_part::class === TInt::class && $container_type_part instanceof TLiteralInt) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_scalar = true;
            }

            return false;
        }

        if ($input_type_part instanceof TIntRange && $container_type_part instanceof TIntRange) {
            return IntegerRangeComparator::isContainedBy(
                $input_type_part,
                $container_type_part,
            );
        }

        if ($input_type_part instanceof TInt && $container_type_part instanceof TIntRange) {
            if ($input_type_part instanceof TLiteralInt) {
                $min_bound = $container_type_part->min_bound;
                $max_bound = $container_type_part->max_bound;

                return
                    ($min_bound === null || $min_bound <= $input_type_part->value) &&
                    ($max_bound === null || $max_bound >= $input_type_part->value);
            }

            //any int can't be pushed inside a range without coercion (unless the range is from min to max)
            if ($container_type_part->min_bound !== null || $container_type_part->max_bound !== null) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                    $atomic_comparison_result->type_coerced_from_scalar = true;
                }
            }

            return false;
        }

        if ($input_type_part::class === TFloat::class && $container_type_part instanceof TLiteralFloat) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_scalar = true;
            }

            return false;
        }

        if (($input_type_part::class === TString::class
                || $input_type_part::class === TSingleLetter::class
                || $input_type_part instanceof TNonEmptyString
                || $input_type_part instanceof TNonspecificLiteralString)
            && $container_type_part instanceof TLiteralString
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_scalar = true;
            }

            return false;
        }

        if (($input_type_part instanceof TLowercaseString
                || $input_type_part instanceof TNonEmptyLowercaseString)
            && $container_type_part instanceof TLiteralString
            && strtolower($container_type_part->value) === $container_type_part->value
        ) {
            if ($atomic_comparison_result
                && ($container_type_part->value)
            ) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_scalar = true;
            }

            return false;
        }

        if ($codebase->config->allow_string_standin_for_class
            && $input_type_part::class === TLiteralString::class
        ) {
            if ($container_type_part instanceof TLiteralClassString) {
                return $input_type_part->value === $container_type_part->value;
            }

            if ($container_type_part instanceof TClassString
                && !$container_type_part instanceof TTemplateParamClass
            ) {
                return ClassLikeStringComparator::canLiteralNameBeClassString(
                    $codebase,
                    $input_type_part,
                    $container_type_part,
                    $allow_interface_equality,
                );
            }
        }

        if (($container_type_part instanceof TClassString || $container_type_part instanceof TLiteralClassString)
            && ($input_type_part instanceof TClassString || $input_type_part instanceof TLiteralClassString)
        ) {
            return ClassLikeStringComparator::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
            );
        }

        // the name of a class or a trait is never numeric
        if (($container_type_part instanceof TNumericString
                && ($input_type_part instanceof TClassString || $input_type_part instanceof TTraitString))
            || ($input_type_part instanceof TNumericString
                && ($container_type_part instanceof TClassString || $container_type_part instanceof TTraitString))
        ) {
            return false;
        }

        if ($container_type_part instanceof TString && $input_type_part instanceof TTraitString) {
            return true;
        }

        if ($container_type_part instanceof TTraitString
            && ($input_type_part::class === TString::class
                || $input_type_part instanceof TNonEmptyString
                || $input_type_part instanceof TNonEmptyNonspecificLiteralString)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($container_type_part instanceof TTraitString
            && $input_type_part instanceof TLiteralClassString
            && $codebase->classlikes->traitExists($input_type_part->value)
        ) {
            return true;
        }

        if (($input_type_part instanceof TClassString
            || $input_type_part instanceof TLiteralClassString)
            && ($container_type_part::class === TNonEmptyString::class
                || $container_type_part::class === TNonFalsyString::class)
        ) {
            return true;
        }

        if ($input_type_part instanceof TNumericString
            && $container_type_part::class === TNonEmptyString::class
        ) {
            return true;
        }

        if ($container_type_part instanceof TString
            && $input_type_part instanceof TNumericString
        ) {
            if ($container_type_part instanceof TLiteralString) {
                if (is_numeric($container_type_part->value) && $atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                }

                return false;
            }

            return true;
        }

        if ($input_type_part instanceof TString
            && $container_type_part instanceof TNumericString
        ) {
            if ($input_type_part instanceof TLiteralString) {
                return is_numeric($input_type_part->value);
            }
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($container_type_part instanceof TCallableString
            && $input_type_part instanceof TLiteralString
        ) {
            $input_callable = CallableTypeComparator::getCallableFromAtomic($codebase, $input_type_part);
            $container_callable = CallableTypeComparator::getCallableFromAtomic($codebase, $container_type_part);

            if ($input_callable && $container_callable) {
                if (CallableTypeComparator::isContainedBy(
                    $codebase,
                    $input_callable,
                    $container_callable,
                    $atomic_comparison_result ?? new TypeComparisonResult(),
                ) === false
                ) {
                    return false;
                }
            }

            if (!$input_callable) {
                //we could not find a callable for the input type, so the input is not contained in the container
                return false;
            }

            return true;
        }

        if ($container_type_part::class === TNonEmptyString::class
            && $input_type_part instanceof TNonEmptyNonspecificLiteralString
        ) {
            return true;
        }

        // types that share a Union slot key are not always related: a subclass refines its parent, not the reverse
        if ($input_type_part instanceof $container_type_part
            && $input_type_part->getKey() === $container_type_part->getKey()
        ) {
            return true;
        }

        if (($container_type_part instanceof TClassString
                || $container_type_part instanceof TLiteralClassString
                || $container_type_part instanceof TCallableString)
            && $input_type_part instanceof TString
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($container_type_part instanceof TNumeric
            && $input_type_part->isNumericType()
        ) {
            return true;
        }

        // a string may be numeric
        if ($container_type_part instanceof TNumeric
            && $input_type_part instanceof TString
            && !$input_type_part instanceof TLiteralString
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($input_type_part instanceof TNumeric) {
            if ($container_type_part->isNumericType()) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->type_coerced = true;
                    $atomic_comparison_result->scalar_type_match_found = !$container_type_part->from_docblock;
                }

                // a numeric is a numeric-string for the values that are strings, so it is only coerced
                if ($container_type_part instanceof TNumericString) {
                    return false;
                }
            }
        }

        if (!$container_type_part instanceof TLiteralInt
            && !$container_type_part instanceof TLiteralString
            && !$container_type_part instanceof TLiteralFloat
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced
                    = $atomic_comparison_result->type_coerced_from_scalar
                    = $input_type_part instanceof TScalar;
                $atomic_comparison_result->scalar_type_match_found = !$container_type_part->from_docblock;
            }
        }

        return false;
    }

    /**
     * Compares string types when either is only modelled by its refinements, such as
     * `lowercase-string&non-falsy-string`: the input is contained when it has every refinement of the container
     */
    private static function isContainedByRefinedString(
        TString $input_type_part,
        TString $container_type_part,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        $input_refinements = StringRefinement::get($input_type_part);
        $container_refinements = StringRefinement::get($container_type_part);

        if ($container_refinements === null) {
            // e.g. a class-string, of which the input may be
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        $input_refinements ??= StringRefinement::getImplied($input_type_part);

        if ($container_type_part instanceof TLiteralString) {
            // the input is not a literal string here, but it may have the value of the container
            if ($atomic_comparison_result && ($input_refinements & ~$container_refinements) === 0) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if (($container_refinements & ~$input_refinements) === 0) {
            return true;
        }

        if ($atomic_comparison_result && !$input_type_part instanceof TLiteralString) {
            $atomic_comparison_result->type_coerced = true;
        }

        return false;
    }

    /**
     * Compares string types when either is a decimal-int-string or a non-decimal-int-string, or returns null to compare
     * them as other scalar types
     */
    private static function isContainedByDecimalIntString(
        Scalar $input_type_part,
        Scalar $container_type_part,
        ?TypeComparisonResult $atomic_comparison_result,
    ): ?bool {
        if (!$input_type_part instanceof TString || !$container_type_part instanceof TString) {
            return null;
        }

        if ($container_type_part instanceof TDecimalIntString || $container_type_part instanceof TNonDecimalIntString) {
            if ($input_type_part::class === $container_type_part::class) {
                return true;
            }

            $wants_decimal_int = $container_type_part instanceof TDecimalIntString;

            if ($input_type_part instanceof TLiteralString) {
                $is_decimal_int = ArrayAnalyzer::getLiteralArrayKeyInt($input_type_part->value) !== false;

                return $is_decimal_int === $wants_decimal_int;
            }

            if ($input_type_part instanceof TDecimalIntString || $input_type_part instanceof TNonDecimalIntString) {
                return false;
            }

            if (!$wants_decimal_int
                && ($input_type_part instanceof TClassString || $input_type_part instanceof TTraitString)
            ) {
                // a class name doesn't start with a digit
                return true;
            }

            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($input_type_part instanceof TNonDecimalIntString) {
            // it can be any string but a decimal int, e.g. the empty string, an uppercase one or a float
            if ($container_type_part instanceof TLiteralString) {
                if ($atomic_comparison_result
                    && ArrayAnalyzer::getLiteralArrayKeyInt($container_type_part->value) === false
                ) {
                    $atomic_comparison_result->type_coerced = true;
                }

                return false;
            }

            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        // a decimal-int-string is a non-empty lowercase numeric string, falsy for "0"
        if ($container_type_part::class === TNumericString::class
            || $container_type_part::class === TNonEmptyString::class
            || $container_type_part::class === TLowercaseString::class
            || $container_type_part::class === TNonEmptyLowercaseString::class
        ) {
            return true;
        }

        if ($container_type_part instanceof TLiteralString) {
            if ($atomic_comparison_result
                && ArrayAnalyzer::getLiteralArrayKeyInt($container_type_part->value) !== false
            ) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($atomic_comparison_result) {
            $atomic_comparison_result->type_coerced = true;
        }

        return false;
    }
}
