<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\CodeLocation;
use Psalm\Codebase;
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
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Reconciler;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;

use function array_any;
use function count;
use function is_nan;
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

        $codebase = $statements_analyzer->codebase;

        // the type that the issues name
        $old_var_type = $existing_var_type;

        $existing_var_type = ClosedInheritanceToUnion::map($existing_var_type, $codebase);

        if ($assertion instanceof DoesNotHaveArrayValue) {
            return ArrayValueAssertionReconciler::reconcile(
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
                $old_var_type,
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

        // the types left are named, not the alias
        if ($existing_var_type instanceof RecursiveUnion) {
            $existing_var_type = $existing_var_type->getBuilder()->freeze();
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
                $old_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        $simple_negated_type = SimpleNegatedAssertionReconciler::reconcile(
            $codebase,
            $assertion,
            $existing_var_type,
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

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();
        $existing_var_type = $existing_var_type->getBuilder();

        $asserts_traversable = !$is_equality
            && $assertion_type instanceof TNamedObject
            && strtolower($assertion_type->value) === 'traversable';

        // the array an iterable may be is countable and isn't an object, the Traversable may be either
        if (($asserts_traversable || $assertion instanceof IsNotCountable)
            && isset($existing_var_atomic_types['iterable'])
            && $existing_var_atomic_types['iterable'] instanceof TIterable
        ) {
            $existing_var_type->removeType('iterable');

            foreach (AtomicParts::splitIterable($existing_var_atomic_types['iterable'], $codebase) as $part) {
                $existing_var_type->addType($part);
            }
        }

        if (($assertion instanceof IsNotType
                && $assertion_type instanceof TIterable
                && $assertion_type->type_params[1]->isMixed()
                // an array is not an instance of the intersected types
                && !$assertion_type->extra_types)
            || $assertion instanceof IsNotCountable
        ) {
            $existing_var_type->removeType('array');
        }

        // `is_subclass_of()` is false for the class itself: only its subclasses are ruled out
        $subclass_of = $assertion instanceof IsNotAClass
            && $assertion->strict_subclass
            && $assertion_type instanceof TNamedObject
                ? $assertion_type
                : null;

        if (!$is_equality && $subclass_of === null && $assertion_type instanceof TNamedObject) {
            // no other class can implement DateTimeInterface
            if (($assertion_type->value === 'DateTime' || $assertion_type->value === 'DateTimeImmutable')
                && !$assertion_type->extra_types
                && isset($existing_var_atomic_types['DateTimeInterface'])
            ) {
                $existing_var_type->removeType('DateTimeInterface');
                $existing_var_type->addType(new TNamedObject(
                    $assertion_type->value === 'DateTime' ? 'DateTimeImmutable' : 'DateTime',
                ));

                return $existing_var_type->freeze();
            }

            // the cases of an enum are of its late static class too, which the comparison below can't tell
            if (!$assertion_type instanceof TEnumCase) {
                foreach ($existing_var_type->getAtomicTypes() as $atomic_key => $type) {
                    if ($type instanceof TEnumCase && $type->value === $assertion_type->value) {
                        $existing_var_type->removeType($atomic_key);
                    }
                }
            }
        }

        if (($assertion_type instanceof TNonEmptyString
                || $assertion_type instanceof TNonEmptyNonspecificLiteralString)
            && $existing_var_type->hasString()
        ) {
            // do nothing
        } elseif ($assertion instanceof IsClassNotEqual) {
            // an object of a final class is of exactly that class: one whose class isn't that one is not of it. A trait
            // is analysed for each class using it, so that class being final says nothing of the code of the trait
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
        } elseif (!$is_equality && $assertion_type !== null) {
            // a wider type of the same key is no direct hit: `string` stays where `lowercase-string` is negated
            $same_key_type = $existing_var_type->getAtomicTypes()[$assertion_type->getKey()] ?? null;

            // `static` is the class called, maybe a child: only an object of that same late static class is one
            $late_static_assertion = $assertion_type instanceof TNamedObject && $assertion_type->is_static;

            $is_direct_hit = $subclass_of === null
                && $same_key_type !== null
                // the key of an array, an iterable or a generic object doesn't tell its type params apart
                && (($same_key_type::class === $assertion_type::class
                    && !$assertion_type instanceof TArray
                    && !$assertion_type instanceof TKeyedArray
                    && !$assertion_type instanceof TIterable
                    && !$assertion_type instanceof TGenericObject
                    && !$assertion_type instanceof TObjectWithProperties)
                    || AtomicTypeComparator::isContainedBy($codebase, $same_key_type, $assertion_type))
                && (!$late_static_assertion || self::isLateStatic($same_key_type))
                && $existing_var_type->removeType($assertion_type->getKey());

            // a part the asserted type holds whole is not what the value is (`!array_is_list()` of a list): the parts
            // of another key (`int<1, max>` of `non-empty-scalar`) are no direct hit; the objects go deeper below
            if (!$assertion_type instanceof TNamedObject
                && !$assertion_type instanceof TObjectWithProperties
                && !$assertion_type instanceof TTemplateParam
            ) {
                foreach ($existing_var_type->getAtomicTypes() as $part_key => $existing_var_type_part) {
                    if (!$existing_var_type_part instanceof TTemplateParam
                        && AtomicTypeComparator::isContainedBy($codebase, $existing_var_type_part, $assertion_type)
                    ) {
                        $existing_var_type->removeType($part_key);
                    }
                }
            }

            // go deeper than the direct hit, eliminating subtypes: an object that is Traversable is iterable, with
            // the same key and value types
            $object_assertion_type = $assertion_type instanceof TIterable
                ? (new TGenericObject('Traversable', $assertion_type->type_params))
                    ->setIntersectionTypes($assertion_type->extra_types)
                : $assertion_type;

            if ($object_assertion_type instanceof TNamedObject) {
                $allow_string = $assertion instanceof IsNotAClass
                    && $assertion->allow_string
                    && $assertion->allow_string_certain;
                $template_type_map = $statements_analyzer->getTemplateTypeMap() ?? [];

                foreach ($existing_var_type->getAtomicTypes() as $part_name => $existing_var_type_part) {
                    if ($existing_var_type_part instanceof TTemplateParam) {
                        // the objects (or class-strings when allowed) the assertion excludes can't be what the
                        // template is bound to either
                        [$narrowed_template, $as_changed, $as_has_reverse_match] = self::narrowTemplateParamBounds(
                            $codebase,
                            $existing_var_type_part,
                            $object_assertion_type,
                            $subclass_of,
                            $allow_string,
                            $late_static_assertion,
                            $is_direct_hit,
                            $template_type_map,
                        );

                        if ($as_changed) {
                            $existing_var_type->removeType($part_name);

                            if ($narrowed_template !== null) {
                                $existing_var_type->addType($narrowed_template);
                            }

                            continue;
                        }

                        if ($as_has_reverse_match) {
                            $existing_var_type->different = true;
                        }
                    }

                    if ($allow_string && $existing_var_type_part instanceof TTemplateParamClass) {
                        $narrowed = self::narrowTemplateParamClassBounds(
                            $codebase,
                            $existing_var_type_part,
                            $object_assertion_type,
                            $subclass_of,
                            $late_static_assertion,
                            $is_direct_hit,
                            $template_type_map,
                        );

                        if ($narrowed !== null) {
                            [$narrowed_type, $bound_changed, $has_reverse_match] = $narrowed;

                            if ($bound_changed) {
                                $existing_var_type->removeType($part_name);

                                if ($narrowed_type !== null) {
                                    $existing_var_type->addType($narrowed_type);
                                }
                            } elseif ($has_reverse_match) {
                                $existing_var_type->different = true;
                            }

                            continue;
                        }
                    }

                    $comparable_part = null;
                    if ($existing_var_type_part->isObjectType()) {
                        $comparable_part = $existing_var_type_part;
                    } elseif ($allow_string
                        && ($existing_var_type_part instanceof TClassString
                            || $existing_var_type_part instanceof TLiteralClassString)
                    ) {
                        $comparable_part = self::getClassStringNamedObject($existing_var_type_part);
                        if ($comparable_part === null) {
                            $existing_var_type->different = true;
                            continue;
                        }
                    }

                    if ($comparable_part === null
                        || ($late_static_assertion && !self::isLateStatic($comparable_part))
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
                            $comparable_part,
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
                            $comparable_part,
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

        $existing_var_type = $existing_var_type->freeze();

        if ($assertion instanceof IsNotIdentical) {
            self::reportIfNeverIdentical(
                $statements_analyzer,
                $assertion,
                $existing_var_type,
                $old_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        if ($existing_var_type->isUnionEmpty()) {
            // code analysed for another class than its own (a trait, a constructor inherited by the analysed class)
            // can have branches that only that class never reaches
            if ($key === '$this' && self::isAnalysedForAnotherClass($statements_analyzer, $original_var_type)) {
                $trait_analyzer = $statements_analyzer->getSource()->getSource();

                // `!$this instanceof Order` in a trait used by `Order` and by `Invoice` is run for `Invoice`: the
                // branch is analysed as for `Invoice` too, whose analysis of the trait reports what it finds there
                if (!$statements_analyzer->collects_initializations
                    && $assertion instanceof IsNotType
                    && $assertion->type instanceof TNamedObject
                    && $trait_analyzer instanceof TraitAnalyzer
                ) {
                    $other_users = $trait_analyzer->getUsersNotOf(
                        $statements_analyzer->codebase,
                        $assertion->type->value,
                    );
                    $intersected_parts = [];

                    foreach ($original_var_type->getAtomicTypes() as $this_atomic) {
                        if (!$this_atomic instanceof TNamedObject) {
                            continue;
                        }

                        foreach ($other_users as $other_user) {
                            $intersected_parts[] = $this_atomic->addIntersectionType(new TNamedObject($other_user));
                        }
                    }

                    if ($intersected_parts !== []) {
                        return new Union($intersected_parts);
                    }
                }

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
                    $old_var_type->getId(),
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
        Union $old_var_type,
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
                    $held_type instanceof TNull || $held_type instanceof TBool
                        ? new IsNotType($held_type)
                        : new IsNotIdentical($held_type),
                    $result_type,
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
                    $old_var_type->getId(),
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
     * @param  string[]   $suppressed_issues
     */
    private static function handleLiteralNegatedEquality(
        StatementsAnalyzer $statements_analyzer,
        Assertion $assertion,
        TLiteralInt|TLiteralString|TLiteralFloat|TEnumCase $assertion_type,
        Union $existing_var_type,
        Union $old_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $existing_types = $existing_var_type->getAtomicTypes();
        $is_loose = $assertion instanceof IsNotLooselyEqual;

        if ($assertion_type instanceof TLiteralInt) {
            $has_kind_of_literal = $existing_var_type->hasInt();
            $has_literals = $existing_var_type->getLiteralInts() !== [];
            $types = self::removeInt($existing_types, $assertion_type);
        } elseif ($assertion_type instanceof TLiteralString) {
            $has_kind_of_literal = $existing_var_type->hasString() || $assertion_type::class !== TLiteralString::class;
            $has_literals = $existing_var_type->getLiteralStrings() !== [];
            $types = self::removeString(
                $existing_types,
                $assertion_type,
                $is_loose,
                $codebase->analysis_php_version_id,
            );

            // the class-string of a final class is the name of that class
            foreach ($types as $type_key => $type) {
                if ($type::class === TClassString::class
                    && $type->as_type !== null
                    && $type->as_type->extra_types === []
                    && strtolower($type->as_type->value) === strtolower($assertion_type->value)
                    && $codebase->classlike_storage_provider->has($type->as_type->value)
                    && $codebase->classlike_storage_provider->get($type->as_type->value)->final
                ) {
                    unset($types[$type_key]);
                }
            }
        } elseif ($assertion_type instanceof TLiteralFloat) {
            $has_kind_of_literal = $existing_var_type->hasFloat();
            $has_literals = $existing_var_type->getLiteralFloats() !== [];
            $types = self::removeFloat($existing_types, $assertion_type);
        } else {
            $has_kind_of_literal = true;
            $has_literals = array_any(
                $existing_types,
                static fn(Atomic $type): bool => $type instanceof TEnumCase
                    && $type->value === $assertion_type->value
                    && $type->case_name !== $assertion_type->case_name,
            );
            $types = self::removeEnumCase($existing_types, $assertion_type, $codebase);
        }

        // whether the value may be the literal, or loosely equal to it
        $may_be_equal = $types !== $existing_types;
        $always_equal = false;

        if ($is_loose && !$assertion_type instanceof TEnumCase) {
            $other_types = self::removeLooselyEqualBoolsAndNull($types, $assertion_type);
            $always_equal = $other_types === [] && $types !== [];
            $may_be_equal = $may_be_equal
                || $other_types !== $types
                || self::hasLooselyEqualTypeOfAnotherKind($codebase, $types, $assertion_type);
            $types = $other_types;
        }

        $narrowed_type = $existing_var_type;

        if ($types !== $existing_types) {
            $builder = $existing_var_type->getBuilder()->setTypes($types === [] ? [new TNever()] : $types);
            $builder->from_docblock = $existing_var_type->from_docblock;
            $narrowed_type = $builder->freeze();
        }

        if ($has_literals
            && $key
            && $code_location
            // `NAN` is not identical to itself
            && !($assertion_type instanceof TLiteralFloat && is_nan($assertion_type->value))
        ) {
            // the literals may not be the only types that hold the value (`1|T`)
            $may_be_equal = $may_be_equal || UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                $existing_var_type,
                new Union([$assertion_type]),
            );
        }

        if ($always_equal || ($has_literals && (!$may_be_equal || count($existing_types) === 1))) {
            if ($key && $code_location) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type->getId(),
                    $key,
                    $assertion,
                    !$may_be_equal,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }
        } elseif (!$has_kind_of_literal && $assertion instanceof IsNotIdentical) {
            self::reportIfNeverIdentical(
                $statements_analyzer,
                $assertion,
                $narrowed_type,
                $old_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        return $narrowed_type;
    }

    /**
     * @param array<string, Atomic> $types
     * @return array<string, Atomic>
     * @psalm-pure
     */
    private static function removeInt(array $types, TLiteralInt $int): array
    {
        $value = $int->value;

        foreach ($types as $key => $type) {
            if ($type instanceof TLiteralInt && $type->value === $value) {
                unset($types[$key]);
            } elseif ($type instanceof TIntRange && $type->contains($value)) {
                unset($types[$key]);

                if ($type->min_bound !== $value && $value !== PHP_INT_MIN) {
                    $below = $type->setBounds($type->min_bound, $value - 1);
                    $types[$below->getKey()] = $below;
                }

                if ($type->max_bound !== $value && $value !== PHP_INT_MAX) {
                    $above = $type->setBounds($value + 1, $type->max_bound);
                    $types[$above->getKey()] = $above;
                }
            }
        }

        return $types;
    }

    /**
     * @param array<string, Atomic> $types
     * @return array<string, Atomic>
     * @psalm-pure
     */
    private static function removeString(
        array $types,
        TLiteralString $string,
        bool $is_loose,
        int $analysis_php_version_id,
    ): array {
        // a string that is not "" is non-empty, and a non-empty string that is not "0" is not falsy
        $refinement = match ($string->value) {
            '' => StringRefinement::NON_EMPTY,
            '0' => StringRefinement::NON_FALSY,
            default => null,
        };

        foreach ($types as $key => $type) {
            if ($type instanceof TLiteralString) {
                if ($key === $string->getKey()
                    || ($is_loose && AssertionReconciler::isLooselyEqualScalar(
                        $type->value,
                        $string->value,
                        $analysis_php_version_id,
                    ))
                ) {
                    unset($types[$key]);
                }

                continue;
            }

            $refinements = $refinement !== null && $type instanceof TString ? StringRefinement::get($type) : null;

            if ($refinements === null
                || ($refinements & $refinement) !== 0
                || ($refinement === StringRefinement::NON_FALSY && ($refinements & StringRefinement::NON_EMPTY) === 0)
            ) {
                continue;
            }

            $refined_type = StringRefinement::getType($refinements | $refinement);

            if ($refined_type !== null) {
                unset($types[$key]);
                $types[$refined_type->getKey()] = $refined_type;
            }
        }

        return $types;
    }

    /**
     * @param array<string, Atomic> $types
     * @return array<string, Atomic>
     * @psalm-pure
     */
    private static function removeFloat(array $types, TLiteralFloat $float): array
    {
        foreach ($types as $key => $type) {
            // -0.0 is identical to 0.0, and `NAN` to no value, itself included
            if ($type instanceof TLiteralFloat && $type->value === $float->value) {
                unset($types[$key]);
            }
        }

        return $types;
    }

    /**
     * @param array<string, Atomic> $types
     * @return array<string, Atomic>
     * @psalm-mutation-free
     */
    private static function removeEnumCase(
        array $types,
        TEnumCase $enum_case,
        Codebase $codebase,
    ): array {
        foreach ($types as $key => $type) {
            if ($key === $enum_case->getKey()) {
                unset($types[$key]);
            } elseif ($type::class === TNamedObject::class && $type->value === $enum_case->value) {
                $enum_storage = $codebase->classlike_storage_provider->get($enum_case->value);

                if (!$enum_storage->is_enum || !$enum_storage->enum_cases) {
                    continue;
                }

                unset($types[$key]);

                foreach ($enum_storage->enum_cases as $case_name => $_) {
                    if ($case_name !== $enum_case->case_name) {
                        $other_case = new TEnumCase($enum_case->value, $case_name);
                        $types[$other_case->getKey()] = $other_case;
                    }
                }
            }
        }

        return $types;
    }

    /**
     * @param array<string, Atomic> $types
     * @return array<string, Atomic>
     * @psalm-pure
     */
    private static function removeLooselyEqualBoolsAndNull(
        array $types,
        TLiteralInt|TLiteralString|TLiteralFloat $literal,
    ): array {
        foreach ($types as $key => $type) {
            if (!$type instanceof TBool && !$type instanceof TNull) {
                continue;
            }

            $loosely_equal = AssertionReconciler::getLooselyEqualBoolsAndNull($literal, [$type]);

            if ($loosely_equal === []) {
                continue;
            }

            unset($types[$key]);

            if ($type::class === TBool::class) {
                $other_bool = $loosely_equal[0] instanceof TTrue ? new TFalse() : new TTrue();
                $types[$other_bool->getKey()] = $other_bool;
            }
        }

        return $types;
    }

    /**
     * Whether a value of another kind than the literal can be loosely equal to it: `7 == '7'`, `1 == new Foo`
     *
     * @param array<string, Atomic> $types
     */
    private static function hasLooselyEqualTypeOfAnotherKind(
        Codebase $codebase,
        array $types,
        TLiteralInt|TLiteralString|TLiteralFloat $literal,
    ): bool {
        return array_any(
            $types,
            static fn(Atomic $type): bool => match (true) {
                $type instanceof TInt && $literal instanceof TLiteralInt,
                $type instanceof TString && $literal instanceof TLiteralString,
                $type instanceof TFloat && $literal instanceof TLiteralFloat => false,
                $type instanceof TLiteralInt,
                $type instanceof TLiteralString,
                $type instanceof TLiteralFloat => AssertionReconciler::isLooselyEqualScalar(
                    $type->value,
                    $literal->value,
                    $codebase->analysis_php_version_id,
                ),
                default => !AssertionReconciler::isNeverLooselyEqualToScalar($codebase, $type, $literal),
            },
        );
    }

    /**
     * @param  string[]   $suppressed_issues
     */
    private static function reportIfNeverIdentical(
        StatementsAnalyzer $statements_analyzer,
        IsNotIdentical $assertion,
        Union $existing_var_type,
        Union $old_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        if ($key !== null
            && $code_location
            && ($key !== '$this' || !($statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer))
            && !UnionTypeComparator::canExpressionTypesBeIdentical(
                $statements_analyzer->codebase,
                $existing_var_type,
                new Union([$assertion->type]),
            )
        ) {
            self::triggerIssueForImpossible(
                $existing_var_type,
                $old_var_type->getId(),
                $key,
                $assertion,
                true,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }
    }

    /**
     * @psalm-pure
     */
    private static function isLateStatic(?Atomic $type): bool
    {
        return $type instanceof TNamedObject && $type->is_static;
    }

    /**
     * @psalm-pure
     */
    private static function getClassStringNamedObject(Atomic $type): ?TNamedObject
    {
        if ($type instanceof TClassString) {
            return $type->as_type;
        }

        if ($type instanceof TLiteralClassString) {
            return new TNamedObject($type->value);
        }

        return null;
    }

    /**
     * Narrows a TTemplateParam's upper bound by excluding or narrowing parts matched by the negated assertion.
     *
     * Returns [narrowed_template_or_null, changed, has_reverse_match].
     *
     * @param array<string, array<string, Union>> $template_type_map
     * @return array{?TTemplateParam, bool, bool}
     */
    private static function narrowTemplateParamBounds(
        Codebase $codebase,
        TTemplateParam $template_param,
        TNamedObject $object_assertion_type,
        ?TNamedObject $subclass_of,
        bool $allow_string,
        bool $late_static_assertion,
        bool $is_direct_hit,
        array $template_type_map,
    ): array {
        $remaining_as_types = [];
        $as_changed = false;
        $as_has_reverse_match = false;

        foreach ($template_param->as->getAtomicTypes() as $as_part) {
            if ($allow_string && $as_part instanceof TTemplateParamClass) {
                $narrowed = self::narrowTemplateParamClassBounds(
                    $codebase,
                    $as_part,
                    $object_assertion_type,
                    $subclass_of,
                    $late_static_assertion,
                    $is_direct_hit,
                    $template_type_map,
                );

                if ($narrowed !== null) {
                    [$narrowed_type, $bound_changed, $bound_has_reverse_match] = $narrowed;
                    $as_changed = $as_changed || $bound_changed;
                    $as_has_reverse_match = $as_has_reverse_match || $bound_has_reverse_match;
                    if ($narrowed_type !== null) {
                        $remaining_as_types[] = $narrowed_type;
                    }

                    continue;
                }
            }

            $comparable_as_part = $as_part instanceof TNamedObject
                ? $as_part
                : ($allow_string ? self::getClassStringNamedObject($as_part) : null);

            if ($comparable_as_part !== null
                && (!$late_static_assertion || self::isLateStatic($comparable_as_part))
                && ($subclass_of === null
                    || !AssertionReconciler::mayBeOfTheClassItself(
                        $codebase,
                        $as_part,
                        $subclass_of,
                    ))
                && AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $comparable_as_part,
                    $object_assertion_type,
                )
            ) {
                $as_changed = true;

                continue;
            }

            $remaining_as_types[] = $as_part;
        }

        if (!$as_changed) {
            return [$template_param, false, $as_has_reverse_match];
        }

        return [
            $remaining_as_types !== [] ? $template_param->replaceAs(new Union($remaining_as_types)) : null,
            true,
            false,
        ];
    }

    /**
     * Narrows a multi-bound TTemplateParamClass by excluding bounds matched by the negated assertion.
     *
     * Returns null when the template class-string is not multi-bound; otherwise returns
     * [narrowed_type_or_null, changed, has_reverse_match].
     *
     * @param array<string, array<string, Union>> $template_type_map
     * @return ?array{?TTemplateParamClass, bool, bool}
     */
    private static function narrowTemplateParamClassBounds(
        Codebase $codebase,
        TTemplateParamClass $type,
        TNamedObject $object_assertion_type,
        ?TNamedObject $subclass_of,
        bool $late_static_assertion,
        bool $is_direct_hit,
        array $template_type_map,
    ): ?array {
        $bound_classes = $type->getBoundClasses(
            $template_type_map[$type->param_name][$type->defining_class] ?? null,
        );

        if ($bound_classes === null) {
            return null;
        }

        $remaining_bounds = [];
        $has_reverse_match = false;

        foreach ($bound_classes as $bound) {
            $reverse_comparison_result = new TypeComparisonResult();

            if (self::isClassStringBoundExcluded(
                $codebase,
                $bound,
                $object_assertion_type,
                $subclass_of,
                $late_static_assertion,
            )) {
                continue;
            }

            $remaining_bounds[] = $bound;

            if (!$is_direct_hit
                && (!$late_static_assertion || self::isLateStatic($bound))
                && AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $object_assertion_type,
                    $bound,
                    false,
                    false,
                    $reverse_comparison_result,
                )
                && !$reverse_comparison_result->type_variable_lower_bounds
                && !$reverse_comparison_result->type_variable_upper_bounds
            ) {
                $has_reverse_match = true;
            }
        }

        if ($remaining_bounds === []) {
            return [null, true, false];
        }

        if (count($remaining_bounds) !== count($bound_classes)) {
            $first_bound = $remaining_bounds[0];

            return [
                new TTemplateParamClass(
                    $type->param_name,
                    $first_bound->value,
                    $first_bound,
                    $type->defining_class,
                    $type->from_docblock,
                    $type->is_interface,
                    $type->is_enum,
                    $type->template_bound,
                    $remaining_bounds,
                ),
                true,
                false,
            ];
        }

        return [$type, false, $has_reverse_match];
    }

    private static function isClassStringBoundExcluded(
        Codebase $codebase,
        TNamedObject $bound,
        TNamedObject $object_assertion_type,
        ?TNamedObject $subclass_of,
        bool $late_static_assertion,
    ): bool {
        if ($late_static_assertion && !self::isLateStatic($bound)) {
            return false;
        }

        if ($subclass_of !== null
            && AssertionReconciler::mayBeOfTheClassItself(
                $codebase,
                new TClassString($bound->value, $bound),
                $subclass_of,
            )
        ) {
            return false;
        }

        $comparison_result = new TypeComparisonResult();

        return AtomicTypeComparator::isContainedBy(
            $codebase,
            $bound,
            $object_assertion_type,
            false,
            false,
            $comparison_result,
        )
            && !$comparison_result->type_variable_lower_bounds
            && !$comparison_result->type_variable_upper_bounds;
    }
}
