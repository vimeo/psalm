<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use AssertionError;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Codebase\ClassConstantByWildcardResolver;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Any;
use Psalm\Storage\Assertion\ArrayKeyExists;
use Psalm\Storage\Assertion\HasArrayKey;
use Psalm\Storage\Assertion\HasAtLeastCount;
use Psalm\Storage\Assertion\HasExactCount;
use Psalm\Storage\Assertion\HasIntOrStringArrayAccess;
use Psalm\Storage\Assertion\HasMethod;
use Psalm\Storage\Assertion\HasStringArrayAccess;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsCountable;
use Psalm\Storage\Assertion\IsEqualIsset;
use Psalm\Storage\Assertion\IsGreaterThan;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsLessThan;
use Psalm\Storage\Assertion\IsLooselyEqual;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\MatchesPattern;
use Psalm\Storage\Assertion\NonEmpty;
use Psalm\Storage\Assertion\NonEmptyCountable;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TEmptyScalar;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseNumericString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyScalar;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyLowercaseNumericString;
use Psalm\Type\Atomic\TNonFalsyLowercaseString;
use Psalm\Type\Atomic\TNonFalsyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonFalsyNumericString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\MutableUnion;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_all;
use function array_filter;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function array_reverse;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function explode;
use function in_array;
use function is_int;
use function is_numeric;
use function ksort;
use function max;
use function min;
use function str_contains;
use function strlen;
use function strpos;
use function strtolower;

/**
 * This class receives a known type and an assertion (probably coming from AssertionFinder). The goal is to refine
 * the known type using the assertion. For example: old type is `int` assertion is `>5` result is `int<6, max>`.
 * Complex reconciliation takes part in AssertionReconciler if this class couldn't handle the reconciliation
 *
 * @internal
 */
final class SimpleAssertionReconciler extends Reconciler
{
    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    public static function reconcile(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key = null,
        bool $negated = false,
        ?CodeLocation $code_location = null,
        array $suppressed_issues = [],
        int &$failed_reconciliation = Reconciler::RECONCILIATION_OK,
        bool $inside_loop = false,
        ?string $file_path = null,
    ): ?Union {
        if ($assertion instanceof IsLooselyEqual
            && ($loose_type = self::reconcileLooseEqualityKeptParts(
                $assertion,
                $codebase,
                $existing_var_type,
                $negated,
                $inside_loop,
            )) !== false
        ) {
            return $loose_type;
        }

        if ($assertion instanceof IsLooselyEqual
            && $existing_var_type->hasMixed()
            && ($loosely_equal_atomic = $assertion->getAtomicType())
            && !$loosely_equal_atomic instanceof Scalar
            && ($loosely_equal_atomic->isObjectType() || $loosely_equal_atomic instanceof TArray
                || $loosely_equal_atomic instanceof TKeyedArray)
        ) {
            return self::getLooselyEqualNonScalarType($codebase, $loosely_equal_atomic);
        }

        $reconciled_type = self::reconcileAssertion(
            $assertion,
            $codebase,
            $existing_var_type,
            $key,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
            $inside_loop,
            $file_path,
        );

        // `non-empty-mixed` is only known to be truthy, and the type asserted for it stays truthy
        if ($reconciled_type
            && $assertion instanceof IsType
            && $existing_var_type->isSingleAtomic()
            && $existing_var_type->getSingleAtomic() instanceof TNonEmptyMixed
            && !$reconciled_type->hasMixed()
        ) {
            $truthy_type = self::reconcileAssertion(new Truthy(), $codebase, $reconciled_type);

            if ($truthy_type && !$truthy_type->isNever()) {
                return $truthy_type;
            }
        }

        return $reconciled_type;
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileAssertion(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key = null,
        bool $negated = false,
        ?CodeLocation $code_location = null,
        array $suppressed_issues = [],
        int &$failed_reconciliation = Reconciler::RECONCILIATION_OK,
        bool $inside_loop = false,
        ?string $file_path = null,
    ): ?Union {
        if ($assertion instanceof Any || $assertion instanceof MatchesPattern) {
            return $existing_var_type;
        }

        // a value of some type within the asserted one is of the asserted type, as any other
        $is_equality = $assertion->hasEquality() && !$assertion instanceof IsType;

        if ($assertion instanceof IsIsset || $assertion instanceof IsEqualIsset) {
            return self::reconcileIsset(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $assertion instanceof IsEqualIsset,
                $inside_loop,
            );
        }

        if ($assertion instanceof ArrayKeyExists) {
            return $existing_var_type->setPossiblyUndefined(false);
        }

        if ($assertion instanceof InArray) {
            return self::reconcileInArray(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
            );
        }

        if ($assertion instanceof HasArrayKey) {
            return self::reconcileHasArrayKey(
                $existing_var_type,
                $assertion,
            );
        }

        if ($assertion instanceof IsGreaterThan || $assertion instanceof IsLessThan) {
            return IntBoundReconciler::reconcile(
                $assertion,
                $existing_var_type,
                $inside_loop,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        if ($assertion instanceof Truthy || $assertion instanceof NonEmpty) {
            return self::reconcileTruthyOrNonEmpty(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                false,
            );
        }

        if ($assertion instanceof IsCountable) {
            return self::reconcileCountable(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        // a value that cannot be has no item either (a loop's first passes may not know its type yet)
        if (($assertion instanceof HasStringArrayAccess || $assertion instanceof HasIntOrStringArrayAccess)
            && $existing_var_type->isNever()
            && !$inside_loop
        ) {
            return $existing_var_type;
        }

        if ($assertion instanceof HasStringArrayAccess) {
            return self::reconcileStringArrayAccess(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $inside_loop,
            );
        }

        if ($assertion instanceof HasIntOrStringArrayAccess) {
            return self::reconcileIntArrayAccess(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $inside_loop,
            );
        }

        if ($assertion instanceof NonEmptyCountable || $assertion instanceof HasAtLeastCount) {
            return self::reconcileNonEmptyCountable(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $is_equality,
            );
        }

        if ($assertion instanceof HasExactCount) {
            return self::reconcileExactlyCountable(
                $existing_var_type,
                $assertion,
                $codebase,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $is_equality,
            );
        }

        if ($assertion instanceof HasMethod) {
            return self::reconcileHasMethod(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
            );
        }

        $assertion_type = $assertion->getAtomicType();

        if ($assertion_type instanceof TObject) {
            return self::reconcileObject(
                $codebase,
                $assertion,
                $assertion_type,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type instanceof TResource) {
            return self::reconcileResource(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type instanceof TCallable) {
            return self::reconcileCallable(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
                $file_path ?? $code_location?->file_path,
            );
        }

        if ($assertion_type instanceof TIterable
            && $assertion_type->type_params[0]->isMixed()
            && $assertion_type->type_params[1]->isMixed()
        ) {
            return self::reconcileIterable(
                $assertion,
                $assertion_type,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type instanceof TArray
            && $assertion_type->type_params[0]->isArrayKey()
            && $assertion_type->type_params[1]->isMixed()
        ) {
            return self::reconcileArray(
                $codebase,
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }



        if ($assertion_type instanceof TKeyedArray
            && $assertion_type->is_list
            && $assertion_type->getGenericValueType()->isMixed()
        ) {
            return self::reconcileListOfTemplates(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
                $assertion_type->isNonEmpty(),
            ) ?? self::reconcileList(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
                $assertion_type->isNonEmpty(),
            );
        }

        if ($assertion_type instanceof TNamedObject
            && $assertion_type->value === 'Traversable'
        ) {
            return self::reconcileTraversable(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type instanceof TNumeric) {
            return self::reconcileNumeric(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type instanceof TScalar) {
            return self::reconcileScalar(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type && $assertion_type::class === TBool::class) {
            return self::reconcileBool(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type instanceof TTrue || $assertion_type instanceof TFalse) {
            return self::reconcileBoolLiteral(
                $assertion_type instanceof TTrue,
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type && $assertion_type::class === TString::class) {
            return self::reconcileString(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $is_equality,
            );
        }

        if ($assertion_type && $assertion_type::class === TInt::class) {
            return self::reconcileInt(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
            );
        }

        if ($assertion_type instanceof TFloat
            && !$assertion instanceof IsLooselyEqual
            && $existing_var_type->from_calculation
            && $existing_var_type->hasInt()
        ) {
            return Type::getFloat();
        }

        // `is_float()` of a float always holds, as `is_int()` of an int
        if ($assertion_type instanceof TFloat
            && $assertion_type::class === TFloat::class
            && (($assertion instanceof IsType
                    && array_all(
                        $existing_var_type->getAtomicTypes(),
                        static fn(Atomic $type): bool => $type instanceof TFloat,
                    ))
                || (!$assertion instanceof IsLooselyEqual && $existing_var_type->hasTemplate()))
        ) {
            return self::reconcileFloat(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
            );
        }

        if ($assertion_type instanceof TClassConstant) {
            return self::reconcileClassConstant(
                $codebase,
                $assertion_type,
                $existing_var_type,
                $failed_reconciliation,
            );
        }

        if ($existing_var_type->isSingleAtomic()
            && $existing_var_type->hasTemplate()
        ) {
            $types = $existing_var_type->getAtomicTypes();
            foreach ($types as $k => $atomic_type) {
                if ($atomic_type instanceof TTemplateParam && $assertion_type) {
                    if ($atomic_type->as->hasMixed()
                        || $atomic_type->as->hasObject()
                    ) {
                        unset($types[$k]);
                        $atomic_type = $atomic_type->replaceAs(new Union([$assertion_type]));
                        $types[$atomic_type->getKey()] = $atomic_type;
                        return new Union($types);
                    }
                }
            }
        }

        if ($assertion_type instanceof TValueOf) {
            return self::reconcileValueOf(
                $codebase,
                $assertion_type,
                $failed_reconciliation,
            );
        }

        return null;
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileIsset(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
        bool $inside_loop,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();
        $existing_var_type = $existing_var_type->getBuilder();

        // if key references an array offset
        $redundant = !(($key && strpos($key, '['))
            || !$existing_var_type->initialized
            || $existing_var_type->possibly_undefined
            || $existing_var_type->ignore_isset);

        if ($existing_var_type->isNullable()) {
            $existing_var_type->removeType('null');

            $redundant = false;
        }

        foreach ($existing_var_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam && $atomic_type->canBeNull()) {
                $as = $atomic_type->as->getBuilder();
                $as->removeType('null');

                if (!$as->isUnionEmpty()) {
                    $existing_var_type->addType($atomic_type->replaceAs($as->freeze()));

                    $redundant = false;
                }
            }
        }

        if (!$existing_var_type->hasMixed()
            && !$is_equality
            && ($redundant || $existing_var_type->isUnionEmpty())
            && $key
            && $code_location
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

            if ($existing_var_type->isUnionEmpty()) {
                $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;
                return Type::getNever();
            }
        }

        if ($inside_loop) {
            if ($existing_var_type->hasType('never')) {
                $existing_var_type->removeType('never');
                $existing_var_type->addType(new TMixed(true));
            }
        }

        $existing_var_type->from_property = false;
        $existing_var_type->from_static_property = false;
        $existing_var_type->possibly_undefined = false;
        $existing_var_type->possibly_undefined_from_try = false;
        $existing_var_type->ignore_isset = false;
        $existing_var_type->initialized = true;

        return $existing_var_type->freeze();
    }

    /**
     * A sealed shape with only optional keys that has an item has one of the keys: one shape for each of them.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getShapesWithAnItem(TKeyedArray $shape): Atomic
    {
        // more shapes than are kept apart combine back into this one
        if (count($shape->properties) > Config::getInstance()->max_disjoint_shapes) {
            Perf\Collector::cap('shapes.disjoint');

            return $shape->setNonEmpty();
        }

        $shapes = [];
        foreach ($shape->properties as $key => $property) {
            $properties = $shape->properties;
            $properties[$key] = $property->setPossiblyUndefined(false);
            $shapes[] = $shape->setProperties($properties);
        }

        return TypeCombiner::combine($shapes)->getSingleAtomic();
    }

    /**
     * The arrays of a sealed shape that have exactly $count items: one shape for each set of its optional keys that
     * are then defined, the others removed.
     *
     * @param positive-int $count
     * @return list<Atomic>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getSealedShapesWithCount(TKeyedArray $shape, int $count): array
    {
        $required_properties = [];
        $optional_properties = [];
        // the keys that can be set, all defined
        $defined_properties = [];
        foreach ($shape->properties as $key => $property) {
            if ($property->possibly_undefined) {
                // a key that can't be set is never one of the items, nor are those after it in a list
                if ($property->isNever()) {
                    if ($shape->is_list) {
                        break;
                    }
                    continue;
                }
                $optional_properties[$key] = $defined_properties[$key] = $property->setPossiblyUndefined(false);
            } else {
                $required_properties[$key] = $defined_properties[$key] = $property;
            }
        }

        $missing_count = $count - count($required_properties);
        if ($missing_count < 0 || $missing_count > count($optional_properties)) {
            return [];
        }

        if ($shape->is_list || $missing_count === count($optional_properties)) {
            $properties = array_slice($defined_properties, 0, $count, true);
            assert($properties !== []);

            return [$shape->setProperties($properties)];
        }

        // each set of $missing_count optional keys, built key by key from those that can still reach that size
        $key_sets = [[]];
        $remaining_count = count($optional_properties);
        foreach (array_keys($optional_properties) as $key) {
            $remaining_count--;
            $new_key_sets = [];
            foreach ($key_sets as $key_set) {
                if (count($key_set) < $missing_count) {
                    $new_key_sets[] = $key_set + [$key => true];
                }
                if (count($key_set) + $remaining_count >= $missing_count) {
                    $new_key_sets[] = $key_set;
                }
            }
            $key_sets = $new_key_sets;

            // more shapes than are kept apart combine back into one
            if (count($key_sets) > Config::getInstance()->max_disjoint_shapes) {
                Perf\Collector::cap('shapes.disjoint');

                return [$required_properties ? $shape : $shape->setNonEmpty()];
            }
        }

        $shapes = [];
        foreach ($key_sets as $key_set) {
            $properties = [];
            foreach ($shape->properties as $key => $property) {
                if (isset($required_properties[$key])) {
                    $properties[$key] = $property;
                } elseif (isset($key_set[$key])) {
                    $properties[$key] = $optional_properties[$key];
                }
            }
            assert($properties !== []);
            $shapes[] = $shape->setProperties($properties);
        }

        return $shapes;
    }

    /**
     * @param NonEmptyCountable|HasAtLeastCount $assertion
     * @param   string[]  $suppressed_issues
     */
    private static function reconcileNonEmptyCountable(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        bool $is_equality,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();
        $existing_var_type = $existing_var_type->getBuilder();
        $has_other_types = count($existing_var_type->getAtomicTypes()) > 1;

        if ($existing_var_type->hasType('array')) {
            $array_atomic_type = $existing_var_type->getArray();
            $redundant = true;

            if ($array_atomic_type instanceof TArray) {
                if (!$array_atomic_type instanceof TNonEmptyArray
                    || ($assertion instanceof HasAtLeastCount
                        && $array_atomic_type->min_count < $assertion->count)
                ) {
                    if ($array_atomic_type->isEmptyArray()) {
                        $existing_var_type->removeType('array');
                    } else {
                        $non_empty_array = new TNonEmptyArray(
                            $array_atomic_type->type_params,
                            null,
                            $assertion instanceof HasAtLeastCount ? $assertion->count : null,
                        );

                        $existing_var_type->addType($non_empty_array);
                    }

                    $redundant = false;
                }
            } elseif ($array_atomic_type instanceof TKeyedArray) {
                $prop_max_count = count($array_atomic_type->properties);
                $prop_min_count = $array_atomic_type->getMinCount();

                if ($assertion instanceof HasAtLeastCount) {
                    // count($a) > 3
                    // count($a) >= 4

                    // 4
                    $count = $assertion->count;
                } else {
                    // count($a) >= 1
                    $count = 1;
                }
                if ($array_atomic_type->fallback_params === null) {
                    // We're asserting that count($a) >= $count
                    // If it's impossible, remove the type
                    // If it's possible but redundant, mark as redundant
                    // If it's possible, mark as not redundant

                    // Impossible because count($a) < $count always
                    if ($prop_max_count < $count) {
                        $redundant = false;
                        $existing_var_type->removeType('array');

                        // Redundant because count($a) >= $count always
                    } elseif ($prop_min_count >= $count) {
                        $redundant = true;

                        // If count($a) === $count and there are possibly undefined properties
                    } elseif ($prop_max_count === $count && $prop_min_count !== $prop_max_count) {
                        $existing_var_type->removeType('array');
                        $existing_var_type->addType($array_atomic_type->setProperties(
                            array_map(
                                static fn(Union $union) => $union->setPossiblyUndefined(false),
                                $array_atomic_type->properties,
                            ),
                        ));
                        $redundant = false;

                        // Possible, alter type if we're a list
                    } elseif ($array_atomic_type->is_list) {
                        // Possible

                        $redundant = false;
                        $properties = $array_atomic_type->properties;
                        for ($i = $prop_min_count; $i < $count; $i++) {
                            $properties[$i] = $properties[$i]->setPossiblyUndefined(false);
                        }
                        $array_atomic_type = $array_atomic_type->setProperties($properties);
                        $existing_var_type->removeType('array');
                        $existing_var_type->addType($array_atomic_type);
                    } else {
                        $redundant = false;
                        if ($prop_min_count === 0) {
                            $existing_var_type->removeType('array');
                            $existing_var_type->addType(self::getShapesWithAnItem($array_atomic_type));
                        }
                    }
                } elseif ($array_atomic_type->is_list) {
                    if ($count <= $prop_min_count) {
                        $redundant = true;
                    } else {
                        $redundant = false;
                        $properties = $array_atomic_type->properties;
                        // past the shape size limit, the items after it stay in the fallback
                        $count = min($count, max($prop_max_count, $codebase->config->max_shaped_array_size));
                        for ($i = $prop_min_count; $i < $count; $i++) {
                            $properties[$i] = isset($properties[$i])
                                ? $properties[$i]->setPossiblyUndefined(false)
                                : $array_atomic_type->fallback_params[1];
                        }
                        $array_atomic_type = $array_atomic_type->setProperties($properties);
                        $existing_var_type->removeType('array');
                        $existing_var_type->addType($array_atomic_type);
                    }
                } elseif ($count <= $prop_min_count) {
                    $redundant = true;
                } else {
                    $redundant = false;
                    $existing_var_type->removeType('array');
                    $existing_var_type->addType($array_atomic_type->setNonEmpty());
                }
            }

            // a Countable object next to the array may hold the items the array lacks
            if ($has_other_types) {
                $redundant = false;
            }

            if (!$is_equality
                && !$existing_var_type->hasMixed()
                && ($redundant || $existing_var_type->isUnionEmpty())
            ) {
                if ($key && $code_location) {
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
                }
            }
        }

        return $existing_var_type->freeze();
    }

    /**
     * @param array<string> $suppressed_issues
     */
    private static function reconcileExactlyCountable(
        Union $existing_var_type,
        HasExactCount $assertion,
        Codebase $codebase,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        bool $is_equality,
    ): Union {
        $old_var_type = $existing_var_type;
        $existing_var_type = $existing_var_type->getBuilder();
        if ($existing_var_type->hasType('array')) {
            $old_var_type_string = $old_var_type->getId();
            $array_atomic_type = $existing_var_type->getArray();
            $redundant = true;

            if ($array_atomic_type instanceof TArray && $array_atomic_type->isEmptyArray()) {
                // Impossible
                $existing_var_type->removeType('array');
                $redundant = false;
            } elseif ($array_atomic_type instanceof TArray) {
                if (!$array_atomic_type instanceof TNonEmptyArray
                    || $array_atomic_type->count !== $assertion->count
                ) {
                    $non_empty_array = new TNonEmptyArray(
                        $array_atomic_type->type_params,
                        $assertion->count,
                    );

                    $existing_var_type->removeType('array');
                    $existing_var_type->addType(
                        $non_empty_array,
                    );

                    $redundant = false;
                } else {
                    $redundant = true;
                }
            } elseif ($array_atomic_type instanceof TKeyedArray) {
                $prop_max_count = count($array_atomic_type->properties);
                $prop_min_count = $array_atomic_type->getMinCount();

                if ($assertion->count < $prop_min_count) {
                    // Impossible
                    $existing_var_type->removeType('array');
                    $redundant = false;
                } elseif ($array_atomic_type->fallback_params === null) {
                    if ($assertion->count === $prop_min_count && $prop_min_count === $prop_max_count) {
                        // Redundant
                        $redundant = true;
                    } else {
                        $redundant = false;
                        $existing_var_type->removeType('array');
                        $shapes = self::getSealedShapesWithCount($array_atomic_type, $assertion->count);
                        if ($shapes) {
                            $existing_var_type->addType(TypeCombiner::combine($shapes, $codebase)->getSingleAtomic());
                        }
                    }
                } else {
                    if ($array_atomic_type->is_list) {
                        $redundant = false;
                        $properties = $array_atomic_type->properties;
                        // past the shape size limit, the list stays unsealed with its first items defined
                        $shape_count = min(
                            $assertion->count,
                            max($prop_max_count, $codebase->config->max_shaped_array_size),
                        );
                        for ($x = $prop_min_count; $x < $shape_count; $x++) {
                            $properties[$x] = isset($properties[$x])
                                ? $properties[$x]->setPossiblyUndefined(false)
                                : $array_atomic_type->fallback_params[1];
                        }
                        $list = TKeyedArray::make(
                            $properties,
                            null,
                            $shape_count < $assertion->count ? $array_atomic_type->fallback_params : null,
                            true,
                        );
                        $existing_var_type->removeType('array');
                        $existing_var_type->addType(
                            $list instanceof TKeyedArray ? $list->keepFlagsOf($array_atomic_type) : $list,
                        );
                    } else {
                        $redundant = false;
                        $required_properties = array_filter(
                            $array_atomic_type->properties,
                            static fn(Union $property): bool => !$property->possibly_undefined,
                        );

                        if ($required_properties !== [] && count($required_properties) === $assertion->count) {
                            // the required keys are all the items
                            $shape = $array_atomic_type->setProperties($required_properties);
                            $existing_var_type->removeType('array');
                            $existing_var_type->addType(
                                $shape instanceof TKeyedArray ? $shape->makeSealed() : $shape,
                            );
                        } elseif (!$required_properties) {
                            $existing_var_type->removeType('array');
                            $existing_var_type->addType($array_atomic_type->setNonEmpty());
                        }
                    }
                }
            }

            if (!$is_equality
                && !$existing_var_type->hasMixed()
                && ($redundant || $existing_var_type->isUnionEmpty())
            ) {
                if ($key && $code_location) {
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
                }
            }
        }

        return $existing_var_type->freeze();
    }

    /**
     * Whether the method, which exists, is also in the analysed PHP version: a native method a later version introduces
     * makes a `method_exists()` check meaningful
     */
    private static function isMethodAvailable(Codebase $codebase, string $fq_class_name, string $method_name): bool
    {
        $since_php_version_id = MethodAnalyzer::getMethodSincePhpVersionId(
            $codebase,
            new MethodIdentifier($fq_class_name, strtolower($method_name)),
        );

        return $since_php_version_id === null || $since_php_version_id <= $codebase->analysis_php_version_id;
    }

    /**
     * Whether an existing method can be called from any scope; a private or protected one only from some
     *
     * @internal
     * @psalm-capabilities read-props
     */
    public static function isMethodPublic(Codebase $codebase, string $fq_class_name, string $method_name): bool
    {
        $method_id = new MethodIdentifier($fq_class_name, strtolower($method_name));
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

        if ($declaring_method_id === null || $appearing_method_id === null) {
            return true;
        }

        $declaring_storage = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);
        $appearing_storage = $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name);
        $visibility = $appearing_storage->trait_visibility_map[$appearing_method_id->method_name]
            ?? ($declaring_storage->methods[$declaring_method_id->method_name]->visibility ?? null);

        return $visibility === null || $visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC;
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileHasMethod(
        HasMethod $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): Union {
        $method_name = $assertion->method;
        $old_var_type_string = $existing_var_type->getId();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $object_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TNamedObject
                && $codebase->classOrInterfaceExists($type->value)
            ) {
                if (!$codebase->methodExists($type->value . '::' . $method_name)) {
                    $match_found = false;

                    $extra_types = $type->extra_types;
                    foreach ($type->extra_types as $k => $extra_type) {
                        if ($extra_type instanceof TNamedObject
                            && $codebase->classOrInterfaceExists($extra_type->value)
                            && $codebase->methodExists($extra_type->value . '::' . $method_name)
                        ) {
                            $match_found = true;
                        } elseif ($extra_type instanceof TObjectWithProperties) {
                            $match_found = true;

                            if (!isset($extra_type->methods[strtolower($method_name)])) {
                                unset($extra_types[$k]);
                                $extra_type = $extra_type->setMethods(array_merge($extra_type->methods, [
                                    strtolower($method_name) => 'object::' . $method_name,
                                ]));
                                $extra_types[$extra_type->getKey()] = $extra_type;
                                $redundant = false;
                            }
                        }
                    }

                    if (!$match_found) {
                        $extra_type = new TObjectWithProperties(
                            [],
                            [strtolower($method_name) => $type->value . '::' . $method_name],
                        );
                        $extra_types[$extra_type->getKey()] = $extra_type;
                        $redundant = false;
                    }

                    $type = $type->setIntersectionTypes($extra_types);
                } elseif (!self::isMethodAvailable($codebase, $type->value, $method_name)
                    || ($assertion->callable && !self::isMethodPublic($codebase, $type->value, $method_name))
                ) {
                    $redundant = false;
                }
                $object_types[] = $type;
            } elseif ($type instanceof TObjectWithProperties) {
                if (!isset($type->methods[strtolower($method_name)])) {
                    $type = $type->setMethods(array_merge($type->methods, [
                        strtolower($method_name) => 'object::' . $method_name,
                    ]));
                    $redundant = false;
                }
                $object_types[] = $type;
            } elseif ($type instanceof TCallableObject) {
                // an object that is callable stays callable
                $extra_types = $type->extra_types;
                $match_found = false;

                foreach ($type->extra_types as $k => $extra_type) {
                    if ($extra_type instanceof TObjectWithProperties) {
                        $match_found = true;

                        if (!isset($extra_type->methods[strtolower($method_name)])) {
                            unset($extra_types[$k]);
                            $extra_type = $extra_type->setMethods(array_merge($extra_type->methods, [
                                strtolower($method_name) => 'object::' . $method_name,
                            ]));
                            $extra_types[$extra_type->getKey()] = $extra_type;
                            $redundant = false;
                        }
                    }
                }

                if (!$match_found) {
                    $extra_type = new TObjectWithProperties(
                        [],
                        [strtolower($method_name) => 'object::' . $method_name],
                    );
                    $extra_types[$extra_type->getKey()] = $extra_type;
                    $redundant = false;
                }

                $object_types[] = $type->setIntersectionTypes($extra_types);
            } elseif ($type instanceof TObject || $type instanceof TMixed) {
                $object_types[] = new TObjectWithProperties(
                    [],
                    [strtolower($method_name) =>  'object::' . $method_name],
                );

                $redundant = false;
            } elseif (($type instanceof TArrayKey || $type instanceof TScalar) && !$type instanceof TEmptyScalar) {
                $object_types[] = new TClassString();
                $redundant = false;
            } elseif ($type instanceof TString) {
                // only the name of a class has a method, a literal may be one we don't know; a numeric string
                // can't be one but stays as it was
                $object_types[] = $type instanceof TClassString
                    || $type instanceof TLiteralString
                    || $type instanceof TNumericString
                    ? $type
                    : new TClassString();
                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                $object_types[] = $type;
                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $object_types ? new Union($object_types) : null,
            $redundant,
            true,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileString(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        if ($existing_var_type->hasMixed()) {
            if ($assertion instanceof IsLooselyEqual) {
                return $existing_var_type;
            }

            return Type::getString();
        }

        $string_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TString) {
                if ($type::class === TString::class) {
                    $type = $type->setFromDocblock(false);
                }
                $string_types[] = $type;
            } elseif ($assertion instanceof IsLooselyEqual
                && ($type instanceof TNumeric
                    || $type instanceof TScalar
                    || $type instanceof TArrayKey
                    || $type instanceof TInt
                    || $type instanceof TFloat
                    || $type instanceof TBool
                    || $type instanceof TNull)
            ) {
                // a non-strict comparison with a string juggles the types: `1 == "1"`, `true == "a"`, `null == ""`
                $string_types[] = $type;
                $redundant = false;
            } elseif ($type instanceof TCallable) {
                $string_types[] = new TCallableString;
                $redundant = false;
            } elseif ($type instanceof TNumeric) {
                $string_types[] = new TNumericString;
                $redundant = false;
            } elseif ($type instanceof TScalar) {
                array_push($string_types, ...AtomicParts::getScalarPartsOfKind($type, TString::class));
                $redundant = false;
            } elseif ($type instanceof TArrayKey) {
                $string_types[] = new TString;
                $redundant = false;
            } elseif ($type instanceof TTemplateParam && $assertion instanceof IsLooselyEqual) {
                $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $as = self::reconcileString(
                    $assertion,
                    $type->as,
                    null,
                    false,
                    null,
                    $suppressed_issues,
                    $bound_failed_reconciliation,
                    $is_equality,
                );

                if (!$as->isNever()) {
                    $string_types[] = $type->replaceAs($as);
                }

                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                $bound = self::getTemplateBound($type);

                // a bound a string can be of: `numeric` and `array-key` include numeric strings, `callable` callable
                // strings
                if ($bound->hasString()
                    || $bound->hasMixed()
                    || $bound->hasScalar()
                    || $bound->hasNumeric()
                    || $bound->hasArrayKey()
                    || self::hasCallableAtomic($bound)
                ) {
                    $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                    $as = self::reconcileString(
                        $assertion,
                        $type->as,
                        null,
                        false,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    );

                    if (!$as->isNever()) {
                        $string_types[] = $type->replaceAs($as);
                    }
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $string_types ? new Union($string_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileInt(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): Union {
        if ($existing_var_type->hasMixed()) {
            if ($assertion instanceof IsLooselyEqual) {
                return $existing_var_type;
            }

            return Type::getInt();
        }

        $old_var_type_string = $existing_var_type->getId();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $int_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TInt) {
                if ($type::class === TInt::class) {
                    $type = $type->setFromDocblock(false);
                }

                $int_types[] = $type;

                if ($existing_var_type->from_calculation) {
                    $redundant = false;
                }
            } elseif ($type instanceof TScalar && !$assertion instanceof IsLooselyEqual) {
                array_push($int_types, ...AtomicParts::getScalarPartsOfKind($type, TInt::class));
                $redundant = false;
            } elseif ($type instanceof TNumeric || $type instanceof TScalar || $type instanceof TArrayKey) {
                // a non-strict comparison with an int juggles the types: `"1" == 1`, `1.0 == 1`
                $int_types[] = $assertion instanceof IsLooselyEqual ? $type : new TInt;
                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                // the bound narrowed as the variable is; a bound that holds no int drops the template
                $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $as = self::reconcileInt(
                    $assertion,
                    $type->as,
                    null,
                    false,
                    null,
                    $suppressed_issues,
                    $bound_failed_reconciliation,
                );

                if (!$as->isNever()) {
                    $int_types[] = $type->replaceAs($as);
                }

                $redundant = false;
            } elseif ($type instanceof TString && $assertion instanceof IsLooselyEqual) {
                $numeric_type = self::getLooselyEqualJuggledAtomic($type, new TInt());

                if ($numeric_type) {
                    $int_types[] = $numeric_type;
                }

                $redundant = false;
            } elseif ($assertion instanceof IsLooselyEqual
                && ($type instanceof TFloat || $type instanceof TBool || $type instanceof TNull)
            ) {
                // a non-strict comparison with an int juggles the types: `1.0 == 1`, `false == 0`, `null == 0`
                $int_types[] = $type;
                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $int_types ? new Union($int_types) : null,
            $redundant,
            // strings that are never numeric can't be loosely equal to an int
            $assertion instanceof IsType
                || ($assertion instanceof IsLooselyEqual && !$int_types && $existing_var_type->isString()),
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * A float asserted of a union with a template keeps the template with its bound narrowed, like an int
     *
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileFloat(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): Union {
        if ($existing_var_type->hasMixed()) {
            return Type::getFloat();
        }

        $old_var_type_string = $existing_var_type->getId();
        $float_types = [];
        $redundant = true;

        foreach ($existing_var_type->getAtomicTypes() as $type) {
            if ($type instanceof TFloat) {
                $float_types[] = $type::class === TFloat::class ? $type->setFromDocblock(false) : $type;
            } elseif ($type instanceof TScalar) {
                array_push($float_types, ...AtomicParts::getScalarPartsOfKind($type, TFloat::class));
                $redundant = false;
            } elseif ($type instanceof TNumeric) {
                $float_types[] = new TFloat();
                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                // the bound narrowed as the variable is; a bound that holds no float drops the template
                $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $as = self::reconcileFloat(
                    $assertion,
                    $type->as,
                    null,
                    false,
                    null,
                    $suppressed_issues,
                    $bound_failed_reconciliation,
                );

                if (!$as->isNever()) {
                    $float_types[] = $type->replaceAs($as);
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $float_types ? new Union($float_types) : null,
            $redundant,
            !$assertion instanceof IsLooselyEqual,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileBool(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        // every value is loosely equal to true or to false
        if ($assertion instanceof IsLooselyEqual) {
            return $existing_var_type;
        }

        if ($existing_var_type->hasMixed()) {
            return Type::getBool();
        }

        $bool_types = [];
        $redundant = true;

        $old_var_type_string = $existing_var_type->getId();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TBool) {
                $type = $type->setFromDocblock(false);
                $bool_types[] = $type;
            } elseif ($type instanceof TScalar) {
                array_push($bool_types, ...AtomicParts::getScalarPartsOfKind($type, TBool::class));
                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                $bound = self::getTemplateBound($type);

                if ($bound->hasBool() || $bound->hasMixed() || $bound->hasScalar()) {
                    $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                    $as = self::reconcileBool(
                        $assertion,
                        $type->as,
                        null,
                        false,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    );

                    if (!$as->isNever()) {
                        $bool_types[] = $type->replaceAs($as);
                    }
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $bool_types ? new Union($bool_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param bool $value the asserted value
     * @param string[] $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileBoolLiteral(
        bool $value,
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        if ($existing_var_type->hasMixed() || $existing_var_type->hasScalar()) {
            return $value ? Type::getTrue() : Type::getFalse();
        }

        $old_var_type_string = $existing_var_type->getId();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $literal_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($value ? $type instanceof TTrue : $type instanceof TFalse) {
                $literal_types[] = $type;
            } elseif ($type instanceof TBool) {
                $literal_types[] = $value ? new TTrue() : new TFalse();
                $redundant = false;
            } elseif ($type instanceof TTemplateParam && $type->as->isMixed()) {
                $type = $type->replaceAs($value ? Type::getTrue() : Type::getFalse());
                $literal_types[] = $type;
                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                $bound = self::getTemplateBound($type);

                if ($bound->hasScalar() || $bound->hasMixed() || $bound->hasBool()) {
                    $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                    $as = self::reconcileBoolLiteral(
                        $value,
                        $assertion,
                        $type->as,
                        null,
                        false,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    );

                    if (!$as->isNever()) {
                        $literal_types[] = $type->replaceAs($as);
                    }
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $literal_types ? new Union($literal_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileScalar(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        if ($existing_var_type->hasMixed()) {
            return Type::getScalar();
        }

        $scalar_types = [];
        $redundant = true;

        $old_var_type_string = $existing_var_type->getId();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof Scalar) {
                $scalar_types[] = $type;
            } elseif ($type instanceof TCallable) {
                // only a callable-string is a scalar
                $scalar_types[] = new TCallableString();
                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                $bound = self::getTemplateBound($type);

                if (self::hasScalarAtomic($bound) || self::hasCallableAtomic($bound) || $bound->hasMixed()) {
                    $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                    $as = self::reconcileScalar(
                        $assertion,
                        $type->as,
                        null,
                        false,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    );

                    if (!$as->isNever()) {
                        $scalar_types[] = $type->replaceAs($as);
                    }
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $scalar_types ? new Union($scalar_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileNumeric(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        if ($existing_var_type->hasMixed()) {
            return Type::getNumeric();
        }
        $old_var_type_string = $existing_var_type->getId();
        $existing_var_type = $existing_var_type->getBuilder();

        $numeric_types = [];
        $redundant = true;

        if ($existing_var_type->hasString()) {
            $redundant = false;
            $string_type = $existing_var_type->getAtomicTypes()['string'] ?? null;
            $refinements = $string_type instanceof TString ? StringRefinement::get($string_type) : null;
            $existing_var_type->removeType('string');
            $numeric_refinements = $refinements !== null ? $refinements | StringRefinement::NUMERIC : null;
            // e.g. lowercase-string&numeric-string for a lowercase-string. Psalm has no numeric literal string type
            $existing_var_type->addType(
                ($numeric_refinements !== null
                    ? StringRefinement::getType($numeric_refinements)
                        ?? StringRefinement::getType($numeric_refinements & ~StringRefinement::LITERAL)
                    : null)
                    ?? new TNumericString,
            );
        }

        foreach ($existing_var_type->getAtomicTypes() as $type) {
            if ($type instanceof TNumeric || $type instanceof TNumericString) {
                // this is a workaround for a possible issue running
                // is_numeric($a) && is_string($a)
                $redundant = false;
                $numeric_types[] = $type;
            } elseif ($type instanceof TNonDecimalIntString) {
                // e.g. "1.5" or "05"
                $redundant = false;
                $numeric_types[] = new TNumericString();
            } elseif ($type->isNumericType()) {
                $numeric_types[] = $type;
            } elseif ($type instanceof TScalar) {
                $redundant = false;

                if ($type::class === TScalar::class) {
                    $numeric_types[] = new TNumeric();
                } else {
                    // what an empty-scalar or a non-empty-scalar says of its emptiness holds for the numbers in it
                    foreach (AtomicParts::getScalarParts($type) ?? [] as $scalar_part) {
                        if ($scalar_part instanceof TNonFalsyString) {
                            $numeric_types[] = new TNonFalsyNumericString();
                        } elseif ($scalar_part instanceof TString && !$scalar_part instanceof TLiteralString) {
                            $numeric_types[] = new TNumericString();
                        } elseif ($scalar_part instanceof TInt
                            || $scalar_part instanceof TFloat
                            || ($scalar_part instanceof TLiteralString && is_numeric($scalar_part->value))
                        ) {
                            $numeric_types[] = $scalar_part->setFromDocblock(false);
                        }
                    }
                }
            } elseif ($type instanceof TArrayKey) {
                $redundant = false;
                $numeric_types[] = new TInt();
                $numeric_types[] = new TNumericString();
            } elseif ($type instanceof TTemplateParam) {
                $bound = self::getTemplateBound($type);

                if (self::hasScalarAtomic($bound) || $bound->hasMixed()) {
                    $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                    $as = self::reconcileNumeric(
                        $assertion,
                        $type->as,
                        null,
                        false,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    );

                    if (!$as->isNever()) {
                        $numeric_types[] = $type->replaceAs($as);
                    }
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $numeric_types ? new Union($numeric_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileObject(
        Codebase $codebase,
        Assertion $assertion,
        TObject $assertion_type,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        if ($existing_var_type->hasMixed()) {
            return new Union([$assertion_type]);
        }

        $old_var_type_string = $existing_var_type->getId();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $object_types = [];
        $redundant = true;

        $assertion_type_is_intersectable_type = Type::isIntersectionType($assertion_type);
        foreach ($existing_var_atomic_types as $type) {
            if ($assertion_type_is_intersectable_type
                && self::areIntersectionTypesAllowed($codebase, $type)
            ) {
                /** @var TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject $assertion_type */
                $intersected_type = AssertionReconciler::addIntersectionPart($codebase, $type, $assertion_type);

                if ($intersected_type !== null) {
                    $object_types[] = $intersected_type;
                }

                $redundant = false;
            } elseif ($type instanceof TCallable) {
                $callable_object = new TCallableObject($type->from_docblock, $type);
                $object_types[] = $callable_object;
                $redundant = false;
            } elseif ($type instanceof TTemplateParam
                && $type->as->isMixed()
            ) {
                $type = $type->replaceAs(Type::getObject());
                $object_types[] = $type;
                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                $bound = self::getTemplateBound($type);

                // a callable can be an object (`Closure`, an invokable one)
                if ($bound->hasObjectType() || $bound->hasMixed() || self::hasCallableAtomic($bound)) {
                    $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;

                    /**
                     * @psalm-suppress PossiblyInvalidArgument This looks wrong, psalm assumes that $assertion_type
                     *                                         can contain TNamedObject due to the reconciliation above
                     *                                         regarding {@see Type::isIntersectionType}. Due to the
                     *                                         native argument type `TObject`, the variable object will
                     *                                         never be `TNamedObject`.
                     */
                    $as = self::reconcileObject(
                        $codebase,
                        $assertion,
                        $assertion_type,
                        $type->as,
                        null,
                        false,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    );

                    if (!$as->isNever()) {
                        $object_types[] = $type->replaceAs($as);
                    }
                }

                $redundant = false;
            } elseif ($type::class === TObject::class && $assertion_type instanceof TObjectWithProperties) {
                $object_types[] = $assertion_type;
                $redundant = false;
            } elseif ($type->isObjectType()) {
                if ($assertion_type_is_intersectable_type
                    && !self::areIntersectionTypesAllowed($codebase, $type)
                ) {
                    $redundant = false;
                } else {
                    $object_types[] = $type;
                }
            } elseif ($type instanceof TIterable) {
                $params = $type->type_params;
                $params[0] = self::refineArrayKey($params[0]);

                $object_types[] = AtomicParts::getTraversable($type, $params);

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $object_types ? new Union($object_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileResource(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        if ($existing_var_type->hasMixed()) {
            return Type::getResource();
        }

        $old_var_type_string = $existing_var_type->getId();
        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $resource_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TResource) {
                $resource_types[] = $type;
            } elseif ($type instanceof TTemplateParam) {
                $bound = self::getTemplateBound($type);

                if ($bound->hasType('resource') || $bound->hasMixed()) {
                    $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                    $as = self::reconcileResource(
                        $assertion,
                        $type->as,
                        null,
                        false,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    );

                    if (!$as->isNever()) {
                        $resource_types[] = $type->replaceAs($as);
                    }
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $resource_types ? new Union($resource_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileCountable(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();


        if ($existing_var_type->hasMixed() || self::hasNestedTemplate($existing_var_type)) {
            return new Union([
                Type::getArrayAtomic(),
                (new TNamedObject('Countable'))->setFromMixed(true),
            ]);
        }

        $iterable_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TTemplateParam) {
                $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $narrowed = self::withNarrowedBound(
                    $type,
                    self::reconcileCountable(
                        $assertion,
                        $codebase,
                        $type->as,
                        null,
                        $negated,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    ),
                );

                if ($narrowed) {
                    $iterable_types[] = $narrowed;
                }

                $redundant = false;
                continue;
            }

            if ($type->isCountable($codebase)) {
                $iterable_types[] = $type;
            } elseif ($type instanceof TObject) {
                $iterable_types[] = (new TNamedObject('Countable'))->setFromMixed(true);
                $redundant = false;
            } elseif ($type instanceof TNamedObject) {
                $countable = new TNamedObject('Countable');
                $type = $type->addIntersectionType($countable);
                $iterable_types[] = $type;
                $redundant = false;
            } elseif (($parts = AtomicParts::split($type, new TIterable(), $codebase)) !== null) {
                // e.g. the countable iterables are the arrays and the Countable Traversable objects, and as with
                // is_iterable() the countable callables are the callable-arrays
                // (a `callable-object&Countable` would lose its `Countable`)
                $parts_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $countable_parts = self::reconcileCountable(
                    $assertion,
                    $codebase,
                    new Union($parts),
                    null,
                    $negated,
                    null,
                    $suppressed_issues,
                    $parts_failed_reconciliation,
                    $is_equality,
                );

                if (!$countable_parts->isNever()) {
                    $iterable_types = [...$iterable_types, ...array_values($countable_parts->getAtomicTypes())];
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $iterable_types ? TypeCombiner::combine($iterable_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileIterable(
        Assertion $assertion,
        TIterable $assertion_type,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        if ($existing_var_type->hasMixed() || self::hasNestedTemplate($existing_var_type)) {
            return new Union([$assertion_type]);
        }

        $iterable_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TTemplateParam) {
                $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $narrowed = self::withNarrowedBound(
                    $type,
                    self::reconcileIterable(
                        $assertion,
                        $assertion_type,
                        $codebase,
                        $type->as,
                        null,
                        $negated,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    ),
                );

                if ($narrowed) {
                    $iterable_types[] = $narrowed;
                }

                $redundant = false;
                continue;
            }

            if ($type->isIterable($codebase)) {
                $iterable_types[] = $type;
            } elseif ($type instanceof TObject) {
                $iterable_types[] = (new TNamedObject('Traversable'))->setFromMixed(true);
                $redundant = false;
            } elseif ($type instanceof TNamedObject
                && $codebase->classlike_storage_provider->has($type->value)
                && !$codebase->classlike_storage_provider->get($type->value)->final
                && !$codebase->classlike_storage_provider->get($type->value)->anonymous
            ) {
                // a class or an interface that isn't Traversable has children that are
                $iterable_types[] = $type->addIntersectionType(new TNamedObject('Traversable'));
                $redundant = false;
            } elseif (($parts = AtomicParts::split($type, new TIterable(), $codebase)) !== null) {
                // e.g. the iterable callables are the callable-arrays and the Traversable objects
                $parts_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $iterable_parts = self::reconcileIterable(
                    $assertion,
                    $assertion_type,
                    $codebase,
                    new Union($parts),
                    null,
                    $negated,
                    null,
                    $suppressed_issues,
                    $parts_failed_reconciliation,
                    $is_equality,
                );

                if (!$iterable_parts->isNever()) {
                    $iterable_types = [...$iterable_types, ...array_values($iterable_parts->getAtomicTypes())];
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        if ($assertion_type->extra_types) {
            $intersected_types = [];

            foreach ($iterable_types as $type) {
                foreach ($assertion_type->extra_types as $extra_type) {
                    if (AtomicTypeComparator::isContainedBy($codebase, $type, $extra_type)) {
                        continue;
                    }

                    $redundant = false;

                    if (!$type instanceof TNamedObject
                        && !$type instanceof TIterable
                        && !$type instanceof TTemplateParam
                        && !$type instanceof TObjectWithProperties
                    ) {
                        // an array is not an object, so it cannot be an instance of the intersected types
                        continue 2;
                    }

                    $type = $type->addIntersectionType($extra_type);
                }

                $intersected_types[] = $type;
            }

            $iterable_types = $intersected_types;
        }

        return self::finishReconciliation(
            $iterable_types ? TypeCombiner::combine($iterable_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileInArray(
        InArray $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): Union {
        $new_var_type = $assertion->type;

        if ($new_var_type->isSingleAtomic() && $new_var_type->getSingleAtomic() instanceof TClassConstant) {
            // Can't do assertion on const with non-literal type
            return $existing_var_type;
        }

        $intersection = self::getTypeInArray($codebase, $existing_var_type, $new_var_type);

        if ($intersection === null) {
            if ($key && $code_location) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $existing_var_type->getId(),
                    $key,
                    $assertion,
                    $negated,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

            return Type::getNever();
        }

        return $intersection;
    }

    /**
     * What a value of the existing type can be when it is strictly in an array of the values of $new_var_type, or
     * null when it can't be in it
     */
    public static function getTypeInArray(Codebase $codebase, Union $existing_var_type, Union $new_var_type): ?Union
    {
        $new_var_type = ArrayAnalyzer::addHiddenIntKeyComparedWith($new_var_type, $existing_var_type);

        $intersection = Type::intersectUnionTypes(
            $new_var_type,
            $existing_var_type,
            $codebase,
            allow_float_int_equality: false,
        );

        if ($intersection !== null) {
            return $new_var_type->hasTemplate()
                ? $intersection
                : self::narrowTemplateBounds($codebase, $intersection, $new_var_type);
        }

        // arrays that can both be empty are identical as the empty array, whatever their values are
        $any_scalar_type_match_found = false;
        $identical_type = AssertionReconciler::filterTypeWithAnother(
            $codebase,
            $existing_var_type,
            $new_var_type,
            $any_scalar_type_match_found,
            true,
        );

        return $identical_type !== null && !$identical_type->isNever() ? $identical_type : null;
    }

    /**
     * The intersection of a template with other types is the template: what is left of its bound is narrowed here
     */
    private static function narrowTemplateBounds(Codebase $codebase, Union $type, Union $new_var_type): Union
    {
        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam
                && !$atomic_type->extra_types
                && !$atomic_type->as->isMixed()
                && ($as = self::getTypeInArray($codebase, $atomic_type->as, $new_var_type)) !== null
            ) {
                $atomic_type = $atomic_type->replaceAs($as);
            }

            $atomic_types[] = $atomic_type;
        }

        return $type->setTypes($atomic_types);
    }

    /**
     * @psalm-pure
     */
    private static function reconcileHasArrayKey(
        Union $existing_var_type,
        HasArrayKey $assertion,
    ): Union {
        $assertion = $assertion->key;
        $types = $existing_var_type->getAtomicTypes();
        foreach ($types as &$atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                assert(strpos($assertion, '::class') === (strlen($assertion)-7));
                [$assertion] = explode('::', $assertion);

                $atomic_type = TKeyedArray::make(
                    array_merge(
                        $atomic_type->properties,
                        [$assertion => Type::getMixed()],
                    ),
                    array_merge(
                        $atomic_type->class_strings ?? [],
                        [$assertion => true],
                    ),
                    $atomic_type->fallback_params,
                    $atomic_type->is_list,
                );
            }
        }
        unset($atomic_type);
        return $existing_var_type->setTypes($types);
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileTraversable(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        if ($existing_var_type->hasMixed() || self::hasNestedTemplate($existing_var_type)) {
            return new Union([(new TNamedObject('Traversable'))->setFromMixed(true)]);
        }

        $traversable_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TTemplateParam) {
                $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $narrowed = self::withNarrowedBound(
                    $type,
                    self::reconcileTraversable(
                        $assertion,
                        $codebase,
                        $type->as,
                        null,
                        $negated,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    ),
                );

                if ($narrowed) {
                    $traversable_types[] = $narrowed;
                }

                $redundant = false;
                continue;
            }

            if ($type->hasTraversableInterface($codebase)) {
                $traversable_types[] = $type;
            } elseif ($type instanceof TIterable) {
                $traversable_types[] = AtomicParts::getTraversable($type, $type->type_params);
                $redundant = false;
            } elseif ($type instanceof TObject) {
                $traversable_types[] = (new TNamedObject('Traversable'))->setFromMixed(true);
                $redundant = false;
            } elseif ($type instanceof TNamedObject) {
                $traversable = new TNamedObject('Traversable');
                $type = $type->addIntersectionType($traversable);
                $traversable_types[] = $type;
                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $traversable_types ? new Union($traversable_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileArray(
        Codebase $codebase,
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $atomic_assertion_type = $assertion->getAtomicType();

        // null and false are loosely equal to an empty array
        $keeps_null = $assertion instanceof IsLooselyEqual
            && $atomic_assertion_type
            && self::getLooselyEqualJuggledAtomic(new TNull(), $atomic_assertion_type);

        if ($existing_var_type->hasMixed()) {
            if ($assertion instanceof IsLooselyEqual && $atomic_assertion_type) {
                return self::getLooselyEqualNonScalarType($codebase, $atomic_assertion_type);
            }
            if ($atomic_assertion_type) {
                return new Union([$atomic_assertion_type]);
            }
            return Type::getArray();
        }

        $array_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TNull && $keeps_null) {
                $array_types[] = $type;
            } elseif ($type instanceof TArray) {
                if ($atomic_assertion_type instanceof TNonEmptyArray) {
                    if (!$type instanceof TNonEmptyArray) {
                        $redundant = false;
                    }

                    // an empty array is never non-empty
                    if ($type->isEmptyArray()) {
                        continue;
                    }

                    $array_types[] = new TNonEmptyArray(
                        $type->type_params,
                        $atomic_assertion_type->count,
                        $atomic_assertion_type->min_count,
                        'non-empty-array',
                        $type->from_docblock,
                    );
                } else {
                    $array_types[] = $type;
                }
            } elseif ($type instanceof TKeyedArray) {
                //we don't currently have "definitely defined" shapes so we keep the one we have even if we have
                //a non-empty-array assertion
                $array_types[] = $type;
            } elseif ($type instanceof TCallable) {
                $array_types[] = TKeyedArray::makeCallable([
                    new Union([new TClassString, new TObject]),
                    Type::getNonEmptyString(),
                ]);

                $redundant = false;
            } elseif ($type instanceof TIterable) {
                $params = $type->type_params;
                $params[0] = self::refineArrayKey($params[0]);
                $array_types[] = new TArray($params);

                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                $bound = self::getTemplateBound($type);

                // a callable can be an array (`[$object, 'method']`)
                if ($bound->hasArray()
                    || $bound->hasIterable()
                    || self::hasCallableAtomic($bound)
                    || $bound->hasMixed()
                ) {
                    $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                    $as = self::reconcileArray(
                        $codebase,
                        $assertion,
                        $type->as,
                        null,
                        false,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $is_equality,
                    );

                    if (!$as->isNever()) {
                        $array_types[] = $type->replaceAs($as);
                    }
                }

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $array_types ? TypeCombiner::combine($array_types) : null,
            $redundant,
            !$is_equality,
            true,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * The values of a sealed array shape that are lists, or null if none is: a list has the keys 0 to n - 1, so a key
     * after a gap is absent (`array{0?: string, 2?: int, a?: int}` is `[]` or a list of one string), and a key before
     * a set one is set (`array{0?: string, 1: int}` is `list{string, int}`)
     *
     * @return TKeyedArray|TArray|null the empty array when `[]` is the only one
     * @psalm-pure
     */
    private static function getListOfSealedShape(TKeyedArray $shape, bool $non_empty): TKeyedArray|TArray|null
    {
        if ($shape->fallback_params !== null || $shape->is_list) {
            return null;
        }

        $properties = [];
        $last_required_key = $non_empty ? 0 : -1;

        $int_properties = [];
        $previous_required_key = -1;

        foreach ($shape->properties as $key => $property) {
            if (is_int($key)) {
                if (!$property->possibly_undefined) {
                    // keys that are always set keep their order: `[1 => 0, 0 => 1]` is not a list
                    if ($key < $previous_required_key) {
                        return null;
                    }

                    $previous_required_key = $key;
                }

                $int_properties[$key] = $property;
            } elseif (!$property->possibly_undefined) {
                return null;
            }
        }

        // `array{1?: int, 0: string}` is a list too: an optional key may be set after the others, so the keys count
        // in numeric order. A key that is not the next one of a list has to be absent
        ksort($int_properties);

        foreach ($int_properties as $key => $property) {
            if ($key !== count($properties)) {
                if (!$property->possibly_undefined) {
                    return null;
                }

                continue;
            }

            $properties[$key] = $property;

            if (!$property->possibly_undefined) {
                $last_required_key = $key;
            }
        }

        if ($last_required_key >= count($properties)) {
            return null;
        }

        if ($properties === []) {
            return Type::getEmptyArrayAtomic();
        }

        foreach ($properties as $key => $property) {
            if ($key < $last_required_key) {
                $properties[$key] = $property->setPossiblyUndefined(false);
            }
        }

        return TKeyedArray::make($properties, null, null, true);
    }

    /**
     * @psalm-pure
     */
    private static function getKeyedArrayAsList(TKeyedArray $keyed_array): TKeyedArray|TArray
    {
        $properties = [];
        $required = false;
        // a key can only be set if all the keys before it are
        foreach (array_reverse($keyed_array->properties, true) as $key => $property) {
            $required = $required || !$property->possibly_undefined;
            $properties[$key] = $required ? $property->setPossiblyUndefined(false) : $property;
        }

        $list = TKeyedArray::make($properties, $keyed_array->class_strings, null, true, $keyed_array->from_docblock);

        return $list instanceof TKeyedArray ? $list->setIsCallable($keyed_array->is_callable) : $list;
    }

    /**
     * Whether an array of these keys can be a list: a template's keys are those of its bound
     *
     * @psalm-pure
     */
    private static function keyCanBeInt(Union $key_type): bool
    {
        if ($key_type->hasArrayKey() || $key_type->hasInt()) {
            return true;
        }

        foreach ($key_type->getAtomicTypes() as $key_atomic) {
            if ($key_atomic instanceof TTemplateParam && self::keyCanBeInt($key_atomic->as)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileList(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
        bool $is_non_empty,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        if ($existing_var_type->hasMixed() || $existing_var_type->hasTemplate()) {
            return $is_non_empty ? Type::getNonEmptyList() : Type::getList();
        }

        $array_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            // the keys 0, 1, 2... of a sealed keyed array make it a list only if they are in order
            if ($type instanceof TKeyedArray
                && !$type->is_list
                && $type->isSealed()
                && array_is_list($type->properties)
            ) {
                $type = self::getKeyedArrayAsList($type);
                $redundant = false;
            }

            if ($type instanceof TKeyedArray && $type->is_list) {
                if ($is_non_empty && !$type->isNonEmpty()) {
                    $properties = $type->properties;
                    $properties[0] = $properties[0]->setPossiblyUndefined(false);
                    $array_types[] = $type->setProperties($properties);
                    $redundant = false;
                } else {
                    $array_types[] = $type;
                }
            } elseif ($type instanceof TKeyedArray
                && ($list_of_shape = self::getListOfSealedShape($type, $is_non_empty)) !== null
            ) {
                $array_types[] = $list_of_shape;
                $redundant = false;
            } elseif ($type instanceof TArray
                || ($type instanceof TKeyedArray && $type->fallback_params !== null)
            ) {
                if ($type instanceof TKeyedArray) {
                    $type = $type->getGenericArrayType();
                }

                if (self::keyCanBeInt($type->type_params[0])) {
                    if ($type instanceof TNonEmptyArray || $is_non_empty) {
                        $array_types[] = Type::getNonEmptyListAtomic($type->type_params[1]);
                    } else {
                        $array_types[] = Type::getListAtomic($type->type_params[1]);
                    }
                } elseif ($type->isEmptyArray()) {
                    //we allow an empty array to pass as a list. We keep the type as empty array though (more precise)
                    $array_types[] = $type;
                } elseif (!$type instanceof TNonEmptyArray && !$is_non_empty) {
                    // an array whose keys can't be ints is a list only when it is empty
                    $array_types[] = Type::getEmptyArrayAtomic();
                }

                $redundant = false;
            } elseif ($type instanceof TCallable) {
                $array_types[] = TKeyedArray::makeCallable([
                    new Union([new TClassString, new TObject]),
                    Type::getNonEmptyString(),
                ]);

                $redundant = false;
            } elseif ($type instanceof TIterable) {
                $array_types[] = $is_non_empty
                    ? Type::getNonEmptyListAtomic($type->type_params[1])
                    : Type::getListAtomic($type->type_params[1]);

                $redundant = false;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $array_types ? TypeCombiner::combine($array_types) : null,
            $redundant,
            !$is_equality,
            true,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * Whether the type only stands for what a later iteration of the loop assigns, which the next pass knows
     *
     * @psalm-pure
     */
    private static function isLoopPlaceholder(Union $type): bool
    {
        return $type->isSingleAtomic()
            && ($mixed = $type->getSingleAtomic()) instanceof TMixed
            && $mixed->from_loop_isset;
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileStringArrayAccess(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $inside_loop,
    ): Union {
        // a write under a literal key leaves a variable the placeholder: only an item gets its type in the next pass
        if ($inside_loop
            && $key !== null
            && str_contains($key, '[')
            && self::isLoopPlaceholder($existing_var_type)
        ) {
            return $existing_var_type;
        }

        $old_var_type_string = $existing_var_type->getId();

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        // a template is kept only where its bound says what it is
        $is_any_type = $existing_var_type->hasMixed();

        foreach ($existing_var_atomic_types as $type) {
            if ($type instanceof TTemplateParam) {
                $is_any_type = $is_any_type || $type->as->hasMixed();
            } elseif ($type instanceof TNamedObject) {
                foreach ($type->extra_types as $extra_type) {
                    $is_any_type = $is_any_type || $extra_type instanceof TTemplateParam;
                }
            }
        }

        if ($is_any_type) {
            return new Union([
                new TNonEmptyArray([Type::getArrayKey(), Type::getMixed()]),
                (new TNamedObject('ArrayAccess'))->setFromMixed(true),
            ]);
        }

        $array_types = [];

        foreach (AtomicParts::splitIterables($existing_var_atomic_types, $codebase) as $type) {
            if ($type->isArrayAccessibleWithStringKey($codebase)) {
                if ($type::class === TArray::class && !$type->isEmptyArray()) {
                    $array_types[] = new TNonEmptyArray($type->type_params);
                } elseif ($type instanceof TKeyedArray && $type->is_list) {
                    $properties = $type->properties;
                    $properties[0] = $properties[0]->setPossiblyUndefined(false);
                    $array_types[] = $type->setProperties($properties);
                } else {
                    $array_types[] = $type;
                }
            } elseif ($type instanceof TTemplateParam) {
                $array_types[] = $type;
            }
        }

        if (!$array_types) {
            if ($key && $code_location) {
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

        if ($array_types) {
            return new Union($array_types);
        }

        $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

        return Type::getMixed($inside_loop);
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileIntArrayAccess(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $inside_loop,
    ): Union {
        $old_var_type_string = $existing_var_type->getId();

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        if ($inside_loop && self::isLoopPlaceholder($existing_var_type)) {
            return $existing_var_type;
        }

        if ($existing_var_type->hasMixed()) {
            return Type::getMixed();
        }

        $array_types = [];

        $split_types = AtomicParts::splitIterablesAndCallables($existing_var_atomic_types, $codebase);

        foreach (AtomicParts::splitKinds($split_types) as $type) {
            if ($type->isArrayAccessibleWithIntOrStringKey($codebase)) {
                if ($type::class === TArray::class && !$type->isEmptyArray()) {
                    $array_types[] = new TNonEmptyArray($type->type_params);
                } elseif ($type::class === TString::class) {
                    // a string with a character at an offset has one
                    $array_types[] = new TNonEmptyString();
                } elseif ($type::class === TLowercaseString::class) {
                    $array_types[] = new TNonEmptyLowercaseString();
                } elseif ($type::class === TNonspecificLiteralString::class) {
                    $array_types[] = new TNonEmptyNonspecificLiteralString();
                } elseif ($type instanceof TLiteralString && $type->value === '') {
                    continue;
                } else {
                    $array_types[] = $type;
                }
            } elseif ($type instanceof TTemplateParam) {
                $array_types[] = $type;
            }
        }

        if (!$array_types) {
            if ($key && $code_location) {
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

        if ($array_types) {
            return TypeCombiner::combine($array_types);
        }

        $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

        return Type::getMixed($inside_loop);
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileCallable(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
        ?string $file_path,
    ): Union {
        if ($existing_var_type->hasMixed()) {
            return Type::parseString('callable');
        }

        $old_var_type_string = $existing_var_type->getId();

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $callable_types = [];
        $redundant = true;

        foreach ($existing_var_atomic_types as $type) {
            if ($type->isCallableType()) {
                $callable_types[] = $type;
            } elseif ($type instanceof TObject) {
                $callable_types[] = new TCallableObject();
                $redundant = false;
            } elseif ($type instanceof TNamedObject
                && ($callable_object = self::getCallableNamedObject($codebase, $type)) !== null
            ) {
                $callable_types[] = $callable_object;
                $redundant = $redundant && $callable_object === $type;
            } elseif ($type instanceof TString
                && !$type instanceof TLiteralString
                // the name of a function is never numeric, but it can be lowercase and a literal
                && ($string_refinements = StringRefinement::get($type)) !== null
                && ($string_refinements & StringRefinement::NUMERIC) === 0
            ) {
                $callable_types[] = new TCallableString();
                $redundant = false;
            } elseif ($type::class === TLiteralString::class
                && $codebase->functions->isNameOfAFunction($type->value, $file_path)
            ) {
                $callable_types[] = $type;
                $redundant = false;
            } elseif ($type instanceof TArray || $type instanceof TKeyedArray) {
                $callable_array = self::getCallableArray($codebase, $type);

                if ($callable_array !== null) {
                    $callable_types[] = $callable_array;
                }

                $redundant = false;
            } elseif ($type instanceof TTemplateParam) {
                $redundant = false;

                $callable_template = self::reconcileCallableTemplate(
                    $assertion,
                    $codebase,
                    $type,
                    $negated,
                    $suppressed_issues,
                    $failed_reconciliation,
                    $is_equality,
                    $file_path,
                );

                if ($callable_template !== null) {
                    $callable_types[] = $callable_template;
                }
            } elseif (($parts = AtomicParts::split($type, new TCallable(), $codebase)) !== null) {
                // e.g. the callable scalars are the callable-strings
                $parts_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $callable_parts = self::reconcileCallable(
                    $assertion,
                    $codebase,
                    new Union($parts),
                    null,
                    $negated,
                    null,
                    $suppressed_issues,
                    $parts_failed_reconciliation,
                    $is_equality,
                    $file_path,
                );

                if (!$callable_parts->isNever()) {
                    $callable_types = [...$callable_types, ...array_values($callable_parts->getAtomicTypes())];
                }

                $redundant = false;
            } elseif ($candidate_callable = CallableTypeComparator::getCallableFromAtomic(
                $codebase,
                $type,
            )) {
                $redundant = false;

                $callable_types[] = $candidate_callable;
            } else {
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $callable_types ? TypeCombiner::combine($callable_types) : null,
            $redundant,
            !$is_equality,
            false,
            $existing_var_type,
            $old_var_type_string,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * The template narrowed to its callable values, null when its bound can't be callable (an object without
     * __invoke()), as the bound itself isn't
     *
     * @param string[] $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileCallableTemplate(
        Assertion $assertion,
        Codebase $codebase,
        TTemplateParam $type,
        bool $negated,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
        ?string $file_path,
    ): ?TTemplateParam {
        $bound = self::getTemplateBound($type);
        $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;

        if (self::reconcileCallable(
            $assertion,
            $codebase,
            $bound,
            null,
            $negated,
            null,
            $suppressed_issues,
            $bound_failed_reconciliation,
            $is_equality,
            $file_path,
        )->isNever()) {
            return null;
        }

        return $type->replaceAs(self::reconcileCallable(
            $assertion,
            $codebase,
            $type->as,
            null,
            $negated,
            null,
            $suppressed_issues,
            $failed_reconciliation,
            $is_equality,
            $file_path,
        ));
    }

    /**
     * The object itself when it has __invoke(), else the object as a callable one, null when it can't be callable
     */
    private static function getCallableNamedObject(Codebase $codebase, TNamedObject $type): ?TNamedObject
    {
        $invoke_member = CallableTypeComparator::getInvokeMember($codebase, $type);
        if ($invoke_member !== null
            && ($codebase->classExists($invoke_member->value)
                || $codebase->classlikes->enumExists($invoke_member->value))
        ) {
            return $type;
        }

        if ($codebase->classlike_storage_provider->has($type->value)
            && !$codebase->classlike_storage_provider->get($type->value)->final
        ) {
            // a class or an interface that doesn't declare __invoke() has implementations or children that do
            return $type->addIntersectionType(new TCallableObject());
        }

        return null;
    }

    /**
     * The callable arrays (a class or an object, and a method name) among those of an array type, if any
     */
    private static function getCallableArray(Codebase $codebase, TArray|TKeyedArray $type): ?TKeyedArray
    {
        if ($type instanceof TArray) {
            if (Type::intersectUnionTypes($type->type_params[0], Type::getInt(), $codebase) === null
                && Type::intersectUnionTypes(
                    self::withTemplatesAsTheirBounds($type->type_params[0]),
                    Type::getInt(),
                    $codebase,
                ) === null
            ) {
                return null;
            }

            return self::getCallableArrayOfValues($codebase, [$type->type_params[1], $type->type_params[1]]);
        }

        if (count($type->properties) === 2 && isset($type->properties[0], $type->properties[1])) {
            return TKeyedArray::makeCallable($type->properties);
        }

        // an array is callable when it holds two elements, the first naming a class or being an object and the second
        // a method: any other element has to be optional, and the offsets the shape lacks have to come from the
        // fallback
        foreach ($type->properties as $offset => $property) {
            if ($offset !== 0 && $offset !== 1 && !$property->possibly_undefined) {
                return null;
            }
        }

        $fallback_value = $type->fallback_params !== null
            && Type::intersectUnionTypes($type->fallback_params[0], Type::getInt(), $codebase) !== null
            ? $type->fallback_params[1]
            : null;

        $first = $type->properties[0] ?? $fallback_value;
        $second = $type->properties[1] ?? $fallback_value;

        if ($first === null || $second === null) {
            return null;
        }

        return self::getCallableArrayOfValues($codebase, [$first, $second]);
    }

    /**
     * @param array{0: Union, 1: Union} $values
     */
    private static function getCallableArrayOfValues(Codebase $codebase, array $values): ?TKeyedArray
    {
        $callable_array = Atomic::create('callable-array');
        assert($callable_array instanceof TKeyedArray);

        $properties = [];

        foreach ($callable_array->properties as $offset => $property) {
            $value = $offset === 0 ? $values[0] : $values[1];
            $name_property = $offset === 0
                ? new Union([new TObject(), new TNonEmptyString()])
                : Type::getNonEmptyString();

            // a template is narrowed by what it is bounded by only when it does not intersect as it is
            $item = Type::intersectUnionTypes($value, $property, $codebase)
                // e.g. a literal-string, which may be the name of a class though Psalm has no type for both
                ?? Type::intersectUnionTypes($value, $name_property, $codebase)
                ?? Type::intersectUnionTypes(
                    self::withTemplatesAsTheirBounds($value),
                    $property,
                    $codebase,
                )
                ?? Type::intersectUnionTypes(
                    self::withTemplatesAsTheirBounds($value),
                    $name_property,
                    $codebase,
                );

            if ($item === null || $item->isNever()) {
                return null;
            }

            $properties[$offset] = $item;
        }

        return TKeyedArray::makeCallable($properties);
    }

    /**
     * @param   Truthy|NonEmpty $assertion
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileTruthyOrNonEmpty(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $recursive_check,
    ): Union {
        $types = $existing_var_type->getAtomicTypes();
        $old_var_type_string = $existing_var_type->getId();

        //empty is used a lot to check for array offset existence, so we have to silent errors a lot
        $is_empty_assertion = $assertion instanceof NonEmpty;

        $redundant = !($existing_var_type->possibly_undefined
            || $existing_var_type->possibly_undefined_from_try);

        foreach ($types as $existing_var_type_key => $existing_var_type_part) {
            //if any atomic in the union is either always falsy, we remove it. If not always truthy, we mark the check
            //as not redundant.
            if ($existing_var_type_part->isFalsy()) {
                $redundant = false;
                unset($types[$existing_var_type_key]);
            } elseif ($existing_var_type->possibly_undefined
                || $existing_var_type->possibly_undefined_from_try
                || !$existing_var_type_part->isTruthy()
            ) {
                $redundant = false;
            }
        }

        if (!$redundant && !$types) {
            //every type was removed, this is an impossible assertion
            if ($code_location && $key && !$is_empty_assertion && !$recursive_check) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $key,
                    $assertion,
                    false,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            $failed_reconciliation = 2;

            return Type::getNever();
        }

        if ($redundant) {
            if ($code_location && $key && !$is_empty_assertion && !$recursive_check) {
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

            $failed_reconciliation = 1;

            if (!$types) {
                throw new AssertionError("We must have some types here!");
            }
            return $existing_var_type->setTypes($types)->setProperties(['initialized' => true]);
        }

        if (isset($types['bool'])) {
            unset($types['bool']);
            $types []= new TTrue;
        }

        if (isset($types['array'])) {
            $array_atomic_type = $types['array'];


            if ($array_atomic_type instanceof TArray
                && !$array_atomic_type instanceof TNonEmptyArray
            ) {
                unset($types['array']);
                $types [] = new TNonEmptyArray($array_atomic_type->type_params);
            } elseif ($array_atomic_type instanceof TKeyedArray
                && $array_atomic_type->is_list
                && $array_atomic_type->properties[0]->possibly_undefined
            ) {
                unset($types['array']);
                $properties = $array_atomic_type->properties;
                $properties[0] = $properties[0]->setPossiblyUndefined(false);
                $types [] = $array_atomic_type->setProperties($properties);
            } elseif ($array_atomic_type instanceof TKeyedArray
                && !$array_atomic_type->is_list
                && !$array_atomic_type->isNonEmpty()
            ) {
                unset($types['array']);
                $types [] = $array_atomic_type->fallback_params === null
                    ? self::getShapesWithAnItem($array_atomic_type)
                    : $array_atomic_type->setNonEmpty();
            }
        }

        if (isset($types['mixed'])) {
            $mixed_atomic_type = $types['mixed'];

            if ($mixed_atomic_type::class === TMixed::class) {
                unset($types['mixed']);
                $types []= new TNonEmptyMixed($mixed_atomic_type->from_loop_isset);
            }
        }

        if (isset($types['scalar'])) {
            $scalar_atomic_type = $types['scalar'];

            if ($scalar_atomic_type::class === TScalar::class) {
                unset($types['scalar']);
                $types []= new TNonEmptyScalar();
            }
        }

        if (isset($types['string'])) {
            $string_atomic_type = $types['string'];

            if ($string_atomic_type::class === TString::class) {
                unset($types['string']);
                $types []= new TNonFalsyString(is_php_binary: $string_atomic_type->is_php_binary);
            } elseif ($string_atomic_type::class === TLowercaseString::class
                || $string_atomic_type::class === TNonEmptyLowercaseString::class
            ) {
                unset($types['string']);
                $types []= new TNonFalsyLowercaseString();
            } elseif ($string_atomic_type::class === TNonspecificLiteralString::class
                || $string_atomic_type::class === TNonEmptyNonspecificLiteralString::class
            ) {
                unset($types['string']);
                $types []= new TNonFalsyNonspecificLiteralString();
            } elseif ($string_atomic_type::class === TNonEmptyString::class) {
                unset($types['string']);
                $types []= new TNonFalsyString();
            }
        }

        if (isset($types['numeric-string'])) {
            $numeric_string_atomic_type = $types['numeric-string'];

            if ($numeric_string_atomic_type::class === TNumericString::class) {
                unset($types['numeric-string']);
                $types []= new TNonFalsyNumericString();
            } elseif ($numeric_string_atomic_type instanceof TLowercaseNumericString) {
                unset($types['numeric-string']);
                $types []= new TNonFalsyLowercaseNumericString();
            }
        }

        if ($existing_var_type->hasInt()) {
            $existing_range_types = $existing_var_type->getRangeInts();

            foreach ($existing_range_types as $int_key => $literal_type) {
                if ($literal_type->contains(0)) {
                    unset($types[$int_key]);
                    if ($literal_type->min_bound === null || $literal_type->min_bound <= -1) {
                        $types []= new TIntRange($literal_type->min_bound, -1);
                    }
                    if ($literal_type->max_bound === null || $literal_type->max_bound >= 1) {
                        $types []= new TIntRange(
                            1,
                            $literal_type->max_bound,
                            dependent_list_key: $literal_type->dependent_list_key,
                        );
                    }
                }
            }
        }

        foreach ($types as $type_key => $existing_var_atomic_type) {
            if ($existing_var_atomic_type instanceof TTemplateParam) {
                if (!$existing_var_atomic_type->as->isMixed()) {
                    $template_did_fail = 0;

                    $existing_var_atomic_type = $existing_var_atomic_type->replaceAs(self::reconcileTruthyOrNonEmpty(
                        $assertion,
                        $existing_var_atomic_type->as,
                        $key,
                        $negated,
                        $code_location,
                        $suppressed_issues,
                        $template_did_fail,
                        true,
                    ));

                    if (!$template_did_fail) {
                        unset($types[$type_key]);
                        $types []= $existing_var_atomic_type;
                    }
                }
            }
        }

        if (!$types) {
            throw new AssertionError("We must have some types here!");
        }
        $new = $existing_var_type->setTypes($types);
        if ($new === $existing_var_type && ($new->possibly_undefined || $new->possibly_undefined_from_try)) {
            $new = $existing_var_type->setPossiblyUndefined(false, false);
        } else {
            /** @psalm-suppress InaccessibleProperty We just created this type */
            $new->possibly_undefined = false;
            /** @psalm-suppress InaccessibleProperty We just created this type */
            $new->possibly_undefined_from_try = false;
        }

        // a property that is not empty has been set
        return $new->setProperties(['initialized' => true]);
    }

    /**
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function reconcileClassConstant(
        Codebase $codebase,
        TClassConstant $class_constant_expression,
        Union $existing_type,
        int &$failed_reconciliation,
    ): Union {
        $class_name = $class_constant_expression->fq_classlike_name;
        if (!$codebase->classlike_storage_provider->has($class_name)) {
            return $existing_type;
        }

        $constant_pattern = $class_constant_expression->const_name;

        $resolver = new ClassConstantByWildcardResolver($codebase);
        $matched_class_constant_types = $resolver->resolve(
            $class_name,
            $constant_pattern,
        );

        if ($matched_class_constant_types === null) {
            $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;
            return Type::getNever();
        }

        return TypeCombiner::combine(array_values($matched_class_constant_types), $codebase);
    }

    /**
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileValueOf(
        Codebase $codebase,
        TValueOf $assertion_type,
        int &$failed_reconciliation,
    ): ?Union {
        $reconciled_types = [];

        // For now, only enums are supported here
        foreach ($assertion_type->type->getAtomicTypes() as $atomic_type) {
            $enum_case_to_assert = null;
            if ($atomic_type instanceof TClassConstant) {
                $class_name = $atomic_type->fq_classlike_name;
                $enum_case_to_assert = $atomic_type->const_name;
            } elseif ($atomic_type instanceof TNamedObject) {
                $class_name = $atomic_type->value;
            } else {
                return null;
            }

            if (!$codebase->classOrInterfaceOrEnumExists($class_name)) {
                return null;
            }

            $class_storage = $codebase->classlike_storage_provider->get($class_name);
            if (!$class_storage->is_enum) {
                return null;
            }

            if (!in_array($class_storage->enum_type, ['string', 'int'], true)) {
                return null;
            }

            // For value-of<MyBackedEnum>, the assertion is meant to return *ANY* value of *ANY* enum case
            if ($enum_case_to_assert === null) {
                foreach ($class_storage->enum_cases as $enum_case) {
                    $reconciled_types[] = $enum_case->getValueType($codebase->classlikes);
                }

                continue;
            }

            $enum_case = $class_storage->enum_cases[$enum_case_to_assert] ?? null;
            if ($enum_case === null) {
                return null;
            }

            $reconciled_types[] = $enum_case->getValueType($codebase->classlikes);
        }

        if ($reconciled_types === []) {
            $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;
            return Type::getNever();
        }

        return TypeCombiner::combine($reconciled_types, $codebase, false, false);
    }

    /**
     * @psalm-assert-if-true TCallableObject|TObjectWithProperties|TNamedObject $type
     * @psalm-mutation-free
     */
    private static function areIntersectionTypesAllowed(Codebase $codebase, Atomic $type): bool
    {
        if ($type instanceof TObjectWithProperties || $type instanceof TCallableObject) {
            return true;
        }

        if (!$type instanceof TNamedObject || !$codebase->classlike_storage_provider->has($type->value)) {
            return false;
        }

        $class_storage = $codebase->classlike_storage_provider->get($type->value);

        return !$class_storage->final;
    }

    /**
     * Whether a type holds a callable, a part of which is a scalar (`callable-string`)
     *
     * @psalm-pure
     */
    private static function hasCallableAtomic(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TCallable) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a type holds a scalar of some kind (`scalar`, `array-key`, `int<0, 10>`, ...)
     *
     * @psalm-pure
     */
    private static function hasScalarAtomic(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof Scalar) {
                return true;
            }
        }

        return false;
    }

    /**
     * A loose comparison keeps the bools, as every value is loosely equal to true or to false, and against a string the
     * objects that convert to one, whatever the reconciliation of the other parts gives.
     * Returns false when there are no such parts, and null when the other parts are left to AssertionReconciler.
     */
    private static function reconcileLooseEqualityKeptParts(
        IsLooselyEqual $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        bool $negated,
        bool $inside_loop,
    ): Union|false|null {
        $assertion_type = $assertion->getAtomicType();

        if ($assertion_type instanceof TBool) {
            return false;
        }

        $kept_types = [];
        $other_types = [];

        foreach ($existing_var_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TBool
                || ($assertion_type && self::canBeLooselyEqualToObject($codebase, $atomic_type, $assertion_type))
            ) {
                $kept_types[] = $atomic_type;
            } elseif ($atomic_type instanceof TTemplateParam
                && ($as = self::reconcileLooseEqualityKeptParts(
                    $assertion,
                    $codebase,
                    $atomic_type->as,
                    $negated,
                    $inside_loop,
                )) instanceof Union
            ) {
                if (!$as->isNever()) {
                    $kept_types[] = $atomic_type->replaceAs($as);
                }
            } else {
                $other_types[] = $atomic_type;
            }
        }

        if (!$kept_types) {
            return false;
        }

        if (!$other_types) {
            return $existing_var_type;
        }

        $other_failed_reconciliation = Reconciler::RECONCILIATION_OK;
        $other_type = self::reconcile(
            $assertion,
            $codebase,
            new Union($other_types),
            null,
            $negated,
            null,
            [],
            $other_failed_reconciliation,
            $inside_loop,
        );

        if ($other_type === null) {
            return null;
        }

        return new Union($other_type->isNever()
            ? $kept_types
            : [...$kept_types, ...array_values($other_type->getAtomicTypes())]);
    }

    /**
     * Whether one of the types is a string and the other an object with a `__toString()` it can be loosely equal to
     */
    public static function canBeLooselyEqualToObject(Codebase $codebase, Atomic $type, Atomic $other_type): bool
    {
        return ($type instanceof TString && self::canBeStringableObject($codebase, $other_type))
            || ($other_type instanceof TString && self::canBeStringableObject($codebase, $type));
    }

    /**
     * Whether a value of the type can be an object with a __toString(), loosely equal to a string
     */
    public static function canBeStringableObject(Codebase $codebase, Atomic $type): bool
    {
        if ($type::class === TObject::class) {
            return true;
        }

        if (!$type instanceof TNamedObject) {
            return false;
        }

        // the __toString() of an intersection can come from any of its parts, of a class that isn't final from a
        // child class, and of a class Psalm doesn't know from its unseen declaration. An intersection with a final
        // class or an enum that has no __toString() is never stringable: its object is of that class
        $can_be_stringable = false;

        foreach ([$type, ...$type->extra_types] as $part) {
            if (!$part instanceof TNamedObject) {
                continue;
            }

            if (!$codebase->classOrInterfaceOrEnumExists($part->value)
                || $codebase->methodExists(new MethodIdentifier($part->value, '__tostring'))
            ) {
                $can_be_stringable = true;
                continue;
            }

            $storage = $codebase->classlike_storage_provider->get($part->value);

            if ($storage->final || $storage->is_enum) {
                return false;
            }

            $can_be_stringable = true;
        }

        return $can_be_stringable;
    }

    /**
     * The values loosely equal to a non-scalar: a string where it is an object with `__toString()`, true where it can
     * be truthy, null and false where it is an array that can be empty
     */
    private static function getLooselyEqualNonScalarType(Codebase $codebase, Atomic $new_type_part): Union
    {
        $types = [$new_type_part];

        if (self::canBeStringableObject($codebase, $new_type_part)) {
            $types[] = new TString();
        }

        if (self::canBeLooselyEqualToTrue($new_type_part)) {
            $types[] = new TTrue();
        }

        if (self::getLooselyEqualJuggledAtomic(new TNull(), $new_type_part)) {
            $types[] = new TNull();
            $types[] = new TFalse();
        }

        return TypeCombiner::combine($types, $codebase);
    }

    /**
     * Whether a non-scalar can be truthy, and so loosely equal to true: any object, and an array that can be non-empty
     *
     * @psalm-pure
     */
    private static function canBeLooselyEqualToTrue(Atomic $type): bool
    {
        if ($type instanceof TArray) {
            return !$type->isEmptyArray();
        }

        return $type instanceof TKeyedArray || $type->isObjectType();
    }

    /**
     * The part of a type that can be loosely equal to a value of another kind (`1.0 == 1`, `"1" == 1.0`,
     * `true == "a"`, `false == []`): null when both are of the same kind or aren't juggled, false when no value of it
     * can be equal
     *
     * @psalm-pure
     */
    public static function getLooselyEqualJuggledAtomic(
        Atomic $existing_type_part,
        Atomic $new_type_part,
    ): Atomic|false|null {
        // the values of two arrays are compared loosely too: `[1] == ["1"]`
        if (($existing_type_part instanceof TArray || $existing_type_part instanceof TKeyedArray)
            && ($new_type_part instanceof TArray || $new_type_part instanceof TKeyedArray)
        ) {
            return self::areArrayValuesJuggled($existing_type_part, $new_type_part) ? $existing_type_part : null;
        }

        // every value is loosely equal to true or to false
        if ($existing_type_part instanceof TBool) {
            return $new_type_part instanceof TBool ? null : $existing_type_part;
        }

        if ($new_type_part instanceof TBool) {
            return $existing_type_part;
        }

        // null is loosely equal to an empty array
        if ($existing_type_part instanceof TNull
            && (($new_type_part instanceof TArray && !$new_type_part instanceof TNonEmptyArray)
                || ($new_type_part instanceof TKeyedArray && !$new_type_part->isNonEmpty()))
        ) {
            return $existing_type_part;
        }

        if ($new_type_part instanceof TString) {
            if ($existing_type_part instanceof TString) {
                return null;
            }

            $can_be_numeric = self::canBeNumericString($new_type_part);

            if ($existing_type_part instanceof TScalar) {
                return $existing_type_part;
            }

            if ($existing_type_part instanceof TNull) {
                // null is only equal to ""
                return $can_be_numeric
                    && !$new_type_part instanceof TNonEmptyString
                    && !$new_type_part instanceof TNonEmptyNonspecificLiteralString
                        ? $existing_type_part
                        : false;
            }

            if ($existing_type_part instanceof TInt
                || $existing_type_part instanceof TFloat
                || $existing_type_part instanceof TNumeric
            ) {
                return $can_be_numeric ? $existing_type_part : false;
            }

            if ($existing_type_part instanceof TArrayKey && $can_be_numeric) {
                return $existing_type_part;
            }

            return null;
        }

        if (!$new_type_part instanceof TInt && !$new_type_part instanceof TFloat) {
            return null;
        }

        if ($new_type_part instanceof TInt
            ? $existing_type_part instanceof TInt
            : $existing_type_part instanceof TFloat
        ) {
            return null;
        }

        if ($existing_type_part instanceof TString) {
            if ($existing_type_part instanceof TLiteralString) {
                return is_numeric($existing_type_part->value) ? $existing_type_part : false;
            }

            if ($existing_type_part instanceof TNumericString) {
                return $existing_type_part;
            }

            return self::canBeNumericString($existing_type_part) ? new TNumericString() : false;
        }

        if ($existing_type_part instanceof TNull) {
            // null is only equal to 0
            return !$new_type_part instanceof TIntRange || $new_type_part->contains(0) ? $existing_type_part : false;
        }

        if ($existing_type_part instanceof TInt
            || $existing_type_part instanceof TFloat
            || $existing_type_part instanceof TNumeric
            || $existing_type_part instanceof TScalar
            || $existing_type_part instanceof TArrayKey
        ) {
            return $existing_type_part;
        }

        return null;
    }

    /**
     * Whether a value of one array can be loosely equal to a value of the other of another kind (`[1] == ["1"]`),
     * in nested arrays too; values of the same kind compare like `===`
     *
     * @psalm-pure
     */
    private static function areArrayValuesJuggled(
        TArray|TKeyedArray $existing_array,
        TArray|TKeyedArray $new_array,
        array $seen = [],
    ): bool {
        $new_values = $new_array instanceof TArray
            ? $new_array->type_params[1]
            : $new_array->getGenericValueType();
        $existing_values = $existing_array instanceof TArray
            ? $existing_array->type_params[1]
            : $existing_array->getGenericValueType();

        if ($existing_values->getRecursiveParts() !== null || $new_values->getRecursiveParts() !== null) {
            $pair = $existing_values->getId() . ' ' . $new_values->getId();

            if (isset($seen[$pair])) {
                return false;
            }

            $seen[$pair] = true;
        }

        foreach ($existing_values->getAtomicTypes() as $existing_value) {
            if ($existing_value instanceof TMixed || $existing_value instanceof TScalar) {
                return true;
            }

            foreach ($new_values->getAtomicTypes() as $new_value) {
                if (($existing_value instanceof TArray || $existing_value instanceof TKeyedArray)
                    && ($new_value instanceof TArray || $new_value instanceof TKeyedArray)
                ) {
                    if (self::areArrayValuesJuggled($existing_value, $new_value, $seen)) {
                        return true;
                    }

                    continue;
                }

                if (self::getLooselyEqualJuggledAtomic($existing_value, $new_value) instanceof Atomic
                    || self::getLooselyEqualJuggledAtomic($new_value, $existing_value) instanceof Atomic
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Class names, callable names and gettype() results are never numeric
     *
     * @psalm-pure
     */
    private static function canBeNumericString(TString $type): bool
    {
        return !$type instanceof TClassString
            && !$type instanceof TCallableString
            && !$type instanceof TTraitString
            && !$type instanceof TDependentGetClass
            && !$type instanceof TDependentGetType
            && !$type instanceof TDependentGetDebugType;
    }

    /**
     * @psalm-pure
     */
    public static function withTemplatesAsTheirBounds(Union $type): Union
    {
        if (!$type->hasTemplate()) {
            return $type;
        }

        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                foreach (self::getTemplateBound($atomic_type)->getAtomicTypes() as $bound_atomic_type) {
                    $atomic_types[] = $bound_atomic_type;
                }
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        return $type->setTypes($atomic_types);
    }

    /**
     * The template with its bound replaced by the narrowed one, or null where nothing of the bound is left
     *
     * @psalm-pure
     */
    private static function withNarrowedBound(TTemplateParam $template, Union $narrowed_bound): ?TTemplateParam
    {
        return $narrowed_bound->isNever() ? null : $template->replaceAs($narrowed_bound);
    }

    /**
     * A list check of a union with templates narrows the bound of each of them, or null without a template
     *
     * @param string[] $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileListOfTemplates(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
        bool $is_non_empty,
    ): ?Union {
        if (!$existing_var_type->hasTemplate()
            || $existing_var_type->hasMixed()
            || self::hasNestedTemplate($existing_var_type)
        ) {
            return null;
        }

        $array_types = [];

        foreach ($existing_var_type->getAtomicTypes() as $type) {
            $part = $type instanceof TTemplateParam ? $type->as : new Union([$type]);
            $part_failed_reconciliation = Reconciler::RECONCILIATION_OK;
            // the bound of a template may be another template
            $lists = self::reconcileListOfTemplates(
                $assertion,
                $part,
                null,
                $negated,
                null,
                $suppressed_issues,
                $part_failed_reconciliation,
                $is_equality,
                $is_non_empty,
            ) ?? self::reconcileList(
                $assertion,
                $part,
                null,
                $negated,
                null,
                $suppressed_issues,
                $part_failed_reconciliation,
                $is_equality,
                $is_non_empty,
            );

            if ($lists->isNever()) {
                continue;
            }

            $array_types = $type instanceof TTemplateParam
                ? [...$array_types, $type->replaceAs($lists)]
                : [...$array_types, ...array_values($lists->getAtomicTypes())];
        }

        return self::finishReconciliation(
            $array_types ? TypeCombiner::combine($array_types) : null,
            false,
            !$is_equality,
            true,
            $existing_var_type,
            $existing_var_type->getId(),
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * Whether a template is nested in a part that is not a template (an intersection member, `array<int, V>`): such a
     * part isn't narrowed through its bound
     *
     * @psalm-pure
     */
    private static function hasNestedTemplate(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TTemplateParam && (new Union([$atomic_type]))->hasTemplate()) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a template is bounded by, looking through the templates that bound it (`U of T`, `T of string`), those
     * of a union too (`P of array<I>|I`, `I of bool|object`)
     *
     * @psalm-pure
     */
    private static function getTemplateBound(TTemplateParam $template, int $depth = 0): Union
    {
        $parts = [];
        $has_template = false;

        foreach ($template->as->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTemplateParam && $depth < 8) {
                $has_template = true;

                foreach (self::getTemplateBound($atomic, $depth + 1)->getAtomicTypes() as $part) {
                    $parts[] = $part;
                }
            } else {
                $parts[] = $atomic;
            }
        }

        return $has_template ? new Union($parts) : $template->as;
    }

    /**
     * Reports a redundant assertion, or one that leaves no type, and returns $result, or never when there is none
     *
     * @param bool $flag_redundant whether a reported redundant assertion sets RECONCILIATION_REDUNDANT
     * @param string[] $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function finishReconciliation(
        ?Union $result,
        bool $redundant,
        bool $report,
        bool $flag_redundant,
        Union|MutableUnion $existing_var_type,
        string $old_var_type_string,
        ?string $key,
        Assertion $assertion,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): Union {
        if (($redundant || $result === null) && $report && $key && $code_location) {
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

            if ($flag_redundant && $redundant) {
                $failed_reconciliation = Reconciler::RECONCILIATION_REDUNDANT;
            }
        }

        if ($result !== null) {
            return $result;
        }

        $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

        return Type::getNever();
    }
}
