<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\DoesNotHaveArrayValue;
use Psalm\Storage\Assertion\FailsCtype;
use Psalm\Storage\Assertion\IsClassNotEqual;
use Psalm\Storage\Assertion\IsNotAClass;
use Psalm\Storage\Assertion\IsNotCountable;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\NotInArray;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_filter;
use function count;
use function strtolower;

use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * @internal
 */
final class NegatedAssertionReconciler extends Reconciler
{
    /**
     * @param  string[]   $suppressed_issues
     * @param  Reconciler::RECONCILIATION_*      $failed_reconciliation
     */
    public static function reconcile(
        StatementsAnalyzer $statements_analyzer,
        Assertion $assertion,
        Union $existing_var_type,
        string $old_var_type_string,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $inside_loop,
    ): Union {
        if ($assertion instanceof FailsCtype) {
            return $existing_var_type;
        }

        $existing_var_type = ClosedInheritanceToUnion::map(
            $existing_var_type,
            $statements_analyzer->codebase,
        );

        if ($assertion instanceof DoesNotHaveArrayValue) {
            return ArrayValueAssertionReconciler::reconcileDoesNotHaveArrayValue(
                $assertion,
                $existing_var_type,
                $statements_analyzer,
                $inside_loop,
                $failed_reconciliation,
            );
        }

        if ($assertion instanceof NotInArray) {
            return self::reconcileNotInArray(
                $statements_analyzer,
                $assertion,
                $existing_var_type,
                $old_var_type_string,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $inside_loop,
            );
        }

        // `class-string<T>` names any class of T: a value of T, or the name of one, may still not be of that class
        if ($assertion instanceof IsNotAClass && $assertion->type instanceof TTemplateParamClass) {
            return $existing_var_type;
        }

        $original_var_type = $existing_var_type;

        $is_equality = $assertion->hasEquality();

        $assertion_type = $assertion->getAtomicType();

        // this is a specific value comparison type that cannot be negated
        if ($is_equality
            && ($assertion_type instanceof TLiteralFloat
                || $assertion_type instanceof TLiteralInt
                || $assertion_type instanceof TLiteralString
                || $assertion_type instanceof TEnumCase)
        ) {
            if ($existing_var_type->hasMixed()) {
                return $existing_var_type;
            }

            // not identical to one of the values an operand may have, the value may still be any of them
            if (($assertion instanceof IsNotIdentical || $assertion instanceof IsNotLooselyEqual)
                && $assertion->comparand !== null
            ) {
                return $existing_var_type;
            }

            return self::handleLiteralNegatedEquality(
                $statements_analyzer,
                $assertion,
                $assertion_type,
                $existing_var_type,
                $old_var_type_string,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();
        $existing_var_type = $existing_var_type->getBuilder();

        $simple_negated_type = SimpleNegatedAssertionReconciler::reconcile(
            $statements_analyzer->codebase,
            $assertion,
            $existing_var_type->freeze(),
            $key,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
            $is_equality,
            $inside_loop,
            $statements_analyzer->getFilePath(),
        );

        if ($simple_negated_type) {
            // `!is_callable($this)` for a class with `__invoke()`
            if ($key === '$this'
                && $simple_negated_type->isUnionEmpty()
                && !$statements_analyzer->collects_initializations
                && self::isAnalysedForAnotherClass($statements_analyzer, $original_var_type)
            ) {
                return $original_var_type;
            }

            return $simple_negated_type;
        }

        $assertion_type = $assertion->getAtomicType();

        if (($assertion instanceof IsNotType
                && $assertion_type instanceof TIterable
                && $assertion_type->type_params[1]->isMixed()
                // an array is not an instance of the intersected types
                && !$assertion_type->extra_types)
            || $assertion instanceof IsNotCountable
        ) {
            $existing_var_type->removeType('array');
        }

        if (!$is_equality
            && isset($existing_var_atomic_types['int'])
            && $existing_var_type->from_calculation
            && ($assertion_type instanceof TInt || $assertion_type instanceof TFloat)
        ) {
            $existing_var_type->removeType($assertion_type->getKey());

            if ($assertion_type instanceof TInt) {
                $existing_var_type->addType(new TFloat);
            } else {
                $existing_var_type->addType(new TInt);
            }

            $existing_var_type->from_calculation = false;

            return $existing_var_type->freeze();
        }

        // `is_subclass_of()` is false for the class itself: only its subclasses are ruled out
        $strict_subclass = $assertion instanceof IsNotAClass && $assertion->strict_subclass;

        if (!$is_equality
            && !$strict_subclass
            && $assertion_type instanceof TNamedObject
            && ($assertion_type->value === 'DateTime' || $assertion_type->value === 'DateTimeImmutable')
            && isset($existing_var_atomic_types['DateTimeInterface'])
        ) {
            $existing_var_type->removeType('DateTimeInterface');

            if ($assertion_type->value === 'DateTime') {
                $existing_var_type->addType(new TNamedObject('DateTimeImmutable'));
            } else {
                $existing_var_type->addType(new TNamedObject('DateTime'));
            }

            return $existing_var_type->freeze();
        }

        if (!$is_equality && !$strict_subclass && $assertion_type instanceof TNamedObject) {
            foreach ($existing_var_type->getAtomicTypes() as $atomic_key => $type) {
                if ($type instanceof TEnumCase && $type->value === $assertion_type->value) {
                    $existing_var_type->removeType($atomic_key);
                }
            }
        }

        $codebase = $statements_analyzer->codebase;

        if (!$is_equality
            && $assertion_type instanceof TNamedObject
            && strtolower($assertion_type->value) === 'traversable'
            && isset($existing_var_atomic_types['iterable'])
        ) {
            /** @var TIterable */
            $iterable = $existing_var_atomic_types['iterable'];
            $existing_var_type->removeType('iterable');

            // an iterable intersected with another type is an object
            if (!$iterable->extra_types) {
                $existing_var_type->addType(new TArray(
                    [
                        $iterable->type_params[0]->hasMixed()
                            ? Type::getArrayKey()
                            : $iterable->type_params[0],
                        $iterable->type_params[1],
                    ],
                ));
            }
        } elseif ($assertion_type !== null && $assertion_type::class === TInt::class
            && isset($existing_var_type->getAtomicTypes()['array-key'])
            && !$is_equality
        ) {
            $existing_var_type->removeType('array-key');
            $existing_var_type->addType(new TString);
        } elseif ($assertion_type instanceof TNonEmptyString
            && $existing_var_type->hasString()
        ) {
            // do nothing
        } elseif ($assertion_type instanceof TNonEmptyNonspecificLiteralString
            && $existing_var_type->hasString()
        ) {
            // do nothing
        } elseif ($assertion instanceof IsClassNotEqual) {
            // an object of a final class is of exactly that class: one whose class isn't that one is not of it. A trait
            // is analysed for each class using it, so that class being final says nothing of the code of the trait
            $codebase = $statements_analyzer->codebase;
            $trait_analyzer = $statements_analyzer->getClassLikeAnalyzer();

            if ($codebase->classlike_storage_provider->has($assertion->type)
                && $codebase->classlike_storage_provider->get($assertion->type)->final
                && !($trait_analyzer instanceof TraitAnalyzer
                    && strtolower($assertion->type) === strtolower((string) $trait_analyzer->using_fq_class_name))
            ) {
                foreach ($existing_var_type->getAtomicTypes() as $key_type => $existing_atomic_type) {
                    if ($existing_atomic_type instanceof TNamedObject
                        && strtolower($existing_atomic_type->value) === strtolower($assertion->type)
                    ) {
                        $existing_var_type->removeType($key_type);
                    }
                }
            }
        } elseif (($assertion_type instanceof TClassString
                && !$assertion_type instanceof TTemplateParamClass
                && $assertion_type->as === 'object')
            || $assertion_type instanceof TTraitString
        ) {
            // `class_exists()` is false for the names of interfaces, enums and traits, and any `*_exists()` is false
            // for a name that isn't loaded or doesn't autoload: a class-like name stays one
        } elseif ($existing_var_type->isArray()
            && ($assertion_type instanceof TArray || $assertion_type instanceof TKeyedArray)
        ) {
            // an array that isn't of the asserted array type is of the existing one, but not of a part the asserted
            // type holds whole (`!array_is_list()` of a list)
            if (!$is_equality) {
                foreach ($existing_var_type->getAtomicTypes() as $part_key => $existing_array_part) {
                    if (AtomicTypeComparator::isContainedBy($codebase, $existing_array_part, $assertion_type)) {
                        $existing_var_type->removeType($part_key);
                    }
                }
            }
        } elseif (!$is_equality) {
            $assertion_type = $assertion->getAtomicType();

            // a wider type of the same key is no direct hit: `string` stays where `lowercase-string` is negated
            $same_key_type = $assertion_type
                ? $existing_var_type->getAtomicTypes()[$assertion_type->getKey()] ?? null
                : null;

            // `static` is the class called, maybe a child: only an object of that same late static class is one
            $late_static_assertion = $assertion_type instanceof TNamedObject && $assertion_type->is_static;

            $subclass_of = $strict_subclass && $assertion_type instanceof TNamedObject ? $assertion_type : null;

            $is_direct_hit = $assertion_type
                && $subclass_of === null
                && (!$same_key_type
                    // the key of an array or an iterable leaves out its type params
                    || ($same_key_type::class === $assertion_type::class
                        && !$assertion_type instanceof TArray
                        && !$assertion_type instanceof TKeyedArray
                        && !$assertion_type instanceof TIterable
                        && !$assertion_type instanceof TObjectWithProperties)
                    || AtomicTypeComparator::isContainedBy($codebase, $same_key_type, $assertion_type))
                && (!$late_static_assertion || self::isLateStatic($same_key_type))
                && $existing_var_type->removeType($assertion_type->getKey());

            // a part the asserted type holds whole is not what the value is, as for the arrays above: the parts of
            // another key (`int<1, max>` of `non-empty-scalar`) are no direct hit; the objects go deeper below
            if ($assertion_type
                && !$assertion_type instanceof TNamedObject
                && !$assertion_type instanceof TObjectWithProperties
                && !$assertion_type instanceof TTemplateParam
                && $subclass_of === null
            ) {
                foreach ($existing_var_type->getAtomicTypes() as $part_key => $existing_var_type_part) {
                    if (!$existing_var_type_part instanceof TTemplateParam
                        && AtomicTypeComparator::isContainedBy($codebase, $existing_var_type_part, $assertion_type)
                    ) {
                        $existing_var_type->removeType($part_key);
                    }
                }
            }

            // go deeper than the direct hit, eliminating subtypes
            if ($assertion_type) {
                // an object that is Traversable is iterable, with the same key and value types
                $object_assertion_type = $assertion_type instanceof TIterable
                    ? (new TGenericObject('Traversable', $assertion_type->type_params))
                        ->setIntersectionTypes($assertion_type->extra_types)
                    : $assertion_type;

                if ($object_assertion_type instanceof TNamedObject) {
                    foreach ($existing_var_type->getAtomicTypes() as $part_name => $existing_var_type_part) {
                        if ($existing_var_type_part instanceof TTemplateParam) {
                            // the objects the assertion excludes can't be what the template is bound to either
                            $remaining_as_types = array_filter(
                                $existing_var_type_part->as->getAtomicTypes(),
                                static fn(Atomic $as_part): bool => !($as_part instanceof TNamedObject
                                    && ($subclass_of === null
                                        || !AssertionReconciler::mayBeOfTheClassItself(
                                            $codebase,
                                            $as_part,
                                            $subclass_of,
                                        ))
                                    && AtomicTypeComparator::isContainedBy(
                                        $codebase,
                                        $as_part,
                                        $object_assertion_type,
                                    )),
                            );

                            if (count($remaining_as_types) !== count($existing_var_type_part->as->getAtomicTypes())) {
                                $existing_var_type->removeType($part_name);

                                if ($remaining_as_types) {
                                    $existing_var_type->addType(
                                        $existing_var_type_part->replaceAs(new Union($remaining_as_types)),
                                    );
                                }

                                continue;
                            }
                        }

                        if (!$existing_var_type_part->isObjectType()
                            || ($late_static_assertion && !self::isLateStatic($existing_var_type_part))
                        ) {
                            continue;
                        }

                        $forward_comparison_result = new TypeComparisonResult();
                        $reverse_comparison_result = new TypeComparisonResult();

                        // a containment that recorded type-variable bounds is
                        // provisional (the variable's constraints reconcile at
                        // the end of the function-like), so it cannot
                        // definitively eliminate a type here
                        if (!$existing_var_type_part instanceof TTemplateParam
                            && ($subclass_of === null
                                || !AssertionReconciler::mayBeOfTheClassItself(
                                    $codebase,
                                    $existing_var_type_part,
                                    $subclass_of,
                                ))
                            && AtomicTypeComparator::isContainedBy(
                                $codebase,
                                $existing_var_type_part,
                                $object_assertion_type,
                                false,
                                false,
                                $forward_comparison_result,
                            )) {
                            if (!$forward_comparison_result->type_variable_lower_bounds
                                && !$forward_comparison_result->type_variable_upper_bounds
                            ) {
                                $existing_var_type->removeType($part_name);
                            }
                        } elseif (!$is_direct_hit
                            && AtomicTypeComparator::isContainedBy(
                                $codebase,
                                $object_assertion_type,
                                $existing_var_type_part,
                                false,
                                false,
                                $reverse_comparison_result,
                            )
                        ) {
                            if (!$reverse_comparison_result->type_variable_lower_bounds
                                && !$reverse_comparison_result->type_variable_upper_bounds
                            ) {
                                $existing_var_type->different = true;
                            }
                        }
                    }
                }
            }
        }

        $existing_var_type = $existing_var_type->freeze();

        if ($assertion instanceof IsNotIdentical
            && ($key !== '$this'
                || !($statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer))
        ) {
            $assertion_type = new Union([$assertion->type]);

            if ($key
                && $code_location
                && !UnionTypeComparator::canExpressionTypesBeIdentical(
                    $statements_analyzer->codebase,
                    $existing_var_type,
                    $assertion_type,
                )
            ) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $key,
                    $assertion,
                    true,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }
        }

        if ($existing_var_type->isUnionEmpty()) {
            // code analysed for another class than its own (a trait, a constructor inherited by the analysed class)
            // can have branches that only that class never reaches
            if ($key === '$this' && self::isAnalysedForAnotherClass($statements_analyzer, $original_var_type)) {
                // the branch initialises nothing of that class (see getThisOfAnotherClass()), unless it is the checked
                // one: `is_subclass_of($this, self::class)` is false
                return $statements_analyzer->collects_initializations
                    && !($assertion instanceof IsNotAClass
                        && isset($original_var_type->getAtomicTypes()[$assertion->type->getKey()]))
                    ? Type::getNever()
                    : $original_var_type;
            }

            if ($key && $code_location && !$is_equality) {
                // the type before the negation removed its atoms tells where they come from
                self::triggerIssueForImpossible(
                    $original_var_type,
                    $old_var_type_string,
                    $key,
                    $assertion,
                    false,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

            return Type::getNever();
        }

        return $existing_var_type;
    }

    /**
     * @param  string[]   $suppressed_issues
     * @param  Reconciler::RECONCILIATION_*      $failed_reconciliation
     */
    private static function reconcileNotInArray(
        StatementsAnalyzer $statements_analyzer,
        NotInArray $assertion,
        Union $existing_var_type,
        string $old_var_type_string,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $inside_loop,
    ): Union {
        $is_redundant = SimpleAssertionReconciler::getTypeInArray(
            $statements_analyzer->codebase,
            $existing_var_type,
            $assertion->type,
        ) === null;

        $result_type = $existing_var_type;

        if (!$is_redundant) {
            foreach ($assertion->always_held?->getAtomicTypes() ?? [] as $held_type) {
                if ($result_type->isUnionEmpty() || $result_type->isNever()) {
                    break;
                }

                // the needle may not be this value but another one of the array: only the whole is reported
                $ignored_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $result_type = self::reconcile(
                    $statements_analyzer,
                    $held_type instanceof TNull || $held_type instanceof TTrue || $held_type instanceof TFalse
                        ? new IsNotType($held_type)
                        : new IsNotIdentical($held_type),
                    $result_type,
                    $result_type->getId(),
                    $key,
                    $negated,
                    null,
                    $suppressed_issues,
                    $ignored_failed_reconciliation,
                    $inside_loop,
                );
            }
        }

        if ($is_redundant || $result_type->isUnionEmpty() || $result_type->isNever()) {
            if ($key !== null && $code_location !== null) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $key,
                    $assertion,
                    $is_redundant,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            // a needle that is never in the array leaves the type as it is: the check is only redundant
            $failed_reconciliation = $result_type->isUnionEmpty() || $result_type->isNever()
                ? Reconciler::RECONCILIATION_EMPTY
                : Reconciler::RECONCILIATION_REDUNDANT;
        }

        return $result_type;
    }

    /**
     * @param  TLiteralInt|TLiteralString|TLiteralFloat|TEnumCase $assertion_type
     * @param  string[]   $suppressed_issues
     */
    private static function handleLiteralNegatedEquality(
        StatementsAnalyzer $statements_analyzer,
        Assertion $assertion,
        Atomic $assertion_type,
        Union $existing_var_type,
        string $old_var_type_string,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
    ): Union {
        $existing_var_type = $existing_var_type->getBuilder();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $redundant = true;
        $did_match_literal_type = false;

        $scalar_var_type = null;

        if ($assertion_type instanceof TLiteralInt) {
            if ($existing_var_type->hasInt()) {
                if ($existing_var_type->getLiteralInts()) {
                    $did_match_literal_type = true;

                    if ($existing_var_type->removeType($assertion_type->getKey())) {
                        $redundant = false;
                    }
                }

                $existing_range_types = $existing_var_type->getRangeInts();

                foreach ($existing_range_types as $int_key => $literal_type) {
                    if ($literal_type->contains($assertion_type->value)) {
                        $redundant = false;
                        $existing_var_type->removeType($int_key);
                        if ($assertion_type->value > PHP_INT_MIN
                            && ($literal_type->min_bound === null
                                || $literal_type->min_bound <= $assertion_type->value - 1)
                        ) {
                            $existing_var_type->addType(new Type\Atomic\TIntRange(
                                $literal_type->min_bound,
                                $assertion_type->value - 1,
                                dependent_list_key: $literal_type->dependent_list_key,
                            ));
                        }
                        if ($assertion_type->value < PHP_INT_MAX
                            && ($literal_type->max_bound === null
                                || $literal_type->max_bound >= $assertion_type->value + 1)
                        ) {
                            $existing_var_type->addType(new Type\Atomic\TIntRange(
                                $assertion_type->value + 1,
                                $literal_type->max_bound,
                                dependent_list_key: $literal_type->dependent_list_key,
                            ));
                        }
                    }
                }

                if (isset($existing_var_type->getAtomicTypes()['int'])
                    && $existing_var_type->getAtomicTypes()['int']::class === Type\Atomic\TInt::class
                ) {
                    $redundant = false;
                    //this may be used to generate a range containing any int except the one that was asserted against
                    //but this is failing some tests
                    /*$existing_var_type->removeType('int');
                    $existing_var_type->addType(new Type\Atomic\TIntRange(null, $assertion_type->value - 1));
                    $existing_var_type->addType(new Type\Atomic\TIntRange($assertion_type->value + 1, null));*/
                }
            } else {
                $scalar_var_type = $assertion_type;
            }
        } elseif ($assertion_type instanceof TLiteralString) {
            if ($existing_var_type->hasString()) {
                if ($existing_var_type->getLiteralStrings()) {
                    $did_match_literal_type = true;

                    // PHP compares two numeric strings by their numbers: `"1" == "01"`
                    $php_version_id = $statements_analyzer->codebase->analysis_php_version_id;

                    if ($assertion instanceof IsNotLooselyEqual
                        && AssertionReconciler::isNumericString($assertion_type->value, $php_version_id)
                    ) {
                        foreach ($existing_var_type->getLiteralStrings() as $literal_key => $literal_string) {
                            /** @psalm-suppress LooseEqualityComparison compares two numeric strings as == does */
                            if (AssertionReconciler::isNumericString($literal_string->value, $php_version_id)
                                && $literal_string->value == $assertion_type->value
                            ) {
                                $existing_var_type->removeType($literal_key);
                                $redundant = false;
                            }
                        }
                    }

                    if ($existing_var_type->removeType($assertion_type->getKey())
                        || UnionTypeComparator::canExpressionTypesBeIdentical(
                            $statements_analyzer->codebase,
                            $existing_var_type->freeze(),
                            new Union([$assertion_type]),
                        )
                    ) {
                        $redundant = false;
                    }
                } elseif ($assertion_type->value === ""&& $existing_var_type->hasType('string')) {
                    $string_type = $existing_var_type->getAtomicTypes()['string'];
                    if ($string_type::class === TString::class) {
                        $existing_var_type->addType(new TNonEmptyString());
                    } elseif ($string_type::class === TLowercaseString::class) {
                        $existing_var_type->addType(new TNonEmptyLowercaseString());
                    } elseif ($string_type::class === TNonspecificLiteralString::class) {
                        $existing_var_type->addType(new TNonEmptyNonspecificLiteralString());
                    }
                } elseif ($assertion_type->value === "0") {
                    // a non-empty string that is not "0" is not falsy
                    foreach ($existing_var_type->getAtomicTypes() as $existing_key => $existing_atomic) {
                        $refinements = $existing_atomic instanceof TString
                            && !$existing_atomic instanceof TLiteralString
                                ? StringRefinement::get($existing_atomic)
                                : null;

                        if ($refinements === null
                            || ($refinements & StringRefinement::NON_EMPTY) === 0
                            || ($refinements & StringRefinement::NON_FALSY) !== 0
                        ) {
                            continue;
                        }

                        $non_falsy = StringRefinement::getType($refinements | StringRefinement::NON_FALSY);

                        if ($non_falsy !== null) {
                            $existing_var_type->removeType($existing_key);
                            $existing_var_type->addType($non_falsy);
                        }
                    }
                }
            } elseif ($assertion_type::class === TLiteralString::class) {
                $scalar_var_type = $assertion_type;
            }
        } elseif ($assertion_type instanceof TLiteralFloat) {
            if ($existing_var_type->hasFloat()) {
                if ($existing_var_type->getLiteralFloats()) {
                    $did_match_literal_type = true;

                    // -0.0 is identical to 0.0, and `NAN` to no value, itself included
                    foreach ($existing_var_type->getLiteralFloats() as $float_key => $literal_float) {
                        if ($literal_float->value === $assertion_type->value) {
                            $existing_var_type->removeType($float_key);
                            $redundant = false;
                        }
                    }
                }
            } else {
                $scalar_var_type = $assertion_type;
            }
        } else {
            $fq_enum_name = $assertion_type->value;
            $case_name = $assertion_type->case_name;

            foreach ($existing_var_type->getAtomicTypes() as $atomic_key => $atomic_type) {
                if ($atomic_type::class === TNamedObject::class
                    && $atomic_type->value === $fq_enum_name
                ) {
                    $codebase = $statements_analyzer->codebase;

                    $enum_storage = $codebase->classlike_storage_provider->get($fq_enum_name);

                    if (!$enum_storage->is_enum || !$enum_storage->enum_cases) {
                        $scalar_var_type = $assertion_type;
                    } else {
                        $existing_var_type->removeType($atomic_type->getKey());
                        $redundant = false;

                        foreach ($enum_storage->enum_cases as $alt_case_name => $_) {
                            if ($alt_case_name === $case_name) {
                                continue;
                            }

                            $existing_var_type->addType(new TEnumCase($fq_enum_name, $alt_case_name));
                        }
                    }
                } elseif ($atomic_type instanceof TEnumCase
                    && $atomic_type->value === $fq_enum_name
                    && $atomic_type->case_name !== $case_name
                ) {
                    $did_match_literal_type = true;
                } elseif ($atomic_key === $assertion_type->getKey()) {
                    $existing_var_type->removeType($assertion_type->getKey());
                    $redundant = false;
                }
            }
        }

        $removed_bool_or_null = false;

        if ($assertion instanceof IsNotLooselyEqual && !$assertion_type instanceof TEnumCase) {
            foreach ($existing_var_type->getAtomicTypes() as $atomic_key => $atomic_type) {
                if (!$atomic_type instanceof TBool && !$atomic_type instanceof TNull) {
                    continue;
                }

                $loosely_equal = AssertionReconciler::getLooselyEqualBoolsAndNull($assertion_type, [$atomic_type]);

                if ($loosely_equal === []) {
                    continue;
                }

                $existing_var_type->removeType($atomic_key);
                $redundant = false;
                $removed_bool_or_null = true;

                if ($atomic_type::class === TBool::class) {
                    $existing_var_type->addType($loosely_equal[0] instanceof TTrue ? new TFalse() : new TTrue());
                }
            }
        }

        if ($assertion instanceof IsNotLooselyEqual
            && ($assertion_type instanceof TLiteralInt
                || $assertion_type instanceof TLiteralString
                || $assertion_type instanceof TLiteralFloat)
        ) {
            // `7 == '7'`: a scalar of another kind, or an object with `__toString()`, can be loosely equal
            foreach ($existing_var_type->getAtomicTypes() as $atomic_type) {
                if (($atomic_type instanceof Atomic\Scalar
                        && !$atomic_type instanceof TBool
                        && !($assertion_type instanceof TLiteralInt && $atomic_type instanceof TInt)
                        && !($assertion_type instanceof TLiteralString && $atomic_type instanceof TString)
                        && !($assertion_type instanceof TLiteralFloat && $atomic_type instanceof TFloat)
                        && (!($atomic_type instanceof TLiteralInt
                                || $atomic_type instanceof TLiteralString
                                || $atomic_type instanceof TLiteralFloat)
                            || $statements_analyzer->codebase->analysis_php_version_id < 80_000
                            || AssertionReconciler::isLooselyEqualScalar(
                                $atomic_type->value,
                                $assertion_type->value,
                                $statements_analyzer->codebase->analysis_php_version_id,
                            )))
                    || ($assertion_type instanceof TLiteralString
                        && SimpleAssertionReconciler::canBeStringableObject(
                            $statements_analyzer->codebase,
                            $atomic_type,
                        ))
                ) {
                    $redundant = false;
                    break;
                }
            }
        }

        $existing_var_type = $existing_var_type->freeze();

        $always_equal = $removed_bool_or_null && $existing_var_type->isUnionEmpty();

        if ($key && $code_location) {
            if (($did_match_literal_type
                    && ($redundant || count($existing_var_atomic_types) === 1))
                || $always_equal
            ) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $key,
                    $assertion,
                    $redundant,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            } elseif ($scalar_var_type
                && $assertion instanceof IsNotIdentical
                && ($key !== '$this'
                    || !($statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer))
            ) {
                if (!UnionTypeComparator::canExpressionTypesBeIdentical(
                    $statements_analyzer->codebase,
                    $existing_var_type,
                    new Union([$scalar_var_type]),
                )) {
                    self::triggerIssueForImpossible(
                        $existing_var_type,
                        $old_var_type_string,
                        $key,
                        $assertion,
                        true,
                        $negated,
                        $code_location,
                        $suppressed_issues,
                    );
                }
            }
        }

        return $always_equal ? Type::getNever() : $existing_var_type;
    }

    /**
     * @psalm-pure
     */
    private static function isLateStatic(?Atomic $type): bool
    {
        return $type instanceof TNamedObject && $type->is_static;
    }
}
