<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\CoalesceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\ClassLikeStringComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\ContainsTypeVariableVisitor;
use Psalm\Internal\TypeVisitor\FromDocblockFinder;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\DocblockTypeContradiction;
use Psalm\Issue\TypeDoesNotContainNull;
use Psalm\Issue\TypeDoesNotContainType;
use Psalm\IssueBuffer;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\DoesNotHaveExactCount;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\HasArrayValue;
use Psalm\Storage\Assertion\HasMethod;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsAClass;
use Psalm\Storage\Assertion\IsClassEqual;
use Psalm\Storage\Assertion\IsEqualIsset;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsLooselyEqual;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\NestedAssertions;
use Psalm\Storage\Assertion\NonEmpty;
use Psalm\Storage\Assertion\NotInArray;
use Psalm\Storage\Assertion\PassesCtype;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TEmptyNumeric;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Reconciler;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_search;
use function array_values;
use function assert;
use function count;
use function floor;
use function in_array;
use function is_finite;
use function is_float;
use function is_infinite;
use function is_int;
use function is_numeric;
use function is_string;
use function ltrim;
use function preg_match;
use function reset;
use function rtrim;
use function str_starts_with;
use function strtolower;

use const ARRAY_FILTER_USE_KEY;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * @internal
 * @psalm-type TemplateKeyOrValueOfBounds = array<
 *     string,
 *     array{TTemplateKeyOf|TTemplateValueOf|TTemplateIndexedAccess|TKeyOf|TValueOf, Union},
 * >
 * @psalm-type TemplateParamKeyOrValueOfBound = array{TTemplateParam, Union, TemplateKeyOrValueOfBounds, Union}
 */
final class AssertionReconciler extends Reconciler
{
    /**
     * What filtering a recursive type with another gave during the outermost one, false while it goes on
     *
     * @var array<string, Union|false|null>
     */
    private static array $filtering = [];

    /**
     * Whether the outermost filter compares a value with another, which keeps the types nested in recursive ones
     */
    private static bool $compares = false;

    /**
     * An assertion says of a union of shapes what it says of each of them.
     *
     * @param array<string, array<string, Union>> $template_type_map
     * @param string[] $suppressed_issues
     * @param-out Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileDisjointShapes(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        ?int &$failed_reconciliation,
        bool $negated,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $array_type = $existing_var_type->getArray();
        assert($array_type instanceof TKeyedArray);

        // what there is to report is reported of the shapes as one
        $merged_result_type = self::reconcileUnion(
            $assertion,
            $existing_var_type->getBuilder()->addType($array_type->setDisjointShapes([]))->freeze(),
            $key,
            $statements_analyzer,
            $inside_loop,
            $template_type_map,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
            $negated,
        );

        if ($failed_reconciliation !== Reconciler::RECONCILIATION_OK) {
            return $failed_reconciliation === Reconciler::RECONCILIATION_REDUNDANT
                ? $existing_var_type
                : $merged_result_type;
        }

        $result_type = null;
        $shapes = $array_type->getDisjointMembers();
        if ($assertion instanceof DoesNotHaveExactCount) {
            // the value is none of the shapes that always have that many items, unless they all do
            $shapes = array_values(array_filter(
                $shapes,
                static fn(TKeyedArray|TArray $shape): bool => !$shape instanceof TKeyedArray
                    || $shape->getMinCount() !== $assertion->count
                    || $shape->getMaxCount() !== $assertion->count,
            )) ?: $shapes;
        }
        $changed = false;
        $asserted_shapes = self::getAssertedSealedShapes($assertion);

        foreach ($shapes as $shape) {
            // the value is one of the shapes, and a sealed shape rules out those of no common key but the empty array
            // both may be; a single shape asserted to be one of no common key still gets the keys of both (#3095)
            if ($asserted_shapes !== []) {
                $shares_a_key = false;
                $both_may_be_empty = false;
                foreach ($asserted_shapes as $asserted_shape) {
                    if ($shape instanceof TKeyedArray
                        && array_intersect_key($shape->properties, $asserted_shape->properties)
                    ) {
                        $shares_a_key = true;
                        break;
                    }

                    $both_may_be_empty = $both_may_be_empty
                        || (self::mayBeEmpty($shape) && self::mayBeEmpty($asserted_shape));
                }

                if (!$shares_a_key) {
                    $changed = true;

                    if ($both_may_be_empty) {
                        $result_type = Type::combineUnionTypes(Type::getEmptyArray(), $result_type, $codebase);
                    }

                    continue;
                }
            }

            $shape_failed_reconciliation = Reconciler::RECONCILIATION_OK;
            $shape_type = $existing_var_type->getBuilder()->addType($shape)->freeze();
            $shape_result_type = self::reconcileUnion(
                $assertion,
                $shape_type,
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
                null,
                $suppressed_issues,
                $shape_failed_reconciliation,
                $negated,
            );

            if ($shape_failed_reconciliation === Reconciler::RECONCILIATION_EMPTY
                || $shape_result_type->isNever()
                || $shape_result_type->isUnionEmpty()
            ) {
                $changed = true;
                continue;
            }

            $changed = $changed || $shape_result_type->getId() !== $shape_type->getId();
            $result_type = Type::combineUnionTypes($shape_result_type, $result_type, $codebase);
        }

        // no shape is narrowed: the assertion is redundant when it is for each of them
        if (!$changed && $code_location && $key !== null) {
            foreach ($shapes as $shape) {
                IssueBuffer::startRecording();
                self::reconcileUnion(
                    $assertion,
                    $existing_var_type->getBuilder()->addType($shape)->freeze(),
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                    $code_location,
                    $suppressed_issues,
                    $shape_failed_reconciliation,
                    $negated,
                );
                $shape_issues = IssueBuffer::clearRecordingLevel();
                IssueBuffer::stopRecording();

                if ($shape_issues === []) {
                    return $result_type ?? $existing_var_type;
                }
            }

            self::reconcileUnion(
                $assertion,
                $existing_var_type->getBuilder()->addType($shapes[0])->freeze(),
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $negated,
            );

            // the ids are equal, but the assertion may have changed a flag (`isset()` drops possibly_undefined)
            return $result_type ?? $existing_var_type;
        }

        return $result_type ?? $merged_result_type;
    }

    /**
     * The sealed shapes an assertion says the value is one of, or none when it allows anything else
     *
     * @return list<TKeyedArray>
     * @psalm-pure
     */
    private static function getAssertedSealedShapes(Assertion $assertion): array
    {
        if (!$assertion instanceof IsType) {
            return [];
        }

        $atomics = [$assertion->type];
        $shapes = [];
        while (($atomic = array_pop($atomics)) !== null) {
            if ($atomic instanceof TTemplateParam) {
                $atomics = [...$atomics, ...$atomic->as->getAtomicTypes()];
            } elseif ($atomic instanceof TKeyedArray && $atomic->fallback_params === null) {
                $shapes[] = $atomic;
            } else {
                return [];
            }
        }

        return $shapes;
    }

    /**
     * @psalm-pure
     */
    private static function mayBeEmpty(TKeyedArray|TArray $shape): bool
    {
        if ($shape instanceof TArray) {
            return $shape->isEmptyArray();
        }

        foreach ($shape->properties as $property) {
            if (!$property->possibly_undefined) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reconciles types
     *
     * think of this as a set of functions e.g. empty(T), notEmpty(T), null(T), notNull(T) etc. where
     *  - empty(Object) => null,
     *  - empty(bool) => false,
     *  - notEmpty(Object|null) => Object,
     *  - notEmpty(Object|false) => Object
     *
     * @param   string[]            $suppressed_issues
     * @param   array<string, array<string, Union>> $template_type_map
     * @param-out Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    public static function reconcile(
        Assertion $assertion,
        ?Union $existing_var_type,
        ?string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        ?CodeLocation $code_location = null,
        array $suppressed_issues = [],
        ?int &$failed_reconciliation = Reconciler::RECONCILIATION_OK,
        bool $negated = false,
    ): Union {
        if ($assertion instanceof PassesCtype) {
            if ($existing_var_type !== null && !$existing_var_type->hasMixed()) {
                return self::reconcileCtype(
                    $assertion,
                    $existing_var_type,
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                    $code_location,
                    $suppressed_issues,
                    $failed_reconciliation,
                    $negated,
                );
            }

            $assertion = new IsType($assertion->string_type);
        }

        $assertion = self::resolveClassAlias($statements_analyzer->codebase, $assertion);

        if ($existing_var_type?->from_array_key && !$existing_var_type->hasInt()) {
            return self::reconcileArrayKey(
                $assertion,
                $existing_var_type,
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $negated,
            );
        }

        if ($existing_var_type?->hasDisjointShapes()) {
            return self::reconcileDisjointShapes(
                $assertion,
                $existing_var_type,
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $negated,
            );
        }

        // a template bounded by key-of<T> or value-of<T> is reconciled with the bound they stand for
        if ($existing_var_type !== null
            && ($template_param_bounds = self::getTemplateParamKeyOrValueOfBounds(
                $statements_analyzer->codebase,
                $existing_var_type,
            )) !== []
        ) {
            return self::restoreTemplateParamKeyOrValueOf(
                $statements_analyzer->codebase,
                $existing_var_type,
                self::reconcile(
                    $assertion,
                    self::expandTemplateParams($existing_var_type, $template_param_bounds),
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                    $code_location,
                    $suppressed_issues,
                    $failed_reconciliation,
                    $negated,
                ),
                $template_param_bounds,
            );
        }

        // `is_a($v, A::class, true)` narrows the objects and the class strings of `$v` each as it would on their own
        if ($assertion instanceof IsAClass
            && $assertion->allow_string
            && $existing_var_type !== null
            && ($parts = self::splitObjectsAndStrings($existing_var_type)) !== null
        ) {
            $reconciled_parts = [];
            $part_failed_reconciliation = Reconciler::RECONCILIATION_OK;

            // a part on its own may be redundant or impossible, the check as a whole is not: nothing is reported
            foreach ($parts as $part) {
                $reconciled_part = self::reconcileUnion(
                    $assertion,
                    $part,
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                    null,
                    $suppressed_issues,
                    $part_failed_reconciliation,
                    $negated,
                );

                if (!$reconciled_part->isNever()) {
                    $reconciled_parts[] = $reconciled_part;
                }
            }

            if ($reconciled_parts !== []) {
                $failed_reconciliation = Reconciler::RECONCILIATION_OK;

                return Type::combineUnionTypeArray($reconciled_parts, $statements_analyzer->codebase);
            }
        }

        return self::reconcileUnion(
            $assertion,
            $existing_var_type,
            $key,
            $statements_analyzer,
            $inside_loop,
            $template_type_map,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
            $negated,
        );
    }

    /**
     * The assertion on the class a class_alias() names: the alias has no storage
     *
     * @psalm-capabilities read-props
     */
    private static function resolveClassAlias(Codebase $codebase, Assertion $assertion): Assertion
    {
        if ($assertion instanceof IsClassEqual) {
            return $codebase->classlikes->isClassAlias($assertion->type)
                ? new IsClassEqual($codebase->classlikes->getUnAliasedName($assertion->type))
                : $assertion;
        }

        $type = $assertion->getAtomicType();

        if (!$type instanceof TNamedObject
            || $assertion->isNegation()
            || !$codebase->classlikes->isClassAlias($type->value)
        ) {
            return $assertion;
        }

        $type = $type->setValue($codebase->classlikes->getUnAliasedName($type->value));

        return $assertion instanceof IsAClass
            ? new IsAClass(
                $type,
                $assertion->allow_string,
                $assertion->strict_subclass,
                $assertion->allow_string_certain,
            )
            : $assertion->setAtomicType($type);
    }

    /**
     * Reconciles the type of a key that may be an int its type doesn't say. The int is only shown when the assertion
     * leaves nothing else.
     *
     * @param   string[]            $suppressed_issues
     * @param   array<string, array<string, Union>> $template_type_map
     * @param-out Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileArrayKey(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        ?int &$failed_reconciliation,
        bool $negated,
    ): Union {
        if ($assertion instanceof IsNotIdentical && $assertion->getAtomicType() instanceof TInt
            || $assertion instanceof NotInArray && $assertion->type->hasInt()
        ) {
            $failed_reconciliation = Reconciler::RECONCILIATION_OK;

            return $existing_var_type;
        }

        $is_check_of_int_or_string = self::isCheckOfIntOrString($assertion);

        $reconciled_type = self::reconcile(
            $assertion,
            $is_check_of_int_or_string
                ? ArrayAnalyzer::addHiddenIntKey($existing_var_type)
                : $existing_var_type->setProperties(['from_array_key' => false]),
            $key,
            $statements_analyzer,
            $inside_loop,
            $template_type_map,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
            $negated,
        );

        if (!$is_check_of_int_or_string) {
            return $assertion instanceof InArray && $assertion->type->hasInt()
                ? $reconciled_type->setProperties(['from_array_key' => true])
                : ArrayAnalyzer::getReadKeyType($reconciled_type);
        }

        if (!$assertion instanceof IsNotType || $reconciled_type->isSingleAtomic()) {
            return $reconciled_type;
        }

        $visible_type = $reconciled_type->getBuilder();

        if ($visible_type->removeType('int')) {
            $visible_type->from_array_key = true;
        }

        return $visible_type->freeze();
    }

    /**
     * Whether the assertion tells the ints from the strings among the keys of an array
     *
     * @psalm-pure
     */
    private static function isCheckOfIntOrString(Assertion $assertion): bool
    {
        if ($assertion instanceof InArray) {
            return $assertion->type->hasInt() && !$assertion->type->hasString();
        }

        $atomic_type = $assertion->getAtomicType();

        return $atomic_type instanceof TInt
            ? $assertion instanceof IsType || $assertion instanceof IsNotType || $assertion instanceof IsIdentical
            : $atomic_type !== null
                && $atomic_type::class === TString::class
                && ($assertion instanceof IsType || $assertion instanceof IsNotType);
    }

    /**
     * The objects and the strings of a type holding both, apart. Its other types, which `is_a()` is never true for,
     * are left out.
     *
     * @return array{Union, Union}|null
     * @psalm-pure
     */
    private static function splitObjectsAndStrings(Union $type): ?array
    {
        $objects = [];
        $strings = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic->isObjectType()) {
                $objects[] = $atomic;
            } elseif ($atomic instanceof TString) {
                $strings[] = $atomic;
            } elseif ($atomic instanceof TMixed || $atomic instanceof TTemplateParam) {
                return null;
            }
        }

        return $objects && $strings
            ? [$type->setTypes($objects), $type->setTypes($strings)]
            : null;
    }

    /**
     * @param   string[]            $suppressed_issues
     * @param   array<string, array<string, Union>> $template_type_map
     * @param-out Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileUnion(
        Assertion $assertion,
        ?Union $existing_var_type,
        ?string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        ?int &$failed_reconciliation,
        bool $negated,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        $failed_reconciliation = Reconciler::RECONCILIATION_OK;

        $is_negation = $assertion->isNegation();

        if ($assertion instanceof NestedAssertions) {
            $assertion = new Falsy();
            $is_negation = true;
        }

        if ($existing_var_type === null
            && is_string($key)
            && VariableFetchAnalyzer::isSuperGlobal($key)
        ) {
            $existing_var_type = VariableFetchAnalyzer::getGlobalType($key, $codebase->analysis_php_version_id);
        }

        if ($existing_var_type === null) {
            return self::getMissingType(
                $assertion,
                $inside_loop,
            );
        }

        // `$a !== $b` narrows only where it is false: where it is true, the operands may hold what they share
        if ($assertion instanceof IsNotIdentical && $assertion->of_operands) {
            return $existing_var_type;
        }

        if ($assertion instanceof IsNotType && $assertion->comparand !== null) {
            return $existing_var_type;
        }

        $type_variables = [];

        foreach ($existing_var_type->getAtomicTypes() as $existing_atomic) {
            if ($existing_atomic instanceof TTypeVariable) {
                $type_variables[] = $existing_atomic;
            }
        }

        if ($type_variables) {
            // A type variable's constraints reconcile at the end of the
            // surrounding function-like: asserting a simple type on it
            // records that type as a lower bound and keeps the variable
            // alive, rather than narrowing it away (which would report
            // spurious contradictions). Other assertions (like instanceof
            // checks, which can simply be false at runtime) leave its bounds
            // alone.
            if (!$is_negation
                && ($assertion_atomic_type = $assertion->getAtomicType())
                && $assertion_atomic_type instanceof Scalar
            ) {
                foreach ($type_variables as $type_variable) {
                    $statements_analyzer->type_variable_tracker->addBounds(
                        [[$type_variable->name, new TemplateBound(new Union([$assertion_atomic_type]))]],
                        [],
                        $code_location,
                    );
                }
            }

            return new Union($type_variables);
        }

        $template_key_or_value_of_bounds = self::getTemplateKeyOrValueOfBounds($codebase, $existing_var_type);

        if ($template_key_or_value_of_bounds) {
            $expanded_var_type = self::expandBounds($existing_var_type, $template_key_or_value_of_bounds);

            $reconciled_type = self::reconcile(
                $assertion,
                $expanded_var_type,
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $negated,
            );

            return self::restoreTemplateKeyOrValueOf(
                $codebase,
                $existing_var_type,
                $expanded_var_type,
                $reconciled_type,
                $template_key_or_value_of_bounds,
            );
        }

        if (($assertion instanceof IsLooselyEqual || $assertion instanceof IsNotLooselyEqual)
            && ($assertion->type instanceof TNull
                || $assertion->type instanceof TTrue
                || $assertion->type instanceof TFalse)
        ) {
            return self::reconcileLooseNullOrBoolComparison(
                $assertion,
                $existing_var_type,
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $negated,
            );
        }

        if ($is_negation) {
            return NegatedAssertionReconciler::reconcile(
                $statements_analyzer,
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $inside_loop,
            );
        }

        if ($assertion instanceof HasArrayValue) {
            return ArrayValueAssertionReconciler::reconcile(
                $assertion,
                $existing_var_type,
                $statements_analyzer,
                $inside_loop,
                $failed_reconciliation,
            );
        }

        $assertion_type = $assertion->getAtomicType();

        if ($assertion_type instanceof TLiteralInt
            || $assertion_type instanceof TLiteralString
            || $assertion_type instanceof TLiteralFloat
            || $assertion_type instanceof TEnumCase
        ) {
            return self::handleLiteralEquality(
                $statements_analyzer,
                $assertion,
                $assertion_type,
                $existing_var_type,
                $existing_var_type->getId(),
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        if ($key === '$this'
            && ($assertion instanceof IsType || $assertion instanceof IsAClass)
            && ($other_class_type = self::getThisOfAnotherClass(
                $statements_analyzer,
                $existing_var_type,
                $assertion_type,
            ))
        ) {
            return $other_class_type;
        }

        if ($assertion instanceof IsAClass) {
            $new_type_part = self::handleIsA(
                $assertion,
                $codebase,
                $existing_var_type,
                $template_type_map,
                $code_location,
                $key,
                $suppressed_issues,
            );

            if ($new_type_part instanceof Union) {
                return $new_type_part;
            }
        } else {
            $simply_reconciled_type = SimpleAssertionReconciler::reconcile(
                $assertion,
                $codebase,
                $assertion instanceof HasMethod
                    ? self::withEveryTemplateBoundClass($existing_var_type, $template_type_map)
                    : $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $inside_loop,
                $statements_analyzer->getFilePath(),
            );

            if ($simply_reconciled_type) {
                return $simply_reconciled_type;
            }

            if ($assertion instanceof IsClassEqual) {
                // a class name, even one that reads as a type (`numeric`, `scalar`)
                $new_type_part = TNamedObject::createFromName($assertion->type);
            } else {
                $new_type_part = $assertion_type ?? new TMixed();
            }
        }

        if ($existing_var_type->hasMixed()) {
            if ($assertion instanceof IsLooselyEqual
                && $new_type_part instanceof Scalar
            ) {
                return $existing_var_type;
            }

            if ($new_type_part instanceof TNamedObject) {
                $new_type_part = $new_type_part->setFromMixed(true);
            }

            return new Union([$new_type_part]);
        }

        $refined_type = self::refineWithJuggling(
            $statements_analyzer,
            $assertion,
            $new_type_part,
            $existing_var_type,
            $key,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );

        // an object of a value known only as `object` may be of any class too
        if ($new_type_part instanceof TNamedObject
            && !array_any(
                $existing_var_type->getAtomicTypes(),
                static fn(Atomic $part): bool => $part instanceof TNamedObject || $part instanceof TTemplateParam,
            )
        ) {
            $refined_parts = [];
            foreach ($refined_type->getAtomicTypes() as $part) {
                $refined_parts[] = $part instanceof TNamedObject ? $part->setFromMixed(true) : $part;
            }
            $refined_type = $refined_type->setTypes($refined_parts);
        }

        return TypeExpander::expandUnion(
            $codebase,
            $refined_type,
            null,
            null,
            null,
            true,
            false,
            false,
            true,
        );
    }

    /**
     * What `$this` is where only other classes running the same code reach the branch: `is_callable($this)` in a parent
     * constructor or a trait is false for a final class without `__invoke()`, but not for another child or user.
     * Null when the class itself may pass the check.
     */
    private static function getThisOfAnotherClass(
        StatementsAnalyzer $statements_analyzer,
        Union $this_type,
        ?Atomic $asserted_type,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;
        $this_object = $this_type->isSingleAtomic() ? $this_type->getSingleAtomic() : null;

        if (!$this_object instanceof TNamedObject
            || !$codebase->classlike_storage_provider->has($this_object->value)
            || !$codebase->classlike_storage_provider->get($this_object->value)->final
            || !self::isAnalysedForAnotherClass($statements_analyzer, $this_type)
            // the code itself narrowed `$this` to that class, e.g. with `$this instanceof FinalChild`
            || (!$this_object->is_static
                && !$statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer)
        ) {
            return null;
        }

        if ($asserted_type instanceof TCallable) {
            if (CallableTypeComparator::getInvokeMember($codebase, $this_object) !== null) {
                return null;
            }

            $asserted_type = new TCallableObject();
        } elseif (!$asserted_type instanceof TNamedObject
            || !$codebase->classOrInterfaceExists($asserted_type->value)
            || strtolower($this_object->value) === strtolower($asserted_type->value)
            || $codebase->classExtendsOrImplements($this_object->value, $asserted_type->value)
        ) {
            return null;
        }

        // the branch initialises nothing of this class, and the code is analysed as its own class elsewhere
        if ($statements_analyzer->collects_initializations) {
            return Type::getNever();
        }

        return new Union([$this_object->addIntersectionType($asserted_type)]);
    }

    /**
     * An int that passes the check stays an int, what else passes it is a string
     *
     * @param string[] $suppressed_issues
     * @param array<string, array<string, Union>> $template_type_map
     * @param-out Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileCtype(
        PassesCtype $assertion,
        Union $existing_var_type,
        ?string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        ?int &$failed_reconciliation,
        bool $negated,
    ): Union {
        $failed_reconciliation = Reconciler::RECONCILIATION_OK;
        $passing_types = [];
        $other_types = [];

        foreach ($existing_var_type->getAtomicTypes() as $existing_atomic) {
            if ($existing_atomic instanceof TInt) {
                $existing_range = TIntRange::convertToIntRange($existing_atomic);
            } elseif ($existing_atomic instanceof TArrayKey
                || $existing_atomic instanceof TScalar
                || $existing_atomic instanceof TNumeric
            ) {
                $existing_range = new TIntRange(null, null);
                $other_types[] = $existing_atomic;
            } else {
                // a template that an int of its bound passes the check with is not narrowed
                if ($existing_atomic instanceof TTemplateParam
                    && !$existing_atomic->as->hasMixed()
                    && self::reconcileCtype(
                        $assertion,
                        $existing_atomic->as,
                        null,
                        $statements_analyzer,
                        $inside_loop,
                        $template_type_map,
                        null,
                        $suppressed_issues,
                        $bound_failed_reconciliation,
                        $negated,
                    )->hasInt()
                ) {
                    $passing_types[] = $existing_atomic;
                } else {
                    $other_types[] = $existing_atomic;
                }

                continue;
            }

            foreach ($assertion->int_ranges as $int_range) {
                $passing_range = TIntRange::intersectIntRanges($existing_range, $int_range);

                if ($passing_range !== null) {
                    $passing_types[] = $existing_atomic instanceof TLiteralInt ? $existing_atomic : $passing_range;
                }
            }
        }

        $codebase = $statements_analyzer->codebase;
        $other_type = $other_types !== [] ? new Union($other_types) : null;

        if ($other_type !== null
            && self::filterTypeWithAnother($codebase, $other_type, new Union([$assertion->string_type])) !== null
        ) {
            $string_type = self::reconcile(
                new IsType($assertion->string_type),
                $other_type,
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
                null,
                $suppressed_issues,
                $string_failed_reconciliation,
                $negated,
            );

            $passing_types = [...$passing_types, ...array_values($string_type->getAtomicTypes())];
        }

        if ($passing_types !== []) {
            return TypeCombiner::combine($passing_types, $codebase);
        }

        if ($code_location && $key !== null) {
            self::triggerIssueForImpossible(
                $existing_var_type,
                $existing_var_type->getId(),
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

    /**
     * The templates of a type bounded by key-of<T>, value-of<T>, T[K], key-of or value-of properties-of<T> or another
     * such template, with their bound where those stand for what they are bounded by
     *
     * @return array<string, TemplateParamKeyOrValueOfBound>
     */
    private static function getTemplateParamKeyOrValueOfBounds(Codebase $codebase, Union $existing_var_type): array
    {
        $template_param_bounds = [];

        foreach ($existing_var_type->getAtomicTypes() as $atomic_key => $existing_atomic) {
            if (!$existing_atomic instanceof TTemplateParam) {
                continue;
            }

            $nested_bounds = self::getTemplateParamKeyOrValueOfBounds($codebase, $existing_atomic->as);
            $as = self::expandTemplateParams($existing_atomic->as, $nested_bounds);
            $bounds = self::getTemplateKeyOrValueOfBounds($codebase, $as);

            if ($nested_bounds === [] && $bounds === []) {
                continue;
            }

            $template_param_bounds[$atomic_key] = [$existing_atomic, $as, $bounds, self::expandBounds($as, $bounds)];
        }

        return $template_param_bounds;
    }

    /**
     * The type with its key-of<T>, value-of<T>, T[K] and key-of or value-of properties-of<T> atomics replaced by the
     * bound each stands for
     *
     * @param TemplateKeyOrValueOfBounds $bounds
     * @psalm-pure
     */
    private static function expandBounds(Union $type, array $bounds): Union
    {
        if ($bounds === []) {
            return $type;
        }

        $expanded_type = $type->getBuilder();

        foreach ($bounds as $atomic_key => [, $bound]) {
            $expanded_type->removeType($atomic_key);

            foreach ($bound->getAtomicTypes() as $bound_atomic) {
                $expanded_type->addType($bound_atomic);
            }
        }

        return $expanded_type->freeze();
    }

    /**
     * @param array<string, TemplateParamKeyOrValueOfBound> $template_param_bounds
     * @psalm-capabilities read-props
     */
    private static function expandTemplateParams(Union $type, array $template_param_bounds): Union
    {
        if ($template_param_bounds === []) {
            return $type;
        }

        $expanded_type = $type->getBuilder();

        foreach ($template_param_bounds as $atomic_key => [$template, , , $expanded_as]) {
            $expanded_type->removeType($atomic_key);
            $expanded_type->addType($template->replaceAs($expanded_as));
        }

        return $expanded_type->freeze();
    }

    /**
     * A template reconciled with its key-of<T> or value-of<T> bound expanded gets back the part of that bound within
     * what is left of the expanded one
     *
     * @param non-empty-array<string, TemplateParamKeyOrValueOfBound> $template_param_bounds
     */
    private static function restoreTemplateParamKeyOrValueOf(
        Codebase $codebase,
        Union $existing_var_type,
        Union $reconciled_type,
        array $template_param_bounds,
    ): Union {
        if ($reconciled_type->isNever() || $reconciled_type->failed_reconciliation) {
            return $reconciled_type;
        }

        $new_type = $reconciled_type->getBuilder();
        $other_atomics = array_diff_key($existing_var_type->getAtomicTypes(), $template_param_bounds);

        foreach ($template_param_bounds as [$template, $as, $bounds, $expanded_as]) {
            $values = [];

            foreach ($reconciled_type->getAtomicTypes() as $reconciled_key => $reconciled_atomic) {
                if ($reconciled_atomic instanceof TTemplateParam) {
                    if ($reconciled_atomic->param_name === $template->param_name
                        && $reconciled_atomic->defining_class === $template->defining_class
                    ) {
                        // the reconciled template keeps what an assertion intersected it with
                        $new_type->removeType($reconciled_key);
                        $new_type->addType($reconciled_atomic->replaceAs(self::restoreTemplateParamBound(
                            $codebase,
                            $template,
                            $as,
                            $bounds,
                            $expanded_as,
                            $reconciled_atomic->as,
                        )));
                    }

                    continue;
                }

                // a value of the bound, as the null `$v === null` leaves of `V of value-of<T>`, is still the template
                if ($new_type->hasType($reconciled_key)
                    && UnionTypeComparator::isContainedBy($codebase, new Union([$reconciled_atomic]), $expanded_as)
                    && !array_any(
                        $other_atomics,
                        static fn(Atomic $other_atomic): bool => AtomicTypeComparator::isContainedBy(
                            $codebase,
                            $reconciled_atomic,
                            $other_atomic,
                        ),
                    )
                ) {
                    $values[$reconciled_key] = $reconciled_atomic;
                }
            }

            if ($values === []) {
                continue;
            }

            foreach ($values as $value_key => $_) {
                $new_type->removeType($value_key);
            }

            $new_type->addType($template->replaceAs(self::restoreTemplateParamBound(
                $codebase,
                $template,
                $as,
                $bounds,
                $expanded_as,
                new Union(array_values($values)),
            )));
        }

        return $new_type->freeze();
    }

    /**
     * The bound of a template bounded by key-of<T> or value-of<T>, narrowed to what the reconciliation left of it
     *
     * @param TemplateKeyOrValueOfBounds $bounds
     */
    private static function restoreTemplateParamBound(
        Codebase $codebase,
        TTemplateParam $template,
        Union $as,
        array $bounds,
        Union $expanded_as,
        Union $narrowed_as,
    ): Union {
        if ($bounds !== []) {
            $narrowed_as = self::restoreTemplateKeyOrValueOf($codebase, $as, $expanded_as, $narrowed_as, $bounds);
        }

        // a template bounded by another one gets that one's bound back too
        $nested_bounds = self::getTemplateParamKeyOrValueOfBounds($codebase, $template->as);

        return $nested_bounds === []
            ? $narrowed_as
            : self::restoreTemplateParamKeyOrValueOf($codebase, $template->as, $narrowed_as, $nested_bounds);
    }

    /**
     * The key-of<T>, value-of<T>, T[K] and key-of or value-of properties-of<T> atomics of a type, with the bound each
     * stands for
     *
     * @return array<string, array{TTemplateKeyOf|TTemplateValueOf|TTemplateIndexedAccess|TKeyOf|TValueOf, Union}>
     */
    private static function getTemplateKeyOrValueOfBounds(Codebase $codebase, Union $existing_var_type): array
    {
        $template_key_or_value_of_bounds = [];

        foreach ($existing_var_type->getAtomicTypes() as $atomic_key => $existing_atomic) {
            $template_of = $existing_atomic instanceof TTemplateIndexedAccess
                ? $existing_atomic->getValueOf()
                : $existing_atomic;

            if (!($template_of instanceof TTemplateKeyOf
                    || $template_of instanceof TTemplateValueOf
                    || $template_of instanceof TKeyOf
                    || $template_of instanceof TValueOf)
                || ($bound = TemplateKeyOrValueOf::getBound($template_of, $codebase)) === null
            ) {
                continue;
            }

            $template_key_or_value_of_bounds[$atomic_key] = [
                $existing_atomic instanceof TTemplateIndexedAccess ? $existing_atomic : $template_of,
                $bound,
            ];
        }

        return $template_key_or_value_of_bounds;
    }

    /**
     * The types a part of the bound of a key-of<T>, value-of<T>, T[K] or key-of or value-of properties-of<T> stands
     * for: the type itself when the part is the whole bound, otherwise the type with its bound narrowed to the part
     *
     * @param non-empty-list<Atomic> $narrowed_atomics the atomics of the bound the type is narrowed to
     * @return non-empty-list<Atomic>
     */
    private static function getTemplateKeyOrValueOfAtomics(
        Codebase $codebase,
        TTemplateKeyOf|TTemplateValueOf|TTemplateIndexedAccess|TKeyOf|TValueOf $template_of,
        Union $bound,
        array $narrowed_atomics,
    ): array {
        $narrowed_bound = new Union($narrowed_atomics);

        if ($narrowed_bound->getId() === $bound->getId()) {
            return [$template_of];
        }

        // a narrowed key-of or value-of properties-of<T> keeps standing for T
        if ($template_of instanceof TKeyOf || $template_of instanceof TValueOf) {
            return [TemplateKeyOrValueOf::withBound($template_of, $narrowed_bound)];
        }

        // a narrowed T[K] is one of the narrowed values of T
        $indexed_access = null;

        if ($template_of instanceof TTemplateIndexedAccess) {
            $value_of = $template_of->getValueOf();

            if ($value_of === null) {
                return $narrowed_atomics;
            }

            $indexed_access = $template_of;
            $template_of = $value_of;
        }

        $template = $template_of->as->isSingleAtomic() ? $template_of->as->getSingleAtomic() : null;
        $key_type = TKeyOf::getArrayKeyType($template_of->as);
        $value_type = TValueOf::getValueType($template_of->as, $codebase);

        if (!$template instanceof TTemplateParam || $key_type === null || $value_type === null) {
            return $narrowed_atomics;
        }

        $narrowed_template_of = TemplateKeyOrValueOf::narrow(
            $template_of,
            $template,
            $narrowed_bound,
            $key_type,
            $value_type,
        );

        // it stays a T[K], so that the branches of a condition join to T[K] again
        return [$indexed_access
            ? new TTemplateIndexedAccess(
                $indexed_access->array_param_name,
                $indexed_access->offset,
                $indexed_access->defining_class,
                $indexed_access->from_docblock,
                $narrowed_template_of->as,
            )
            : $narrowed_template_of];
    }

    /**
     * key-of<T>, value-of<T> and T[K] are reconciled as their bound, then the part of the result within that bound
     * becomes key-of<T> or value-of<T> again, with T narrowed to it, or stays T[K] if it isn't narrowed
     *
     * @param non-empty-array<
     *     string,
     *     array{TTemplateKeyOf|TTemplateValueOf|TTemplateIndexedAccess|TKeyOf|TValueOf, Union}
     * > $template_key_or_value_of_bounds
     */
    private static function restoreTemplateKeyOrValueOf(
        Codebase $codebase,
        Union $existing_var_type,
        Union $expanded_var_type,
        Union $reconciled_type,
        array $template_key_or_value_of_bounds,
    ): Union {
        if ($reconciled_type->isNever() || $reconciled_type->failed_reconciliation) {
            return $reconciled_type;
        }

        if ($reconciled_type->getId() === $expanded_var_type->getId()) {
            return $existing_var_type;
        }

        $new_type = $reconciled_type->getBuilder();
        $other_atomics = array_diff_key(
            $existing_var_type->getAtomicTypes(),
            $template_key_or_value_of_bounds,
        );

        foreach ($reconciled_type->getAtomicTypes() as $reconciled_key => $reconciled_atomic) {
            $in_bound = false;

            foreach ($template_key_or_value_of_bounds as [, $bound]) {
                if (UnionTypeComparator::isContainedBy($codebase, new Union([$reconciled_atomic]), $bound)) {
                    $in_bound = true;
                    break;
                }
            }

            if (!$in_bound) {
                continue;
            }

            $in_other_type = false;

            foreach ($other_atomics as $other_atomic) {
                if (AtomicTypeComparator::isContainedBy($codebase, $reconciled_atomic, $other_atomic)) {
                    $in_other_type = true;
                    break;
                }
            }

            if (!$in_other_type) {
                $new_type->removeType($reconciled_key);
            }
        }

        foreach ($template_key_or_value_of_bounds as [$template_of, $bound]) {
            $narrowed_atomics = [];

            foreach ($reconciled_type->getAtomicTypes() as $reconciled_atomic) {
                if (UnionTypeComparator::isContainedBy($codebase, new Union([$reconciled_atomic]), $bound)) {
                    $narrowed_atomics[] = $reconciled_atomic;
                }
            }

            if ($narrowed_atomics === []) {
                continue;
            }

            $template_atomics = self::getTemplateKeyOrValueOfAtomics(
                $codebase,
                $template_of,
                $bound,
                $narrowed_atomics,
            );

            foreach ($template_atomics as $atomic) {
                $new_type->addType($atomic);
            }
        }

        return $new_type->freeze();
    }

    /**
     * `$x == true` is `(bool) $x`, `$x == false` and `$x == null` are `!$x`, except that null is compared to a string
     * as '': the falsy '0' is still != null
     *
     * @param   string[]            $suppressed_issues
     * @param   array<string, array<string, Union>> $template_type_map
     * @param-out Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileLooseNullOrBoolComparison(
        IsLooselyEqual|IsNotLooselyEqual $assertion,
        Union $existing_var_type,
        ?string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        ?int &$failed_reconciliation,
        bool $negated,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $zero = TLiteralString::make('0');
        $zero_types = $assertion->type instanceof TNull
            ? self::getZeroStringTypes($codebase, $existing_var_type, $zero)
            : [];

        if ($zero_types === []) {
            return self::reconcile(
                ($assertion instanceof IsLooselyEqual) === ($assertion->type instanceof TTrue)
                    ? new Truthy()
                    : new Falsy(),
                $existing_var_type,
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
                $negated,
            );
        }

        // the truthiness check is done without issues, they would be wrong about '0'
        if ($assertion instanceof IsLooselyEqual) {
            $result = self::reconcile(
                new IsNotIdentical($zero),
                self::reconcile(
                    new Falsy(),
                    $existing_var_type,
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                ),
                $key,
                $statements_analyzer,
                $inside_loop,
                $template_type_map,
            );
        } else {
            $result = Type::combineUnionTypes(
                self::reconcile(
                    new Truthy(),
                    $existing_var_type,
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                ),
                new Union($zero_types),
                $codebase,
            );
        }

        $failed_reconciliation = Reconciler::RECONCILIATION_OK;

        $impossible = $result->isNever() || $result->isUnionEmpty();

        if ($impossible) {
            $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;
        }

        if ($key !== null
            && $code_location
            && ($impossible || $result->getId() === $existing_var_type->getId())
        ) {
            self::triggerIssueForImpossible(
                $existing_var_type,
                $existing_var_type->getId(),
                $key,
                $assertion,
                !$impossible,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        return $result;
    }

    /**
     * The parts of $type that can be '0'. A mixed is left out: it stays non-empty-mixed rather than becoming
     * '0'|non-empty-mixed
     *
     * @return list<Atomic>
     */
    private static function getZeroStringTypes(Codebase $codebase, Union $type, TLiteralString $zero): array
    {
        $zero_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                $as_zero_types = self::getZeroStringTypes($codebase, $atomic_type->as, $zero);

                if ($as_zero_types !== []) {
                    $zero_types[] = $atomic_type->replaceAs(new Union($as_zero_types));
                }
            } elseif (!$atomic_type instanceof TMixed
                && AtomicTypeComparator::isContainedBy($codebase, $zero, $atomic_type)
            ) {
                $zero_types[] = $zero;
            }
        }

        return $zero_types;
    }

    /**
     * @psalm-pure
     */
    private static function getMissingType(
        Assertion $assertion,
        bool $inside_loop,
    ): Union {
        if ($assertion instanceof NonEmpty) {
            return new Union([new TNonEmptyMixed($inside_loop)]);
        }

        if ($assertion instanceof IsIsset || $assertion instanceof IsEqualIsset) {
            return Type::getMixed($inside_loop);
        }

        // false, 0, '' and [] are loosely null too
        if ($assertion instanceof IsLooselyEqual && $assertion->type instanceof TNull) {
            return Type::getMixed($inside_loop);
        }

        if (!$assertion->isNegation()) {
            $assertion_type = $assertion->getAtomicType();

            if ($assertion_type) {
                return new Union([$assertion_type]);
            }
        }

        return Type::getMixed();
    }

    /**
     * This method is called when SimpleAssertionReconciler was not enough. It receives the existing type, the assertion
     * and also a new type created from the assertion string.
     *
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     * @param   string[]    $suppressed_issues
     * @param-out Reconciler::RECONCILIATION_* $failed_reconciliation
     * @param-out bool $impossible whether no value of the type can match. It is set with or without a location, while
     *                             $failed_reconciliation is only RECONCILIATION_EMPTY with one: callers without a
     *                             location rely on getting the asserted type with RECONCILIATION_OK (e.g. `$this`
     *                             narrowed again by instanceof keeps its property types)
     */
    private static function refine(
        StatementsAnalyzer $statements_analyzer,
        Assertion $assertion,
        Atomic $new_type_part,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool &$impossible = false,
    ): Union {
        $impossible = false;

        $codebase = $statements_analyzer->codebase;

        if ($new_type_part instanceof TMixed) {
            return $existing_var_type;
        }

        if ($new_type_part instanceof TTemplateParam
            && $new_type_part->as->isSingleAtomic()
        ) {
            $new_as_atomic = $new_type_part->as->getSingleAtomic();

            $acceptable_atomic_types = [];
            $narrowed = false;

            foreach ($existing_var_type->getAtomicTypes() as $existing_var_type_part) {
                if ($existing_var_type_part instanceof TNamedObject
                    || $existing_var_type_part instanceof TTemplateParam
                ) {
                    $acceptable_atomic_types[] = $existing_var_type_part;
                } elseif (AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $existing_var_type_part,
                    $new_as_atomic,
                )) {
                    $acceptable_atomic_types[] = $existing_var_type_part;
                } elseif (($overlap = Type::intersectUnionTypes(
                    new Union([$existing_var_type_part]),
                    new Union([$new_as_atomic]),
                    $codebase,
                )) !== null
                    && !$overlap->isNever()
                ) {
                    // a string can be the value of a template of `numeric`: a numeric string
                    $narrowed = true;

                    foreach ($overlap->getAtomicTypes() as $overlap_atomic_type) {
                        $acceptable_atomic_types[] = $overlap_atomic_type;
                    }
                }
            }

            if ($acceptable_atomic_types !== []) {
                $acceptable_atomic_types =
                    !$narrowed && count($acceptable_atomic_types) === count($existing_var_type->getAtomicTypes())
                        ? $existing_var_type
                        : new Union($acceptable_atomic_types);
                return new Union([$new_type_part->replaceAs($acceptable_atomic_types)]);
            }
        }

        if ($new_type_part instanceof TKeyedArray) {
            $acceptable_atomic_types = [];

            foreach ($existing_var_type->getAtomicTypes() as $existing_var_type_part) {
                if ($existing_var_type_part instanceof TKeyedArray) {
                    if (!array_intersect_key(
                        $existing_var_type_part->properties,
                        $new_type_part->properties,
                    )) {
                        $acceptable_atomic_types[] = $existing_var_type_part->setProperties(array_merge(
                            $existing_var_type_part->properties,
                            $new_type_part->properties,
                        ));
                    }
                }
            }

            if ($acceptable_atomic_types !== []) {
                return new Union($acceptable_atomic_types);
            }
        }

        if ($new_type_part instanceof TNamedObject
            && self::isIntersectedWithObject($codebase, $existing_var_type, $new_type_part)
        ) {
            $acceptable_atomic_types = [];

            foreach ($existing_var_type->getAtomicTypes() as $existing_var_type_part) {
                $acceptable_atomic_types = [
                    ...$acceptable_atomic_types,
                    ...self::getAcceptableParts($codebase, $existing_var_type_part, $new_type_part),
                ];
            }

            if ($acceptable_atomic_types !== []) {
                return new Union($acceptable_atomic_types);
            }
        } else {
            $any_scalar_type_match_found = false;

            $redundant_comparison_result = new TypeComparisonResult();

            if ($code_location
                && $key
                && !$assertion->hasEquality()
                && ($new_type_part instanceof TNamedObject
                    || $new_type_part instanceof TIterable
                    || $new_type_part instanceof TArray
                    || $new_type_part instanceof TKeyedArray)
                && (!($statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer)
                    || $key !== '$this')
                && (!$assertion instanceof IsAClass
                    || !$assertion->strict_subclass
                    || !$new_type_part instanceof TNamedObject
                    || !array_filter(
                        $existing_var_type->getAtomicTypes(),
                        static fn(Atomic $type): bool => self::mayBeOfTheClassItself($codebase, $type, $new_type_part),
                    ))
                && UnionTypeComparator::isContainedBy(
                    $codebase,
                    $existing_var_type,
                    new Union([$new_type_part]),
                    false,
                    false,
                    $redundant_comparison_result,
                    false,
                    false,
                )
                // a containment that recorded type-variable bounds is
                // provisional (the variable's constraints reconcile at the
                // end of the function-like), so it cannot prove the
                // assertion redundant
                && !$redundant_comparison_result->type_variable_lower_bounds
                && !$redundant_comparison_result->type_variable_upper_bounds
            ) {
                // never is contained by every type, but no value is of it: the check of it can't be true
                self::triggerIssueForImpossible(
                    // the values of a native array or iterable that only a docblock declares
                    !$new_type_part instanceof TNamedObject && (new FromDocblockFinder())->isIn($existing_var_type)
                        ? $existing_var_type->setProperties(['from_docblock' => true])
                        : $existing_var_type,
                    $existing_var_type->getId(),
                    $key,
                    $assertion,
                    !$existing_var_type->isNever(),
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            $template_type_map = $statements_analyzer->getTemplateTypeMap() ?? [];
            $intersection_type = self::filterTypeWithAnother(
                $codebase,
                self::withEveryTemplateBoundClass($existing_var_type, $template_type_map),
                self::withEveryTemplateBoundClass(new Union([$new_type_part]), $template_type_map),
                $any_scalar_type_match_found,
                $assertion instanceof IsIdentical,
                $assertion instanceof IsLooselyEqual,
            );

            // a key or a value of the bound of T can be one of key-of<T> or value-of<T>, and the same for
            // key-of<properties-of<T>> and value-of<properties-of<T>>
            if (!$intersection_type
                && ($new_type_part instanceof TTemplateKeyOf
                    || $new_type_part instanceof TTemplateValueOf
                    || $new_type_part instanceof TKeyOf
                    || $new_type_part instanceof TValueOf)
                && ($bound = TemplateKeyOrValueOf::getBound($new_type_part, $codebase)) !== null
                && ($overlap = Type::intersectUnionTypes($existing_var_type, $bound, $codebase)) !== null
                && !$overlap->isNever()
            ) {
                // the narrowed variable keeps its link to T
                $intersection_type = new Union(self::getTemplateKeyOrValueOfAtomics(
                    $codebase,
                    $new_type_part,
                    $bound,
                    array_values($overlap->getAtomicTypes()),
                ));
            }

            // the missing class may have an __invoke()
            if (!$intersection_type
                && $new_type_part instanceof TNamedObject
                && $existing_var_type->hasCallableType()
                && !$codebase->classOrInterfaceOrEnumExists($new_type_part->value)
            ) {
                $intersection_type = new Union([$new_type_part]);
            }

            $impossible = !$intersection_type
                && (!$assertion instanceof IsLooselyEqual || !$any_scalar_type_match_found);

            if ($code_location && $impossible) {
                if ($new_type_part instanceof TNull) {
                    if ($existing_var_type->from_docblock) {
                        IssueBuffer::maybeAdd(
                            new DocblockTypeContradiction(
                                'Cannot resolve types for '
                                    . CoalesceAnalyzer::getDisplayName($key, $code_location)
                                    . ' - docblock-defined type '
                                    . (string) $existing_var_type . ' does not contain null',
                                $code_location,
                                $existing_var_type->getId() . ' null',
                            ),
                            $suppressed_issues,
                        );
                    } else {
                        IssueBuffer::maybeAdd(
                            new TypeDoesNotContainNull(
                                'Cannot resolve types for '
                                    . CoalesceAnalyzer::getDisplayName($key, $code_location)
                                    . ' - ' . (string) $existing_var_type
                                    . ' does not contain null',
                                $code_location,
                                $existing_var_type->getId(),
                            ),
                            $suppressed_issues,
                        );
                    }
                } elseif (!($statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer)
                    || ($key !== '$this'
                        && !($existing_var_type->hasLiteralClassString()
                            && $assertion instanceof IsAClass))
                ) {
                    if (self::isGivenByDocblock($existing_var_type, $assertion)) {
                        IssueBuffer::maybeAdd(
                            new DocblockTypeContradiction(
                                'Cannot resolve types for '
                                    . CoalesceAnalyzer::getDisplayName($key, $code_location)
                                    . ' - docblock-defined type '
                                    . $existing_var_type->getId() . ' does not contain ' . $new_type_part->getId(),
                                $code_location,
                                $existing_var_type->getId() . ' ' . $new_type_part->getId(),
                            ),
                            $suppressed_issues,
                        );
                    } else {
                        IssueBuffer::maybeAdd(
                            new TypeDoesNotContainType(
                                'Cannot resolve types for '
                                    . CoalesceAnalyzer::getDisplayName($key, $code_location)
                                    . ' - ' . $existing_var_type->getId()
                                    . ' does not contain ' . $new_type_part->getId(),
                                $code_location,
                                $existing_var_type->getId() . ' ' . $new_type_part->getId(),
                            ),
                            $suppressed_issues,
                        );
                    }
                }

                $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;
            }

            if ($intersection_type) {
                return $intersection_type;
            }

            if ($new_type_part instanceof TNull) {
                $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

                return Type::getNever();
            }
        }

        return new Union([$new_type_part]);
    }

    /**
     * What a key-of<T> or value-of<T> is compared loosely as when it has nothing in common with the existing type: the
     * parts of the bound of its keys or values, which PHP may juggle into an equal value (`1 == '1'`)
     *
     * @return non-empty-list<Atomic>
     */
    private static function getJuggledBound(Codebase $codebase, Atomic $new_type_part, Union $existing_var_type): array
    {
        $bound = TemplateKeyOrValueOf::getBound($new_type_part, $codebase);

        if ($bound === null || Type::intersectUnionTypes($existing_var_type, $bound, $codebase) !== null) {
            return [$new_type_part];
        }

        return array_values($bound->getAtomicTypes());
    }

    /**
     * Refines the type, keeping for a loose comparison the parts that PHP juggles into an equal value
     *
     * @param   string[]    $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     * @param-out Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function refineWithJuggling(
        StatementsAnalyzer $statements_analyzer,
        Assertion $assertion,
        Atomic $new_type_part,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): Union {
        $juggled_type = null;

        if ($assertion instanceof IsLooselyEqual) {
            $codebase = $statements_analyzer->codebase;

            $bound_parts = self::getJuggledBound($codebase, $new_type_part, $existing_var_type);

            // the value is loosely equal to one of the parts of the bound
            foreach ($bound_parts as $bound_part) {
                $juggled_part = self::refineLooseEquality(
                    $statements_analyzer,
                    $assertion,
                    $bound_part,
                    $existing_var_type,
                    $negated,
                    count($bound_parts) > 1,
                );

                if ($juggled_part === null) {
                    $juggled_type = null;

                    break;
                }

                $juggled_type = $juggled_type
                    ? Type::combineUnionTypes($juggled_type, $juggled_part, $codebase)
                    : $juggled_part;
            }
        }

        if ($juggled_type === null) {
            return self::refine(
                $statements_analyzer,
                $assertion,
                $new_type_part,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
            );
        }

        if ($juggled_type->isNever()) {
            if ($key !== null && $code_location !== null) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $existing_var_type->getId(),
                    $key,
                    $assertion,
                    false,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;
        }

        return $juggled_type;
    }

    /**
     * A loose comparison keeps the parts of the type of another kind that PHP juggles into an equal value (`1.0 == 1`,
     * `"1" == 1.0`, `true == "a"`, `false == []`), and refines the others as usual.
     * Returns null when no part of the type is juggled, unless $always_refine, and never when no part can be equal.
     */
    private static function refineLooseEquality(
        StatementsAnalyzer $statements_analyzer,
        IsLooselyEqual $assertion,
        Atomic $new_type_part,
        Union $existing_var_type,
        bool $negated,
        bool $always_refine = false,
    ): ?Union {
        $kept_types = [];
        $refined_types = [];
        $juggled = false;

        foreach ($existing_var_type->getAtomicTypes() as $existing_type_part) {
            if ($existing_type_part instanceof TTemplateParam) {
                $as = self::refineLooseEquality(
                    $statements_analyzer,
                    $assertion,
                    $new_type_part,
                    $existing_type_part->as,
                    $negated,
                );

                if ($as === null) {
                    $refined_types[] = $existing_type_part;
                } else {
                    $juggled = true;

                    if (!$as->isNever()) {
                        $kept_types[] = $existing_type_part->replaceAs($as);
                    }
                }

                continue;
            }

            if (SimpleAssertionReconciler::canBeLooselyEqualToObject(
                $statements_analyzer->codebase,
                $existing_type_part,
                $new_type_part,
            )) {
                $juggled = true;
                $kept_types[] = $existing_type_part;

                continue;
            }

            $loosely_equal_type_part = SimpleAssertionReconciler::getLooselyEqualJuggledAtomic(
                $existing_type_part,
                $new_type_part,
            );

            if ($loosely_equal_type_part === null) {
                $refined_types[] = $existing_type_part;
            } else {
                $juggled = true;

                if ($loosely_equal_type_part !== false) {
                    $kept_types[] = $loosely_equal_type_part;
                }
            }
        }

        if (!$juggled && !$always_refine) {
            return null;
        }

        if ($refined_types !== []) {
            $refined_type = new Union($refined_types);
            $failed_reconciliation = Reconciler::RECONCILIATION_OK;
            $impossible = false;

            $refined_type = self::refine(
                $statements_analyzer,
                $assertion,
                $new_type_part,
                $refined_type,
                null,
                $negated,
                null,
                [],
                $failed_reconciliation,
                $impossible,
            );

            if (!$impossible && !$refined_type->isNever()) {
                $kept_types = [...$kept_types, ...$refined_type->getAtomicTypes()];
            }
        }

        return $kept_types !== [] ? new Union($kept_types) : Type::getNever();
    }

    /**
     * This method receives two types. The goal is to use data in the new type to reduce the existing_type to a more
     * precise version. For example: new is `array<int>` old is `list<mixed>` so the result is `list<int>`
     */
    public static function filterTypeWithAnother(
        Codebase $codebase,
        Union $existing_type,
        Union $new_type,
        bool &$any_scalar_type_match_found = false,
        bool $is_identity = false,
        bool $is_loose_equality = false,
    ): ?Union {
        // the types nested in these are filtered without the flags, but recursive ones keep their type (narrowerOf())
        if (($is_identity || $is_loose_equality) && !self::$compares) {
            self::$compares = true;

            try {
                return self::filterTypeWithAnother(
                    $codebase,
                    $existing_type,
                    $new_type,
                    $any_scalar_type_match_found,
                    $is_identity,
                    $is_loose_equality,
                );
            } finally {
                self::$compares = false;
            }
        }

        if (!$existing_type instanceof RecursiveUnion && !$new_type instanceof RecursiveUnion) {
            return self::filterUnfoldedTypeWithAnother(
                $codebase,
                $existing_type,
                $new_type,
                $any_scalar_type_match_found,
                $is_identity,
                $is_loose_equality,
            );
        }

        $pair = $existing_type->getId() . '&' . $new_type->getId()
            . '&' . (int) $is_identity . (int) $is_loose_equality;

        // the same types around these ones: the value is of both, so of the one that is contained in the other
        if (array_key_exists($pair, self::$filtering)) {
            $known = self::$filtering[$pair];

            return $known === false
                ? self::narrowerOf($codebase, $existing_type, $new_type)
                : $known;
        }

        $is_outermost = self::$filtering === [];
        self::$filtering[$pair] = false;
        $kept_comparisons = UnionTypeComparator::keepComparisons(true);
        $filtered_type = null;

        try {
            $filtered_type = self::filterUnfoldedTypeWithAnother(
                $codebase,
                $existing_type,
                $new_type,
                $any_scalar_type_match_found,
                $is_identity,
                $is_loose_equality,
            );

            // inside another recursive type, a type made of both would be unfolded again, and grow at every level
            if ($filtered_type !== null && !$is_outermost) {
                $filtered_type = self::narrowerOf($codebase, $existing_type, $new_type);
            }

            return $filtered_type;
        } finally {
            UnionTypeComparator::keepComparisons($kept_comparisons);

            if ($is_outermost) {
                self::$filtering = [];
            } else {
                self::$filtering[$pair] = $filtered_type;
            }
        }
    }

    /**
     * The value is of both types: of the existing one if the new one contains it, else of the new one, asserted. A
     * comparison keeps the existing one: comparing a value with another doesn't make it stop being of its type
     */
    private static function narrowerOf(Codebase $codebase, Union $existing_type, Union $new_type): Union
    {
        return self::$compares || UnionTypeComparator::isContainedBy($codebase, $existing_type, $new_type)
            ? $existing_type
            : $new_type;
    }

    private static function filterUnfoldedTypeWithAnother(
        Codebase $codebase,
        Union $existing_type,
        Union $new_type,
        bool &$any_scalar_type_match_found,
        bool $is_identity,
        bool $is_loose_equality,
    ): ?Union {
        $matching_atomic_types = [];

        foreach ($new_type->getAtomicTypes() as $new_type_part) {
            $new_type_part_matches = [];
            $new_type_part_fully_accepted = false;
            $callable_objects = [];

            foreach ($existing_type->getAtomicTypes() as $existing_type_part) {
                $matching_atomic_type = self::filterAtomicWithAnother(
                    $existing_type_part,
                    $new_type_part,
                    $codebase,
                    $any_scalar_type_match_found,
                    $is_loose_equality,
                );

                if ($matching_atomic_type) {
                    if (!$new_type_part_fully_accepted
                        && $new_type_part instanceof TNamedObject
                        && $matching_atomic_type instanceof TNamedObject
                        && AtomicTypeComparator::isContainedBy($codebase, $new_type_part, $matching_atomic_type)
                    ) {
                        $new_type_part_fully_accepted = true;
                    }

                    $new_type_part_matches[] = $matching_atomic_type;
                    continue;
                }

                $matching_parts = self::filterAtomicPartsWithAnother(
                    $existing_type_part,
                    $new_type_part,
                    $codebase,
                    $any_scalar_type_match_found,
                    $is_identity,
                    $is_loose_equality,
                );

                $new_type_part_matches = [...$new_type_part_matches, ...$matching_parts];

                if (!$matching_parts
                    && ($callable_object = self::getCallableObject($codebase, $existing_type_part, $new_type_part))
                ) {
                    $callable_objects[] = $callable_object;
                }
            }

            if ($new_type_part instanceof TNamedObject
                && $new_type_part_fully_accepted
                && count($new_type_part_matches) > 1
            ) {
                $new_type_part_matches = self::dropRedundantUnknownIntersections(
                    $codebase,
                    $new_type_part_matches,
                    $new_type_part,
                );
            }

            // a child of a non-final class may declare __invoke(), as an implementation of an interface may; like the
            // callable part of a union narrowed by `instanceof` of an interface, it counts only if nothing else
            // matches this part
            $matching_atomic_types = [
                ...$matching_atomic_types,
                ...($new_type_part_matches ?: $callable_objects),
            ];
        }

        return $matching_atomic_types !== [] ? new Union($matching_atomic_types) : null;
    }

    /**
     * Drops `Unknown&X` intersections when `X` itself was already accepted from the union
     *
     * @param list<Atomic> $matches
     * @return list<Atomic>
     */
    private static function dropRedundantUnknownIntersections(
        Codebase $codebase,
        array $matches,
        TNamedObject $new_type_part,
    ): array {
        $filtered = [];

        foreach ($matches as $match) {
            if ($match instanceof TNamedObject
                && self::isRedundantUnknownIntersection($codebase, $match, $new_type_part)
                && AtomicTypeComparator::isContainedBy($codebase, $match, $new_type_part)
            ) {
                continue;
            }

            $filtered[] = $match;
        }

        return $filtered;
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function isRedundantUnknownIntersection(
        Codebase $codebase,
        TNamedObject $match,
        TNamedObject $new_type_part,
    ): bool {
        $match_is_unknown = !self::classLikeExists($codebase, $match->value);

        foreach ($match->extra_types as $key => $extra_type) {
            if ($extra_type instanceof TNamedObject
                && !isset($new_type_part->extra_types[$key])
                && ($match_is_unknown || !self::classLikeExists($codebase, $extra_type->value))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The matching types of the parts of two types neither of which contains the other: e.g. callable filtered with
     * string is a callable-string, A&I filtered with a subclass B of A is B&I
     *
     * @return list<Atomic>
     */
    private static function filterAtomicPartsWithAnother(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool &$any_scalar_type_match_found,
        bool $is_identity = false,
        bool $is_loose_equality = false,
    ): array {
        $type_1_parts = AtomicParts::split($type_1_atomic, $type_2_atomic, $codebase);
        $type_2_parts = $type_1_parts === null ? AtomicParts::split($type_2_atomic, $type_1_atomic, $codebase) : null;

        if ($type_1_parts === null && $type_2_parts === null) {
            // `instanceof` of an interface on a callable keeps what it did: only `===` makes the object a callable
            $refined_type = ($is_identity ? self::getCallableObject($codebase, $type_1_atomic, $type_2_atomic) : null)
                ?? self::getClassStringOfLiteralName($codebase, $type_1_atomic, $type_2_atomic)
                ?? self::getShapedObject($codebase, $type_1_atomic, $type_2_atomic)
                ?? ($is_identity || $is_loose_equality
                    ? ($type_1_atomic instanceof TKeyedArray && $type_2_atomic instanceof TKeyedArray
                        ? self::intersectOverlappingKeyedArrays(
                            $codebase,
                            $type_1_atomic,
                            $type_2_atomic,
                            $any_scalar_type_match_found,
                            $is_loose_equality,
                        )
                        : null) ?? self::intersectArraysThatCanBeEmpty(
                            $codebase,
                            $type_1_atomic,
                            $type_2_atomic,
                            $any_scalar_type_match_found,
                            $is_loose_equality,
                        )
                    : null)
                ?? self::refineWithIntersectionParts(
                    $type_1_atomic,
                    $type_2_atomic,
                    $codebase,
                    $any_scalar_type_match_found,
                );

            return $refined_type ? [$refined_type] : [];
        }

        $matching_atomic_types = [];

        foreach ($type_1_parts ?? [$type_1_atomic] as $type_1_part) {
            foreach ($type_2_parts ?? [$type_2_atomic] as $type_2_part) {
                $matching_atomic_type = self::filterAtomicWithAnother(
                    $type_1_part,
                    $type_2_part,
                    $codebase,
                    $any_scalar_type_match_found,
                    $is_loose_equality,
                );

                $matching_atomic_types = [
                    ...$matching_atomic_types,
                    ...($matching_atomic_type !== null
                        ? [$matching_atomic_type]
                        : self::filterAtomicPartsWithAnother(
                            $type_1_part,
                            $type_2_part,
                            $codebase,
                            $any_scalar_type_match_found,
                            $is_identity,
                            $is_loose_equality,
                        )),
                ];
            }
        }

        return $matching_atomic_types;
    }

    /**
     * Narrowing a `Parent<A, B>` to a child class whose templates are passed straight to Parent's
     * (`@extends Parent<T, U>`, `@implements Iterator[P]<K, V>`) gives the child those arguments:
     * `Iterator[pure]<int, string>` narrowed to `Child` is a `Child[pure]<int, string>`. With
     * $unknown_as_star, the other type templates are `*` rather than leaving the child without arguments. An argument
     * outside the bound of the child's template leaves the child without arguments, unless it is not $check_bounds
     * (the arguments of `static<...>` are those the method declares, whatever the child's bounds).
     */
    public static function inferTemplateParamsFromParent(
        Codebase $codebase,
        TNamedObject $child,
        TGenericObject $parent,
        bool $unknown_as_star = false,
        bool $check_bounds = true,
    ): TNamedObject {
        if (!$codebase->classlike_storage_provider->has($child->value)
            || !$codebase->classlike_storage_provider->has($parent->value)
        ) {
            return $child;
        }

        $child_storage = $codebase->classlike_storage_provider->get($child->value);
        $parent_storage = $codebase->classlike_storage_provider->get($parent->value);

        $all_extended_params = $child_storage->template_extended_params ?? [];
        $extended_params = $all_extended_params[$parent_storage->name] ?? null;

        if ($child_storage->template_types === null
            || $child_storage->template_types === []
            || $parent_storage->template_types === null
            || $parent_storage->template_types === []
            || $extended_params === null
        ) {
            return $child;
        }

        $parent_template_names = array_keys($parent_storage->template_types);
        $type_params = [];
        $projections = [];

        foreach ($child_storage->template_types as $template_name => $type_map) {
            $inferred = null;

            foreach ($extended_params as $parent_template_name => $extended_type) {
                $offset = array_search($parent_template_name, $parent_template_names, true);

                if ($offset === false || !isset($parent->type_params[$offset]) || !$extended_type->isSingleAtomic()) {
                    continue;
                }

                $extended_atomic = $extended_type->getSingleAtomic();

                // a grandparent's arguments are those of the class in between (`Arrayable<TKey, TValue>` of an
                // `Enumerable` the child implements): follow them down to the child's templates
                if ($extended_atomic instanceof TTemplateParam) {
                    $child_atomics = Methods::getExtendedTemplatedTypes(
                        $extended_atomic,
                        $all_extended_params,
                    );

                    if (count($child_atomics) === 1) {
                        $extended_atomic = $child_atomics[0];
                    }
                }

                if ($extended_atomic instanceof TTemplateParam
                    && $extended_atomic->param_name === $template_name
                    && $extended_atomic->defining_class === $child_storage->name
                ) {
                    $inferred = $parent->type_params[$offset];

                    $projection = $parent->getProjection($offset);

                    if ($projection !== null) {
                        $projections[count($type_params)] = $projection;
                    }

                    if ($check_bounds
                        && !$projection?->isUnknown()
                        && !UnionTypeComparator::isContainedBy($codebase, $inferred, reset($type_map))
                    ) {
                        // an argument outside the child's bound: no such child has it
                        return $child;
                    }

                    break;
                }
            }

            if ($inferred === null) {
                // a purity template is left to its bound, which a `*` cannot stand for
                $bound = reset($type_map);

                if (Capabilities::isPurityType($bound)) {
                    $inferred = PurityArguments::getOmittedArgument($bound);
                } elseif (!$unknown_as_star) {
                    // a template not passed straight to the parent: nothing is known about it
                    return $child;
                } else {
                    $inferred = Type::getMixed();
                    $projections[count($type_params)] = TypeArgumentProjection::Star;
                }
            }

            $type_params[] = $inferred;
        }

        $narrowed = (new TGenericObject(
            $child->value,
            $type_params,
            false,
            $child->is_static,
            $child->extra_types,
            $child->from_docblock,
        ))->setProjections($projections);

        // a `*` passed down holds the bound of the child's template, with the child's other arguments applied
        return StarProjection::resolve(
            $narrowed,
            $codebase,
            array_keys($projections, TypeArgumentProjection::Star, true),
        );
    }

    /**
     * Two arrays of the same keys overlap when every pair of their items does, e.g. list{int, true} and list{0, bool}
     */
    private static function intersectKeyedArrays(
        Codebase $codebase,
        TKeyedArray $array_1,
        TKeyedArray $array_2,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality = false,
    ): ?Atomic {
        if ($array_1->fallback_params !== null
            || $array_2->fallback_params !== null
            || count($array_1->properties) !== count($array_2->properties)
            || array_diff_key($array_1->properties, $array_2->properties) !== []
        ) {
            return null;
        }

        $properties = [];

        foreach ($array_1->properties as $key => $property_1) {
            $property_2 = $array_2->properties[$key];

            // an optional key of shapes compared with === or == is left to intersectOverlappingKeyedArrays(), at every
            // level of the comparison
            if (self::$compares && ($property_1->possibly_undefined || $property_2->possibly_undefined)) {
                return null;
            }

            $property = self::filterTypeWithAnother(
                $codebase,
                $property_1,
                $property_2,
                $any_scalar_type_match_found,
                false,
                $is_loose_equality,
            );

            if ($property === null) {
                return null;
            }

            // a key is missing only from the arrays of both shapes that may lack it
            $properties[$key] = $property->setPossiblyUndefined(
                $property_1->possibly_undefined && $property_2->possibly_undefined,
            );
        }

        return TKeyedArray::make(
            $properties,
            $array_1->class_strings,
            null,
            $array_1->is_list && $array_2->is_list,
            $array_1->from_docblock && $array_2->from_docblock,
        );
    }

    /**
     * Two shapes overlap on the arrays that fit both: a key stays optional when both shapes allow it to be missing,
     * and a key a sealed shape lacks must be missing from the other,
     * e.g. list<string> and non-empty-list<non-empty-string>
     */
    private static function intersectOverlappingKeyedArrays(
        Codebase $codebase,
        TKeyedArray $array_1,
        TKeyedArray $array_2,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality = false,
    ): ?Atomic {
        $is_list = $array_1->is_list && $array_2->is_list;
        $fallback_params = null;

        if ($array_1->fallback_params !== null && $array_2->fallback_params !== null) {
            [$key_1, $value_1] = $array_1->fallback_params;
            [$key_2, $value_2] = $array_2->fallback_params;

            $fallback_key = self::filterTypeWithAnother(
                $codebase,
                $key_1,
                $key_2,
                $any_scalar_type_match_found,
                !$is_loose_equality,
                $is_loose_equality,
            );
            $fallback_value = self::filterTypeWithAnother(
                $codebase,
                $value_1,
                $value_2,
                $any_scalar_type_match_found,
                !$is_loose_equality,
                $is_loose_equality,
            );

            if ($fallback_key !== null && $fallback_value !== null) {
                $fallback_params = [$fallback_key, $fallback_value];
            }
        }

        // A fallback allows again a key no value has in both shapes, so the first shape keeps it
        $keep_excluded_keys = $fallback_params !== null;
        // In a list, an element that cannot exist excludes the following ones
        $list_is_cut = false;
        $properties = [];

        foreach ($array_1->properties + $array_2->properties as $key => $_) {
            $property_1 = self::getKeyedArrayProperty($codebase, $array_1, $key);
            $property_2 = self::getKeyedArrayProperty($codebase, $array_2, $key);
            $property = null;

            if ($list_is_cut) {
                if (($property_1 ?? $property_2)?->possibly_undefined === false
                    || $property_2?->possibly_undefined === false
                ) {
                    return null;
                }

                continue;
            }

            if ($property_1 === null || $property_2 === null) {
                if (($property_1 ?? $property_2)?->possibly_undefined === false) {
                    return null;
                }
            } else {
                $property = self::filterTypeWithAnother(
                    $codebase,
                    $property_1,
                    $property_2,
                    $any_scalar_type_match_found,
                    !$is_loose_equality,
                    $is_loose_equality,
                );

                if ($property === null && (!$property_1->possibly_undefined || !$property_2->possibly_undefined)) {
                    return null;
                }
            }

            if ($property !== null && $property_1 !== null && $property_2 !== null) {
                $properties[$key] = $property->setPossiblyUndefined(
                    $property_1->possibly_undefined && $property_2->possibly_undefined,
                );
            } elseif ($keep_excluded_keys && isset($array_1->properties[$key])) {
                $properties[$key] = $array_1->properties[$key];
            } elseif ($array_1->is_list) {
                $list_is_cut = true;
            }
        }

        if ($properties === []) {
            if ($fallback_params === null) {
                return Type::getEmptyArrayAtomic();
            }

            return $is_list
                ? Type::getListAtomic($fallback_params[1])
                : new TArray($fallback_params);
        }

        return TKeyedArray::make(
            $properties,
            $array_1->class_strings,
            $fallback_params,
            $is_list || ($array_1->is_list && $fallback_params === null),
            $array_1->from_docblock && $array_2->from_docblock,
        );
    }

    /**
     * The type of a key in a shape (optional when only its fallback provides it), null if no array of it has the key
     */
    private static function getKeyedArrayProperty(Codebase $codebase, TKeyedArray $array, int|string $key): ?Union
    {
        if (isset($array->properties[$key])) {
            return $array->properties[$key];
        }

        if ($array->fallback_params === null) {
            return null;
        }

        $key_type = is_int($key) ? Type::getInt(false, $key) : Type::getString($key);

        return UnionTypeComparator::isContainedBy($codebase, $key_type, $array->fallback_params[0])
            ? $array->fallback_params[1]->setPossiblyUndefined(true)
            : null;
    }

    /**
     * @psalm-pure
     */
    private static function isArrayKeyOfKnownKind(Union $key_type): bool
    {
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TInt
                && !$atomic_type instanceof TString
                && !$atomic_type instanceof TArrayKey
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The keyed array with its values filtered by the value type of the iterable
     */
    private static function filterKeyedArrayWithIterable(
        Codebase $codebase,
        TKeyedArray $keyed_array,
        TArray|TIterable $iterable,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality = false,
        bool $is_iterable_narrowed = false,
    ): ?Atomic {
        [$iterable_key, $iterable_value] = $iterable->type_params;
        $generic_key = $keyed_array->getGenericKeyType();

        // an array that has an item has a key both types allow, an empty one needs none
        if (($iterable instanceof TNonEmptyArray || $keyed_array->isNonEmpty())
            && self::isArrayKeyOfKnownKind($generic_key)
            && self::isArrayKeyOfKnownKind($iterable_key)
            && Type::intersectUnionTypes($generic_key, $iterable_key, $codebase) === null
        ) {
            return null;
        }

        // a loose comparison keeps the types of the existing side, which are not those of the asserted one
        $keeps_iterable_value = $is_iterable_narrowed && $is_loose_equality;
        $type_1_properties = $keyed_array->properties;
        $list_ends_before_optional_item = false;

        foreach ($type_1_properties as $key => $type_1_param) {
            // a list has no item after the first one it lacks
            if ($list_ends_before_optional_item) {
                unset($type_1_properties[$key]);

                continue;
            }

            $filtered_param = self::filterTypeWithAnother(
                $codebase,
                $keeps_iterable_value ? $iterable_value : $type_1_param,
                $keeps_iterable_value ? $type_1_param : $iterable_value,
                $any_scalar_type_match_found,
                false,
                $is_loose_equality,
            );

            if ($filtered_param === null || $filtered_param->isNever()) {
                // no array has an item without a value
                if (!$type_1_param->possibly_undefined) {
                    return null;
                }

                if ($keyed_array->is_list) {
                    // an item no value fits is not there
                    unset($type_1_properties[$key]);
                    $list_ends_before_optional_item = true;
                } elseif ($keyed_array->fallback_params === null
                    || !UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        new Union([is_int($key) ? new TLiteralInt($key) : Type::getAtomicStringFromLiteral($key)]),
                        $keyed_array->fallback_params[0],
                    )
                ) {
                    unset($type_1_properties[$key]);
                }
            } elseif ($type_1_param->getId() !== $filtered_param->getId()) {
                $type_1_properties[$key] = $filtered_param->setPossiblyUndefined($type_1_param->possibly_undefined);
            }
        }

        if ($keyed_array->fallback_params === null || $list_ends_before_optional_item) {
            $fallback_types = null;
        } else {
            [$fallback_key, $fallback_value] = $keyed_array->fallback_params;
            $filtered_fallback = self::filterTypeWithAnother(
                $codebase,
                $keeps_iterable_value ? $iterable_value : $fallback_value,
                $keeps_iterable_value ? $fallback_value : $iterable_value,
                $any_scalar_type_match_found,
                false,
                $is_loose_equality,
            );
            // no value fits both types, so there can't be any extra entry
            $fallback_types = $filtered_fallback === null ? null : [$fallback_key, $filtered_fallback];
        }

        if ($type_1_properties === []) {
            // none of its optional items fits: the shape is its rest, or the empty array
            if ($fallback_types !== null) {
                if ($keyed_array->is_list) {
                    return $iterable instanceof TNonEmptyArray
                        ? Type::getNonEmptyListAtomic($fallback_types[1], $keyed_array->from_docblock)
                        : Type::getListAtomic($fallback_types[1], $keyed_array->from_docblock);
                }

                return $iterable instanceof TNonEmptyArray
                    ? new TNonEmptyArray($fallback_types, from_docblock: $keyed_array->from_docblock)
                    : new TArray($fallback_types, $keyed_array->from_docblock);
            }

            return $iterable instanceof TNonEmptyArray ? null : Type::getEmptyArrayAtomic();
        }

        // $keyed_array may be the array compared with the narrowed one, whose next key is not known then
        $filtered_atomic_type = $keyed_array
            ->setNextKey($keyed_array->next_key === null ? null : false)
            ->withItems($type_1_properties, $fallback_types);

        if (!$filtered_atomic_type instanceof TKeyedArray) {
            return $filtered_atomic_type;
        }

        return $iterable instanceof TNonEmptyArray ? $filtered_atomic_type->setNonEmpty() : $filtered_atomic_type;
    }

    /**
     * The object half of an iterable is a Traversable, which can be narrowed to any of its subclasses
     *
     * @return array{Atomic, Atomic}
     */
    private static function narrowIterableToItsTraversableHalf(
        Codebase $codebase,
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
    ): array {
        if ($type_1_atomic instanceof TIterable && $type_2_atomic instanceof TNamedObject) {
            $type_1_atomic = AtomicTypeComparator::getTraversableHalf($codebase, $type_1_atomic, $type_2_atomic)
                ?? $type_1_atomic;
        } elseif ($type_2_atomic instanceof TIterable && $type_1_atomic instanceof TNamedObject) {
            $type_2_atomic = AtomicTypeComparator::getTraversableHalf($codebase, $type_2_atomic, $type_1_atomic)
                ?? $type_2_atomic;
        }

        return [$type_1_atomic, $type_2_atomic];
    }

    /**
     * The object of a shape, of a non-final class or of an interface that a callable may be (a child or an
     * implementation may declare __invoke()), or null if one of the types isn't a callable and the other such an object
     *
     * @psalm-capabilities read-props
     */
    private static function getCallableObject(
        Codebase $codebase,
        Atomic $type_1,
        Atomic $type_2,
        bool $objects_only = false,
    ): TNamedObject|TObjectWithProperties|null {
        foreach ([[$type_1, $type_2], [$type_2, $type_1]] as [$callable, $object]) {
            if ((!$objects_only || $callable instanceof TCallableObject)
                && AtomicTypeComparator::mayBeTheSameCallableObject($codebase, $callable, $object)
            ) {
                if ($object instanceof TObjectWithProperties && $object->isCallableType()) {
                    return $object;
                }

                // a callable object keeps its signature
                return $object->addIntersectionType(
                    $callable instanceof TCallableObject && !$callable->extra_types
                        ? $callable
                        : new TCallableObject(),
                );
            }
        }

        return null;
    }

    /**
     * The object of a non-final class or of an interface that an object shape may be (a child or an implementation may
     * declare its properties, but can't change the type of a property the class declares), or null if one of the
     * types isn't an object shape and the other such an object
     */
    public static function getShapedObject(Codebase $codebase, Atomic $type_1, Atomic $type_2): ?Atomic
    {
        [$shape, $object] = $type_1 instanceof TObjectWithProperties ? [$type_1, $type_2] : [$type_2, $type_1];

        if (!$shape instanceof TObjectWithProperties
            || !$object instanceof TNamedObject
            || !$codebase->classlike_storage_provider->has($object->value)
        ) {
            return null;
        }

        $storage = $codebase->classlike_storage_provider->get($object->value);

        // a final class has the public members it declares, unless it takes others through __call(), __callStatic(),
        // __get() or dynamic properties
        if ($storage->final && !$storage->final_from_docblock) {
            $missing_methods = array_diff_key($shape->methods, $storage->declaring_method_ids);

            // PHP never calls __toString() through __call()
            if (isset($missing_methods['__tostring'])
                || ($missing_methods
                    && !isset($storage->declaring_method_ids['__call'])
                    && !isset($storage->declaring_method_ids['__callstatic']))
            ) {
                return null;
            }
        }

        $has_only_public_properties = $storage->final && !isset($storage->declaring_method_ids['__get']);
        $has_only_declared_properties = $has_only_public_properties
            && !$storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase);

        foreach ($shape->properties as $name => $property_type) {
            $declaring_class = $storage->declaring_property_ids[$name] ?? null;

            if ($declaring_class === null) {
                if ($has_only_declared_properties && !$property_type->possibly_undefined) {
                    return null;
                }

                continue;
            }

            $property_storage = $codebase->properties->getStorage($declaring_class . '::$' . $name);

            if ($has_only_public_properties
                && !$property_type->possibly_undefined
                && $property_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
            ) {
                return null;
            }

            if ($property_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
                && $property_storage->signature_type !== null
                && !UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $property_storage->signature_type,
                    $property_type,
                )
            ) {
                return null;
            }
        }

        return self::addIntersectionPart($codebase, $object, $shape);
    }

    /**
     * The values of two arrays that can both be empty: those of both types when they share some, else only [].
     * An array shape is kept as it is.
     */
    private static function intersectArraysThatCanBeEmpty(
        Codebase $codebase,
        Atomic $type_1,
        Atomic $type_2,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality = false,
    ): ?Atomic {
        if (!AtomicTypeComparator::canBeTheEmptyArray($type_1) || !AtomicTypeComparator::canBeTheEmptyArray($type_2)) {
            return null;
        }

        $params_1 = self::getGenericArrayParams($type_1);
        $params_2 = self::getGenericArrayParams($type_2);

        if ($params_1 === null || $params_2 === null) {
            return $type_1;
        }

        [$key_1, $value_1] = $params_1;
        [$key_2, $value_2] = $params_2;

        $key = self::filterTypeWithAnother(
            $codebase,
            $key_1,
            $key_2,
            $any_scalar_type_match_found,
            !$is_loose_equality,
            $is_loose_equality,
        );
        $value = self::filterTypeWithAnother(
            $codebase,
            $value_1,
            $value_2,
            $any_scalar_type_match_found,
            !$is_loose_equality,
            $is_loose_equality,
        );

        if ($key === null || $value === null || $key->isNever() || $value->isNever()) {
            return Type::getEmptyArrayAtomic();
        }

        return $type_1 instanceof TKeyedArray || $type_2 instanceof TKeyedArray
            ? Type::getListAtomic($value)
            : new TArray([$key, $value]);
    }

    /**
     * @return array{Union, Union}|null null for an array shape
     * @psalm-mutation-free
     */
    private static function getGenericArrayParams(Atomic $type): ?array
    {
        if ($type instanceof TArray) {
            return $type->type_params;
        }

        if ($type instanceof TKeyedArray && $type->isGenericList()) {
            return [Type::getListKey(), $type->fallback_params[1]];
        }

        return null;
    }

    /**
     * The parts of the existing type that an assertion of an object type with an interface on either side keeps
     *
     * @return list<Atomic>
     */
    private static function getAcceptableParts(
        Codebase $codebase,
        Atomic $existing_var_type_part,
        TNamedObject $new_type_part,
    ): array {
        $checked_methods = $existing_var_type_part instanceof TNamedObject
            ? self::getCheckedMethods($existing_var_type_part)
            : null;

        if ($existing_var_type_part instanceof TNamedObject && $checked_methods !== null) {
            $object = self::withoutCheckedMethods($existing_var_type_part);
            $parts = AtomicTypeComparator::isContainedBy($codebase, $new_type_part, $object)
                ? [$new_type_part]
                : self::getAcceptableParts($codebase, $object, $new_type_part);

            return array_values(array_filter(array_map(
                static fn(Atomic $part): ?Atomic => $part instanceof TNamedObject
                    ? self::addCheckedMethods($codebase, $part, $checked_methods)
                    : $part,
                $parts,
            )));
        }

        $contained_part = self::getPartWithin($codebase, $existing_var_type_part, $new_type_part);

        if ($contained_part !== null) {
            return [$contained_part];
        }

        $acceptable_atomic_types = [];

        if ($existing_var_type_part instanceof TNamedObject
            && (self::canBeInterface($codebase, $existing_var_type_part->value)
                || $codebase->classExists($existing_var_type_part->value))
            && self::canBeIntersected($codebase, $existing_var_type_part, $new_type_part)
        ) {
            $intersected_type_part = $new_type_part;

            if ($existing_var_type_part instanceof TGenericObject
                && !$new_type_part instanceof TGenericObject
            ) {
                $intersected_type_part = self::inferTemplateParamsFromParent(
                    $codebase,
                    $new_type_part,
                    $existing_var_type_part,
                );

                // the subclass with the parent's type arguments already is that parent
                if ($intersected_type_part instanceof TGenericObject
                    && $existing_var_type_part->extra_types === []
                    && $new_type_part->extra_types === []
                    && AtomicTypeComparator::isContainedBy($codebase, $intersected_type_part, $existing_var_type_part)
                ) {
                    return [$intersected_type_part];
                }
            }

            $existing_var_type_part = $existing_var_type_part->addIntersectionType($intersected_type_part);
            $acceptable_atomic_types[] = $existing_var_type_part;
        }

        if ($existing_var_type_part instanceof TTemplateParam) {
            $narrowed_bound = self::getAcceptableBoundParts($codebase, $existing_var_type_part->as, $new_type_part);

            if ($narrowed_bound !== []) {
                $existing_var_type_part = $existing_var_type_part->replaceAs(new Union($narrowed_bound));
            }

            $existing_var_type_part = $existing_var_type_part->addIntersectionType($new_type_part);
            $acceptable_atomic_types[] = $existing_var_type_part;
        }

        $shaped_object = self::getShapedObject($codebase, $existing_var_type_part, $new_type_part);

        if ($shaped_object !== null) {
            $acceptable_atomic_types[] = $shaped_object;
        }

        $callable_object = self::getCallableObject($codebase, $existing_var_type_part, $new_type_part, true);

        if ($callable_object !== null) {
            $acceptable_atomic_types[] = $callable_object;
        }

        return $acceptable_atomic_types;
    }

    /**
     * The types of the union bound of a template that can be the asserted class, each narrowed to it: a final class
     * that isn't the asserted class, or a type that is no object, is dropped (`T of A|FinalB|array` narrowed to an
     * interface `I` is bounded by `A&I`). Empty when the bound is left as it is.
     *
     * @return list<Atomic>
     */
    private static function getAcceptableBoundParts(
        Codebase $codebase,
        Union $bound,
        TNamedObject $new_type_part,
    ): array {
        if ($bound->isSingleAtomic()) {
            $bound_part = $bound->getSingleAtomic();

            if (!$bound_part instanceof TTemplateParam) {
                return [];
            }

            // `T of U` with `U of A|FinalB`
            $nested_bound = self::getAcceptableBoundParts($codebase, $bound_part->as, $new_type_part);

            return $nested_bound !== [] ? [$bound_part->replaceAs(new Union($nested_bound))] : [];
        }

        $acceptable_bound_parts = [];

        foreach ($bound->getAtomicTypes() as $bound_part) {
            if ($bound_part instanceof TTemplateParam
                ? !self::canBoundBe($codebase, $bound_part->as, $new_type_part)
                : !$bound_part instanceof TNamedObject && !self::canBeObject($codebase, $bound_part)
            ) {
                continue;
            }

            if (!$bound_part instanceof TNamedObject && !$bound_part instanceof TTemplateParam) {
                // an `object`, a `callable` or an `iterable` may be of the asserted class in ways not known here
                return [];
            }

            $acceptable_bound_parts = [
                ...$acceptable_bound_parts,
                ...self::getAcceptableParts($codebase, $bound_part, $new_type_part),
            ];
        }

        return $acceptable_bound_parts;
    }

    /**
     * Whether a value of the bound of a template can be of the asserted class: not when the bound only has final
     * classes that aren't the asserted class and types that are no objects
     */
    private static function canBoundBe(Codebase $codebase, Union $bound, TNamedObject $new_type_part): bool
    {
        foreach ($bound->getAtomicTypes() as $bound_part) {
            if ($bound_part instanceof TTemplateParam
                ? self::canBoundBe($codebase, $bound_part->as, $new_type_part)
                : ($bound_part instanceof TNamedObject
                    ? self::getAcceptableParts($codebase, $bound_part, $new_type_part) !== []
                    : self::canBeObject($codebase, $bound_part))
            ) {
                return true;
            }
        }

        return false;
    }

    private static function canBeObject(Codebase $codebase, Atomic $type): bool
    {
        $objects = Type::intersectUnionTypes(new Union([$type]), Type::getObject(), $codebase);

        return $objects !== null && !$objects->isNever();
    }

    /**
     * What is left of a part of the existing type that the asserted one keeps whole: the part when it is within the
     * asserted type, or the asserted type when it only narrows the type arguments of the part (see
     * narrowsTypeArguments())
     */
    private static function getPartWithin(Codebase $codebase, Atomic $existing_part, Atomic $new_part): ?Atomic
    {
        if (AtomicTypeComparator::isContainedBy($codebase, $existing_part, $new_part)) {
            return $existing_part;
        }

        return self::narrowsTypeArguments($codebase, $existing_part, $new_part)
            ? $new_part
            : self::narrowTypeArgumentsOfSubclass($codebase, $existing_part, $new_part);
    }

    /**
     * Whether $new_type is the generic class $existing_type is with type arguments each within those of $existing_type
     * (`Foo<stdClass>` of a `Foo<object>`): asserting it narrows them, rather than intersecting the class with itself
     *
     * @psalm-external-mutation-free
     */
    private static function narrowsTypeArguments(Codebase $codebase, Atomic $existing_type, Atomic $new_type): bool
    {
        return $existing_type instanceof TGenericObject
            && $new_type instanceof TGenericObject
            && strtolower($existing_type->value) === strtolower($new_type->value)
            && !$existing_type->extra_types
            && !$new_type->extra_types
            && count($existing_type->type_params) === count($new_type->type_params)
            && array_all(
                $new_type->type_params,
                static fn(Union $type_param, int $offset): bool => UnionTypeComparator::isContainedBy(
                    $codebase,
                    $type_param,
                    $existing_type->type_params[$offset],
                ),
            );
    }

    /**
     * A generic object of a class that is one of a generic class it extends (`Pair<int|float, string|bool>` that is a
     * `Base<string, int>`, where `Pair<A, B>` extends `Base<B, A>`), with each type argument narrowed to what the
     * argument of the other class it is passed as allows (`Pair<int, string>`), or null when that isn't one type
     */
    private static function narrowTypeArgumentsOfSubclass(
        Codebase $codebase,
        Atomic $child,
        Atomic $parent,
    ): ?TGenericObject {
        if (!$child instanceof TGenericObject
            || !$parent instanceof TGenericObject
            || strtolower($child->value) === strtolower($parent->value)
            || $child->extra_types
            || $parent->extra_types
            || $child->hasUnknownArgument()
            || $parent->hasUnknownArgument()
            // the bounds of a type variable are narrowed where its values are known
            || (new ContainsTypeVariableVisitor())->isInAny([$child, $parent])
            || !AtomicTypeComparator::isChildOf($codebase, $child->value, $parent->value)
        ) {
            return null;
        }

        $child_offsets = null;

        $passed_params = TemplateStandinTypeReplacer::getMappedGenericTypeParams(
            $codebase,
            $child,
            $parent,
            input_offsets: $child_offsets,
        );

        $type_params = $child->type_params;

        foreach ($passed_params as $offset => $passed_param) {
            $parent_param = $parent->type_params[$offset] ?? null;

            if ($parent_param === null) {
                return null;
            }

            $child_offset = $child_offsets[$offset] ?? null;

            // an argument passed in another type (`Base<list<A>>`) is not narrowed, and has to fit already
            if ($child_offset === null) {
                if (!UnionTypeComparator::isContainedBy($codebase, $passed_param, $parent_param)) {
                    return null;
                }

                continue;
            }

            // a child written with fewer type arguments than it has templates
            if (!isset($type_params[$child_offset])) {
                return null;
            }

            $narrowed_param = Type::intersectUnionTypes($type_params[$child_offset], $parent_param, $codebase);

            if ($narrowed_param === null || $narrowed_param->isNever()) {
                return null;
            }

            $type_params[$child_offset] = $narrowed_param;
        }

        $narrowed = $child->setTypeParams($type_params);

        return AtomicTypeComparator::isContainedBy($codebase, $narrowed, $parent) ? $narrowed : null;
    }

    /**
     * The intersection of the classes of two class-strings, as a class-string of it. A template class-string is
     * narrowed bound by bound, as is_a() narrows it, so a bound that does not meet the assertion is dropped.
     */
    private static function intersectClassStrings(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
    ): ?Atomic {
        if (!$type_1_atomic instanceof TClassString
            || !$type_2_atomic instanceof TClassString
            || $type_1_atomic->as_type === null
            || $type_2_atomic->as_type === null
            || ($type_1_atomic instanceof TTemplateParamClass && $type_2_atomic instanceof TTemplateParamClass)
        ) {
            return null;
        }

        if ($type_1_atomic instanceof TTemplateParamClass) {
            return self::narrowClassString($codebase, $type_1_atomic, $type_2_atomic->as_type, [], false);
        }

        if ($type_2_atomic instanceof TTemplateParamClass) {
            return self::narrowClassString($codebase, $type_2_atomic, $type_1_atomic->as_type, [], false);
        }

        $class_intersection = self::intersectNamedObjects($type_1_atomic->as_type, $type_2_atomic->as_type, $codebase);

        return $class_intersection === null
            ? null
            : $type_1_atomic->setAs($class_intersection->value, $class_intersection);
    }

    /**
     * The intersection of objects neither of which contains the other: an interface and a class that can implement
     * it, or a subclass, which narrows the class part of an intersection and keeps the interfaces already known
     */
    private static function intersectNamedObjects(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
    ): ?TNamedObject {
        if (!$type_1_atomic instanceof TNamedObject || !$type_2_atomic instanceof TNamedObject) {
            return null;
        }

        $narrowed_child = self::narrowTypeArgumentsOfSubclass($codebase, $type_1_atomic, $type_2_atomic)
            ?? self::narrowTypeArgumentsOfSubclass($codebase, $type_2_atomic, $type_1_atomic);

        if ($narrowed_child !== null) {
            return $narrowed_child;
        }

        // a subclass of a generic class is the subclass with the type arguments the class has
        // (`Success<T>` for a `Result<T, E>` whose subclass `Success<T>` extends `Result<T, never>`)
        if ($type_1_atomic instanceof TGenericObject
            && !$type_2_atomic instanceof TGenericObject
            && $type_1_atomic->extra_types === []
            && $type_2_atomic->extra_types === []
            && $codebase->classOrInterfaceExists($type_2_atomic->value)
            && $codebase->classExtendsOrImplements($type_2_atomic->value, $type_1_atomic->value)
            && ($inferred = self::inferTemplateParamsFromParent($codebase, $type_2_atomic, $type_1_atomic))
                instanceof TGenericObject
            && AtomicTypeComparator::isContainedBy($codebase, $inferred, $type_1_atomic)
        ) {
            return $inferred;
        }

        if ((self::canBeInterface($codebase, $type_1_atomic->value)
                || self::canBeInterface($codebase, $type_2_atomic->value))
            && self::canBeIntersected($codebase, $type_1_atomic, $type_2_atomic)
            && self::childMayHaveTypeArguments($codebase, $type_1_atomic, $type_2_atomic)
            && self::childMayHaveTypeArguments($codebase, $type_2_atomic, $type_1_atomic)
        ) {
            if ($type_1_atomic instanceof TGenericObject && !$type_2_atomic instanceof TGenericObject) {
                $type_2_atomic = self::inferTemplateParamsFromParent($codebase, $type_2_atomic, $type_1_atomic);
            }

            return $type_2_atomic->addIntersectionType($type_1_atomic);
        }

        if ($type_1_atomic::class !== TNamedObject::class
            || $type_2_atomic::class !== TNamedObject::class
            || !$type_1_atomic->extra_types
            || $type_2_atomic->extra_types
            || !$codebase->classExists($type_1_atomic->value)
            || !$codebase->classExists($type_2_atomic->value)
            || $codebase->classlike_storage_provider->get($type_2_atomic->value)->final
            || !$codebase->classlikes->classExtends($type_2_atomic->value, $type_1_atomic->value)
        ) {
            return null;
        }

        foreach ($type_1_atomic->extra_types as $constraint) {
            if ($constraint::class !== TNamedObject::class || !$codebase->interfaceExists($constraint->value)) {
                return null;
            }
        }

        return $type_2_atomic->setIntersectionTypes($type_1_atomic->extra_types);
    }

    /**
     * `static` of a generic class has the type arguments the object already has
     *
     * @psalm-pure
     */
    private static function getStaticOfGenericObject(Atomic $type_1_atomic, Atomic $type_2_atomic): ?TGenericObject
    {
        if ($type_1_atomic instanceof TGenericObject
            && $type_2_atomic::class === TNamedObject::class
            && $type_2_atomic->is_static
            && !$type_1_atomic->extra_types
            && !$type_2_atomic->extra_types
            && strtolower($type_1_atomic->value) === strtolower($type_2_atomic->value)
        ) {
            return $type_1_atomic->setIsStatic(true);
        }

        return null;
    }

    /**
     * An object that is callable stays callable when it turns out to be of a class
     *
     * @psalm-capabilities read-props
     */
    private static function keepCallableObject(
        Codebase $codebase,
        Atomic $type_1_atomic,
        ?Atomic $refined_atomic,
    ): ?Atomic {
        if (!$type_1_atomic instanceof TCallableObject || !$refined_atomic instanceof TNamedObject) {
            return $refined_atomic;
        }

        return self::getCallableObject($codebase, $type_1_atomic, $refined_atomic, true) ?? $refined_atomic;
    }

    /**
     * The params of the first type filtered by those of the second, or null when one of them can't match
     */
    private static function filterTypeParamsWithAnother(
        Codebase $codebase,
        TGenericObject|TArray|TIterable $type_2_atomic,
        TGenericObject|TArray|TIterable $type_1_atomic,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality,
    ): ?Atomic {
        $type_1_params = $type_1_atomic->type_params;
        foreach ($type_2_atomic->type_params as $i => $type_2_param) {
            $type_1_param = $type_1_params[$i];

            $type_2_param_id = $type_2_param->getId();

            $type_2_param = self::filterTypeWithAnother(
                $codebase,
                $type_1_param,
                $type_2_param,
                $any_scalar_type_match_found,
                is_loose_equality: $is_loose_equality,
            );

            if ($type_2_param === null) {
                return null;
            }

            if ($type_1_params[$i]->getId() !== $type_2_param_id) {
                $type_1_params[$i] = $type_2_param;
            }
        }

        /** @psalm-suppress ArgumentTypeCoercion */
        return $type_1_atomic->setTypeParams(
            $type_1_params,
        );
    }

    /**
     * The name of an existing class passes `class_exists()`, that of an interface only `interface_exists()`; with a
     * leading backslash it is a `class-string<Foo>`, as no `Foo::class` has one
     */
    private static function getClassStringOfLiteralName(
        Codebase $codebase,
        Atomic $literal,
        Atomic $class_string,
    ): ?Atomic {
        if ($literal::class !== TLiteralString::class
            || !$class_string instanceof TClassString
            || $class_string instanceof TTemplateParamClass
            || !ClassLikeStringComparator::canLiteralNameBeClassString($codebase, $literal, $class_string, false)
        ) {
            return null;
        }

        $class_name = ltrim($literal->value, '\\');
        $named_storage = $codebase->classlike_storage_provider->get($class_name);

        if ($named_storage->is_trait || ($named_storage->is_interface && !$class_string->is_interface)) {
            return null;
        }

        if (!str_starts_with($literal->value, '\\')) {
            return new TLiteralClassString($literal->value);
        }

        return new TClassString(
            $class_name,
            new TNamedObject($class_name),
            is_interface: $named_storage->is_interface,
            is_enum: $named_storage->is_enum,
        );
    }

    /**
     * A value of two templates fits both bounds: `T of int|string` and `S of string|bool` share strings
     */
    private static function intersectTemplates(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool $is_loose_equality,
    ): TTemplateParam|TTemplateParamClass|null {
        if ($type_1_atomic instanceof TTemplateParamClass && $type_2_atomic instanceof TTemplateParamClass) {
            return self::intersectTemplateClassStrings($type_1_atomic, $type_2_atomic, $codebase);
        }

        if (!$type_1_atomic instanceof TTemplateParam || !$type_2_atomic instanceof TTemplateParam) {
            return null;
        }

        if ($type_2_atomic->param_name !== $type_1_atomic->param_name
            && $type_2_atomic->as->hasObject()
            && $type_1_atomic->as->hasObject()
        ) {
            return $type_2_atomic->addIntersectionType($type_1_atomic);
        }

        // loosely equal values can be of different types (`1 == true`), so the bounds need no common type
        if ($is_loose_equality) {
            return $type_1_atomic;
        }

        if (!AtomicTypeComparator::canBeIdentical($codebase, $type_1_atomic, $type_2_atomic)) {
            return null;
        }

        $overlap = Type::intersectUnionTypes($type_1_atomic->as, $type_2_atomic->as, $codebase, false, false);

        // bounds without a shared type may still share a value, as `array<int, int>` and `array<int, string>` share []
        return $overlap === null || $overlap->isNever()
            ? $type_1_atomic
            : $type_2_atomic->replaceAs(new Union([$type_1_atomic->replaceAs($overlap)]));
    }

    /**
     * The type with the class-strings of templates bounded by several classes (`T of A|B`) naming any of them, as they
     * do until an assertion narrows them, instead of the first one only
     *
     * @param array<string, array<string, Union>> $template_type_map
     * @psalm-capabilities read-props
     */
    public static function withEveryTemplateBoundClass(Union $type, array $template_type_map): Union
    {
        $types = [];
        $changed = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParamClass) {
                $expanded = $atomic_type->withEveryBoundClass(
                    $template_type_map[$atomic_type->param_name][$atomic_type->defining_class] ?? null,
                );
                $changed = $changed || $expanded !== $atomic_type;
                $atomic_type = $expanded;
            }

            $types[] = $atomic_type;
        }

        return $changed ? $type->setTypes($types) : $type;
    }

    /**
     * The class-string of two templates is that of the first one bounded by the second one, which is of both: `T of U`;
     * of one template narrowed in only one of them, it is the narrowed one
     */
    private static function intersectTemplateClassStrings(
        TTemplateParamClass $type_1_atomic,
        TTemplateParamClass $type_2_atomic,
        Codebase $codebase,
    ): ?TTemplateParamClass {
        if (!AtomicTypeComparator::canBeIdentical($codebase, $type_1_atomic, $type_2_atomic)) {
            return null;
        }

        if ($type_1_atomic->param_name === $type_2_atomic->param_name
            && $type_1_atomic->defining_class === $type_2_atomic->defining_class
            && $type_1_atomic->template_bound === null
            && $type_2_atomic->template_bound === null
        ) {
            return $type_1_atomic->narrowed_bounds !== null
                && ($type_2_atomic->narrowed_bounds === null
                    || count($type_1_atomic->narrowed_bounds) <= count($type_2_atomic->narrowed_bounds))
                ? $type_1_atomic
                : $type_2_atomic;
        }

        $template_2 = $type_2_atomic->getTemplateParam();
        $bound = Type::intersectUnionTypes(
            $type_1_atomic->getTemplateParam()->as,
            $template_2->as,
            $codebase,
            false,
            false,
        );

        return $bound === null || $bound->isNever()
            ? $type_1_atomic
            : $type_1_atomic->replaceTemplateBound(new Union([$template_2->replaceAs($bound)]));
    }

    /**
     * `$this instanceof Child` narrows a late static `$this` to a `Child` that is still late static, unless `Child`
     * is final
     */
    private static function filterAtomicWithAnother(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality = false,
    ): ?Atomic {
        $type_1_is_static = $type_1_atomic instanceof TNamedObject && $type_1_atomic->is_static;

        $narrowed = self::narrowTypeWithCheckedMethods(
            $type_1_atomic,
            $type_2_atomic,
            $codebase,
            $any_scalar_type_match_found,
            $is_loose_equality,
        );

        if ($narrowed === false) {
            $narrowed = self::narrowShapedObjectWithAnother(
                $type_1_atomic,
                $type_2_atomic,
                $codebase,
                $any_scalar_type_match_found,
                $is_loose_equality,
            );
        }

        if ($narrowed === false) {
            $narrowed = self::narrowAtomicWithAnother(
                $type_1_atomic,
                $type_2_atomic,
                $codebase,
                $any_scalar_type_match_found,
                $is_loose_equality,
            );
        }

        if (!$type_1_is_static) {
            return $narrowed;
        }

        if ($narrowed === null && self::isChildOfLateStatic($codebase, $type_1_atomic, $type_2_atomic)) {
            $narrowed = $type_2_atomic;
        }

        // the late static of a final class is that class
        if (!$narrowed instanceof TNamedObject
            || ($codebase->classlike_storage_provider->has($narrowed->value)
                && $codebase->classlike_storage_provider->get($narrowed->value)->final)
        ) {
            return $narrowed;
        }

        return $narrowed->setIsStatic(true, true);
    }

    /**
     * An object with methods `method_exists()` found (`A&object{foo()}`), or the class-string of one, narrowed to a
     * class: `A` is narrowed as without them, and the class it becomes, or a child of it, has them.
     * Returns false when there are no such methods, and null when no object has both types.
     */
    private static function narrowTypeWithCheckedMethods(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality,
    ): Atomic|false|null {
        if ($type_1_atomic::class === TClassString::class && $type_2_atomic::class === TClassString::class) {
            if ($type_1_atomic->as_type === null
                || $type_2_atomic->as_type === null
                || self::getCheckedMethods($type_1_atomic->as_type) === null
            ) {
                return false;
            }

            $class = self::filterAtomicWithAnother(
                $type_1_atomic->as_type,
                $type_2_atomic->as_type,
                $codebase,
                $any_scalar_type_match_found,
                $is_loose_equality,
            );

            return $class instanceof TNamedObject ? $type_2_atomic->setAs($class->value, $class) : null;
        }

        $checked_methods = self::getCheckedMethods($type_1_atomic);

        if ($checked_methods === null
            && $type_1_atomic instanceof TNamedObject
            && $type_2_atomic instanceof TNamedObject
        ) {
            // `===` with an object that has the methods
            $checked_methods = self::getCheckedMethods($type_2_atomic);
            $type_2_atomic = self::withoutCheckedMethods($type_2_atomic);
        }

        if ($checked_methods === null || !$type_2_atomic instanceof TNamedObject) {
            return false;
        }

        $object = $type_1_atomic instanceof TNamedObject
            ? self::filterAtomicWithAnother(
                self::withoutCheckedMethods($type_1_atomic),
                $type_2_atomic,
                $codebase,
                $any_scalar_type_match_found,
                $is_loose_equality,
            )
            : $type_2_atomic;

        return $object instanceof TNamedObject
            ? self::addCheckedMethods($codebase, $object, $checked_methods)
            : $object;
    }

    /**
     * Two objects that both have a shape: `Box&object{a: int}` narrowed to `Box&object{b: string}` has both
     * properties. Returns false when one of the types has no shape, and null when no object has both types.
     */
    private static function narrowShapedObjectWithAnother(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality,
    ): Atomic|false|null {
        if (!$type_1_atomic instanceof TNamedObject || !$type_2_atomic instanceof TNamedObject) {
            return false;
        }

        $extra_types_1 = $type_1_atomic->extra_types;
        $extra_types_2 = $type_2_atomic->extra_types;
        $shape_1 = $extra_types_1['object'] ?? null;
        $shape_2 = $extra_types_2['object'] ?? null;

        if (!$shape_1 instanceof TObjectWithProperties || !$shape_2 instanceof TObjectWithProperties) {
            return false;
        }

        $shape = Type::intersectUnionTypes(new Union([$shape_1]), new Union([$shape_2]), $codebase);
        $shape = $shape !== null && $shape->isSingleAtomic() ? $shape->getSingleAtomic() : null;

        if (!$shape instanceof TObjectWithProperties) {
            return null;
        }

        unset($extra_types_1['object'], $extra_types_2['object']);

        $object = self::narrowAtomicWithAnother(
            $type_1_atomic->setIntersectionTypes($extra_types_1),
            $type_2_atomic->setIntersectionTypes($extra_types_2),
            $codebase,
            $any_scalar_type_match_found,
            $is_loose_equality,
        );

        return $object instanceof TNamedObject
            ? $object->setIntersectionTypes([...$object->extra_types, 'object' => $shape])
            : null;
    }

    /**
     * Whether narrowing one of the types, or the bound of a template, merges two object shapes
     *
     * @psalm-pure
     */
    private static function hasShapeToMerge(Union $type, TNamedObject $object): bool
    {
        return ($object->extra_types['object'] ?? null) instanceof TObjectWithProperties
            && array_any(
                $type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TTemplateParam
                    ? self::hasShapeToMerge($atomic->as, $object)
                    : $atomic instanceof TNamedObject
                        && ($atomic->extra_types['object'] ?? null) instanceof TObjectWithProperties,
            );
    }

    /**
     * The shape of the methods `method_exists()` found on an object, null if there are none
     *
     * @psalm-pure
     */
    public static function getCheckedMethods(Atomic $type): ?TObjectWithProperties
    {
        $shape = $type instanceof TNamedObject ? $type->extra_types['object'] ?? null : $type;

        return $shape instanceof TObjectWithProperties
            && $shape->methods !== []
            && $shape->properties === []
            && $shape->extra_types === []
                ? $shape
                : null;
    }

    /**
     * @psalm-pure
     */
    public static function withoutCheckedMethods(TNamedObject $object): TNamedObject
    {
        if (self::getCheckedMethods($object) === null) {
            return $object;
        }

        $extra_types = $object->extra_types;
        unset($extra_types['object']);

        return $object->setIntersectionTypes($extra_types);
    }

    /**
     * The object with the methods its classes don't declare, or null if one of these is final
     */
    private static function addCheckedMethods(
        Codebase $codebase,
        TNamedObject $object,
        TObjectWithProperties $checked_methods,
    ): ?Atomic {
        $classes = array_filter(
            [$object, ...$object->extra_types],
            static fn(Atomic $type): bool => $type instanceof TNamedObject
                && $codebase->classlike_storage_provider->has($type->value),
        );
        $missing_methods = array_filter(
            $checked_methods->methods,
            /** @param lowercase-string $method_name */
            static fn(string $method_name): bool => !array_any(
                $classes,
                static fn(TNamedObject $class): bool => $codebase->methodExists(
                    new MethodIdentifier($class->value, $method_name),
                ),
            ),
            ARRAY_FILTER_USE_KEY,
        );

        if ($missing_methods === []) {
            return $object;
        }

        $shape = $checked_methods->setMethods($missing_methods);

        foreach ($classes as $class) {
            if (self::getShapedObject($codebase, $shape, $class) === null) {
                return null;
            }
        }

        return self::addIntersectionPart($codebase, $object, $shape);
    }

    /**
     * Whether `$child` is a class extending the class of the late static `$ancestor` that is not contained by it, as
     * when it fixes the template arguments of the ancestor (`@extends Bag<string>`) of a templated `$this`
     *
     * @psalm-assert-if-true TNamedObject $child
     */
    private static function isChildOfLateStatic(Codebase $codebase, Atomic $ancestor, Atomic $child): bool
    {
        return $ancestor instanceof TNamedObject
            && $child instanceof TNamedObject
            && $codebase->classExists($child->value)
            && $codebase->classlikes->classExtends($child->value, $ancestor->value)
            && self::childMayHaveTypeArguments($codebase, $child, $ancestor);
    }

    /**
     * Whether the type arguments `$child` gives its ancestor (`@extends Bag<string>`, or `Child<string>` of a
     * `@template T` `@extends Bag<T>`) may be those of `$ancestor`. Only invariant ones can rule it out: a covariant
     * `Bag<never>` is a `Bag<int>` and a `Bag<string>`, as a contravariant `Bag<int|string>` is.
     */
    private static function childMayHaveTypeArguments(
        Codebase $codebase,
        TNamedObject $child,
        TNamedObject $ancestor,
    ): bool {
        if (!$ancestor instanceof TGenericObject
            || !$codebase->classlike_storage_provider->has($ancestor->value)
            || !$codebase->classlike_storage_provider->has($child->value)
        ) {
            return true;
        }

        $ancestor_storage = $codebase->classlike_storage_provider->get($ancestor->value);
        $child_storage = $codebase->classlike_storage_provider->get($child->value);

        if ($child_storage !== $ancestor_storage
            && !isset($child_storage->template_extended_params[$ancestor_storage->name])
        ) {
            return true;
        }

        $child_params = TemplateStandinTypeReplacer::getMappedGenericTypeParams(
            $codebase,
            $child,
            $ancestor,
            $covariant_offsets,
            container_type_params_contravariant: $contravariant_offsets,
        );

        foreach ($ancestor->type_params as $offset => $ancestor_param) {
            if (isset($child_params[$offset])
                && !($covariant_offsets[$offset] ?? false)
                && !($contravariant_offsets[$offset] ?? false)
                && !Capabilities::isPurityType($ancestor_param)
                && !UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $child_params[$offset],
                    $ancestor_param,
                )
            ) {
                return false;
            }
        }

        return true;
    }

    private static function narrowAtomicWithAnother(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool &$any_scalar_type_match_found,
        bool $is_loose_equality,
    ): ?Atomic {
        if ($type_1_atomic instanceof TFloat
            && $type_2_atomic instanceof TInt
        ) {
            $any_scalar_type_match_found = true;
            return $type_2_atomic;
        }

        [$type_1_atomic, $type_2_atomic] = self::narrowIterableToItsTraversableHalf(
            $codebase,
            $type_1_atomic,
            $type_2_atomic,
        );

        if ($type_1_atomic instanceof TNamedObject) {
            $type_1_atomic = $type_1_atomic->setIsStatic(false);
        }

        $static_generic_object = self::getStaticOfGenericObject($type_1_atomic, $type_2_atomic);
        if ($static_generic_object !== null) {
            return $static_generic_object;
        }

        if ($type_1_atomic instanceof TNamedObject
            && $type_2_atomic instanceof TString
            && $codebase->classOrInterfaceExists($type_1_atomic->value)
            && $codebase->methodExists(new MethodIdentifier($type_1_atomic->value, '__tostring'))
        ) {
            $any_scalar_type_match_found = true;
            return $type_1_atomic;
        }

        $atomic_comparison_results = new TypeComparisonResult();

        // class-strings are not equal through an interface: the class of one may not implement it
        $atomic_contained_by = AtomicTypeComparator::isContainedBy(
            $codebase,
            $type_2_atomic,
            $type_1_atomic,
            !($type_1_atomic instanceof TNamedObject && $type_2_atomic instanceof TNamedObject)
                && !(($type_1_atomic instanceof TArray || $type_1_atomic instanceof TKeyedArray)
                    && ($type_2_atomic instanceof TArray || $type_2_atomic instanceof TKeyedArray))
                && !($type_1_atomic instanceof TClassString && $type_2_atomic instanceof TClassString),
            false,
            $atomic_comparison_results,
        );

        // an object with __toString() is accepted where a string is expected, but no string is such an object;
        // it can only be loosely equal to one
        if ($atomic_contained_by && $atomic_comparison_results->to_string_cast === true) {
            $any_scalar_type_match_found = true;
        } elseif ($atomic_contained_by) {
            $refined_atomic = self::narrowInterfaceEqualityParams($type_1_atomic, $type_2_atomic, $codebase)
                ?? self::refineContainedAtomicWithAnother(
                    $type_1_atomic,
                    $type_2_atomic,
                    $codebase,
                    $atomic_comparison_results->type_coerced ?? false,
                );

            return self::keepCallableObject($codebase, $type_1_atomic, $refined_atomic);
        }

        $atomic_comparison_results = new TypeComparisonResult();

        // a type variable is contained by any type, as a bound recorded for later: whether the existing type
        // already is the asserted one depends on the values the variable holds (`Child<`_0:A>` is no `Parent<A&B>`)
        $resolved_type_1_atomic = $type_1_atomic;
        (new TypeVariableResolver($codebase, construction_site_only: false))->traverse($resolved_type_1_atomic);

        $atomic_contained_by = AtomicTypeComparator::isContainedBy(
            $codebase,
            $resolved_type_1_atomic,
            $type_2_atomic,
            false,
            false,
            $atomic_comparison_results,
        );

        if ($atomic_contained_by) {
            // a template is contained by a class when one part of its bound is, so the other parts are filtered out
            if ($type_1_atomic instanceof TTemplateParam
                && $type_2_atomic instanceof TNamedObject
                && !$type_1_atomic->as->isSingleAtomic()
            ) {
                return self::refineContainedAtomicWithAnother($type_1_atomic, $type_2_atomic, $codebase, false);
            }

            return self::refineContainedAtomicWithAnother(
                $type_2_atomic,
                $type_1_atomic,
                $codebase,
                $atomic_comparison_results->type_coerced ?? false,
            );
        }

        $object_intersection = self::intersectNamedObjects($type_1_atomic, $type_2_atomic, $codebase)
            ?? self::intersectClassStrings($type_1_atomic, $type_2_atomic, $codebase);
        if ($object_intersection !== null) {
            return $object_intersection;
        }

        $matching_atomic_type = null;

        $template_intersection = self::intersectTemplates(
            $type_1_atomic,
            $type_2_atomic,
            $codebase,
            $is_loose_equality,
        );
        if ($template_intersection !== null) {
            return $template_intersection;
        }

        if ($type_1_atomic instanceof TTemplateParam && $type_2_atomic instanceof TNamedObject) {
            return self::narrowTemplateToClass($codebase, $type_1_atomic, $type_2_atomic);
        }

        if (($type_1_atomic instanceof TTemplateParamClass && $type_1_atomic->getEffectiveUnionBound() !== null
                && $type_2_atomic instanceof TClassString)
            || ($type_2_atomic instanceof TTemplateParamClass && $type_2_atomic->getEffectiveUnionBound() !== null
                && $type_1_atomic instanceof TClassString)
        ) {
            return self::narrowTemplateParamClassWithClassString($codebase, $type_1_atomic, $type_2_atomic);
        }

        //we filter both types of standard iterables
        if (($type_2_atomic instanceof TGenericObject
                || $type_2_atomic instanceof TArray
                || $type_2_atomic instanceof TIterable)
            && ($resolved_type_1_atomic instanceof TGenericObject
                || $resolved_type_1_atomic instanceof TArray
                || $resolved_type_1_atomic instanceof TIterable)
            && count($type_2_atomic->type_params) === count($resolved_type_1_atomic->type_params)
        ) {
            $filtered_atomic = self::filterTypeParamsWithAnother(
                $codebase,
                $type_2_atomic,
                $resolved_type_1_atomic,
                $any_scalar_type_match_found,
                $is_loose_equality,
            );

            if ($filtered_atomic === null) {
                return null;
            }

            $type_1_atomic = $filtered_atomic;
            $matching_atomic_type = $filtered_atomic;
            $atomic_comparison_results->type_coerced = true;
        }

        //we filter each property of a Keyed Array with the second part of standard iterables
        if (($type_2_atomic instanceof TArray
                || $type_2_atomic instanceof TIterable)
            && $type_1_atomic instanceof TKeyedArray
        ) {
            $matching_atomic_type = self::filterKeyedArrayWithIterable(
                $codebase,
                $type_1_atomic,
                $type_2_atomic,
                $any_scalar_type_match_found,
                $is_loose_equality,
            );

            if ($matching_atomic_type === null) {
                return null;
            }

            $atomic_comparison_results->type_coerced = true;
        } elseif ($type_1_atomic instanceof TArray && $type_2_atomic instanceof TKeyedArray) {
            $matching_atomic_type = self::filterKeyedArrayWithIterable(
                $codebase,
                $type_2_atomic,
                $type_1_atomic,
                $any_scalar_type_match_found,
                $is_loose_equality,
                true,
            );

            if ($matching_atomic_type === null) {
                return null;
            }

            $atomic_comparison_results->type_coerced = true;
        }

        if ($matching_atomic_type === null
            && $type_1_atomic instanceof TKeyedArray
            && $type_2_atomic instanceof TKeyedArray
        ) {
            $matching_atomic_type = self::intersectKeyedArrays(
                $codebase,
                $type_1_atomic,
                $type_2_atomic,
                $any_scalar_type_match_found,
                $is_loose_equality,
            );
        }

        $matching_atomic_type = self::intersectPartiallyMatchingAtomics(
            $type_1_atomic,
            $type_2_atomic,
            $matching_atomic_type,
        );

        if (!$atomic_comparison_results->type_coerced && $atomic_comparison_results->scalar_type_match_found) {
            $any_scalar_type_match_found = true;
        }

        return $matching_atomic_type;
    }

    /**
     * The types that match only partly, which AtomicTypeComparator does not handle: int ranges and refined strings
     *
     * @psalm-pure
     */
    private static function intersectPartiallyMatchingAtomics(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        ?Atomic $matching_atomic_type,
    ): ?Atomic {
        //These partial match wouldn't have been handled by AtomicTypeComparator
        $new_range = null;
        if ($type_2_atomic instanceof TIntRange
            && $type_1_atomic instanceof TIntRange
        ) {
            $new_range = TIntRange::intersectIntRanges(
                $type_1_atomic,
                $type_2_atomic,
            );
        }

        if ($new_range !== null) {
            $matching_atomic_type = $new_range;
        } elseif (($type_1_atomic instanceof TNonspecificLiteralInt && $type_2_atomic instanceof TIntRange)
            || ($type_1_atomic instanceof TIntRange && $type_2_atomic instanceof TNonspecificLiteralInt)
        ) {
            // literal-int and int<0, 10> are compatible, but Psalm has no type for a literal int of a range
            $matching_atomic_type = $type_1_atomic;
        }

        $refined_string = StringRefinement::intersectAsserted($type_1_atomic, $type_2_atomic);

        if ($refined_string !== null) {
            // e.g. lowercase-string and non-falsy-string, none of which is contained into the other completely
            $matching_atomic_type = $refined_string;
        } elseif (($type_2_atomic instanceof TLowercaseString && $type_1_atomic instanceof TNonEmptyString) ||
            ($type_2_atomic instanceof TNonEmptyString && $type_1_atomic instanceof TLowercaseString)
        ) {
            // Lowercase-string and non-empty-string are compatible but none is contained into the other completely
            $matching_atomic_type = new TNonEmptyLowercaseString();
        }

        $matching_atomic_type ??= StringRefinement::intersectDecimalIntString($type_1_atomic, $type_2_atomic)
            ?? StringRefinement::intersectSingleLetter($type_1_atomic, $type_2_atomic)
            ?? StringRefinement::intersectSingleLetter($type_2_atomic, $type_1_atomic);

        return $matching_atomic_type;
    }

    /**
     * `array<B>` is contained by `iterable<A>` for unrelated interfaces, as a value can be both. Narrowing the
     * iterable to the array then gives `array<A&B>`, not `array<B>`.
     */
    private static function narrowInterfaceEqualityParams(
        Atomic $existing,
        Atomic $asserted,
        Codebase $codebase,
    ): ?Atomic {
        if ($asserted instanceof TKeyedArray
            && ($existing instanceof TArray || $existing instanceof TIterable)
            && !AtomicTypeComparator::isContainedBy($codebase, $asserted, $existing)
            && !$existing->type_params[0]->hasTemplate()
            && !$existing->type_params[1]->hasTemplate()
        ) {
            $any_scalar_type_match_found = false;

            return self::filterKeyedArrayWithIterable($codebase, $asserted, $existing, $any_scalar_type_match_found);
        }

        // only `array` and `iterable` share the `<K, V>` order: a class's params map to `Traversable<K, V>` through its
        // `@implements`/`@extends`, so lining them up by index is wrong for an object
        if (!($asserted instanceof TArray || $asserted instanceof TIterable)
            || !($existing instanceof TArray || $existing instanceof TIterable)
            || AtomicTypeComparator::isContainedBy($codebase, $asserted, $existing)
        ) {
            return null;
        }

        // a template on the existing side stays with the old result, which keeps the asserted param
        foreach ($existing->type_params as $existing_param) {
            if ($existing_param->hasTemplate()) {
                return null;
            }
        }

        $any_scalar_type_match_found = false;

        return self::filterTypeParamsWithAnother($codebase, $existing, $asserted, $any_scalar_type_match_found, false);
    }

    /**
     * `T of Traversable<mixed, int>` narrowed to Iterator is a `T of Iterator<mixed, int>`. Null when no value of the
     * template is of the class.
     */
    private static function narrowTemplateToClass(
        Codebase $codebase,
        TTemplateParam $template,
        TNamedObject $class,
    ): ?TTemplateParam {
        foreach ($template->extra_types as $extra_type) {
            if ($extra_type instanceof TNamedObject && !self::canBeIntersected($codebase, $extra_type, $class)) {
                return null;
            }
        }

        $narrowed_bound = self::filterTypeWithAnother($codebase, $template->as, new Union([$class]));

        return $narrowed_bound === null ? null : $template->replaceAs($narrowed_bound);
    }

    private static function narrowTemplateParamClassWithClassString(
        Codebase $codebase,
        TClassString $type_1_atomic,
        TClassString $type_2_atomic,
    ): ?TTemplateParamClass {
        if ($type_1_atomic instanceof TTemplateParamClass
            && ($bound_1 = $type_1_atomic->getEffectiveUnionBound()) !== null
        ) {
            $template_class = $type_1_atomic;
            $other_class = $type_2_atomic;
            $existing_bound = $bound_1;
            $other_bound = $other_class->as_type !== null ? new Union([$other_class->as_type]) : null;
        } elseif ($type_2_atomic instanceof TTemplateParamClass
            && ($bound_2 = $type_2_atomic->getEffectiveUnionBound()) !== null
        ) {
            $template_class = $type_2_atomic;
            $other_class = $type_1_atomic;
            $existing_bound = $other_class->as_type !== null ? new Union([$other_class->as_type]) : null;
            $other_bound = $bound_2;
        } else {
            return null;
        }

        if ($existing_bound === null || $other_bound === null) {
            return null;
        }

        $narrowed_bound = self::filterTypeWithAnother($codebase, $existing_bound, $other_bound);

        if ($narrowed_bound === null) {
            return null;
        }

        return TypeParser::getGenericParamClass(
            $template_class->param_name,
            $narrowed_bound,
            $template_class->defining_class,
            $template_class->from_docblock,
            $type_1_atomic->is_interface || $type_2_atomic->is_interface,
            $type_1_atomic->is_enum || $type_2_atomic->is_enum,
        );
    }

    private static function refineContainedAtomicWithAnother(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool $type_coerced,
    ): ?Atomic {
        if ($type_2_atomic::class === TNamedObject::class && $type_1_atomic instanceof TGenericObject) {
            // `Pair<int, T>` narrowed to `Pair` is still a `Pair<int, T>` (with the intersection asserted next to it)
            if (strtolower($type_2_atomic->value) === strtolower($type_1_atomic->value)) {
                $extra_types = [...$type_1_atomic->extra_types, ...$type_2_atomic->extra_types];
                return $type_1_atomic->setIntersectionTypes($extra_types)->setIsStatic($type_2_atomic->is_static);
            }

            // what a `*`, `covariant` or `contravariant` argument leaves unknown stays unknown: `Pair<int, *>` narrowed
            // to a `Child` that `@extends Pair<int, T>` is a `Child<*>`, not one of the template's bound
            if ($type_1_atomic->hasUnknownArgument()) {
                return self::inferTemplateParamsFromParent($codebase, $type_2_atomic, $type_1_atomic, true);
            }

            // a `Child` that `@extends Pair<K, V>` is contained by a `Pair<K, V>` of the templates of a class it is
            // narrowed in, and keeps them
            $inferred = self::inferTemplateParamsFromParent($codebase, $type_2_atomic, $type_1_atomic);

            if ($inferred instanceof TGenericObject || !$type_coerced) {
                return $inferred;
            }

            // this is a hack - it's not actually rigorous, as the params may be different
            return new TGenericObject(
                $type_2_atomic->value,
                $type_1_atomic->type_params,
            );
        }

        // an enum case narrowed to its enum is still that case
        if ($type_1_atomic instanceof TEnumCase
            && $type_2_atomic::class === TNamedObject::class
            && strtolower($type_1_atomic->value) === strtolower($type_2_atomic->value)
            && !$type_2_atomic->extra_types
        ) {
            return $type_1_atomic;
        }

        if ($type_2_atomic instanceof TNamedObject
            && $type_1_atomic instanceof TTemplateParam
            && $type_1_atomic->as->hasObjectType()
        ) {
            return self::narrowTemplateToClass($codebase, $type_1_atomic, $type_2_atomic);
        } elseif ($type_1_atomic instanceof TNamedObject
            && $type_2_atomic instanceof TTemplateParam
            && $type_2_atomic->as->hasObjectType()
        ) {
            // a template bounded by a union is contained by a class that contains one type of its bound, and
            // that class narrows the other types of the bound too
            $type_2_as = self::filterTypeWithAnother($codebase, $type_2_atomic->as, new Union([$type_1_atomic]));

            return $type_2_as === null || $type_2_as->getId() === $type_2_atomic->as->getId()
                ? $type_2_atomic
                : $type_2_atomic->replaceAs($type_2_as);
        } else {
            return $type_2_atomic;
        }
    }

    /**
     * @param  TLiteralInt|TLiteralFloat|TLiteralString|TEnumCase $assertion_type
     * @param  string[]          $suppressed_issues
     */
    private static function handleLiteralEquality(
        StatementsAnalyzer $statements_analyzer,
        Assertion          $assertion,
        Atomic             $assertion_type,
        Union              $existing_var_type,
        string             $old_var_type_string,
        ?string            $var_id,
        bool               $negated,
        ?CodeLocation      $code_location,
        array              $suppressed_issues,
    ): Union {
        $existing_var_atomic_types = [];

        foreach ($existing_var_type->getAtomicTypes() as $existing_var_atomic_type) {
            if ($existing_var_atomic_type instanceof TClassConstant) {
                $expanded = TypeExpander::expandAtomic(
                    $statements_analyzer->codebase,
                    $existing_var_atomic_type,
                    $existing_var_atomic_type->fq_classlike_name,
                    $existing_var_atomic_type->fq_classlike_name,
                    null,
                    true,
                    true,
                );

                foreach ($expanded as $atomic_type) {
                    $existing_var_atomic_types[$atomic_type->getKey()] = $atomic_type;
                }
            } else {
                $existing_var_atomic_types[$existing_var_atomic_type->getKey()] = $existing_var_atomic_type;
            }
        }

        foreach ($existing_var_atomic_types as $existing_var_atomic_type) {
            if ($existing_var_atomic_type instanceof TTemplateParam) {
                return self::handleLiteralEqualityWithTemplates(
                    $statements_analyzer,
                    $assertion,
                    $assertion_type,
                    $existing_var_type,
                    $existing_var_atomic_types,
                    $old_var_type_string,
                    $var_id,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }
        }

        if ($assertion instanceof IsLooselyEqual && !$assertion_type instanceof TEnumCase) {
            $bools_and_null = array_filter(
                $existing_var_atomic_types,
                static fn(Atomic $atomic_type): bool => $atomic_type instanceof TBool
                    || $atomic_type instanceof TNull,
            );
            $loosely_equal_bools_and_null = self::getLooselyEqualBoolsAndNull($assertion_type, $bools_and_null);

            if ($loosely_equal_bools_and_null !== []) {
                $other_atomic_types = array_diff_key($existing_var_atomic_types, $bools_and_null);
                $other_types = $other_atomic_types === [] ? null : new Union(array_values($other_atomic_types), [
                    'from_docblock' => $existing_var_type->from_docblock,
                ]);

                // the other types are reconciled without reporting: the comparison may be true for a bool or null
                $other_type = $other_types === null
                    ? Type::getNever()
                    : self::handleLiteralEquality(
                        $statements_analyzer,
                        $assertion,
                        $assertion_type,
                        $other_types,
                        $old_var_type_string,
                        null,
                        $negated,
                        null,
                        $suppressed_issues,
                    );

                // nothing narrowed: the same type tells the caller that the comparison didn't reconcile it
                if (($other_types === null || $other_type === $other_types)
                    && $loosely_equal_bools_and_null === array_values($bools_and_null)
                ) {
                    return $existing_var_type;
                }

                return new Union([
                    ...$other_type->isNever() ? [] : array_values($other_type->getAtomicTypes()),
                    ...$loosely_equal_bools_and_null,
                ], ['from_docblock' => $existing_var_type->from_docblock]);
            }
        }

        if ($assertion_type instanceof TLiteralInt
            || $assertion_type instanceof TLiteralString
            || $assertion_type instanceof TLiteralFloat
        ) {
            return self::handleLiteralEqualityWithScalar(
                $statements_analyzer,
                $assertion,
                $assertion_type,
                $existing_var_type,
                $existing_var_atomic_types,
                $old_var_type_string,
                $var_id,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        } else {
            $fq_enum_name = $assertion_type->value;
            $case_name = $assertion_type->case_name;

            if ($existing_var_type->hasMixed()) {
                if ($assertion instanceof IsLooselyEqual) {
                    return $existing_var_type;
                }

                return new Union([new TEnumCase($fq_enum_name, $case_name)]);
            }

            $can_be_equal = false;
            $redundant = true;

            $existing_var_type = $existing_var_type->getBuilder();
            foreach ($existing_var_atomic_types as $atomic_key => $atomic_type) {
                if ($atomic_type::class === TNamedObject::class
                    && $atomic_type->value === $fq_enum_name
                ) {
                    $can_be_equal = true;
                    $redundant = false;
                    $existing_var_type->removeType($atomic_key);
                    $existing_var_type->addType(new TEnumCase($fq_enum_name, $case_name));
                } elseif (($atomic_type::class !== TEnumCase::class || $atomic_type->extra_types !== [])
                    // two enum cases are identical only when they're the same case: their keys tell
                    && AtomicTypeComparator::canBeIdentical(
                        $statements_analyzer->codebase,
                        $atomic_type,
                        $assertion_type,
                    )
                ) {
                    $can_be_equal = true;
                    $redundant = $atomic_key === $assertion_type->getKey();
                    $existing_var_type->removeType($atomic_key);
                    $existing_var_type->addType(new TEnumCase($fq_enum_name, $case_name));
                } elseif ($atomic_key !== $assertion_type->getKey()) {
                    $existing_var_type->removeType($atomic_key);
                    $redundant = false;
                } else {
                    $can_be_equal = true;
                }
            }
            $existing_var_type = $existing_var_type->freeze();

            if ($var_id
                && $code_location
                && (!$can_be_equal || ($redundant && count($existing_var_atomic_types) === 1))
            ) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $var_id,
                    $assertion,
                    $can_be_equal,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }
        }

        return $existing_var_type;
    }

    /**
     * The bools and null loosely equal to the scalar: a bool is compared to the scalar cast to bool (`false == 0`),
     * null to a string as "" (`null == ""`) and to anything else as false (`null == 0`)
     *
     * @param array<TBool|TNull> $bools_and_null
     * @return list<TBool|TNull>
     * @psalm-pure
     */
    public static function getLooselyEqualBoolsAndNull(
        TLiteralInt|TLiteralString|TLiteralFloat $scalar,
        array $bools_and_null,
    ): array {
        $scalar_is_truthy = LiteralCast::toBool($scalar->value);
        $loosely_equal = [];

        foreach ($bools_and_null as $atomic_type) {
            if ($atomic_type instanceof TNull) {
                if ($scalar instanceof TLiteralString ? $scalar->value === '' : !$scalar_is_truthy) {
                    $loosely_equal[] = $atomic_type;
                }
            } elseif ($atomic_type instanceof TTrue || $atomic_type instanceof TFalse) {
                if ($atomic_type instanceof TTrue === $scalar_is_truthy) {
                    $loosely_equal[] = $atomic_type;
                }
            } else {
                $loosely_equal[] = $scalar_is_truthy ? new TTrue() : new TFalse();
            }
        }

        return $loosely_equal;
    }

    /**
     * A value of a template type equal to the literal is still of that type: narrow its bound, and the other
     * members of the union separately
     *
     * @param non-empty-array<string, Atomic> $existing_var_atomic_types
     * @param string[] $suppressed_issues
     */
    private static function handleLiteralEqualityWithTemplates(
        StatementsAnalyzer $statements_analyzer,
        Assertion          $assertion,
        TLiteralInt|TLiteralFloat|TLiteralString|TEnumCase $assertion_type,
        Union              $existing_var_type,
        array              $existing_var_atomic_types,
        string             $old_var_type_string,
        ?string            $var_id,
        bool               $negated,
        ?CodeLocation      $code_location,
        array              $suppressed_issues,
    ): Union {
        // a lone template reports impossible and redundant conditions through its bound
        $is_single = count($existing_var_atomic_types) === 1;

        $narrowed_types = [];
        $other_types = [];

        foreach ($existing_var_atomic_types as $existing_var_atomic_type) {
            if (!$existing_var_atomic_type instanceof TTemplateParam) {
                $other_types[] = $existing_var_atomic_type;
                continue;
            }

            $as = $existing_var_atomic_type->as->setProperties([
                'from_docblock' => $existing_var_type->from_docblock,
            ]);

            $narrowed_as = self::handleLiteralEquality(
                $statements_analyzer,
                $assertion,
                $assertion_type,
                $as,
                $old_var_type_string,
                $is_single ? $var_id : null,
                $negated,
                $is_single ? $code_location : null,
                $suppressed_issues,
            );

            if ($narrowed_as === $as) {
                // e.g. a loose equality with a `mixed` bound: any member of the union can still be equal
                if ($assertion instanceof IsLooselyEqual) {
                    return $existing_var_type;
                }

                $narrowed_types[] = $existing_var_atomic_type;
            } elseif (!$narrowed_as->isNever()) {
                $narrowed_types[] = $existing_var_atomic_type->replaceAs($narrowed_as);
            }
        }

        if ($other_types !== []) {
            $narrowed_others = self::handleLiteralEquality(
                $statements_analyzer,
                $assertion,
                $assertion_type,
                new Union($other_types, ['from_docblock' => $existing_var_type->from_docblock]),
                $old_var_type_string,
                null,
                $negated,
                null,
                $suppressed_issues,
            );

            if (!$narrowed_others->isNever()) {
                $narrowed_types = [...$narrowed_types, ...$narrowed_others->getAtomicTypes()];
            }
        }

        if ($narrowed_types === []) {
            if (!$is_single && $var_id !== null && $code_location) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $var_id,
                    $assertion,
                    false,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            return Type::getNever();
        }

        return new Union($narrowed_types, ['from_docblock' => $existing_var_type->from_docblock]);
    }

    /**
     * @param array<string, Atomic> $existing_var_atomic_types
     * @param string[]     $suppressed_issues
     */
    private static function handleLiteralEqualityWithScalar(
        StatementsAnalyzer $statements_analyzer,
        Assertion      $assertion,
        TLiteralInt|TLiteralString|TLiteralFloat $assertion_type,
        Union              $existing_var_type,
        array              $existing_var_atomic_types,
        string             $old_var_type_string,
        ?string            $var_id,
        bool               $negated,
        ?CodeLocation      $code_location,
        array              $suppressed_issues,
    ): Union {
        $is_loose_equality = $assertion instanceof IsLooselyEqual;

        if ($assertion_type instanceof TLiteralInt) {
            $compatible_type = self::getCompatibleNumberType(
                $existing_var_type,
                $existing_var_atomic_types,
                $assertion_type,
                $is_loose_equality,
            );
            $literal_atomic = new TLiteralInt($assertion_type->value);
            $literal_class = TLiteralInt::class;
            $general_class = TInt::class;
            $is_single_literal = $existing_var_type->isSingleIntLiteral();
        } elseif ($assertion_type instanceof TLiteralString) {
            $compatible_type = self::getCompatibleStringType(
                $statements_analyzer->codebase,
                $existing_var_type,
                $existing_var_atomic_types,
                $assertion_type,
                $is_loose_equality,
                $statements_analyzer->codebase->analysis_php_version_id >= 8_00_00,
            );
            $literal_atomic = $assertion_type;
            $literal_class = TLiteralString::class;
            $general_class = TString::class;
            $is_single_literal = $existing_var_type->isSingleStringLiteral();
        } else {
            $compatible_type = self::getCompatibleNumberType(
                $existing_var_type,
                $existing_var_atomic_types,
                $assertion_type,
                $is_loose_equality,
            );
            $literal_atomic = new TLiteralFloat($assertion_type->value);
            $literal_class = TLiteralFloat::class;
            $general_class = TFloat::class;
            $is_single_literal = $existing_var_type->isSingleFloatLiteral();
        }

        if ($compatible_type !== null) {
            return $compatible_type;
        }

        if ($assertion instanceof IsLooselyEqual) {
            return self::handleLiteralLooseEquality(
                $statements_analyzer,
                $assertion,
                $assertion_type,
                $existing_var_type,
                $existing_var_atomic_types,
                $old_var_type_string,
                $var_id,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        // the literal that is asserted, returned when the type may hold it
        $literal_asserted_type = new Union([$literal_atomic], [
            'from_docblock' => $existing_var_type->from_docblock,
        ]);

        foreach ($existing_var_atomic_types as $existing_var_atomic_type) {
            if ($existing_var_atomic_type instanceof $literal_class) {
                if ($existing_var_atomic_type->value !== $assertion_type->value) {
                    continue;
                }

                // the same literal alone in the union is redundant
                if ($is_single_literal) {
                    if ($var_id && $code_location) {
                        self::triggerIssueForImpossible(
                            $existing_var_type,
                            $old_var_type_string,
                            $var_id,
                            $assertion,
                            true,
                            $negated,
                            $code_location,
                            $suppressed_issues,
                        );
                    }

                    return $existing_var_type;
                }

                return $literal_asserted_type;
            }

            if ($existing_var_atomic_type instanceof $general_class) {
                return $literal_asserted_type;
            }
        }

        // no type can hold the literal
        if ($var_id && $code_location) {
            self::triggerIssueForImpossible(
                $existing_var_type,
                $old_var_type_string,
                $var_id,
                $assertion,
                false,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        return Type::getNever();
    }

    /**
     * What `is_numeric()` tells for the PHP version analysed: a trailing whitespace is allowed as of PHP 8
     *
     * @psalm-pure
     */
    public static function isNumericString(string $value, int $analysis_php_version_id): bool
    {
        return is_numeric($value)
            && ($analysis_php_version_id >= 8_00_00 || rtrim($value, " \t\n\r\v\f") === $value);
    }

    /**
     * `$a == $b` for the PHP version analysed: before PHP 8, a string compared to a number is converted to a number,
     * even when it isn't numeric (`'abc' == 0`, `'5a' == 5`)
     *
     * @psalm-pure
     */
    public static function isLooselyEqualScalar(
        int|float|string $a,
        int|float|string $b,
        int $analysis_php_version_id,
    ): bool {
        if (is_string($a) && is_string($b)) {
            /** @psalm-suppress LooseEqualityComparison compares two numeric strings as == does */
            return $a === $b
                || (self::isNumericString($a, $analysis_php_version_id)
                    && self::isNumericString($b, $analysis_php_version_id)
                    && $a == $b);
        }

        if ($analysis_php_version_id < 8_00_00 && (is_string($a) || is_string($b))) {
            /** @psalm-suppress LooseEqualityComparison compares two numbers as == does */
            return (is_string($a) ? self::convertToNumberBeforePhp8($a) : $a)
                == (is_string($b) ? self::convertToNumberBeforePhp8($b) : $b);
        }

        if (is_float($a) && is_infinite($a) && is_string($b)) {
            /** @psalm-suppress LooseEqualityComparison compares an infinite float and a string as == does */
            return $a == $b || self::canBeAnInfiniteFloatString($b, $a);
        }

        if (is_float($b) && is_infinite($b) && is_string($a)) {
            /** @psalm-suppress LooseEqualityComparison compares an infinite float and a string as == does */
            return $a == $b || self::canBeAnInfiniteFloatString($a, $b);
        }

        /** @psalm-suppress LooseEqualityComparison compares a number and a number or a string as == does */
        return $a == $b;
    }

    /**
     * The number PHP 7 converts a string to when it compares the string to a number: the integer the string starts
     * with if it fits an int and no decimal point or exponent follows it (`'9007199254740993abc'`), otherwise the float
     * it starts with, which is 0 if there is none
     *
     * @psalm-pure
     */
    private static function convertToNumberBeforePhp8(string $value): int|float
    {
        if (preg_match('/^[ \t\n\r\v\f]*([+-]?)0*(\d++)(?!\.|[eE][+-]?\d)/', $value, $matches)) {
            $integer = $matches[1] === '-' && $matches[2] !== '0' ? '-' . $matches[2] : $matches[2];

            // a cast saturates at PHP_INT_MAX and PHP_INT_MIN, but PHP 7 converts an integer out of range to a float
            if ((string) (int) $integer === $integer) {
                return (int) $integer;
            }
        }

        return (float) $value;
    }

    /**
     * Whether the infinite float, of either sign when not given, cast to a string can be the string: as of PHP 8.1,
     * the `precision` setting cuts it (`INF == 'I'` with a precision of 1, `-INF == '-'`)
     *
     * @psalm-pure
     */
    private static function canBeAnInfiniteFloatString(string $value, ?float $infinity = null): bool
    {
        return ($infinity === null || $infinity > 0) && in_array($value, ['I', 'IN', 'INF'], true)
            || ($infinity === null || $infinity < 0) && in_array($value, ['-', '-I', '-IN', '-INF'], true);
    }

    /**
     * Whether no value of the type is loosely equal to the scalar; the bools and null equal to it are kept by the
     * caller. An object is compared to a number as 1 unless its class compares to numbers (`gmp_init(5) == 5`), and
     * to a string by its `__toString()`
     */
    public static function isNeverLooselyEqualToScalar(
        Codebase $codebase,
        Atomic $type,
        TLiteralInt|TLiteralString|TLiteralFloat $scalar,
    ): bool {
        if ($type instanceof TArray
            || $type instanceof TKeyedArray
            || $type instanceof TClassStringMap
            || $type instanceof TBool
            || $type instanceof TNull
            || $type instanceof TNever
        ) {
            return true;
        }

        if ($type instanceof TNamedObject) {
            return $codebase->classlikes->enumExists($type->value)
                || ($scalar instanceof TLiteralString
                    && !SimpleAssertionReconciler::canBeStringableObject($codebase, $type));
        }

        // a resource is compared by its id, an int from 1, to the number a string starts with (`'6abc'`)
        if ($type instanceof TResource || $type instanceof TClosedResource) {
            $number = is_string($scalar->value) ? (float) $scalar->value : $scalar->value;

            return $number < 1 || (float) $number !== floor($number);
        }

        // before PHP 8, a string compared to a number is cast to a number, even when it isn't numeric. As of PHP 8,
        // the number is cast to a string, which isn't numeric only for an infinite float
        if (!$scalar instanceof TLiteralString
            || $codebase->analysis_php_version_id < 8_00_00
            || self::isNumericString($scalar->value, $codebase->analysis_php_version_id)
        ) {
            return false;
        }

        return $type instanceof TInt
            || (($type instanceof TFloat || $type instanceof TNumeric)
                && !self::canBeAnInfiniteFloatString($scalar->value));
    }

    /**
     * `==` juggles ints, floats and strings: a value loosely equal to the literal may be of any type of the union
     * that holds such a value, not only of the literal's
     *
     * @param array<string, Atomic> $existing_var_atomic_types
     * @param string[]     $suppressed_issues
     */
    private static function handleLiteralLooseEquality(
        StatementsAnalyzer $statements_analyzer,
        IsLooselyEqual     $assertion,
        TLiteralInt|TLiteralString|TLiteralFloat $assertion_type,
        Union              $existing_var_type,
        array              $existing_var_atomic_types,
        string             $old_var_type_string,
        ?string            $var_id,
        bool               $negated,
        ?CodeLocation      $code_location,
        array              $suppressed_issues,
    ): Union {
        $single_type = count($existing_var_type->getAtomicTypes()) === 1 ? $existing_var_type->getSingleAtomic() : null;

        if (($single_type instanceof TLiteralInt
                || $single_type instanceof TLiteralFloat
                || $single_type instanceof TLiteralString)
            && $single_type::class === $assertion_type::class
            && $single_type->value === $assertion_type->value
        ) {
            if ($var_id !== null && $code_location) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $var_id,
                    $assertion,
                    true,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            return $existing_var_type;
        }

        $codebase = $statements_analyzer->codebase;
        $loosely_equal_types = [];

        foreach ($existing_var_atomic_types as $key => $atomic_type) {
            if ($atomic_type instanceof TLiteralInt
                || $atomic_type instanceof TLiteralFloat
                || $atomic_type instanceof TLiteralString
            ) {
                if (self::isLooselyEqualScalar(
                    $atomic_type->value,
                    $assertion_type->value,
                    $codebase->analysis_php_version_id,
                )) {
                    $loosely_equal_types[$key] = $atomic_type;
                }
            } elseif ($atomic_type instanceof TString
                && ($assertion_type instanceof TLiteralString
                    ? self::isNumericString($assertion_type->value, $codebase->analysis_php_version_id)
                    : $codebase->analysis_php_version_id >= 8_00_00 && is_finite((float) $assertion_type->value))
            ) {
                // two numeric strings, and as of PHP 8 a number and a string, are equal only when the string is a
                // numeric spelling of the number (`'05'`, `' 5'`, `'5.0'`); `INF == 'INF'` is the exception
                $numeric_string = new TNumericString();

                if (!$atomic_type instanceof TNumericString
                    && AtomicTypeComparator::isContainedBy($codebase, $numeric_string, $atomic_type)
                ) {
                    $loosely_equal_types[$numeric_string->getKey()] = $numeric_string;
                } else {
                    $loosely_equal_types[$key] = $atomic_type;
                }
            } elseif ($atomic_type instanceof TInt
                && $assertion_type instanceof TLiteralString
                && $codebase->analysis_php_version_id < 8_00_00
                && !self::isNumericString($assertion_type->value, $codebase->analysis_php_version_id)
            ) {
                // before PHP 8 a number is compared with the number the string starts with (`0 == 'a'`)
                $number = (float) $assertion_type->value;

                if (floor($number) === $number && $number >= (float) PHP_INT_MIN && $number < (float) PHP_INT_MAX) {
                    $int_type = new TLiteralInt((int) $number);

                    if (AtomicTypeComparator::isContainedBy($codebase, $int_type, $atomic_type)) {
                        $loosely_equal_types[$int_type->getKey()] = $int_type;
                    }
                }
            } elseif (($atomic_type instanceof TInt && $assertion_type instanceof TLiteralInt)
                || ($atomic_type instanceof TFloat && $assertion_type instanceof TLiteralFloat)
                || ($atomic_type instanceof TString && $assertion_type instanceof TLiteralString)
            ) {
                $loosely_equal_types[$assertion_type->getKey()] = $assertion_type;
            } elseif (!self::isNeverLooselyEqualToScalar($codebase, $atomic_type, $assertion_type)) {
                $loosely_equal_types[$key] = $atomic_type;
            }
        }

        if ($loosely_equal_types === []) {
            if ($var_id !== null && $code_location) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $var_id,
                    $assertion,
                    false,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            return Type::getNever();
        }

        if (array_values($loosely_equal_types) === array_values($existing_var_type->getAtomicTypes())) {
            return $existing_var_type;
        }

        return new Union(array_values($loosely_equal_types), ['from_docblock' => $existing_var_type->from_docblock]);
    }

    /**
     * @param array<string, Atomic> $existing_var_atomic_types
     * @psalm-pure
     */
    private static function getCompatibleNumberType(
        Union $existing_var_type,
        array $existing_var_atomic_types,
        TLiteralInt|TLiteralFloat $assertion_type,
        bool $is_loose_equality,
    ): ?Union {
        foreach ($existing_var_atomic_types as $existing_var_atomic_type) {
            if ($existing_var_atomic_type instanceof TMixed
                || $existing_var_atomic_type instanceof TScalar
                || $existing_var_atomic_type instanceof TNumeric
                || ($existing_var_atomic_type instanceof TArrayKey && $assertion_type instanceof TLiteralInt)
            ) {
                if ($is_loose_equality) {
                    return $existing_var_type;
                }

                return new Union([$assertion_type], [
                    'from_docblock' => $existing_var_type->from_docblock,
                ]);
            }
        }

        return null;
    }

    /**
     * @param array<string, Atomic> $existing_var_atomic_types
     */
    private static function getCompatibleStringType(
        Codebase $codebase,
        Union $existing_var_type,
        array $existing_var_atomic_types,
        TLiteralString $assertion_type,
        bool $is_loose_equality,
        bool $is_php8,
    ): ?Union {
        $value = $assertion_type->value;

        foreach ($existing_var_atomic_types as $existing_var_atomic_type) {
            if ($existing_var_atomic_type instanceof TMixed
                || $existing_var_atomic_type instanceof TScalar
                || $existing_var_atomic_type instanceof TArrayKey
                // e.g. '1'
                || ($existing_var_atomic_type instanceof TNumeric
                    && is_numeric($value)
                    && (!$existing_var_atomic_type instanceof TEmptyNumeric || $value === '0'))
                // the name of a function is never numeric, e.g. 'strlen'
                || ($existing_var_atomic_type::class === TCallable::class
                    && $value !== ''
                    && !is_numeric($value)
                    && (($existing_var_atomic_type->params === null && $existing_var_atomic_type->return_type === null)
                        || AtomicTypeComparator::isContainedBy($codebase, $assertion_type, $existing_var_atomic_type)))
            ) {
                // Since PHP 8, an int is only loosely equal to a numeric string (`switch` compares loosely), so an
                // array key loosely equal to a string that isn't numeric is that string
                if ($is_loose_equality
                    && !($is_php8
                        && $existing_var_atomic_type instanceof TArrayKey
                        && !is_numeric($assertion_type->value))
                ) {
                    return $existing_var_type;
                }

                return new Union([$assertion_type], [
                    'from_docblock' => $existing_var_type->from_docblock,
                ]);
            }
        }

        return null;
    }

    /**
     * Whether a value of the type may be the class itself (an object of it, or its name), which `is_subclass_of()`
     * rejects: only its subclasses pass
     *
     * @internal
     * @psalm-capabilities read-props
     */
    public static function mayBeOfTheClassItself(Codebase $codebase, Atomic $type, TNamedObject $class): bool
    {
        if ($type instanceof TTemplateParam) {
            foreach ($type->as->getAtomicTypes() as $as_type) {
                if (self::mayBeOfTheClassItself($codebase, $as_type, $class)) {
                    return true;
                }
            }

            return false;
        }

        $is_name = $type instanceof TClassString || $type instanceof TLiteralClassString;
        if ($type instanceof TClassString) {
            $type = $type->as_type;
        } elseif ($type instanceof TLiteralClassString) {
            $type = new TNamedObject($type->value);
        }

        if (!$type instanceof TNamedObject) {
            return false;
        }

        $target_class_lc = $codebase->classlikes->getUnAliasedNameLc($class->value);
        $matched_class_name = null;

        $class_name = $codebase->classlikes->getUnAliasedName($type->value);
        if (strtolower($class_name) === $target_class_lc) {
            $matched_class_name = $class_name;
        } else {
            foreach ($type->getIntersectionTypes() as $intersection_type) {
                if (!$intersection_type instanceof TNamedObject) {
                    continue;
                }

                $intersection_class_name = $codebase->classlikes->getUnAliasedName($intersection_type->value);
                if (strtolower($intersection_class_name) === $target_class_lc) {
                    $matched_class_name = $intersection_class_name;
                    break;
                }
            }
        }

        if ($matched_class_name === null) {
            return false;
        }

        // no object is of exactly an abstract class or an interface, but their names can be given
        if (!$is_name && $codebase->classlike_storage_provider->has($matched_class_name)) {
            $storage = $codebase->classlike_storage_provider->get($matched_class_name);

            return !$storage->abstract && !$storage->is_interface;
        }

        return true;
    }

    /**
     * The class-string of a template asserted to name a class of $assertion_type
     *
     * @param array<string, array<string, Union>> $template_type_map
     * @return ?TTemplateParamClass null when no class of the bound can be of the asserted class, unless $is_asserted
     */
    private static function narrowClassString(
        Codebase $codebase,
        TTemplateParamClass $class_string,
        TNamedObject $assertion_type,
        array $template_type_map,
        bool $is_asserted,
    ): ?TTemplateParamClass {
        $bound_classes = $class_string->getBoundClasses(
            $template_type_map[$class_string->param_name][$class_string->defining_class] ?? null,
        );
        $narrowed_bounds = [];

        foreach ($bound_classes ?? [$class_string->as_type] as $bound) {
            $checked_methods = $bound !== null ? self::getCheckedMethods($bound) : null;
            $bound = $bound !== null ? self::withoutCheckedMethods($bound) : null;

            if ($bound === null || AtomicTypeComparator::isContainedBy($codebase, $assertion_type, $bound)) {
                $narrowed_bound = $assertion_type;
            } elseif (AtomicTypeComparator::isContainedBy($codebase, $bound, $assertion_type)) {
                $narrowed_bound = $bound;
            } elseif (($bound_classes === null && $is_asserted)
                || self::canBeIntersected($codebase, $bound, $assertion_type)
            ) {
                $narrowed_bound = $bound->addIntersectionType($assertion_type);
            } else {
                continue;
            }

            if ($checked_methods !== null) {
                $narrowed_bound = self::addCheckedMethods($codebase, $narrowed_bound, $checked_methods);

                if (!$narrowed_bound instanceof TNamedObject) {
                    continue;
                }
            }

            $narrowed_bounds[$narrowed_bound->getId()] = $narrowed_bound;
        }

        if ($narrowed_bounds === [] && !$is_asserted) {
            return null;
        }

        $narrowed_bounds = $narrowed_bounds === [] ? [$assertion_type] : array_values($narrowed_bounds);
        $as_type = $narrowed_bounds[0];

        return new TTemplateParamClass(
            $class_string->param_name,
            $as_type->value,
            $as_type,
            $class_string->defining_class,
            is_interface: $class_string->is_interface,
            is_enum: $class_string->is_enum,
            narrowed_bounds: $narrowed_bounds,
        );
    }

    /**
     * What each part of a type of strings is once it names a class of $assertion_type, without the parts that can't
     *
     * @param array<string, array<string, Union>> $template_type_map
     * @return list<Atomic>
     */
    private static function narrowClassStrings(
        Codebase $codebase,
        Union $existing_type,
        TNamedObject $assertion_type,
        Union $asserted_class_string,
        array $template_type_map,
        bool $is_asserted,
    ): array {
        $narrowed_parts = [];

        foreach ($existing_type->getAtomicTypes() as $part) {
            if ($part instanceof TTemplateParamClass) {
                $narrowed_part = self::narrowClassString(
                    $codebase,
                    $part,
                    $assertion_type,
                    $template_type_map,
                    $is_asserted,
                );

                if ($narrowed_part !== null) {
                    $narrowed_parts[] = $narrowed_part;
                }
            } elseif ($part instanceof TClassString && $part->as_type !== null) {
                foreach (self::getAcceptableParts($codebase, $part->as_type, $assertion_type) as $class) {
                    if ($class instanceof TNamedObject) {
                        $narrowed_parts[] = $part->setAs($class->value, $class);
                    }
                }
            } else {
                $any_scalar_type_match_found = false;
                $narrowed_part = self::filterTypeWithAnother(
                    $codebase,
                    new Union([$part]),
                    $asserted_class_string,
                    $any_scalar_type_match_found,
                );
                $narrowed_parts = [...$narrowed_parts, ...array_values($narrowed_part?->getAtomicTypes() ?? [])];
            }
        }

        return $narrowed_parts;
    }

    /**
     * @param array<string, array<string, Union>> $template_type_map
     * @param array<string>           $suppressed_issues
     * @return Atomic|Union the type the variable gets, or what it is reconciled further from
     */
    private static function handleIsA(
        IsAClass $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        array $template_type_map,
        ?CodeLocation $code_location,
        ?string $key,
        array $suppressed_issues,
    ): Atomic|Union {
        $allow_string_comparison = $assertion->allow_string;

        $assertion_type = $assertion->type;

        if ($existing_var_type->hasMixed()) {
            if (!$assertion_type instanceof TNamedObject) {
                return $assertion_type;
            }

            $assertion_type = $assertion_type->setFromMixed(true);
            $types = [$assertion_type];

            if ($allow_string_comparison) {
                $types[] = new TClassString(
                    $assertion_type->value,
                    $assertion_type,
                );
            }

            return new Union($types);
        }

        $existing_has_object = $existing_var_type->hasObjectType();
        $existing_has_string = $existing_var_type->hasString();

        if ($existing_has_object && !$existing_has_string) {
            if ($assertion_type instanceof TTemplateParamClass) {
                return $assertion_type->getTemplateParam();
            }
            return $assertion_type;
        }

        if ($existing_has_string && !$existing_has_object) {
            if (!$allow_string_comparison && $code_location) {
                IssueBuffer::maybeAdd(
                    new TypeDoesNotContainType(
                        'Cannot allow string comparison to object for '
                            . CoalesceAnalyzer::getDisplayName($key, $code_location),
                        $code_location,
                        "no string comparison to $key",
                    ),
                    $suppressed_issues,
                );

                return new TMixed();
            } else {
                if (!$assertion_type instanceof TNamedObject) {
                    return $assertion_type;
                }

                $new_type = Type::getClassString($assertion_type->value);

                // a `class-string<T>` stays one of `T`, restricted to the asserted class; those whose bound can't be of
                // that class are kept only when none can
                if (array_all(
                    $existing_var_type->getAtomicTypes(),
                    static fn(Atomic $part): bool => $part instanceof TTemplateParamClass,
                )) {
                    $narrowed_class_strings = self::narrowClassStrings(
                        $codebase,
                        $existing_var_type,
                        $assertion_type,
                        $new_type,
                        $template_type_map,
                        false,
                    ) ?: self::narrowClassStrings(
                        $codebase,
                        $existing_var_type,
                        $assertion_type,
                        $new_type,
                        $template_type_map,
                        true,
                    );

                    if ($narrowed_class_strings !== []) {
                        return new Union($narrowed_class_strings);
                    }
                }

                $new_type_has_interface_string = self::canBeInterface($codebase, $assertion_type->value);

                $old_type_has_interface_string = false;
                $assertion_accepts_unknown = self::canBeIntersectedWithUnknown($codebase, $assertion_type->value);

                foreach ($existing_var_type->getAtomicTypes() as $existing_type_part) {
                    if ($existing_type_part instanceof TClassString
                        && $existing_type_part->as_type
                        && ($codebase->interfaceExists($existing_type_part->as_type->value)
                            || ($assertion_accepts_unknown
                                && !self::classLikeExists($codebase, $existing_type_part->as_type->value)))
                    ) {
                        $old_type_has_interface_string = true;
                        break;
                    }
                }

                if ((
                        $new_type_has_interface_string
                        && !UnionTypeComparator::isContainedBy(
                            $codebase,
                            $existing_var_type,
                            $new_type,
                        )
                    )
                    || (
                        $old_type_has_interface_string
                        && !UnionTypeComparator::isContainedBy(
                            $codebase,
                            $new_type,
                            $existing_var_type,
                        )
                    )
                ) {
                    $narrowed_class_strings = self::narrowClassStrings(
                        $codebase,
                        $existing_var_type,
                        $assertion_type,
                        $new_type,
                        $template_type_map,
                        false,
                    );

                    if ($narrowed_class_strings !== []) {
                        return new Union($narrowed_class_strings);
                    }
                }
            }

            return $new_type->getSingleAtomic();
        } else {
            return ($allow_string_comparison && !$existing_has_object
                ? self::narrowTemplatesOfStringsToClass(
                    $assertion,
                    $codebase,
                    $existing_var_type,
                    $template_type_map,
                )
                : null) ?? new TMixed();
        }
    }

    /**
     * A `T of string` that names the class A is a `T of class-string<A>`
     *
     * @param array<string, array<string, Union>> $template_type_map
     * @return ?Union null when no part of the type is a template of strings, or when another part may be an object
     */
    private static function narrowTemplatesOfStringsToClass(
        IsAClass $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        array $template_type_map,
    ): ?Union {
        $templates = [];

        foreach ($existing_var_type->getAtomicTypes() as $existing_type_part) {
            if (self::isNeitherObjectNorString($existing_type_part)) {
                continue;
            }

            if (!$existing_type_part instanceof TTemplateParam
                || !array_all(
                    $existing_type_part->as->getAtomicTypes(),
                    static fn(Atomic $part): bool => $part instanceof TString
                        || $part instanceof TTemplateParam
                        || self::isNeitherObjectNorString($part),
                )
            ) {
                return null;
            }

            $bound = self::handleIsA(
                $assertion,
                $codebase,
                $existing_type_part->as,
                $template_type_map,
                null,
                null,
                [],
            );

            if ($bound instanceof Atomic) {
                $bound = $bound instanceof TClassString
                    ? self::filterTypeWithAnother($codebase, $existing_type_part->as, new Union([$bound]))
                    : null;
            }

            if ($bound === null) {
                return null;
            }

            $templates[] = $existing_type_part->replaceAs($bound);
        }

        return $templates === [] ? null : new Union($templates);
    }

    /**
     * @psalm-pure
     */
    private static function isNeitherObjectNorString(Atomic $type): bool
    {
        return $type instanceof TNull
            || $type instanceof TArray
            || $type instanceof TKeyedArray
            || ($type instanceof Scalar
                && !$type instanceof TString
                && !$type instanceof TArrayKey
                && !$type instanceof TScalar);
    }

    /**
     * @param TNamedObject|TTemplateParam|TObjectWithProperties|TCallableObject $type
     * @param TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject $part
     * @return TNamedObject|TTemplateParam|TObjectWithProperties|TCallableObject|null null when no value has both
     *     types of a property of two object shapes
     */
    public static function addIntersectionPart(Codebase $codebase, Atomic $type, Atomic $part): ?Atomic
    {
        if (!$part instanceof TObjectWithProperties) {
            return $type->addIntersectionType($part);
        }

        if ($type instanceof TObjectWithProperties) {
            try {
                return TypeParser::mergeObjectShapes($codebase, $type, $part);
            } catch (TypeParseTreeException) {
                return null;
            }
        }

        $shape = $type->extra_types['object'] ?? null;

        if ($shape instanceof TObjectWithProperties) {
            try {
                $part = TypeParser::mergeObjectShapes($codebase, $shape, $part);
            } catch (TypeParseTreeException) {
                return null;
            }
        }

        return $type->addIntersectionType($part);
    }

    /**
     * The second type refined with each part of the first, an intersection of named objects
     */
    private static function refineWithIntersectionParts(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool &$any_scalar_type_match_found,
    ): ?TNamedObject {
        if (!$type_1_atomic instanceof TNamedObject
            || !$type_1_atomic->extra_types
            || !$type_2_atomic instanceof TNamedObject
        ) {
            return null;
        }

        $type_1_parts = [$type_1_atomic->setIntersectionTypes([])];

        foreach ($type_1_atomic->extra_types as $extra_type) {
            if (!$extra_type instanceof TNamedObject || $extra_type->extra_types) {
                return null;
            }

            $type_1_parts[] = $extra_type;
        }

        foreach ($type_1_parts as $type_1_part) {
            $type_2_atomic = self::filterAtomicWithAnother(
                $type_1_part,
                $type_2_atomic,
                $codebase,
                $any_scalar_type_match_found,
            );

            if (!$type_2_atomic instanceof TNamedObject) {
                return null;
            }
        }

        return $type_2_atomic;
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function isOnlyImplementedByEnums(Codebase $codebase, string $interface_name): bool
    {
        return strtolower($interface_name) === 'unitenum'
            || ($codebase->interfaceExists($interface_name)
                && $codebase->interfaceExtends($interface_name, 'UnitEnum'));
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function classLikeExists(Codebase $codebase, string $class_name): bool
    {
        return $codebase->classOrInterfaceOrEnumExists($class_name)
            || $codebase->classlikes->traitExists($class_name);
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function canBeInterface(Codebase $codebase, string $class_name): bool
    {
        return $codebase->interfaceExists($class_name)
            || !self::classLikeExists($codebase, $class_name);
    }

    /**
     * Unknown names can only intersect with interfaces, non-final classes or other unknown names
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function canBeIntersectedWithUnknown(Codebase $codebase, string $class_name): bool
    {
        if (!self::classLikeExists($codebase, $class_name)) {
            return true;
        }

        if ($codebase->interfaceExists($class_name)) {
            return true;
        }

        return $codebase->classExists($class_name)
            && (!$codebase->classlike_storage_provider->has($class_name)
                || !$codebase->classlike_storage_provider->get($class_name)->final);
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function canAtomicIntersectUnknown(Codebase $codebase, Atomic $atomic_type): bool
    {
        if ($atomic_type instanceof TObject || $atomic_type instanceof TObjectWithProperties) {
            return true;
        }

        if ($atomic_type instanceof TTemplateParam) {
            foreach ($atomic_type->as->getAtomicTypes() as $bound_part) {
                if (self::canAtomicIntersectUnknown($codebase, $bound_part)) {
                    return true;
                }
            }

            return false;
        }

        if (!$atomic_type instanceof TNamedObject) {
            return false;
        }

        if (!self::canBeIntersectedWithUnknown($codebase, $atomic_type->value)) {
            return false;
        }

        foreach ($atomic_type->extra_types as $extra_type) {
            if ($extra_type instanceof TNamedObject
                && !self::canBeIntersectedWithUnknown($codebase, $extra_type->value)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function canUnionIntersectUnknown(Codebase $codebase, Union $union_type): bool
    {
        if (!$union_type->hasObjectType()) {
            return false;
        }

        foreach ($union_type->getAtomicTypes() as $atomic_type) {
            if (self::canAtomicIntersectUnknown($codebase, $atomic_type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function hasOldInterfaceOrIntersectableUnknown(
        Codebase $codebase,
        Union $existing_var_type,
        TNamedObject $new_type_part,
    ): bool {
        if (!$existing_var_type->hasObjectType()) {
            return false;
        }

        $new_type_accepts_unknown = self::canBeIntersectedWithUnknown($codebase, $new_type_part->value);

        foreach ($existing_var_type->getAtomicTypes() as $existing_type_part) {
            if ($existing_type_part instanceof TNamedObject
                && ($codebase->interfaceExists($existing_type_part->value)
                    || ($new_type_accepts_unknown
                        && !self::classLikeExists($codebase, $existing_type_part->value)))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * No object is an instance of two classes that don't extend one another, or of a final class and an interface
     * it doesn't implement
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function canBeIntersected(
        Codebase $codebase,
        TNamedObject $existing_type_part,
        TNamedObject $new_type_part,
    ): bool {
        $existing_names = [$existing_type_part->value];

        foreach ($existing_type_part->extra_types as $extra_type) {
            if ($extra_type instanceof TNamedObject) {
                $existing_names[] = $extra_type->value;
            }
        }

        // the extra types of the new side are checked too: an asserted intersection must not hold an unrelated class
        $new_names = [$new_type_part->value];

        foreach ($new_type_part->extra_types as $extra_type) {
            if ($extra_type instanceof TNamedObject) {
                $new_names[] = $extra_type->value;
            }
        }

        foreach ($existing_names as $existing_name) {
            foreach ($new_names as $new_name) {
                if (!self::canBeIntersectedNames($codebase, $existing_name, $new_name)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether an object type of an interface, or of a class that may not exist, is intersected with the existing parts
     */
    private static function isIntersectedWithObject(
        Codebase $codebase,
        Union $existing_var_type,
        TNamedObject $new_type_part,
    ): bool {
        return ($codebase->interfaceExists($new_type_part->value)
                || (!self::classLikeExists($codebase, $new_type_part->value)
                    && self::canUnionIntersectUnknown($codebase, $existing_var_type))
                || self::hasOldInterfaceOrIntersectableUnknown($codebase, $existing_var_type, $new_type_part))
            && !self::hasShapeToMerge($existing_var_type, $new_type_part)
            && !self::isOnlyUnintersectableObjects($codebase, $existing_var_type, $new_type_part)
            && !UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                new Union([$new_type_part]),
                $existing_var_type,
                false,
            );
    }

    /**
     * Whether every part of the existing type is an object that can't be an instance of the new object type
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function isOnlyUnintersectableObjects(
        Codebase $codebase,
        Union $existing_var_type,
        TNamedObject $new_type_part,
    ): bool {
        foreach ($existing_var_type->getAtomicTypes() as $existing_type_part) {
            if (!$existing_type_part instanceof TNamedObject
                || self::canBeIntersected($codebase, $existing_type_part, $new_type_part)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function canBeIntersectedNames(Codebase $codebase, string $existing_name, string $new_name): bool
    {
        if (!self::classLikeExists($codebase, $existing_name)
            || !self::classLikeExists($codebase, $new_name)
        ) {
            return self::canBeIntersectedWithUnknown($codebase, $existing_name)
                && self::canBeIntersectedWithUnknown($codebase, $new_name);
        }

        if (!$codebase->classOrInterfaceExists($existing_name)
            || !$codebase->classOrInterfaceExists($new_name)
        ) {
            return true;
        }

        $existing_storage = $codebase->classlike_storage_provider->get($existing_name);
        $new_storage = $codebase->classlike_storage_provider->get($new_name);

        $existing_is_class = !$existing_storage->is_interface && !$existing_storage->is_trait;
        $new_is_class = !$new_storage->is_interface && !$new_storage->is_trait;

        // only an enum implements UnitEnum, and an enum extends no class
        if (($existing_is_class
                && !$existing_storage->is_enum
                && self::isOnlyImplementedByEnums($codebase, $new_name))
            || ($new_is_class
                && !$new_storage->is_enum
                && self::isOnlyImplementedByEnums($codebase, $existing_name))
        ) {
            return false;
        }

        if ($existing_is_class && $new_is_class) {
            return $codebase->classExtends($existing_name, $new_name)
                || $codebase->classExtends($new_name, $existing_name)
                || strtolower($existing_name) === strtolower($new_name);
        }

        if ($existing_is_class && $existing_storage->final) {
            return $codebase->classImplements($existing_name, $new_name);
        }

        if ($new_is_class && $new_storage->final) {
            return $codebase->classImplements($new_name, $existing_name);
        }

        return true;
    }
}
