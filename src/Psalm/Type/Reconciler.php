<?php

declare(strict_types=1);

namespace Psalm\Type;

use Closure;
use InvalidArgumentException;
use Psalm\CodeLocation;
use Psalm\CodeLocation\Raw;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ConditionIssueFactory;
use Psalm\Internal\Analyzer\ExtensionRequirementAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\CoalesceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ConditionTypeCollector;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\DocblockTypeContradiction;
use Psalm\Issue\PsalmInternalError;
use Psalm\Issue\RedundantPropertyInitializationCheck;
use Psalm\Issue\TypeDoesNotContainNull;
use Psalm\Issue\TypeDoesNotContainType;
use Psalm\IssueBuffer;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Any;
use Psalm\Storage\Assertion\ArrayKeyDoesNotExist;
use Psalm\Storage\Assertion\ArrayKeyExists;
use Psalm\Storage\Assertion\DoesNotHaveAtLeastCount;
use Psalm\Storage\Assertion\DoesNotHaveExactCount;
use Psalm\Storage\Assertion\Empty_;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\HasArrayKey;
use Psalm\Storage\Assertion\HasAtLeastCount;
use Psalm\Storage\Assertion\HasExactCount;
use Psalm\Storage\Assertion\HasIntOrStringArrayAccess;
use Psalm\Storage\Assertion\HasStringArrayAccess;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsCountable;
use Psalm\Storage\Assertion\IsEqualIsset;
use Psalm\Storage\Assertion\IsGreaterThan;
use Psalm\Storage\Assertion\IsGreaterThanOrEqualTo;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsLessThan;
use Psalm\Storage\Assertion\IsLessThanOrEqualTo;
use Psalm\Storage\Assertion\IsLooselyEqual;
use Psalm\Storage\Assertion\IsNotCountable;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotIsset;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\MatchesPattern;
use Psalm\Storage\Assertion\NestedAssertions;
use Psalm\Storage\Assertion\NonEmpty;
use Psalm\Storage\Assertion\NonEmptyCountable;
use Psalm\Storage\Assertion\NotNestedAssertions;
use Psalm\Storage\Assertion\NotNonEmptyCountable;
use Psalm\Storage\Assertion\PassesCtype;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type;
use Psalm\Type\Atomic\DependentType;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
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
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use ReflectionProperty;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_push;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_numeric;
use function is_string;
use function key;
use function ksort;
use function min;
use function preg_match;
use function preg_quote;
use function reset;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_split;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;

/**
 * @api
 */
class Reconciler
{
    public const RECONCILIATION_OK = 0;
    public const RECONCILIATION_REDUNDANT = 1;
    public const RECONCILIATION_EMPTY = 2;

    /** @var array<string, non-empty-list<string>> */
    private static array $broken_paths = [];

    /**
     * Takes two arrays and consolidates them, removing null values from existing types where applicable.
     * Returns a tuple of [new_types, new_references].
     *
     * @param  array<string, array<array<int, Assertion>>> $new_types
     * @param  array<string, array<array<int, Assertion>>> $active_new_types - types we can complain about
     * @param  array<string, Union> $existing_types
     * @param  array<string, string> $existing_references Maps keys of $existing_types that are references to other
     *                                                    keys of $existing_types that they are references to.
     * @param  array<string, bool>       $changed_var_ids
     * @param  array<string, bool>       $referenced_var_ids
     * @param  array<string, array<string, Union>> $template_type_map
     * @return array{array<string, Union>, array<string, string>}
     * @psalm-suppress ComplexMethod
     */
    public static function reconcileKeyedTypes(
        array $new_types,
        array $active_new_types,
        array $existing_types,
        array $existing_references,
        array &$changed_var_ids,
        array $referenced_var_ids,
        StatementsAnalyzer $statements_analyzer,
        array $template_type_map = [],
        bool $inside_loop = false,
        ?CodeLocation $code_location = null,
        bool $negated = false,
    ): array {
        if ($new_types === []) {
            return [$existing_types, $existing_references];
        }

        if (Perf\Collector::$enabled) {
            Perf\Collector::work('reconciler.reconciliations');
        }

        $reference_graph = [];
        if ($existing_references !== []) {
            // PHP behaves oddly when passing an array containing references: https://bugs.php.net/bug.php?id=20993
            // To work around the issue, if there are any references, we have to recreate the array and fix the
            // references so they're properly scoped and won't affect the caller. Starting with a new array is
            // required for some unclear reason, just cloning elements of the existing array doesn't work properly.
            // The offsets of the variables bound (see below) are references to each other too.
            $old_existing_types = Context::copyVarsInScope($existing_types);
            $existing_types = [];

            $cloned_referenceds = [];
            foreach ($existing_references as $reference => $referenced) {
                if (!isset($cloned_referenceds[$referenced])) {
                    $existing_types[$referenced] = $old_existing_types[$referenced];
                    $cloned_referenceds[$referenced] = true;
                }
                $existing_types[$reference] = &$existing_types[$referenced];
            }
            $existing_types += $old_existing_types;

            // Build a map from reference/referenced variables to other variables with the same reference
            foreach ($existing_references as $reference => $referenced) {
                $reference_graph[$reference][$referenced] = true;
                foreach ($reference_graph[$referenced] ?? [] as $existing_referenced => $_) {
                    $reference_graph[$existing_referenced][$reference] = true;
                    $reference_graph[$reference][$existing_referenced] = true;
                }
                $reference_graph[$referenced][$reference] = true;
            }
        }

        $suppressed_issues = $statements_analyzer->getSuppressedIssues();

        $depended_assertions = self::getAssertionsOnDependedVars(
            $new_types,
            $existing_types,
            $statements_analyzer->codebase,
        );

        foreach ($depended_assertions as [$depended_var_id, $alternatives, $key, $offset]) {
            $new_types[$depended_var_id][] = $alternatives;

            // an issue about the variable is reported where one about its type would be
            if (isset($active_new_types[$key][$offset])) {
                $active_new_types[$depended_var_id][array_key_last($new_types[$depended_var_id])] = $alternatives;
            }

            if (isset($referenced_var_ids[$key])) {
                $referenced_var_ids[$depended_var_id] = true;
            }
        }

        $old_new_types = $new_types;

        $types_before_reconciling = $existing_types;

        $new_types = self::addNestedAssertions(
            $new_types,
            $existing_types,
            $statements_analyzer->codebase->analysis_php_version_id,
        );

        // make sure array keys come after base keys
        ksort($new_types);
        $new_types = self::moveOffsetsAfterTheirIndexVars($new_types);
        $new_types = self::moveNestedAssertionsLast($new_types);

        $codebase = $statements_analyzer->codebase;

        foreach ($new_types as $key => $new_type_parts) {
            // a class constant of a single type is what it is, but the one of `static` depends on the called class.
            // In a trait, the classes that Psalm knows may not be all those using it
            if (str_contains($key, '::')
                && !strpos($key, '$')
                && !str_contains($key, '[')
                && !str_starts_with($key, 'static::')
                && (!isset($existing_types[$key])
                    || $existing_types[$key]->isSingleAtomic()
                    || $statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer)
            ) {
                continue;
            }

            // an undeclared constant has a type to narrow only where `defined()` recorded it
            if (!isset($existing_types[$key]) && ConstFetchAnalyzer::isConstVarId($key)) {
                continue;
            }

            // a property_exists(), a lone isset() or a lone !empty() that holds shows that the object has the property
            // (see ExpressionIdentifier::getFoundPropertyId()); a property_exists() that fails shows nothing
            $is_found_id = str_starts_with($key, '#');

            foreach ($new_type_parts as $new_type_part_parts) {
                $new_type_part_part = reset($new_type_part_parts);

                if (count($new_type_part_parts) === 1
                    && ($is_found_id
                        ? $new_type_part_part instanceof Any && !$new_type_part_part->negated
                        : $new_type_part_part instanceof IsIsset || $new_type_part_part instanceof NonEmpty)
                ) {
                    if ($is_found_id || self::issetFindsProperty($codebase, $key, $existing_types)) {
                        $found_id = $is_found_id ? $key : ExpressionIdentifier::getFoundPropertyId($key);
                        $existing_types[$found_id] = Type::getInt(false, Context::getLatestRemovalStamp());
                        $changed_var_ids[$found_id] = true;
                    }

                    break;
                }
            }

            if ($is_found_id) {
                continue;
            }

            foreach ($new_type_parts as $new_type_part_parts) {
                foreach (ExtensionRequirementAnalyzer::getAssertedExtensions(
                    $codebase,
                    $new_type_part_parts,
                    $statements_analyzer->getFilePath(),
                ) as $extension) {
                    $extension_var_id = Context::getExtensionVarId($extension);
                    $existing_types[$extension_var_id] = Type::getTrue();
                    $changed_var_ids[$extension_var_id] = true;
                }

                // an object that isn't an instance of the class doesn't say whether the extension is loaded: recorded
                // for the catch of an exception thrown there
                foreach ($new_type_part_parts as $new_type_part_part) {
                    if (!$new_type_part_part->isNegation()) {
                        continue;
                    }

                    foreach (ExtensionRequirementAnalyzer::getAssertedExtensions(
                        $codebase,
                        [$new_type_part_part->getNegation()],
                        $statements_analyzer->getFilePath(),
                    ) as $extension) {
                        $existing_types[Context::getExtensionVarId($extension)] ??= Type::getBool();
                    }
                }
            }

            $has_negation = false;
            $has_isset = false;
            $has_inverted_isset = false;
            $has_inverted_key_exists = false;
            $has_truthy_or_falsy_or_empty = false;
            $has_empty = false;
            $has_truthy = false;
            // a negated isset() or array_key_exists() that holds on its own, not as one alternative of a clause
            $is_surely_not_set = false;
            $is_surely_absent = false;
            $is_real = ($old_new_types[$key] ?? null) === $new_type_parts;
            $is_equality = $is_real;
            $asserts_offset_exists = false;

            foreach ($new_type_parts as $new_type_part_parts) {
                foreach ($new_type_part_parts as $new_type_part_part) {
                    if ($new_type_part_part instanceof IsIdentical
                        && $new_type_part_part->comparand !== null
                        && count($new_type_part_parts) === 1
                        && ($contained_id = ExpressionIdentifier::getContainedId(
                            $key,
                            $new_type_part_part->comparand,
                        )) !== null
                    ) {
                        $existing_types[$contained_id] = Type::getInt(false, Context::getLatestRemovalStamp());
                        $changed_var_ids[$contained_id] = true;
                    }

                    $asserts_offset_exists = $asserts_offset_exists
                        || (count($new_type_part_parts) === 1
                            && ($new_type_part_part instanceof IsIsset
                                || $new_type_part_part instanceof ArrayKeyExists));

                    if ($new_type_part_part->isNegation()) {
                        $has_negation = true;
                    }

                    $has_isset = $has_isset
                        || $new_type_part_part instanceof IsIsset
                        || $new_type_part_part instanceof IsEqualIsset
                        || $new_type_part_part instanceof ArrayKeyExists
                        || $new_type_part_part instanceof HasStringArrayAccess;

                    $has_empty = $has_empty || $new_type_part_part instanceof Empty_;

                    $has_truthy = $has_truthy
                        || $new_type_part_part instanceof NonEmpty
                        || $new_type_part_part instanceof Truthy;

                    $has_truthy_or_falsy_or_empty = $has_truthy_or_falsy_or_empty
                        || $new_type_part_part instanceof NonEmpty
                        || $new_type_part_part instanceof Truthy
                        || $new_type_part_part instanceof Empty_
                        || $new_type_part_part instanceof Falsy;

                    $is_equality = $is_equality
                        && $new_type_part_part instanceof IsIdentical;

                    $has_inverted_isset = $has_inverted_isset
                        || $new_type_part_part instanceof IsNotIsset;

                    $has_inverted_key_exists = $has_inverted_key_exists
                        || $new_type_part_part instanceof ArrayKeyDoesNotExist;

                    if (count($new_type_part_parts) === 1) {
                        $is_surely_not_set = $is_surely_not_set || $new_type_part_part instanceof IsNotIsset;
                        $is_surely_absent = $is_surely_absent || $new_type_part_part instanceof ArrayKeyDoesNotExist;
                    }
                }
            }

            $did_type_exist = isset($existing_types[$key]);

            $has_object_array_access = false;
            $object_offset_type = null;
            $has_only_dom_object_offsets = false;

            $offsets_are_set = false;

            $result_type = $existing_types[$key] ?? self::getValueForKey(
                $codebase,
                $key,
                $existing_types,
                $new_types,
                $code_location,
                $has_isset,
                $has_inverted_isset,
                $has_inverted_key_exists,
                $has_empty,
                $inside_loop,
                $has_object_array_access,
                $object_offset_type,
                $has_only_dom_object_offsets,
                $offsets_are_set,
                $types_before_reconciling,
                $statements_analyzer,
            );

            // an offset of what may be an ArrayAccess, on the way to an offset an assertion is about, holds what
            // offsetGet() returns: something that offset can be read from, which the assertion narrows. Of a mixed
            // variable, every offset is a mixed access
            $root_type = $existing_types[explode('[', $key, 2)[0]] ?? null;
            $is_offset_of_object_on_the_way = $result_type === null
                && $has_object_array_access
                && $object_offset_type !== null
                && !self::dependsOnTheOffset($object_offset_type)
                && self::isOnTheWayToAnAssertedOffset($key, $new_types)
                && !self::mayBeMixed($codebase, $root_type);

            if ($is_offset_of_object_on_the_way) {
                // the offset also holds what the arrays the value may be give
                $result_type = self::arraysMayHoldMixed($root_type, substr_count($key, '['))
                    ? Type::getMixed()
                    : $object_offset_type;
            }

            // an offset already in scope (narrowed by an earlier condition) is set where its arrays always have it
            if ($did_type_exist) {
                $offsets_are_set = self::offsetsAreAlwaysSet($codebase, $key, $types_before_reconciling);
            }

            // a sealed shape has no key it doesn't list (the first pass of a loop doesn't have all keys yet)
            $array_without_offset = !$did_type_exist && !$inside_loop && ($has_isset || $has_inverted_key_exists)
                ? self::getSealedShapesWithoutOffset($key, $existing_types)
                : null;
            $array_key_parts = $array_without_offset !== null
                ? array_slice(self::breakUpPathIntoParts($key), 0, -3)
                : [];
            $offset_cannot_exist = false;

            // the remembered result of a function call that this context never made (the call was in the
            // condition of an `if`): nothing is known to refine
            if ($result_type === null && !$did_type_exist && ExpressionIdentifier::isFunctionCallId($key)) {
                continue;
            }

            if ($result_type && $result_type->isUnionEmpty()) {
                throw new InvalidArgumentException('Union::$types cannot be empty after get value for ' . $key);
            }

            // empty() is true for an item the array doesn't have
            if ($has_empty && $result_type?->possibly_missing_offset) {
                $result_type = $result_type->setPossiblyUndefined(true);
            }

            // a variable that is not set reads as null: only isset() and empty() tell it from one set to null
            $undefined_reads_as_null = $result_type
                && $result_type->possibly_undefined
                && !$result_type->possibly_undefined_from_try
                && !$has_isset
                && !$has_inverted_isset
                && !$has_empty
                && str_starts_with($key, '$')
                && strpbrk($key, '[-:') === false;

            if ($undefined_reads_as_null) {
                // the flags only make falsy narrowing keep the truthy types: the null stands for an undefined value
                $result_type = $result_type->setPossiblyUndefined(false, false);

                if (!$result_type->isNullable() && !$result_type->hasMixed()) {
                    $result_type = $result_type->getBuilder()->addType(new TNull())->freeze();
                }
            }

            // a property no fetch put in scope was derived from its receiver, which isset() has just narrowed to not
            // null (`isset($a?->b)` sets `$a`): the property is null where the receiver was
            if ($has_isset
                && !$did_type_exist
                && $result_type
                && !$result_type->isNullable()
                && !$result_type->hasMixed()
                && ($receiver_end = strrpos($key, '->')) !== false
                && strpbrk(substr($key, $receiver_end), '[]') === false
                && ($receiver_type_before = $types_before_reconciling[substr($key, 0, $receiver_end)] ?? null) !== null
                && ($receiver_type_before->isNullable() || $receiver_type_before->hasMixed())
                && self::isOnlyNarrowedToNotNull($new_types[substr($key, 0, $receiver_end)] ?? [])
            ) {
                $result_type = $result_type->getBuilder()->addType(new TNull())->freeze();
            }

            $before_adjustment = $result_type;

            $unset_property_null_check = $result_type?->initialized === false
                && self::startsAsNull($key, $existing_types['$this'] ?? null, $statements_analyzer)
                ? self::getNullCheck($new_type_parts)
                : null;
            $adds_null = $unset_property_null_check !== null && $result_type?->isNullable() === false;

            if ($adds_null) {
                $result_type = $result_type->getBuilder()->addType(new TNull())->freeze();
            }

            // a magic property that is not set is still read through __get() (one that can return null is taken to)
            $not_set_reads_through_magic_getter = $has_inverted_isset
                && $result_type
                && $result_type->ignore_isset
                && !$result_type->isNullable()
                && self::isReadThroughMagicGetter($codebase, $key, $existing_types);

            $failed_reconciliation = self::RECONCILIATION_OK;

            // on the first pass of a loop, `isset()` of a variable or of its offset that nothing has set yet finds
            // what a later iteration assigns (`is_array($a[$k] ?? null)`): the next pass knows its type, and the
            // asserted type would widen it. What was already in scope, a property included, stays unknown.
            $keeps_loop_placeholder = $inside_loop
                && !$did_type_exist
                && str_starts_with($key, '$')
                && !array_intersect(self::breakUpPathIntoParts($key), ['->', '::$']);

            // a variable bound by reference to an item keeps the placeholder of the item when an offset of it is
            // asserted, as the item does (see SimpleAssertionReconciler::reconcileStringArrayAccess())
            $is_bound_to_an_item = $inside_loop && str_contains($existing_references[$key] ?? '', '[');

            foreach (self::orderExclusionOfEmptyStringFirst($new_type_parts) as $offset => $new_type_part_parts) {
                $orred_type = null;
                $may_stay_unset = false;
                $report_location = $code_location
                    && isset($referenced_var_ids[$key])
                    && isset($active_new_types[$key][$offset])
                    && !Context::isSymbolCheckVarId($key)
                    ? $code_location
                    : null;
                // of several alternatives, one that cannot be the value is only a problem when none can
                $record_alternatives = $report_location !== null && count($new_type_part_parts) > 1;
                $recorded_issues = [];
                $any_alternative_possible = false;
                // the alternatives of the clause are ORed: it can't hold only when none of them can
                $all_alternatives_empty = true;
                $any_alternative_failed = false;

                // of several alternatives, the nested assertions each one holds are joined, not applied in turn
                $nested_alternatives = [];
                $has_unnested_alternative = false;

                foreach ($new_type_part_parts as $new_type_part_part) {
                    if ($new_type_part_part instanceof NestedAssertions
                        || $new_type_part_part instanceof NotNestedAssertions
                    ) {
                        $data = $new_type_part_part->assertions;

                        // the polarity is in the assertion (a negated formula holds NotNestedAssertions for the
                        // NestedAssertions of the condition); $negated only words the issues
                        $nested_negated = $new_type_part_part instanceof NotNestedAssertions;

                        if ($nested_negated) {
                            $data = self::negateNestedAssertions($data);
                        }

                        if ($code_location) {
                            // they are checked against the types before the condition, which the other assertions,
                            // reconciled first, may have narrowed from a later operand
                            $ignored_changed_var_ids = $changed_var_ids;

                            self::reconcileKeyedTypes(
                                $data,
                                $data,
                                $types_before_reconciling,
                                $existing_references,
                                $ignored_changed_var_ids,
                                $referenced_var_ids,
                                $statements_analyzer,
                                $template_type_map,
                                $inside_loop,
                                $code_location,
                                $negated,
                            );
                        }

                        [$nested_types, $_] = self::reconcileKeyedTypes(
                            $data,
                            $data,
                            $existing_types,
                            $existing_references,
                            $changed_var_ids,
                            $referenced_var_ids,
                            $statements_analyzer,
                            $template_type_map,
                            $inside_loop,
                            null,
                            $negated,
                        );

                        if (count($new_type_part_parts) === 1) {
                            $existing_types = $nested_types;
                        } else {
                            $nested_alternatives[] = $nested_types;
                        }

                        $new_type_part_part = $nested_negated ? new Falsy() : new Truthy();
                    } else {
                        $has_unnested_alternative = true;
                    }

                    // the isset of an offset that the keyed array has, and that isn't null, is always true (and its
                    // negation never is)
                    if ($offsets_are_set
                        && $report_location
                        && ($new_type_part_part instanceof IsIsset
                            || ($new_type_part_part instanceof IsNotIsset && !$negated))
                        && $result_type
                        && !$is_equality
                        && !$inside_loop
                        && !$result_type->possibly_undefined
                        && !self::mayHoldNull($result_type)
                    ) {
                        self::triggerIssueForImpossible(
                            $result_type,
                            $result_type->getId(),
                            $key,
                            $new_type_part_part,
                            $new_type_part_part instanceof IsIsset,
                            $negated,
                            $report_location,
                            $suppressed_issues,
                        );
                    }

                    $asserts_absent_offset = $array_without_offset !== null
                        && count($new_type_part_parts) === 1
                        && $new_type_part_part instanceof ArrayKeyExists;
                    $offset_cannot_exist = $offset_cannot_exist || $asserts_absent_offset;

                    // what array_key_exists() refers to is the array
                    if ($array_without_offset !== null
                        && $code_location
                        && isset($referenced_var_ids[implode('', $array_key_parts)])
                        && isset($active_new_types[$key][$offset])
                        && count($new_type_part_parts) === 1
                        && ($asserts_absent_offset
                            || ($new_type_part_part instanceof ArrayKeyDoesNotExist && !$negated))
                    ) {
                        self::triggerIssueForAbsentOffset(
                            $array_without_offset,
                            implode('', $array_key_parts),
                            $key,
                            $new_type_part_part instanceof ArrayKeyDoesNotExist,
                            $negated,
                            $code_location,
                            $suppressed_issues,
                        );
                    }

                    if ($record_alternatives) {
                        IssueBuffer::startRecording();
                    }

                    $failed_alternative = self::RECONCILIATION_OK;

                    $result_type_candidate = ($not_set_reads_through_magic_getter
                            && $result_type
                            && $new_type_part_part instanceof IsNotIsset)
                        || ((($keeps_loop_placeholder
                                    && !$new_type_part_part->isNegation()
                                    && $new_type_part_part->getAtomicType() !== null)
                                || ($is_bound_to_an_item && $new_type_part_part instanceof HasStringArrayAccess))
                            && $result_type
                            && $result_type->isSingleAtomic()
                            && ($placeholder = $result_type->getSingleAtomic()) instanceof TMixed
                            && $placeholder->from_loop_isset)
                        ? $result_type
                        : AssertionReconciler::reconcile(
                            $new_type_part_part,
                            $result_type,
                            $key,
                            $statements_analyzer,
                            $inside_loop,
                            $template_type_map,
                            $report_location,
                            $suppressed_issues,
                            $failed_alternative,
                            $negated,
                        );

                    $all_alternatives_empty = $all_alternatives_empty
                        && $failed_alternative === self::RECONCILIATION_EMPTY;
                    $any_alternative_failed = $any_alternative_failed
                        || $failed_alternative !== self::RECONCILIATION_OK;

                    if ($record_alternatives) {
                        $alternative_issues = IssueBuffer::clearRecordingLevel();
                        IssueBuffer::stopRecording();

                        $recorded_issues[] = $alternative_issues;

                        $is_impossible = false;

                        foreach ($alternative_issues as $alternative_issue) {
                            if ($alternative_issue instanceof TypeDoesNotContainType
                                || $alternative_issue instanceof TypeDoesNotContainNull
                                || $alternative_issue instanceof DocblockTypeContradiction
                            ) {
                                $is_impossible = true;
                            }
                        }

                        $any_alternative_possible = $any_alternative_possible || !$is_impossible;
                    }

                    if ($result_type_candidate->isUnionEmpty()) {
                        $result_type_candidate = $result_type_candidate->getBuilder()->addType(new TNever)->freeze();
                    }

                    if ($result_type) {
                        if ($result_type_candidate->isNever()) {
                            $result_type_candidate = $result_type_candidate->setProperties([
                                'kind_from_docblock' => self::isGivenByDocblock($result_type, $new_type_part_part)
                                    || self::isCheckOfDocblockList($result_type, $new_type_part_part),
                            ]);
                        } elseif (!$result_type_candidate->kind_from_docblock
                            && self::narrowsOnlyValue($new_type_part_part)
                            && self::isKindFromDocblock($result_type)
                        ) {
                            $result_type_candidate = $result_type_candidate->setProperties([
                                'kind_from_docblock' => true,
                            ]);
                        }
                    }

                    // one of several alternatives is the property not being set: it has no value there, and the
                    // other alternatives don't make it set
                    if ($new_type_part_part instanceof IsNotIsset
                        && count($new_type_part_parts) > 1
                        && $result_type?->possibly_undefined
                        && $result_type_candidate->isNever()
                        && str_contains($key, '->')
                    ) {
                        $may_stay_unset = true;
                    }

                    $orred_type = Type::combineUnionTypes(
                        $result_type_candidate,
                        $orred_type,
                        $codebase,
                    );
                }

                $clause_reconciliation = $all_alternatives_empty
                    ? self::RECONCILIATION_EMPTY
                    : ($any_alternative_failed ? self::RECONCILIATION_REDUNDANT : self::RECONCILIATION_OK);

                if ($nested_alternatives && !$has_unnested_alternative) {
                    $existing_types = self::joinNestedAlternatives(
                        $nested_alternatives,
                        $existing_types,
                        $key,
                        $codebase,
                    );
                }

                if ($record_alternatives) {
                    // when one alternative can be the value, what the others say about being impossible is dropped
                    $reported_alternatives = $any_alternative_possible
                        ? $recorded_issues
                        : array_slice($recorded_issues, 0, 1);

                    foreach ($reported_alternatives as $alternative_issues) {
                        foreach ($alternative_issues as $alternative_issue) {
                            if ($any_alternative_possible
                                && ($alternative_issue instanceof TypeDoesNotContainType
                                    || $alternative_issue instanceof TypeDoesNotContainNull
                                    || $alternative_issue instanceof DocblockTypeContradiction)
                            ) {
                                continue;
                            }

                            IssueBuffer::bubbleUp($alternative_issue);
                        }
                    }

                    if ($any_alternative_possible) {
                        $clause_reconciliation = self::RECONCILIATION_OK;
                    }
                }

                // the clauses of the key are ANDed: one that can't hold makes the type impossible whatever the others
                // say, and one that is redundant is only overridden by one that can't hold
                if ($clause_reconciliation === self::RECONCILIATION_EMPTY
                    || $failed_reconciliation === self::RECONCILIATION_OK
                ) {
                    $failed_reconciliation = $clause_reconciliation;
                }

                $result_type = $may_stay_unset && $orred_type ? $orred_type->setPossiblyUndefined(true) : $orred_type;
            }

            if (!$result_type) {
                throw new UnexpectedValueException('$result_type should not be null');
            }

            $result_type = self::withCertainObjects($result_type);

            // narrowing a value does not make its false or null (that the config ignores) matter again
            if ($before_adjustment
                && (($before_adjustment->ignore_falsable_issues && !$result_type->ignore_falsable_issues)
                    || ($before_adjustment->ignore_nullable_issues && !$result_type->ignore_nullable_issues))
            ) {
                $result_type = $result_type->setProperties([
                    'ignore_falsable_issues' => $result_type->ignore_falsable_issues
                        || $before_adjustment->ignore_falsable_issues,
                    'ignore_nullable_issues' => $result_type->ignore_nullable_issues
                        || $before_adjustment->ignore_nullable_issues,
                ]);
            }

            // isset() tells where the property is null, unlike the null check of a method before it
            if (($has_isset || $has_inverted_isset)
                && $before_adjustment?->initialized === false
                && $result_type->ignore_nullable_issues
            ) {
                $result_type = $result_type->setProperties(['ignore_nullable_issues' => false]);
            }

            if ($unset_property_null_check !== null) {
                $is_set = $unset_property_null_check->isNegation();
                $result_type = $result_type->setProperties([
                    'initialized' => $is_set,
                    // only the callers of the method know whether the property may still be null after the check
                    'ignore_nullable_issues' => $result_type->ignore_nullable_issues || ($adds_null && !$is_set),
                ]);
            }

            if ($undefined_reads_as_null) {
                // where the value cannot be null the variable is set
                $result_type = $result_type->setPossiblyUndefined(
                    $result_type->isNullable()
                        // a mixed or a template does not tell whether its null was kept
                        || (($result_type->hasMixed() || $result_type->hasTemplate())
                            && self::nullPassesAssertions(
                                $new_type_parts,
                                $key,
                                $statements_analyzer,
                                $inside_loop,
                                $template_type_map,
                                $negated,
                            )),
                    false,
                );
            }

            if (($has_inverted_key_exists || $has_inverted_isset)
                && !(str_ends_with($key, ']')
                    && !$has_empty
                    && !$is_equality
                    && self::adjustDisjointShapes(
                        self::breakUpPathIntoParts($key),
                        $existing_types,
                        $changed_var_ids,
                        $result_type,
                        $is_surely_not_set,
                        $is_surely_absent,
                        true,
                        $codebase,
                        static fn(): bool => true,
                    ))
            ) {
                self::reconcileAbsentArrayValue(
                    $is_surely_absent,
                    $is_surely_not_set,
                    $key,
                    $existing_types,
                    $changed_var_ids,
                    $statements_analyzer,
                    $code_location,
                );
            }

            if (!$did_type_exist && $result_type->isNever()) {
                // the offset of a shape that can never hold a value is not possibly undefined where it is asserted
                // to be set: the branch is not reachable
                if (isset($existing_types[$key])
                    && $existing_types[$key]->isNever()
                    && $existing_types[$key]->possibly_undefined
                    && self::isAssertedSet($key, $old_new_types)
                ) {
                    $existing_types[$key] = $existing_types[$key]->setPossiblyUndefined(false);
                    $changed_var_ids[$key] = true;
                }

                continue;
            }

            // a value narrowed to a type holding no input (a literal a validation asserts) can't carry taints. An int
            // or a bool still carries what a number can: the time it makes the code wait, what it decodes to, ...
            $input_taints = $codebase->getInputTaints();

            // what narrowing left of a type that isn't all the value can be isn't either, but for what the checks tell
            $taints_removed_by_checks = 0;
            $removed_before = null;

            if ($before_adjustment?->isFromTypeVariable() === true || self::checksTypeVariable($new_type_parts)) {
                $taints_removed_by_checks = self::getTaintsRemovedByChecks($new_type_parts, $input_taints);
                $result_type = $result_type->setFromTypeVariable(false);
                $removed_before = $before_adjustment?->getTaintsToRemove($input_taints) ?? 0;

                if ($taints_removed_by_checks === 0
                    || $result_type->isNever()
                    || ($result_type->getTaintsToRemove($input_taints)
                        & ~($taints_removed_by_checks | $removed_before)) !== 0
                ) {
                    $result_type = $result_type->setFromTypeVariable(true);
                }
            }

            if ($graph = $statements_analyzer->data_flow_graph) {
                $parent_nodes = null;

                if ($before_adjustment && $before_adjustment->parent_nodes) {
                    $parent_nodes = $before_adjustment->parent_nodes;
                } elseif (!$did_type_exist && $code_location) {
                    $parent_nodes = $statements_analyzer->getParentNodesForPossiblyUndefinedVariable($key);
                }

                if ($parent_nodes !== null
                    && $parent_nodes !== []
                    && $statements_analyzer->taint_flow_graph
                ) {
                    $taints_to_remove = $result_type->getTaintsToRemove($input_taints) | $taints_removed_by_checks;
                    $input_taints_to_remove = $taints_to_remove & $input_taints;
                    $can_carry_taints = $input_taints_to_remove !== $input_taints;

                    // A type that cannot carry taints keeps its data flow, but gets nodes standing for its
                    // parent nodes, that no taint goes through. One that can't carry some taints the type it is
                    // narrowed from could (e.g. a scalar, nosql) gets nodes those don't go through.
                    $removed_before ??= $before_adjustment?->getTaintsToRemove($input_taints) ?? 0;
                    $narrowed_taints = $can_carry_taints
                        ? ($taints_to_remove
                            | (self::getTaintsRemovedByPatterns($new_type_parts, $before_adjustment, $input_taints)
                                & $input_taints))
                            & ~$removed_before
                        : TaintKind::ALL;
                    // those the value can't carry while it stays whole keep their shadows (see TaintShadows)
                    $whole_narrowed_taints = $can_carry_taints
                        ? self::getTaintsRemovedByPatterns($new_type_parts, $before_adjustment, $input_taints, true)
                            & $input_taints & ~$removed_before & ~$narrowed_taints
                        : 0;

                    if ($narrowed_taints !== 0 || $whole_narrowed_taints !== 0) {
                        $narrowed_parent_nodes = [];

                        foreach ($parent_nodes as $parent_node) {
                            // a node narrowed away while whole has an id of its own: its path keeps the shadows
                            $narrowed_node = $can_carry_taints
                                ? DataFlowNode::getForNarrowingAway(
                                    $parent_node,
                                    $narrowed_taints | TaintShadows::of($whole_narrowed_taints),
                                )
                                : DataFlowNode::getForNarrowingToScalar($parent_node);

                            if ($narrowed_node->id !== $parent_node->id) {
                                $graph->addNode($narrowed_node);
                                $graph->addPath(
                                    $parent_node,
                                    $narrowed_node,
                                    '=',
                                    0,
                                    $narrowed_taints,
                                    $whole_narrowed_taints,
                                );
                            }

                            $narrowed_parent_nodes[$narrowed_node->id] = $narrowed_node;
                        }

                        $parent_nodes = $narrowed_parent_nodes;
                    }

                    if ($before_adjustment
                        && FunctionCallAnalyzer::isOnlyObjects($result_type)
                        && !FunctionCallAnalyzer::isOnlyObjects($before_adjustment)
                    ) {
                        $parent_nodes = $statements_analyzer->taint_flow_graph->narrowParametersToObjects(
                            $graph,
                            $parent_nodes,
                        );
                    }
                }

                if ($parent_nodes !== null) {
                    $result_type = $result_type->setParentNodes($parent_nodes);
                }
            }

            if ($before_adjustment) {
                $kept_properties = [];

                if ($before_adjustment->by_ref) {
                    $kept_properties['by_ref'] = true;
                }

                if ($before_adjustment->from_global_state) {
                    $kept_properties['from_global_state'] = true;
                }

                if ($before_adjustment->possibly_filled_by_include) {
                    $kept_properties['possibly_filled_by_include'] = true;
                }

                // the array has the item where a missing one, which reads as null, would fail the assertions. A
                // literal offset of a generic array may be missing too: the array gets it as an optional key
                if ($before_adjustment->possibly_missing_offset
                    || (self::isLiteralOffset($key) && self::isOffsetOfGenericArray($key, $existing_types))
                ) {
                    $kept_properties['possibly_missing_offset'] = !$asserts_offset_exists
                        && self::missingOffsetPassesAssertions(
                            $new_type_parts,
                            $key,
                            $statements_analyzer,
                            $inside_loop,
                            $template_type_map,
                            $negated,
                        );
                }

                // narrowing doesn't change the value: an object nothing else references stays so, as do one that may
                // not be mutated (`$this` of a mutation-free method) and a closure's own state
                if ($before_adjustment->reference_free) {
                    $kept_properties['reference_free'] = true;
                }

                if (!$before_adjustment->allow_mutations) {
                    $kept_properties['allow_mutations'] = false;
                }

                if ($before_adjustment->closure_state) {
                    $kept_properties['closure_state'] = true;
                }

                // nor what can change it: a readonly property stays unchanged by calls, unless it may be
                // uninitialized (a type narrowed by empty() is built from the old one and would inherit the flag)
                if (!$before_adjustment->has_mutations) {
                    $kept_properties['has_mutations'] = $has_inverted_isset || $has_empty;
                }

                $result_type = $result_type->setProperties($kept_properties);
            }

            if ($asserts_offset_exists && str_ends_with($key, ']')) {
                $result_type = $result_type->setProperties(['offset_asserted_set' => true]);
            }

            $type_changed = !$before_adjustment
                || !$result_type->equals($before_adjustment)
                || $result_type->different
                || $before_adjustment->different
                // isset() decided what the type could not (a magic property), like it removes null from a nullable one
                || $result_type->ignore_isset !== $before_adjustment->ignore_isset
                // the array has the item now
                || $result_type->possibly_missing_offset !== $before_adjustment->possibly_missing_offset
                // a truthy offset the array was not known to have exists
                || ($has_truthy
                    && str_ends_with($key, ']')
                    && (!$did_type_exist || self::isOffsetOfGenericArray($key, $existing_types)));

            $key_parts = self::breakUpPathIntoParts($key);
            $offset_possibly_unset = false;

            if ($type_changed || $failed_reconciliation) {
                $changed_var_ids[$key] = true;

                // what the assertions leave of the item or the property that one type of a union gives
                $narrow_item = $has_inverted_isset || $has_inverted_key_exists
                    ? null
                    : static fn(Union $item_type): ?Union => self::narrowItem(
                        $item_type,
                        $new_type_parts,
                        $key,
                        $statements_analyzer,
                        $inside_loop,
                        $template_type_map,
                        $negated,
                    );

                if (!$has_inverted_isset
                    && !$has_inverted_key_exists
                    && !$has_empty
                ) {
                    self::adjustTObjectWithPropertiesType(
                        $key_parts,
                        $existing_types,
                        $changed_var_ids,
                        $result_type,
                        $codebase,
                        $narrow_item,
                    );
                }

                $array_value_type = $has_inverted_isset
                    ? self::getPossiblyUnsetArrayValue(
                        $key_parts,
                        $existing_types,
                        $result_type,
                        $asserts_offset_exists,
                    )
                    : $result_type;

                $offset_possibly_unset = $has_inverted_isset && $array_value_type?->possibly_undefined;

                // An isset() result may describe only the array part of a union.
                if (str_ends_with($key, ']')
                    && !$has_empty
                    && self::adjustDisjointShapes(
                        $key_parts,
                        $existing_types,
                        $changed_var_ids,
                        $result_type,
                        $is_surely_not_set,
                        $is_surely_absent,
                        $has_inverted_isset || $has_inverted_key_exists,
                        $codebase,
                        static fn(): bool => !$asserts_offset_exists && self::missingOffsetPassesAssertions(
                            $new_type_parts,
                            $key,
                            $statements_analyzer,
                            $inside_loop,
                            $template_type_map,
                            $negated,
                        ),
                        $narrow_item,
                        result_includes_object_offsets: !$has_object_array_access,
                    )
                ) {
                    // each shape took what the offset says of it
                } elseif (str_ends_with($key, ']')
                    && $array_value_type !== null
                    && !$has_inverted_key_exists
                    && !$has_empty
                ) {
                    self::adjustTKeyedArrayType(
                        $key_parts,
                        $existing_types,
                        $changed_var_ids,
                        $array_value_type,
                        // nothing says the offset exists, and reading one the array doesn't have gives null too
                        !$has_isset && !$has_inverted_isset && self::mayHoldNull($array_value_type),
                        $codebase,
                        $narrow_item,
                        result_includes_object_offsets: !$has_object_array_access,
                    );
                } elseif ($key !== '$this'
                    && $is_real
                    // a redundant assertion says nothing new of the parts of the value
                    && ($type_changed || $failed_reconciliation === self::RECONCILIATION_EMPTY)
                ) {
                    foreach ($existing_types as $new_key => $_) {
                        // the cheap checks come first: the calls below copy the whole scope or look up storage
                        if ($new_key === $key
                            || !str_contains($new_key, $key)
                            || (isset($new_types[$new_key]) && !str_contains($new_key, '[' . $key . ']'))
                            || self::narrowingKeepsDescendant(
                                $codebase,
                                $before_adjustment,
                                $result_type,
                                $key,
                                $new_key,
                            )
                        ) {
                            continue;
                        }

                        // the types are only read for an offset whose index is the key: don't copy the scope for others
                        $narrowed_types = str_contains($new_key, '[' . $key . ']')
                            ? [$key => $result_type] + $existing_types
                            : $existing_types;

                        if (!self::dependsOnNarrowedVar($codebase, $new_key, $key, $narrowed_types)) {
                            continue;
                        }

                        $offset_type = self::getOffsetTypeAfterNarrowingIndex(
                            $codebase,
                            $new_key,
                            $key,
                            $narrowed_types,
                        );

                        if ($offset_type !== null) {
                            $existing_types[$new_key] = $offset_type;

                            continue;
                        }

                        // Fix any references to the type before removing it.
                        $references_to_fix = array_keys($reference_graph[$new_key] ?? []);
                        if (count($references_to_fix) > 1) {
                            // Still multiple references, just remove $new_key
                            foreach ($references_to_fix as $reference_to_fix) {
                                unset($reference_graph[$reference_to_fix][$new_key]);
                            }
                            // Set references pointing to $new_key to point
                            // to the first other reference from the same group
                            $new_primary_reference = (string) key($reference_graph[$references_to_fix[0]]);
                            unset($existing_references[$new_primary_reference]);
                            foreach ($existing_references as $existing_reference => $existing_referenced) {
                                if ($existing_referenced === $new_key) {
                                    $existing_references[$existing_reference] = $new_primary_reference;
                                }
                            }
                        } elseif (count($references_to_fix) === 1) {
                            // Since reference target is going to be removed,
                            // pretend the reference is just a normal variable
                            $reference_to_fix = $references_to_fix[0];
                            unset($reference_graph[$reference_to_fix], $existing_references[$reference_to_fix]);
                        }
                        unset(
                            $existing_types[$new_key],
                            $reference_graph[$new_key],
                            $existing_references[$new_key],
                        );
                    }
                }
            } elseif (!$has_negation && !$has_truthy_or_falsy_or_empty && !$has_isset) {
                $changed_var_ids[$key] = true;
            }

            if ($failed_reconciliation === self::RECONCILIATION_EMPTY) {
                $result_type = $result_type->setProperties(['failed_reconciliation' => true]);
            }

            // a variable that was not set before is still possibly undefined where it is asserted not to be set
            if ((!$did_type_exist && $has_inverted_isset && count($key_parts) === 1 && str_starts_with($key, '$'))
                // an offset the array may not have is read from the array, which reports it
                || $offset_possibly_unset
                // an item derived from its array for an assertion on a nested offset may not be in the array either
                || ($is_surely_not_set && $before_adjustment?->possibly_missing_offset === true)
                // an offset the array doesn't have is not set, as after a negated isset()
                || ($is_surely_absent && $result_type->isNever())
            ) {
                $result_type = $result_type->setPossiblyUndefined(true);
            } elseif ($result_type->possibly_undefined
                && !self::missingOffsetPassesAssertions(
                    $new_type_parts,
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                    $negated,
                )
            ) {
                // it is defined: when it is not, it reads as null, which would fail the assertions
                $result_type = $result_type->setPossiblyUndefined(false);
            }

            if (!$has_object_array_access || ($is_offset_of_object_on_the_way && !$result_type->hasMixed())) {
                $existing_types[$key] = $result_type;
            } elseif (!$did_type_exist) {
                // A set property of a DOM item also shows that the offset exists.
                $can_remember_object_offset = true;

                if (self::isOnTheWayToAnAssertedOffset($key, $new_types, true)) {
                    $can_remember_object_offset = $has_only_dom_object_offsets
                        && self::isAssertedSet($key, $old_new_types);
                }

                // a check of the value of an offset isset() leaves untracked narrows what a read of it gives, as it
                // does after the isset() (`isset($a["k"]) && is_string($a["k"])`)
                $value_checks = array_values(array_filter(
                    $new_type_parts,
                    static fn(array $assertions): bool => !array_any(
                        $assertions,
                        static fn(Assertion $assertion): bool => $assertion instanceof IsIsset
                            || $assertion instanceof IsEqualIsset
                            || $assertion instanceof ArrayKeyExists
                            || $assertion instanceof HasStringArrayAccess,
                    ),
                ));

                if ($can_remember_object_offset
                    && $has_isset
                    && $value_checks === []
                    && !$has_inverted_isset
                    && !$has_inverted_key_exists
                    && !$has_empty
                    && $object_offset_type !== null
                    && !$result_type->possibly_undefined
                    && !$result_type->hasMixed()
                    && !self::dependsOnTheOffset($object_offset_type)
                ) {
                    $existing_types[$key] = Type::combineUnionTypes($result_type, $object_offset_type, $codebase);
                } else {
                    unset($existing_types[$key]);

                    if ($value_checks !== [] && count($value_checks) < count($new_type_parts)) {
                        [$existing_types, $existing_references] = self::reconcileKeyedTypes(
                            [$key => $value_checks],
                            [],
                            $existing_types,
                            $existing_references,
                            $changed_var_ids,
                            $referenced_var_ids,
                            $statements_analyzer,
                            $template_type_map,
                            $inside_loop,
                            null,
                            $negated,
                        );
                    }
                }
            }

            if (str_ends_with($key, ']')
                && $statements_analyzer->taint_flow_graph
                && self::isAssertedNotNull($old_new_types[$key] ?? [])
            ) {
                $existing_types = self::narrowKeysOfConstants($statements_analyzer, $key_parts, $existing_types);
            }

            if (!$did_type_exist && isset($existing_types[$key]) && isset($reference_graph[$key_parts[0]])) {
                // If key is new, create references for other variables that reference the root variable.
                $reference_key_parts = $key_parts;
                foreach ($reference_graph[$key_parts[0]] as $reference => $_) {
                    $reference_key_parts[0] = $reference;
                    $reference_key = implode("", $reference_key_parts);
                    $existing_types[$reference_key] = &$existing_types[$key];
                }
            }

            // like a shape of a union that doesn't have the offset, the array is left out
            if ($offset_cannot_exist) {
                $array_key = implode('', $array_key_parts);
                $existing_types[$array_key] = Type::getNever();
                $changed_var_ids[$array_key] = true;

                if (str_ends_with($array_key, ']')) {
                    self::adjustTKeyedArrayType(
                        $array_key_parts,
                        $existing_types,
                        $changed_var_ids,
                        $existing_types[$array_key],
                        false,
                        $codebase,
                    );
                }
            }
        }

        return [$existing_types, $existing_references];
    }

    /**
     * What a comparison narrows of a template is its bound: the template keeps its name and gets the narrowed bound,
     * and is dropped when nothing is left of the bound
     *
     * @param callable(Union): Union $reconcile_bound
     */
    protected static function narrowTemplateBound(
        MutableUnion $existing_var_type,
        TTemplateParam $template,
        callable $reconcile_bound,
    ): void {
        $existing_var_type->removeType($template->getKey());
        $narrowed_bound = $reconcile_bound($template->as);

        if (!$narrowed_bound->isNever()) {
            $existing_var_type->addType($template->replaceAs($narrowed_bound));
        }
    }

    /**
     * Where the checks leave no array, the value whose offset is checked is an object for certain
     *
     * @psalm-pure
     */
    private static function withCertainObjects(Union $type): Union
    {
        $atomic_types = $type->getAtomicTypes();

        if (isset($atomic_types['array'])) {
            return $type;
        }

        foreach ($atomic_types as $type_key => $atomic_type) {
            if ($atomic_type instanceof TNamedObject) {
                $atomic_types[$type_key] = $atomic_type->setFromCheckedOffset(false);
            }
        }

        return $type->setTypes($atomic_types);
    }

    /**
     * `'0' !== $s` leaves `string` as it is, so it is only worth something after `'' !== $s` has made the string
     * non-empty: the assertions of a variable that exclude `''` are applied before the one that excludes `'0'`,
     * whatever order they were written in. The other assertions (`is_string()`) keep their place.
     *
     * @param array<array-key, array<int, Assertion>> $new_type_parts
     * @return array<array-key, array<int, Assertion>>
     * @psalm-pure
     */
    private static function orderExclusionOfEmptyStringFirst(array $new_type_parts): array
    {
        $first_zero_exclusion = null;
        $empty_string_exclusions_after_it = [];

        foreach ($new_type_parts as $offset => $new_type_part_parts) {
            $excluded = self::getExcludedLiteralString($new_type_part_parts);

            if ($excluded === '0') {
                $first_zero_exclusion ??= $offset;
            } elseif ($excluded === '' && $first_zero_exclusion !== null) {
                $empty_string_exclusions_after_it[$offset] = $new_type_part_parts;
            }
        }

        if ($empty_string_exclusions_after_it === []) {
            return $new_type_parts;
        }

        $ordered = [];

        foreach ($new_type_parts as $offset => $new_type_part_parts) {
            if (isset($empty_string_exclusions_after_it[$offset])) {
                continue;
            }

            if ($offset === $first_zero_exclusion) {
                $ordered += $empty_string_exclusions_after_it;
            }

            $ordered[$offset] = $new_type_part_parts;
        }

        return $ordered;
    }

    /**
     * The literal string a lone assertion says the variable is not (`'' !== $s`, `'0' != $s`)
     *
     * @param array<int, Assertion> $assertions
     * @psalm-pure
     */
    private static function getExcludedLiteralString(array $assertions): ?string
    {
        $assertion = $assertions[0] ?? null;

        if (count($assertions) === 1
            && ($assertion instanceof IsNotIdentical || $assertion instanceof IsNotLooselyEqual)
            && $assertion->type instanceof TLiteralString
        ) {
            return $assertion->type->value;
        }

        return null;
    }

    /**
     * The types of the variables the nested assertions of every alternative narrowed: their union, where each
     * alternative narrowed the variable (another one may hold anything)
     *
     * @param non-empty-list<array<string, Union>> $nested_alternatives
     * @param array<string, Union> $existing_types the types before the alternatives
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function joinNestedAlternatives(
        array $nested_alternatives,
        array $existing_types,
        string $key,
        Codebase $codebase,
    ): array {
        foreach ($nested_alternatives[0] as $var_id => $first_type) {
            if ($var_id === $key || $first_type === ($existing_types[$var_id] ?? null)) {
                continue;
            }

            $joined_type = $first_type;

            foreach ($nested_alternatives as $alternative_types) {
                if (!isset($alternative_types[$var_id])
                    || $alternative_types[$var_id] === ($existing_types[$var_id] ?? null)
                ) {
                    continue 2;
                }

                $joined_type = Type::combineUnionTypes($joined_type, $alternative_types[$var_id], $codebase);
            }

            $existing_types[$var_id] = $joined_type;
        }

        return $existing_types;
    }

    /**
     * Whether a clause that holds on its own sets the value of the key or of a fetch nested in it. Read from the
     * assertions before the nested ones are added: those are added for a first assertion that has alternatives too
     *
     * @param array<string, array<array<int, Assertion>>> $new_types
     * @psalm-pure
     */
    private static function isAssertedSet(string $key, array $new_types): bool
    {
        foreach ($new_types as $nk => $type) {
            if ($nk !== $key && !str_starts_with($nk, $key . '[') && !str_starts_with($nk, $key . '->')) {
                continue;
            }

            foreach ($type as $assertions) {
                $assertion = reset($assertions);

                if (count($assertions) === 1
                    && ($assertion instanceof IsIsset
                        || $assertion instanceof ArrayKeyExists
                        || ($nk !== $key && $assertion instanceof NonEmpty))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the value is mixed, or was until an isset() made a builtin interface (ArrayAccess) of it: a mixed value
     * narrowed to a class by another check, such as instanceof, is of that class
     *
     * @psalm-mutation-free
     */
    private static function mayBeMixed(Codebase $codebase, ?Union $type): bool
    {
        return $type === null
            || $type->hasMixed()
            || array_any(
                $type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TNamedObject
                    && $atomic->from_mixed
                    && $codebase->classlike_storage_provider->has($atomic->value)
                    && ($storage = $codebase->classlike_storage_provider->get($atomic->value))->is_interface
                    && !$storage->user_defined,
            );
    }

    /**
     * Whether an array the value may be, or one such an array holds down to the depth of an offset, holds mixed: that
     * offset may then hold anything, not only what offsetGet() returns
     *
     * @psalm-pure
     */
    private static function arraysMayHoldMixed(?Union $type, int $depth): bool
    {
        if ($type === null || $depth === 0) {
            return false;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            $values = match (true) {
                $atomic instanceof TKeyedArray => [...array_values($atomic->properties), ...($atomic->fallback_params
                    ? [$atomic->fallback_params[1]]
                    : [])],
                $atomic instanceof TArray => [$atomic->type_params[1]],
                default => [],
            };

            foreach ($values as $value) {
                if ($value->hasMixed() || self::arraysMayHoldMixed($value, $depth - 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a template of offsetGet() itself is in the type, which takes its type from the offset of each read
     *
     * @psalm-pure
     */
    private static function dependsOnTheOffset(Union $offset_type): bool
    {
        return array_any(
            $offset_type->getTemplateTypes(),
            static fn(TTemplateParam $template): bool => str_ends_with($template->defining_class, '::offsetget'),
        );
    }

    /**
     * Whether an assertion is about an offset of what the key holds, or with $or_property, about a property of it
     *
     * @param array<string, mixed> $new_types
     * @psalm-pure
     */
    private static function isOnTheWayToAnAssertedOffset(
        string $key,
        array $new_types,
        bool $or_property = false,
    ): bool {
        foreach ($new_types as $new_key => $_) {
            if (str_starts_with($new_key, $key . '[')
                || ($or_property
                    && (str_starts_with($new_key, $key . '->') || str_starts_with($new_key, $key . '::$')))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array<int, Assertion>> $assertions
     * @psalm-pure
     */
    private static function isAssertedNotNull(array $assertions): bool
    {
        return array_any(
            $assertions,
            static fn(array $alternatives): bool => array_all(
                $alternatives,
                static fn(Assertion $assertion): bool => $assertion instanceof IsIsset
                    || $assertion instanceof ArrayKeyExists
                    || $assertion instanceof Truthy
                    || $assertion instanceof NonEmpty,
            ),
        );
    }

    /**
     * Where `isset(A::MAP[$k])` holds, `$k` is one of the keys of the constant: the code wrote them, no taint is
     * left in it
     *
     * @param non-empty-list<string> $key_parts
     * @param array<string, Union> $existing_types
     * @return array<string, Union>
     */
    private static function narrowKeysOfConstants(
        StatementsAnalyzer $statements_analyzer,
        array $key_parts,
        array $existing_types,
    ): array {
        $graph = $statements_analyzer->data_flow_graph;

        foreach ($key_parts as $i => $key_part) {
            $index = $key_parts[$i + 1] ?? '';
            $array_key = implode('', array_slice($key_parts, 0, $i));

            if ($graph === null
                || $key_part !== '['
                || preg_match('/^\$\w+$/D', $index) !== 1
                || !isset($existing_types[$index])
                || !str_contains($array_key, '::')
                || str_contains($array_key, '$')
            ) {
                continue;
            }

            $array_type = $existing_types[$array_key]
                ?? self::getClassConstantTypeOfKey($statements_analyzer->codebase, $array_key, $statements_analyzer);

            if ($array_type === null
                || $array_type->isFromTypeVariable()
                || !array_all(
                    $array_type->getAtomicTypes(),
                    static fn(Atomic $atomic): bool => $atomic instanceof TNull
                        || ($atomic instanceof TKeyedArray && $atomic->fallback_params === null),
                )
            ) {
                continue;
            }

            $narrowed_nodes = [];

            foreach ($existing_types[$index]->parent_nodes as $node) {
                $narrowed_node = DataFlowNode::getForNarrowingToScalar($node);

                if ($narrowed_node->id !== $node->id) {
                    $graph->addNode($narrowed_node);
                    $graph->addPath($node, $narrowed_node, '=', 0, TaintKind::ALL);
                }

                $narrowed_nodes[$narrowed_node->id] = $narrowed_node;
            }

            $existing_types[$index] = $existing_types[$index]->setParentNodes($narrowed_nodes);
        }

        return $existing_types;
    }

    /**
     * With `$type = gettype($a)`, `$type === 'string'` also says that `$a` is a string
     *
     * @param array<string, array<array<int, Assertion>>> $new_types
     * @param array<string, Union> $existing_types
     * @return list<array{string, non-empty-list<Assertion>, string, array-key}> the id of `$a`, an assertion on it,
     *         and the id and the offset of the one on `$type` it comes from
     */
    private static function getAssertionsOnDependedVars(
        array $new_types,
        array $existing_types,
        Codebase $codebase,
    ): array {
        $depended_assertions = [];

        foreach ($new_types as $key => $new_type_parts) {
            $type = isset($existing_types[$key]) && $existing_types[$key]->isSingleAtomic()
                ? $existing_types[$key]->getSingleAtomic()
                : null;

            if (!$type instanceof DependentType || !isset($existing_types[$type->getVarId()])) {
                continue;
            }

            foreach ($new_type_parts as $offset => $new_type_part_parts) {
                $alternatives = [];

                foreach ($new_type_part_parts as $assertion) {
                    $alternatives[] = AssertionFinder::getAssertionOnDependedVar($type, $assertion, $codebase);
                }

                if ($alternatives !== [] && !in_array(null, $alternatives, true)) {
                    $depended_assertions[] = [$type->getVarId(), $alternatives, $key, $offset];
                }
            }
        }

        return $depended_assertions;
    }

    /**
     * This generates a list of extra assertions for an assertion on a nested key.
     *
     * For example  ['$a[0]->foo->bar' => 'isset']
     *
     * generates the assertions
     *
     * [
     * '$a' => '=int-or-string-array-access',
     * '$a[0]' => '=isset',
     * '$a[0]->foo' => '=isset',
     * '$a[0]->foo->bar' => 'isset' // original assertion
     * ]
     *
     * @param array<string, array<array<int, Assertion>>> $new_types
     * @param array<string, Union> $existing_types
     * @return array<string, array<array<int, Assertion>>>
     * @psalm-external-mutation-free
     */
    private static function addNestedAssertions(
        array $new_types,
        array $existing_types,
        int $analysis_php_version_id,
    ): array {
        foreach ($new_types as $nk => $type) {
            if (!str_contains($nk, '[')) {
                continue;
            }

            $key_exists = false;

            foreach ($type as $assertions) {
                if (count($assertions) === 1 && reset($assertions) instanceof ArrayKeyExists) {
                    $key_exists = true;
                    break;
                }
            }

            $key_parts = self::breakUpPathIntoParts($nk);
            $key_part_count = count($key_parts);

            if (!$key_exists || $key_part_count < 4 || $key_parts[$key_part_count - 3] !== '[') {
                continue;
            }

            $array_key = implode('', array_slice($key_parts, 0, -3));

            // array_key_exists() is only true for a non-empty array, or before PHP 8 an object too. The non-empty
            // assertion makes the loop below add the isset ones on the keys the array is nested in
            $array_type = self::getPathType($array_key, $existing_types);

            // the offset of an object is left to it, and a value that can't be a non-empty array is left as it is where
            // the condition can't be true
            if ($array_type === null || self::cannotBeNonEmptyArray($array_type)) {
                continue;
            }

            // an item that isset() or array_key_exists() found on the first pass of a loop is what a later iteration
            // assigns, as for isset() of its offset: the next pass knows its type, and an asserted array would widen it
            if (str_contains($array_key, '[')
                && !array_intersect(array_slice($key_parts, 0, -3), ['->', '::$'])
                && $array_type->isSingleAtomic()
                && ($placeholder = $array_type->getSingleAtomic()) instanceof TMixed
                && $placeholder->from_loop_isset
            ) {
                continue;
            }

            // reconciling an array that is already non-empty would forget what is known of its offsets
            $array_assertions = $array_type->isAlwaysTruthy() ? [] : [[new NonEmpty()]];

            // asserting a type would replace the arrays a value already is, or widen one that can't be (never)
            if ($array_type->hasMixed()) {
                $array_assertions[] = $analysis_php_version_id >= 8_00_00
                    ? [new IsType(new TArray([Type::getArrayKey(), Type::getMixed()]))]
                    : [
                        new IsType(new TArray([Type::getArrayKey(), Type::getMixed()])),
                        new IsType((new TNamedObject('ArrayAccess'))->setFromCheckedOffset(true)),
                    ];
            } else {
                foreach ($array_type->getAtomicTypes() as $atomic_type) {
                    if ($atomic_type instanceof TArray
                        || $atomic_type instanceof TKeyedArray
                        || $atomic_type instanceof TNull
                        || $atomic_type instanceof TFalse
                        || $atomic_type instanceof TTemplateParam
                        || ($analysis_php_version_id < 8_00_00 && $atomic_type->isObjectType())
                    ) {
                        continue;
                    }

                    $array_assertions[] = $analysis_php_version_id >= 8_00_00
                        ? [new IsType(new TArray([Type::getArrayKey(), Type::getMixed()]))]
                        : [new IsType(new TArray([Type::getArrayKey(), Type::getMixed()])), new IsType(new TObject())];
                    break;
                }
            }

            // after the array's own assertions: the offsets of the active ones stay where they are
            if ($array_assertions !== []) {
                $new_types[$array_key] = array_merge($new_types[$array_key] ?? [], $array_assertions);
            }
        }

        foreach ($new_types as $nk => $type) {
            if (str_contains($nk, '[') || str_contains($nk, '->')) {
                $type = array_values($type);
                if (!isset($type[0][0])) {
                    continue;
                }

                // the offset is set where every alternative of a clause says so
                $is_set = false;

                foreach ($type as $assertions) {
                    $is_set = true;

                    foreach ($assertions as $assertion) {
                        if (!$assertion instanceof IsEqualIsset
                            && !$assertion instanceof IsIsset
                            && !$assertion instanceof NonEmpty
                            && !($assertion instanceof IsIdentical
                                && self::isCharacterOfAString($nk, $assertion->type, $existing_types))
                        ) {
                            $is_set = false;
                            break;
                        }
                    }

                    if ($is_set) {
                        break;
                    }
                }

                if ($is_set) {
                    $key_parts = self::breakUpPathIntoParts($nk);

                    $base_key = array_shift($key_parts);

                    if (!str_starts_with($base_key, '$') && count($key_parts) > 2 && $key_parts[0] === '::$') {
                        $base_key .= array_shift($key_parts);
                        $base_key .= array_shift($key_parts);
                    }

                    if (!isset($existing_types[$base_key])
                        || $existing_types[$base_key]->isNullable()
                        || $existing_types[$base_key]->possibly_undefined
                        || $existing_types[$base_key]->possibly_undefined_from_try
                    ) {
                        $new_types[$base_key][] = [new IsEqualIsset()];
                    }

                    while ($key_parts) {
                        $divider = array_shift($key_parts);

                        if ($divider === '[') {
                            $array_key = (string) array_shift($key_parts);
                            array_shift($key_parts);

                            if (str_starts_with($array_key, '\'') || str_starts_with($array_key, '"')) {
                                $possibly_property_key = ExpressionIdentifier::unquoteOffset($array_key);
                                $string_to_int = ArrayAnalyzer::getLiteralArrayKeyInt($possibly_property_key);
                                $array_key = $string_to_int === false ? $array_key : $string_to_int;
                            }

                            $new_base_key = $base_key . '[' . $array_key . ']';

                            if (is_string($array_key) && str_starts_with($array_key, '\'')) {
                                $new_types[$base_key][] = [new HasStringArrayAccess()];
                            } else {
                                $new_types[$base_key][] = [new HasIntOrStringArrayAccess()];
                            }

                            $base_key = $new_base_key;

                            continue;
                        }

                        if ($divider === '->') {
                            $property_name = array_shift($key_parts);
                            $new_base_key = $base_key . '->' . $property_name;

                            $new_types[$base_key] ??= [[new IsEqualIsset()]];

                            $base_key = $new_base_key;
                        } else {
                            break;
                        }

                        if ($key_parts === []) {
                            break;
                        }

                        $new_types[$base_key][] = [new IsNotLooselyEqual(new TBool())];
                        $new_types[$base_key][] = [new IsNotLooselyEqual(new TInt())];
                        $new_types[$base_key][] = [new IsEqualIsset()];
                    }
                }

                if ($type[0][0] instanceof ArrayKeyExists) {
                    $key_parts = self::breakUpPathIntoParts($nk);

                    if (count($key_parts) === 4
                        && $key_parts[1] === '['
                        && str_ends_with($key_parts[2], '::class')
                        && $key_parts[2] !== 'static::class'
                        && $key_parts[2] !== 'parent::class'
                        && str_starts_with($key_parts[0], '$')
                    ) {
                        $new_types[$key_parts[0]][] = [new HasArrayKey($key_parts[2])];
                    }
                }
            }
        }

        return $new_types;
    }

    /**
     * Whether an offset of a string is asserted to be a character, which it is only where the string has it
     *
     * @param array<string, Union> $existing_types
     * @psalm-capabilities read-props|write-this-props
     */
    private static function isCharacterOfAString(string $offset_id, Atomic $type, array $existing_types): bool
    {
        if (!$type instanceof TLiteralString || $type->value === '') {
            return false;
        }

        $key_parts = self::breakUpPathIntoParts($offset_id);

        return count($key_parts) === 4
            && $key_parts[1] === '['
            && isset($existing_types[$key_parts[0]])
            && $existing_types[$key_parts[0]]->isString();
    }

    /**
     * An offset asserted along with its index variable is read under the narrowed index
     *
     * @param array<string, array<array<int, Assertion>>> $new_types
     * @return array<string, array<array<int, Assertion>>>
     * @psalm-pure
     */
    private static function moveOffsetsAfterTheirIndexVars(array $new_types): array
    {
        $offsets = self::getOffsetsIndexedBy($new_types, $new_types);

        return $offsets === [] ? $new_types : array_diff_key($new_types, $offsets) + $offsets;
    }

    /**
     * @param array<string, array<array<int, Assertion>>> $new_types
     * @param array<string, array<array<int, Assertion>>> $index_vars
     * @return array<string, array<array<int, Assertion>>> the assertions on an offset whose index is one of the keys of
     *                                                     $index_vars
     * @psalm-pure
     */
    private static function getOffsetsIndexedBy(array $new_types, array $index_vars): array
    {
        $offsets = [];

        foreach ($new_types as $key => $type) {
            if (!str_contains($key, '[$')) {
                continue;
            }

            foreach ($index_vars as $index_var => $_) {
                if (str_contains($key, '[' . $index_var . ']')) {
                    $offsets[$key] = $type;
                    break;
                }
            }
        }

        return $offsets;
    }

    /**
     * The nested assertions of a variable assigned in the condition (`($p = $t['k']) && ...`) narrow other variables,
     * so they come last: a direct assertion on those variables is checked against their type before the condition. An
     * offset whose index is such a variable still comes after it.
     *
     * @param array<string, array<array<int, Assertion>>> $new_types
     * @return array<string, array<array<int, Assertion>>>
     * @psalm-pure
     */
    private static function moveNestedAssertionsLast(array $new_types): array
    {
        $nested = [];

        foreach ($new_types as $key => $type) {
            foreach ($type as $orred_parts) {
                foreach ($orred_parts as $part) {
                    if ($part instanceof NestedAssertions || $part instanceof NotNestedAssertions) {
                        $nested[$key] = $type;
                        unset($new_types[$key]);
                        continue 3;
                    }
                }
            }
        }

        if ($nested === []) {
            return $new_types;
        }

        $offsets = self::getOffsetsIndexedBy($new_types, $nested);

        return array_diff_key($new_types, $offsets) + $nested + $offsets;
    }

    /**
     * Whether what is known about $var_id may be stale after $narrowed_var_id has been narrowed. It is not when
     * $narrowed_var_id is only an index of $var_id into an array whose value type is the same for every key and whose
     * keys include the narrowed index.
     *
     * @internal
     * @param array<string, Union> $types
     */
    public static function dependsOnNarrowedVar(
        Codebase $codebase,
        string $var_id,
        string $narrowed_var_id,
        array $types,
    ): bool {
        if (!str_contains($var_id, $narrowed_var_id)) {
            return false;
        }

        $index = '[' . $narrowed_var_id . ']';

        $other_uses = str_replace($index, '[]', $var_id);

        if (preg_match(
            '/' . ExpressionIdentifier::ID_START_PATTERN . preg_quote($narrowed_var_id, '/') . '[\[\]\-]/',
            $other_uses,
        ) === 1) {
            return true;
        }

        $position = strpos($var_id, $index);

        while ($position !== false) {
            $array_type = $types[substr($var_id, 0, $position)] ?? null;

            if ($array_type === null
                || !self::hasSameValueTypeForEveryKey($array_type)
                || !self::hasKeyType($codebase, $array_type, $types[$narrowed_var_id] ?? null)
            ) {
                return true;
            }

            $position = strpos($var_id, $index, $position + 1);
        }

        return false;
    }

    /**
     * What is known about the offset $var_id once its index $narrowed_var_id has been narrowed to keys of a shape:
     * what was known before still holds for the narrowed index, within what the shape holds at those keys. Null when
     * that can't be told.
     *
     * @param array<string, Union> $types
     */
    private static function getOffsetTypeAfterNarrowingIndex(
        Codebase $codebase,
        string $var_id,
        string $narrowed_var_id,
        array $types,
    ): ?Union {
        $index = '[' . $narrowed_var_id . ']';

        if (!str_ends_with($var_id, $index)) {
            return null;
        }

        $array_var_id = substr($var_id, 0, -strlen($index));
        $known_type = $types[$var_id] ?? null;
        $array_type = $types[$array_var_id] ?? null;
        $index_type = $types[$narrowed_var_id] ?? null;

        if (str_contains($array_var_id, $narrowed_var_id)
            || $known_type === null
            || $array_type === null
            || $index_type === null
            || $known_type->possibly_undefined
        ) {
            return null;
        }

        $value_types = [];

        foreach ($array_type->getAtomicTypes() as $array_atomic_type) {
            if (!$array_atomic_type instanceof TKeyedArray) {
                return null;
            }

            foreach ($index_type->getAtomicTypes() as $index_atomic_type) {
                if (!$index_atomic_type instanceof TLiteralString && !$index_atomic_type instanceof TLiteralInt) {
                    return null;
                }

                $value_type = $array_atomic_type->properties[$index_atomic_type->value] ?? null;

                // an optional key is there if the array was asserted to have the item under the index: the type of
                // the array says nothing of which key that was (`array_key_exists($k, $a)` for a union of keys)
                if ($value_type === null || ($value_type->possibly_undefined && !$known_type->offset_asserted_set)) {
                    return null;
                }

                $value_types[] = $value_type->setPossiblyUndefined(false);
            }
        }

        return Type::intersectUnionTypes($known_type, Type::combineUnionTypeArray($value_types, $codebase), $codebase)
            ?->setProperties(['offset_asserted_set' => $known_type->offset_asserted_set]);
    }

    /**
     * Updates $var_id, which depends on $narrowed_var_id, after the narrowing of a branch condition: it keeps what is
     * known of an offset whose index was narrowed (see getOffsetTypeAfterNarrowingIndex()), and is forgotten otherwise
     *
     * @internal
     */
    public static function updateDependentVarOfBranch(
        Codebase $codebase,
        Context $branch_context,
        string $var_id,
        string $narrowed_var_id,
    ): void {
        $offset_type = self::getOffsetTypeAfterNarrowingIndex(
            $codebase,
            $var_id,
            $narrowed_var_id,
            $branch_context->vars_in_scope,
        );

        if ($offset_type !== null) {
            $branch_context->vars_in_scope[$var_id] = $offset_type;
        } else {
            $branch_context->removePossibleReference($var_id);
        }
    }

    /**
     * Whether the keys of the array include the narrowed index, which a fetch reports otherwise. The index is cast as
     * PHP casts a key: '1' is 1. An index still mixed is no more invalid than before it was narrowed.
     */
    private static function hasKeyType(Codebase $codebase, Union $array_type, ?Union $index_type): bool
    {
        if ($index_type === null) {
            return false;
        }

        if ($index_type->hasMixed()) {
            return true;
        }

        $key_type = ArrayFetchAnalyzer::replaceOffsetTypeWithInts($index_type);

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TMixed) {
                continue;
            }

            $array_key_type = match (true) {
                $atomic_type instanceof TArray => $atomic_type->type_params[0],
                $atomic_type instanceof TKeyedArray => $atomic_type->getGenericKeyType(),
                default => null,
            };

            if ($array_key_type === null
                || !UnionTypeComparator::isContainedBy($codebase, $key_type, $array_key_type)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-pure
     */
    private static function hasSameValueTypeForEveryKey(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray || $atomic_type instanceof TMixed) {
                continue;
            }

            if (!$atomic_type instanceof TKeyedArray) {
                return false;
            }

            $value_types = $atomic_type->properties;

            if ($atomic_type->fallback_params !== null) {
                $value_types[] = $atomic_type->fallback_params[1];
            }

            $value_type_id = null;

            foreach ($value_types as $value_type) {
                $id = $value_type->getId();

                if ($value_type_id !== null && $id !== $value_type_id) {
                    return false;
                }

                $value_type_id = $id;
            }
        }

        return true;
    }

    /**
     * The type of a variable or of an offset of one that the known types give: mixed where nothing is known of it,
     * null for an offset of something other than an array (an ArrayAccess), whose value isn't known either
     *
     * @internal
     * @param array<string, Union> $existing_types
     * @psalm-external-mutation-free
     */
    public static function getPathType(string $path, array $existing_types): ?Union
    {
        if (isset($existing_types[$path])) {
            return $existing_types[$path];
        }

        $key_parts = self::breakUpPathIntoParts($path);
        $key_part_count = count($key_parts);

        if ($key_part_count < 4 || $key_parts[$key_part_count - 3] !== '[') {
            return Type::getMixed();
        }

        $parent_type = self::getPathType(implode('', array_slice($key_parts, 0, -3)), $existing_types);

        if ($parent_type === null) {
            return null;
        }

        $offset = ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($key_parts[$key_part_count - 2]);

        $value_types = [];
        $atomic_types = $parent_type->getAtomicTypes();

        while ($atomic_types) {
            $atomic_type = array_shift($atomic_types);

            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...array_values($atomic_type->as->getAtomicTypes())];
            } elseif ($atomic_type instanceof TMixed) {
                $value_types[] = Type::getMixed();
            } elseif ($atomic_type instanceof TArray) {
                $value_types[] = $atomic_type->type_params[1];
            } elseif ($atomic_type instanceof TKeyedArray) {
                if ($offset !== null && isset($atomic_type->properties[$offset])) {
                    $value_types[] = $atomic_type->properties[$offset];
                } elseif ($offset === null) {
                    array_push($value_types, ...array_values($atomic_type->properties));
                }

                if ($atomic_type->fallback_params !== null) {
                    $value_types[] = $atomic_type->fallback_params[1];
                }
            } elseif (!$atomic_type instanceof TNull && !$atomic_type instanceof TFalse) {
                return null;
            }
        }

        return $value_types !== [] ? Type::combineUnionTypeArray($value_types, null) : Type::getNever();
    }

    /**
     * @psalm-pure
     */
    private static function cannotBeNonEmptyArray(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNull
                && !$atomic_type instanceof TFalse
                && !$atomic_type instanceof TNever
                && (!$atomic_type instanceof TArray || !$atomic_type->type_params[1]->isNever())
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether what is known of `$descendant_id`, an offset or a property of `$var_id`, still holds after `$var_id` was
     * narrowed from `$before` to `$after`
     *
     * @internal
     */
    public static function narrowingKeepsDescendant(
        Codebase $codebase,
        ?Union $before,
        ?Union $after,
        string $var_id,
        string $descendant_id,
    ): bool {
        return self::narrowingKeepsOffsetOfMixed($before, $after, $var_id, $descendant_id)
            || self::narrowingKeepsProperty($codebase, $before, $after, $var_id, $descendant_id);
    }

    /**
     * Whether what is known of an offset of a mixed value still holds after the value was narrowed to something it can
     * be fetched from (`isset($a['k'])`): the value is the same, and says no more of the offset than mixed did
     *
     * @psalm-external-mutation-free
     */
    private static function narrowingKeepsOffsetOfMixed(
        ?Union $before,
        ?Union $after,
        string $var_id,
        string $offset_var_id,
    ): bool {
        if ($before === null
            || $after === null
            || !$before->hasMixed()
            || !str_starts_with($offset_var_id, $var_id . '[')
        ) {
            return false;
        }

        // narrowed by another offset of it (`$a['k'] > 0`), the value may still be anything
        if ($after->hasMixed() && !$after->isMixed()) {
            return true;
        }

        if (!$before->isMixed()) {
            return false;
        }

        foreach ($after->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TArray
                && !$atomic_type instanceof TKeyedArray
                && !$atomic_type instanceof TNamedObject
            ) {
                return false;
            }
        }

        // null: an offset of an ArrayAccess, whose value isn't known either
        $offset_type = self::getPathType($offset_var_id, [$var_id => $after]);

        return $offset_type === null || $offset_type->isMixed();
    }

    /**
     * Whether what is known of `$property_var_id` still holds after its object was narrowed: the object is the same,
     * unless it was narrowed to a class that redeclares the property
     */
    public static function narrowingKeepsProperty(
        Codebase $codebase,
        ?Union $before,
        ?Union $after,
        string $object_id,
        string $property_var_id,
    ): bool {
        if ($before === null
            || $after === null
            || !str_starts_with($property_var_id, $object_id . '->')
            || !preg_match('/\G(\w+)(?=$|->|\[)/', $property_var_id, $match, 0, strlen($object_id) + 2)
        ) {
            return false;
        }

        // narrowed to one of several classes, the object may be of another class than the one the property was read on
        $every_member_contains_after = array_all(
            $before->getAtomicTypes(),
            static fn(Atomic $before_part): bool => UnionTypeComparator::isContainedBy(
                $codebase,
                $after,
                new Union([$before_part]),
            ),
        );

        $declaring_class = null;
        $appearing_class = null;

        foreach ([...array_values($before->getAtomicTypes()), ...array_values($after->getAtomicTypes())] as $atomic) {
            if (!$atomic instanceof TNamedObject || !$codebase->classlike_storage_provider->has($atomic->value)) {
                return false;
            }

            $property_id = $atomic->value . '::$' . $match[1];
            $declaring = $codebase->properties->getDeclaringClassForProperty($property_id, true);

            if ($declaring === null || ($declaring_class !== null && $declaring !== $declaring_class)) {
                return false;
            }

            $declaring_class = $declaring;

            if ($every_member_contains_after) {
                continue;
            }

            // what is read then depends on the class of the object: `self` in a trait is the class using it
            $appearing = $codebase->properties->getAppearingClassForProperty($property_id);

            if ($appearing === null
                || ($appearing_class !== null && $appearing !== $appearing_class)
                || $codebase->properties->property_type_provider->getPropertyType($atomic->value, $match[1], true)
                    !== null
                || $codebase->properties->getPseudoTypeOfProperty(
                    $codebase->classlike_storage_provider->get($atomic->value),
                    $match[1],
                    false,
                ) !== null
            ) {
                return false;
            }

            $appearing_class = $appearing;
        }

        // narrowing a template of the class gives its property a more precise type, and so does narrowing the class
        // `static` is, when the object may be of another class
        $property_type = $codebase->classlike_storage_provider->get($declaring_class)->properties[$match[1]]->type
            ?? null;

        if ($property_type !== null) {
            $template_collector = new TemplateTypeCollector(true);
            $template_collector->traverse($property_type);

            if ($template_collector->getTemplateTypes() !== []
                || (!$every_member_contains_after
                    && (new ContainsStaticVisitor(with_class_constants: true))->isIn($property_type))
            ) {
                return false;
            }
        }

        return $every_member_contains_after || UnionTypeComparator::isContainedBy($codebase, $after, $before);
    }

    /**
     * Whether $key is an offset by a literal key (`$a['id']`, `$a[0]`), which an array shape can have
     *
     * @psalm-external-mutation-free
     */
    private static function isLiteralOffset(string $key): bool
    {
        if (!str_ends_with($key, ']')) {
            return false;
        }

        $key_parts = self::breakUpPathIntoParts($key);

        return ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($key_parts[count($key_parts) - 2] ?? '') !== null;
    }

    /**
     * Whether the array an offset is read from has no keys of its own, so that it is not known to have the offset
     *
     * @param array<string, Union> $existing_types
     * @psalm-external-mutation-free
     */
    private static function isOffsetOfGenericArray(string $key, array $existing_types): bool
    {
        $key_parts = self::breakUpPathIntoParts($key);
        array_pop($key_parts);
        array_pop($key_parts);
        array_pop($key_parts);

        $holder = $existing_types[implode('', $key_parts)] ?? null;

        return $holder !== null && array_any(
            $holder->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TArray,
        );
    }

    /**
     * @return non-empty-list<string>
     * @psalm-external-mutation-free
     */
    public static function breakUpPathIntoParts(string $path): array
    {
        if (isset(self::$broken_paths[$path])) {
            return self::$broken_paths[$path];
        }

        $chars = str_split($path);

        $string_char = null;
        $escape_char = false;
        $brackets = 0;

        $parts = [''];
        $parts_offset = 0;

        for ($i = 0, $char_count = count($chars); $i < $char_count; ++$i) {
            $char = $chars[$i];

            if ($string_char) {
                if ($char === $string_char && !$escape_char) {
                    $string_char = null;
                }

                $escape_char = $char === '\\' && !$escape_char;

                $parts[$parts_offset] .= $char;
                continue;
            }

            switch ($char) {
                case '[':
                case ']':
                    if ($char === ']') {
                        $brackets--;
                    }

                    if ($brackets) {
                        // an offset that is an item itself (`$a[$b['k']]`) is a single part
                        $parts[$parts_offset] .= $char;
                    } else {
                        $parts_offset++;
                        $parts[$parts_offset] = $char;
                        ++$parts_offset;
                    }

                    if ($char === '[') {
                        $brackets++;
                    }

                    continue 2;

                case '\'':
                case '"':
                    $parts[$parts_offset] ??= '';
                    $parts[$parts_offset] .= $char;
                    $string_char = $char;

                    continue 2;

                case ':':
                    if (!$brackets
                        && $i < $char_count - 2
                        && $chars[$i + 1] === ':'
                        && $chars[$i + 2] === '$'
                    ) {
                        ++$i;
                        ++$i;

                        ++$parts_offset;
                        $parts[$parts_offset] = '::$';
                        ++$parts_offset;
                        continue 2;
                    }
                    // fall through

                case '-':
                    if (!$brackets
                        && $i < $char_count - 1
                        && $chars[$i + 1] === '>'
                    ) {
                        ++$i;

                        ++$parts_offset;
                        $parts[$parts_offset] = '->';
                        ++$parts_offset;
                        continue 2;
                    }
                    // fall through

                    // no break
                default:
                    $parts[$parts_offset] ??= '';
                    $parts[$parts_offset] .= $char;
            }
        }

        $parts = array_values($parts);

        self::$broken_paths[$path] = $parts;

        return $parts;
    }

    /**
     * What an `ArrayAccess<K, V>` can give for an offset that is indexed further: its value type without the
     * parts that can't be indexed (an `int`), false when nothing of it can, null when it isn't known
     *
     * @psalm-pure
     */
    private static function getIndexableValueTypeOfArrayAccess(TNamedObject $object): Union|false|null
    {
        if (!$object instanceof TGenericObject
            || strtolower($object->value) !== 'arrayaccess'
            || count($object->type_params) !== 2
        ) {
            return null;
        }

        $indexable_atomic_types = [];

        foreach ($object->type_params[1]->getAtomicTypes() as $value_atomic_type) {
            if ($value_atomic_type instanceof TArray
                || $value_atomic_type instanceof TKeyedArray
                || $value_atomic_type instanceof TNamedObject
                || $value_atomic_type instanceof TMixed
            ) {
                $indexable_atomic_types[] = $value_atomic_type;
            }
        }

        return $indexable_atomic_types === [] ? false : new Union($indexable_atomic_types);
    }

    /**
     * The type of the class constant a key such as `Foo::BAR` or `static::BAR` stands for.
     */
    private static function getClassConstantTypeOfKey(
        Codebase $codebase,
        string $key,
        ?StatementsAnalyzer $statements_analyzer,
    ): ?Union {
        [$fq_class_name, $const_name] = explode('::', $key);

        $is_static = strtolower($fq_class_name) === 'static';

        // the class of `static::NAME` is the one the code is in, as for a static property
        if ($is_static) {
            $fq_class_name = $statements_analyzer?->getFQCLN() ?? $fq_class_name;
        }

        if (!$codebase->classlikes->classOrInterfaceExists($fq_class_name)) {
            return null;
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $constant_storage = $class_storage->constants[$const_name] ?? null;

        // a subclass may give `static::NAME` another value, of the type the constant declares
        $late_static_binding = $is_static
            && !$class_storage->final
            && !$constant_storage?->final
            && ($constant_storage?->type?->from_docblock === true
                || ClassConstAnalyzer::hasDeclaredType($constant_storage));

        return $codebase->classlikes->getClassConstantType(
            $fq_class_name,
            $const_name,
            ReflectionProperty::IS_PRIVATE,
            null,
            [],
            $late_static_binding,
        );
    }

    /**
     * @param array<array<Assertion>> $assertions
     * @psalm-pure
     */
    private static function isOnlyNarrowedToNotNull(array $assertions): bool
    {
        if ($assertions === []) {
            return false;
        }

        foreach ($assertions as $alternatives) {
            $assertion = reset($alternatives);

            if (count($alternatives) !== 1
                || !($assertion instanceof IsIsset
                    || $assertion instanceof IsEqualIsset
                    || ($assertion instanceof IsNotType && $assertion->type instanceof TNull))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an isset() of the key shows that the object has a property its class doesn't declare: not when a
     * class the object can be of answers isset() itself with __isset()
     *
     * @param array<string, Union> $existing_types
     */
    private static function issetFindsProperty(Codebase $codebase, string $key, array $existing_types): bool
    {
        $divider = strrpos($key, '->');

        if ($divider === false) {
            return false;
        }

        $object_type = $existing_types[substr($key, 0, $divider)] ?? null;
        $name = substr($key, $divider + 2);

        if ($object_type === null) {
            return false;
        }

        if (str_starts_with($name, '{$') && isset($existing_types[substr($name, 1, -1)])) {
            $names = ExpressionIdentifier::getLiteralPropertyNames($existing_types[substr($name, 1, -1)]);
        } else {
            $names = preg_match('/^\w+$/', $name) === 1 ? [$name] : [];
        }

        if ($names === []) {
            return false;
        }

        $is_declared = true;

        foreach ($object_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject || !$codebase->classOrInterfaceExists($atomic_type->value)) {
                return false;
            }

            $storage = $codebase->classlike_storage_provider->get($atomic_type->value);

            if (isset($storage->declaring_method_ids['__isset'])) {
                return false;
            }

            foreach ($names as $declared_name) {
                $is_declared = $is_declared && isset($storage->declaring_property_ids[$declared_name]);
            }
        }

        return !$is_declared;
    }

    /**
     * Gets the type for a given (non-existent key) based on the passed keys
     *
     * @param array<string, Union>  $existing_keys
     * @param array<string,mixed>       $new_assertions
     * @param array<string, Union>  $types_before_reconciling
     * @psalm-suppress ComplexMethod
     */
    private static function getValueForKey(
        Codebase $codebase,
        string $key,
        array &$existing_keys,
        array $new_assertions,
        ?CodeLocation $code_location,
        bool $has_isset,
        bool $has_inverted_isset,
        bool $has_inverted_key_exists,
        bool $has_empty,
        bool $inside_loop,
        bool &$has_object_array_access,
        ?Union &$object_offset_type,
        bool &$has_only_dom_object_offsets,
        bool &$offsets_are_set,
        array $types_before_reconciling,
        ?StatementsAnalyzer $statements_analyzer = null,
    ): ?Union {
        $offsets_are_set = false;

        $key_parts = self::breakUpPathIntoParts($key);

        if (count($key_parts) === 1) {
            if ($key === Context::PHP_VERSION_ID_VAR_ID || $key === Context::PHP_SYMBOL_GUARD_VAR_ID) {
                return $existing_keys[$key] ?? Type::getIntRange(1, null);
            }

            if ($key === Context::PHP_SAPI_VAR_ID) {
                return $existing_keys[$key] ?? Type::getString();
            }

            if (Context::isSymbolCheckVarId($key)) {
                return $existing_keys[$key] ?? Type::getBool();
            }

            if (!isset($existing_keys[$key_parts[0]]) && str_contains($key, '::') && !str_contains($key, '$')) {
                return self::getClassConstantTypeOfKey($codebase, $key, $statements_analyzer);
            }

            return $existing_keys[$key_parts[0]] ?? null;
        }

        $base_key = array_shift($key_parts);
        $key_parts_root = $base_key;

        if (!str_starts_with($base_key, '$') && count($key_parts) > 1 && $key_parts[0] === '::$') {
            array_shift($key_parts);
            $fq_class_name = $base_key;
            $property_name = array_shift($key_parts);
            $base_key .= '::$' . $property_name;

            // the class of `self::$p` and `static::$p` is the one the code is in, that of `parent::$p` its parent
            $relative_class = match (strtolower($fq_class_name)) {
                'self', 'static' => $statements_analyzer?->getFQCLN(),
                'parent' => $statements_analyzer?->getParentFQCLN(),
                default => null,
            };
            $fq_class_name = $relative_class ?? $fq_class_name;

            if (!isset($existing_keys[$base_key])) {
                // the trait that is analysed for each class using it: what it declares for the property, with
                // `static` still standing for the class that uses it
                $static_property_type = $relative_class !== null
                    && $codebase->classlike_storage_provider->has($fq_class_name)
                    && $codebase->classlike_storage_provider->get($fq_class_name)->is_trait
                    ? $codebase->classlike_storage_provider->get($fq_class_name)->properties[$property_name]->type
                        ?? null
                    : self::getStaticPropertyType($codebase, $fq_class_name, $property_name);

                if (!$static_property_type) {
                    return null;
                }

                $existing_keys[$base_key] = $static_property_type;
            }
        } elseif (!isset($existing_keys[$base_key])) {
            $class_constant = str_contains($base_key, '::')
                ? self::getClassConstantTypeOfKey($codebase, $base_key, $statements_analyzer)
                : null;

            if (!$class_constant) {
                return null;
            }

            $existing_keys[$base_key] = $class_constant;
        }

        // whether every offset of the key is a key that a keyed array always has: PHP may leave out the ones of
        // the globals that it provides, and drops the null or false that an internal function can return
        $is_root = true;

        $all_offsets_are_set = !VariableFetchAnalyzer::isSuperGlobal($key_parts_root)
            && $key_parts_root !== '$argv'
            && $key_parts_root !== '$argc';

        while ($key_parts) {
            $divider = array_shift($key_parts);

            if ($divider === '[') {
                $array_key = (string) array_shift($key_parts);
                array_shift($key_parts);

                $new_base_key = $base_key . '[' . $array_key . ']';

                if (!isset($existing_keys[$new_base_key])) {
                    $new_base_type = null;
                    $has_object_part = false;
                    $has_array_part = false;
                    $has_array_access_part = false;
                    $has_unknown_object_part = false;
                    $has_object_offset_in_prefix = $has_object_array_access;
                    $object_value_type = null;

                    // a variable holding literals is one of those literals as a key
                    $lookup_keys = [$array_key];

                    if (str_starts_with($array_key, '$') && isset($existing_keys[$array_key])) {
                        $literal_keys = [];

                        foreach ($existing_keys[$array_key]->getAtomicTypes() as $key_atomic_type) {
                            if ($key_atomic_type instanceof TLiteralString) {
                                $literal_keys[] = ExpressionIdentifier::quoteOffset($key_atomic_type->value);
                            } elseif ($key_atomic_type instanceof TLiteralInt) {
                                $literal_keys[] = (string) $key_atomic_type->value;
                            } else {
                                $literal_keys = [];
                                break;
                            }
                        }

                        if ($literal_keys !== []) {
                            $lookup_keys = $literal_keys;
                        }
                    }

                    $lookup_key = $lookup_keys[0];

                    $array_may_be_unset = $existing_keys[$base_key]->possibly_undefined
                        || $existing_keys[$base_key]->possibly_undefined_from_try
                        || $existing_keys[$base_key]->possibly_missing_offset;

                    $atomic_types = AtomicParts::splitIterablesAndCallables(
                        $existing_keys[$base_key]->getAtomicTypes(),
                        $codebase,
                    );

                    $offset_is_set = true;

                    while ($atomic_types) {
                        $existing_key_type_part = array_shift($atomic_types);



                        if ($existing_key_type_part instanceof TTemplateParam) {
                            $atomic_types = array_merge(
                                $atomic_types,
                                AtomicParts::splitIterablesAndCallables(
                                    $existing_key_type_part->as->getAtomicTypes(),
                                    $codebase,
                                ),
                            );
                            continue;
                        }

                        $part_has_offset = false;

                        if ($existing_key_type_part instanceof TArray) {
                            // an included file Psalm doesn't analyze may have filled the empty array
                            $new_base_type_candidate = $existing_key_type_part->isEmptyArray()
                                && $existing_keys[$base_key]->possibly_filled_by_include
                                ? Type::getMixed()
                                : $existing_key_type_part->type_params[1];

                            if ($new_base_type_candidate->isMixed()
                                && !$has_isset
                                && !$has_inverted_isset
                                && !$has_inverted_key_exists
                            ) {
                                return $new_base_type_candidate;
                            }

                            if (($has_isset || $has_inverted_isset || $has_inverted_key_exists || $has_empty)
                                && isset($new_assertions[$new_base_key])
                            ) {
                                // an offset of a generic array that is not set is missing, or holds a null of its
                                // value type; empty() reads a missing one as null
                                if ($has_empty && $new_base_key === $key) {
                                    $new_base_type_candidate = $new_base_type_candidate->getBuilder()
                                        ->addType(new TNull)
                                        ->freeze();
                                }

                                $new_base_type_candidate = $new_base_type_candidate->setPossiblyUndefined(true);
                            }
                        } elseif ($existing_key_type_part instanceof TNull
                            || $existing_key_type_part instanceof TFalse
                        ) {
                            $new_base_type_candidate = Type::getNull();

                            if ($existing_keys[$base_key]->ignore_nullable_issues) {
                                /** @psalm-suppress InaccessibleProperty We just created this type */
                                $new_base_type_candidate->ignore_nullable_issues = true;
                            }
                        } elseif ($existing_key_type_part instanceof TClassStringMap) {
                            return Type::getMixed();
                        } elseif ($existing_key_type_part instanceof TNever && !$inside_loop) {
                            // a value that cannot be has no item either
                            return Type::getNever();
                        } elseif ($existing_key_type_part instanceof TNever
                            || ($existing_key_type_part instanceof TMixed
                                && $existing_key_type_part->from_loop_isset)
                        ) {
                            return Type::getMixed($inside_loop);
                        } elseif ($existing_key_type_part instanceof TString) {
                            $new_base_type_candidate = Type::getString();
                        } elseif ($existing_key_type_part instanceof TCallableObject
                            && ($has_isset || $has_inverted_isset || $has_inverted_key_exists)
                        ) {
                            $has_object_array_access = true;

                            return null;
                        } elseif ($existing_key_type_part instanceof TNamedObject
                            && ($has_isset || $has_inverted_isset || $has_inverted_key_exists)
                        ) {
                            $dom_offset_type = $has_isset && !$has_inverted_isset && !$has_inverted_key_exists
                                && $key_parts === []
                                ? ArrayFetchAnalyzer::getDeclaredNativeOffsetType(
                                    $codebase,
                                    $existing_key_type_part,
                                )
                                : null;

                            // an object without a known offset may not take the key at all
                            if ($dom_offset_type === null
                                && !$existing_key_type_part->hasArrayAccessInterface($codebase)
                                && !$existing_key_type_part->hasUnknownClassLike($codebase)
                            ) {
                                $has_object_array_access = true;

                                return null;
                            }

                            if ($dom_offset_type === null) {
                                $has_array_access_part = true;
                            } elseif ($dom_offset_type->isNullable()) {
                                // A missing DOM item makes isset() false.
                                $non_null_types = self::withoutNull($dom_offset_type);
                                $dom_offset_type = $non_null_types === []
                                    ? Type::getNever()
                                    : $dom_offset_type->setTypes($non_null_types);
                            }

                            // only the array alternatives are narrowed here; for a nested offset, the value the
                            // object returns must be indexable too
                            $has_object_array_access = true;
                            $has_object_part = true;

                            if ($key_parts === []) {
                                $declared_offset_type = $dom_offset_type
                                    ?? ArrayFetchAnalyzer::getDeclaredOffsetGetType(
                                        $codebase,
                                        $existing_key_type_part,
                                        $statements_analyzer,
                                    );

                                $object_offset_type = Type::combineUnionTypes(
                                    $object_offset_type,
                                    $declared_offset_type ?? Type::getMixed(),
                                    $codebase,
                                );
                            }

                            if ($key_parts !== []) {
                                $indexable_value_type = self::getIndexableValueTypeOfArrayAccess(
                                    $existing_key_type_part,
                                );

                                if ($indexable_value_type === null) {
                                    $has_unknown_object_part = true;
                                } elseif ($indexable_value_type !== false) {
                                    $object_value_type = Type::combineUnionTypes(
                                        $object_value_type,
                                        $indexable_value_type,
                                        $codebase,
                                    );
                                }
                            }

                            continue;
                        } elseif ($existing_key_type_part instanceof TNamedObject
                            && !$has_empty
                            && $existing_key_type_part->hasArrayAccessInterface($codebase)
                            && ($declared_offset_type = ArrayFetchAnalyzer::getDeclaredOffsetGetType(
                                $codebase,
                                $existing_key_type_part,
                                $statements_analyzer,
                            )) !== null
                            && !$declared_offset_type->hasMixed()
                            && !self::offsetGetTypeDependsOnTheCall(
                                $codebase,
                                $existing_key_type_part,
                                $statements_analyzer,
                            )
                        ) {
                            // a check of the offset's value narrows what offsetGet() is declared to return; empty() is
                            // also true when offsetExists() is false, which says nothing of what offsetGet() gives
                            $new_base_type_candidate = $declared_offset_type;
                        } elseif (!$existing_key_type_part instanceof TKeyedArray) {
                            return Type::getMixed();
                        } elseif (str_starts_with($lookup_key, '$')
                            || (!str_starts_with($lookup_key, '\'')
                                && ArrayAnalyzer::getLiteralArrayKeyInt($lookup_key) === false)
                        ) {
                            if ($has_empty) {
                                return null;
                            }

                            // the offset is possibly undefined only if an assertion is about whether it is set: as the
                            // array of a nested offset, or checked by its value, it is what a read of it gives, like
                            // the offset of a generic array
                            $possibly_undefined = isset($new_assertions[$new_base_key])
                                && ($has_isset || $has_inverted_isset || $has_inverted_key_exists);
                            $new_base_type_candidate = (isset($existing_keys[$lookup_key])
                                ? ArrayFetchAnalyzer::getValueTypeForIntOffset(
                                    $existing_key_type_part,
                                    $existing_keys[$lookup_key],
                                    $possibly_undefined,
                                )
                                : null) ?? $existing_key_type_part->getValueTypeOfUnknownKey($possibly_undefined);
                        } else {
                            $array_properties = $existing_key_type_part->properties;
                            $new_base_type_candidate = null;
                            $part_has_offset = true;
                            $reads_fallback = false;
                            // a read of the first offset of a list<T> doesn't report it possibly undefined either,
                            // and only an assertion about whether the offset is set asks if it is
                            $reads_first_list_offset_as_fallback = !(
                                    isset($new_assertions[$new_base_key])
                                    && ($has_isset || $has_inverted_isset || $has_inverted_key_exists || $has_empty)
                                )
                                && !$codebase->config->ensure_array_int_offsets_exist
                                && AtomicTypeComparator::isLegacyTListLike($existing_key_type_part);

                            foreach ($lookup_keys as $lookup_key) {
                                $key_parts_key = $lookup_key;
                                if (str_starts_with($lookup_key, '\'')) {
                                    $key_parts_key = ExpressionIdentifier::unquoteOffset($lookup_key);
                                }

                                $part_has_offset = $part_has_offset
                                    && isset($array_properties[$key_parts_key])
                                    && !$array_properties[$key_parts_key]->possibly_undefined;

                                if (isset($array_properties[$key_parts_key])
                                    && !($reads_first_list_offset_as_fallback && $key_parts_key === '0')
                                ) {
                                    $value_type = $array_properties[$key_parts_key];
                                } elseif ($existing_key_type_part->fallback_params === null) {
                                    // a sealed shape has nothing under a key it doesn't list
                                    continue;
                                } else {
                                    // a key the shape doesn't list holds what its unlisted keys hold
                                    $value_type = $existing_key_type_part->fallback_params[1];
                                    $reads_fallback = true;
                                }

                                $new_base_type_candidate = Type::combineUnionTypes(
                                    $new_base_type_candidate,
                                    $value_type,
                                    $codebase,
                                );
                            }

                            if ($reads_fallback && $new_base_type_candidate !== null) {
                                $new_base_type_candidate = $new_base_type_candidate->setProperties([
                                    'different' => true,
                                    // the shape may have none of the keys, and empty() is true for a key it
                                    // doesn't list, as for an offset of a generic array
                                    'possibly_undefined' => $new_base_type_candidate->possibly_undefined
                                        || (count($lookup_keys) > 1 && isset($new_assertions[$new_base_key]))
                                        || $has_empty,
                                ]);
                            }

                            if ($new_base_type_candidate === null) {
                                if (count($lookup_keys) === 1) {
                                    return null;
                                }

                                // none of the keys is in this sealed shape: what it holds, as for an unknown key
                                $new_base_type_candidate = $existing_key_type_part->getGenericValueType(true);
                            }
                        }

                        $offset_is_set = $offset_is_set && $part_has_offset;
                        $has_array_part = $has_array_part
                            || !($existing_key_type_part instanceof TNull
                                || $existing_key_type_part instanceof TFalse
                                || ($existing_key_type_part instanceof TArray
                                    && $existing_key_type_part->isEmptyArray()));

                        $new_base_type = Type::combineUnionTypes(
                            $new_base_type,
                            TypeVariableResolver::resolveTopLevel($new_base_type_candidate, $codebase),
                            $codebase,
                        );
                    }

                    $has_only_dom_object_offsets = $object_offset_type !== null
                        && !$has_array_access_part
                        && !$has_object_offset_in_prefix;

                    // next to an object, only what an array (or a string) gives is known of the offset:
                    // `null` alone, from a `?Foo` or `Foo|false`, is not, nor is the empty array of `Foo|array{}`
                    if ($has_object_part
                        && (!$has_array_part
                            || $new_base_type === null
                            || $new_base_type->isMixed()
                            || $has_unknown_object_part)
                    ) {
                        return !$has_array_part && !$has_array_access_part
                            ? $object_offset_type?->setPossiblyUndefined(true)
                            : null;
                    }

                    if ($object_value_type !== null) {
                        $new_base_type = Type::combineUnionTypes($new_base_type, $object_value_type, $codebase);
                    }

                    // only now that every part has given its type: a part whose type isn't known returns above, and
                    // what the parts before it give would be taken for the type of the offset
                    if ($new_base_type !== null) {
                        $existing_keys[$new_base_key] = $new_base_type;
                    }

                    if ($is_root) {
                        // the assertions of the offset have removed null and whatever else cannot have the offset
                        // from the array by now: what counts is the type it had before
                        $offset_is_set = isset($types_before_reconciling[$base_key]);

                        // for empty(), a key variable that holds literals is one of those keys
                        foreach ($has_empty ? $lookup_keys : [$array_key] as $root_key) {
                            $offset_is_set = $offset_is_set
                                && self::hasOffsetThatIsAlwaysSet($types_before_reconciling[$base_key], $root_key);
                        }
                    }

                    // derived for an assertion on a nested offset, it is what a read of the item gives: isset() being
                    // false still leaves the item possibly undefined, as does an array that may be missing itself
                    if ((!$offset_is_set || $array_may_be_unset)
                        && !isset($new_assertions[$new_base_key])
                        && isset($existing_keys[$new_base_key])
                    ) {
                        $existing_keys[$new_base_key] = $existing_keys[$new_base_key]->setProperties([
                            'possibly_missing_offset' => true,
                        ]);
                    }

                    $all_offsets_are_set = $all_offsets_are_set && $offset_is_set;

                    // empty() is true for an offset of an array that is not there, whatever the array holds
                    if ($has_empty
                        && isset($existing_keys[$new_base_key])
                        && ($array_may_be_unset || ($new_base_key !== $key && !$offset_is_set))
                    ) {
                        $existing_keys[$new_base_key] = $existing_keys[$new_base_key]->setPossiblyUndefined(true);
                    }
                } else {
                    // it is not known where the type of the offset comes from
                    $all_offsets_are_set = false;
                }

                $base_key = $new_base_key;
                $is_root = false;
            } elseif ($divider === '->' || $divider === '::$') {
                $all_offsets_are_set = false;

                $property_name = (string) array_shift($key_parts);
                $new_base_key = $base_key . $divider . $property_name;

                if (!isset($existing_keys[$new_base_key])) {
                    $new_base_type = null;

                    // a readonly property of an object that can't be replaced keeps its value after a call
                    $keeps_value = $divider === '->'
                        && (!$existing_keys[$base_key]->has_mutations || strpbrk($base_key, '[-:') === false);

                    $atomic_types = $existing_keys[$base_key]->getAtomicTypes();

                    while ($atomic_types) {
                        $existing_key_type_part = array_shift($atomic_types);

                        if ($existing_key_type_part instanceof TTemplateParam) {
                            $atomic_types = array_merge($atomic_types, $existing_key_type_part->as->getAtomicTypes());
                            continue;
                        }

                        $part_keeps_value = false;

                        if ($existing_key_type_part instanceof TNull) {
                            $class_property_type = Type::getNull();
                        } elseif ($existing_key_type_part instanceof TObjectWithProperties) {
                            $class_property_type =
                                $existing_key_type_part->properties[$property_name] ?? Type::getMixed();
                        } elseif ($existing_key_type_part instanceof TMixed
                            || $existing_key_type_part instanceof TObject
                            || ($existing_key_type_part instanceof TNamedObject
                                && strtolower($existing_key_type_part->value) === 'stdclass')
                        ) {
                            $class_property_type = Type::getMixed();
                        } elseif ($existing_key_type_part instanceof TNamedObject) {
                            if (!$codebase->classOrInterfaceOrEnumExists($existing_key_type_part->value)) {
                                $class_property_type = Type::getMixed();
                            } else {
                                if (str_ends_with($property_name, ')')) {
                                    $method_id = new MethodIdentifier(
                                        $existing_key_type_part->value,
                                        strtolower(substr($property_name, 0, (int) strpos($property_name, '('))),
                                    );

                                    if (!$codebase->methodExists($method_id)) {
                                        return null;
                                    }

                                    $declaring_method_id = $codebase->methods->getDeclaringMethodId(
                                        $method_id,
                                    );

                                    if ($declaring_method_id === null) {
                                        return null;
                                    }

                                    $declaring_class = $declaring_method_id->fq_class_name;

                                    $method_return_type = $codebase->getMethodReturnType(
                                        $method_id,
                                        $declaring_class,
                                    );

                                    // what a method of its own templates returns depends on the arguments of the call
                                    if (!str_ends_with($property_name, '()')
                                        && $codebase->methods->getStorage($declaring_method_id)->template_types !== null
                                    ) {
                                        $class_property_type = Type::getMixed();
                                    } elseif ($method_return_type) {
                                        $class_property_type = self::resolveZeroArgCallReturnType(
                                            $codebase,
                                            TypeExpander::expandUnion(
                                                $codebase,
                                                $method_return_type,
                                                $declaring_class,
                                                $declaring_class,
                                                null,
                                            ),
                                            $declaring_method_id,
                                            $existing_key_type_part,
                                        );
                                    } else {
                                        $class_property_type = Type::getMixed();
                                    }
                                } else {
                                    // `$o->{$p}` is any of the properties `$p` names
                                    $property_names = str_starts_with($property_name, '{')
                                        ? (isset($existing_keys[substr($property_name, 1, -1)])
                                            ? ExpressionIdentifier::getLiteralPropertyNames(
                                                $existing_keys[substr($property_name, 1, -1)],
                                            )
                                            : [])
                                        : [$property_name];

                                    $class_property_type = null;
                                    $part_keeps_value = $property_names !== [];

                                    foreach ($property_names as $name) {
                                        $name_type = AtomicPropertyFetchAnalyzer::getEnumPropertyType(
                                            $codebase,
                                            $codebase->classlike_storage_provider->get($existing_key_type_part->value),
                                            $existing_key_type_part instanceof TEnumCase
                                                ? [$existing_key_type_part->case_name]
                                                : null,
                                            $name,
                                        ) ?? self::getPropertyType(
                                            $codebase,
                                            $existing_key_type_part->value,
                                            $name,
                                            $statements_analyzer,
                                            $code_location,
                                        );

                                        if ($name_type === null) {
                                            return null;
                                        }

                                        $class_property_type = Type::combineUnionTypes(
                                            $class_property_type,
                                            $name_type,
                                            $codebase,
                                        );

                                        $part_keeps_value = $keeps_value
                                            && $part_keeps_value
                                            && self::isReadonlyProperty(
                                                $codebase,
                                                $existing_key_type_part->value,
                                                $name,
                                            );
                                    }

                                    if (!$class_property_type) {
                                        return null;
                                    }
                                }
                            }
                        } else {
                            $class_property_type = Type::getMixed();
                        }

                        $keeps_value = $keeps_value && $part_keeps_value;

                        $new_base_type = Type::combineUnionTypes(
                            $new_base_type,
                            $class_property_type,
                            $codebase,
                        );
                    }

                    if ($new_base_type) {
                        $existing_keys[$new_base_key] = $keeps_value
                            ? $new_base_type->setProperties(['has_mutations' => false])
                            : $new_base_type;
                    }
                }

                $base_key = $new_base_key;
            } else {
                return null;
            }
        }

        if (!isset($existing_keys[$base_key])) {
            if ($code_location) {
                IssueBuffer::add(
                    new PsalmInternalError(
                        'Unknown key ' . $base_key,
                        $code_location,
                    ),
                );
            }

            return null;
        }

        $offsets_are_set = $all_offsets_are_set;

        return $existing_keys[$base_key];
    }

    /**
     * A read of an offset resolves a conditional return type of offsetGet() and asks the return type providers, which
     * the declared type of the offset doesn't do
     */
    private static function offsetGetTypeDependsOnTheCall(
        Codebase $codebase,
        TNamedObject $type,
        ?StatementsAnalyzer $statements_analyzer,
    ): bool {
        $get_method_id = new MethodIdentifier($type->value, 'offsetget');
        $self_class = $type->value;
        $return_type = $codebase->methods->getMethodReturnType(
            $codebase,
            $get_method_id,
            $self_class,
            $statements_analyzer,
        );

        if ($return_type !== null) {
            $condition_collector = new ConditionTypeCollector();
            $condition_collector->traverse($return_type);

            if ($condition_collector->getConditions() !== []) {
                return true;
            }
        }

        $return_type_provider = $codebase->methods->return_type_provider;
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($get_method_id);

        return $return_type_provider->has($type->value)
            || ($declaring_method_id !== null && $return_type_provider->has($declaring_method_id->fq_class_name));
    }

    /**
     * Whether each array that holds the offset of a key (`$a['b']['c']`) always had that offset before the assertions
     *
     * @param array<string, Union> $types_before_reconciling
     */
    private static function offsetsAreAlwaysSet(
        Codebase $codebase,
        string $key,
        array $types_before_reconciling,
    ): bool {
        $key_parts = self::breakUpPathIntoParts($key);
        $base_key = array_shift($key_parts);

        // PHP may leave out the offsets of the globals that it provides
        if (!$key_parts
            || VariableFetchAnalyzer::isSuperGlobal($base_key)
            || $base_key === '$argv'
            || $base_key === '$argc'
        ) {
            return false;
        }

        // the array is a property (`$this->a['k']`). Whether one read through `__get()` is set is up to `__isset()`
        while ($key_parts && ($key_parts[0] === '->' || $key_parts[0] === '::$')) {
            $base_key .= array_shift($key_parts) . (string) array_shift($key_parts);

            if (self::isReadThroughMagicGetter($codebase, $base_key, $types_before_reconciling)) {
                return false;
            }
        }

        if (!$key_parts) {
            return false;
        }

        while ($key_parts) {
            if (array_shift($key_parts) !== '[') {
                return false;
            }

            $array_key = (string) array_shift($key_parts);
            array_shift($key_parts);

            if (!isset($types_before_reconciling[$base_key])
                || !self::hasOffsetThatIsAlwaysSet($types_before_reconciling[$base_key], $array_key)
            ) {
                return false;
            }

            $base_key .= '[' . $array_key . ']';
        }

        return true;
    }

    /**
     * Every part of the type is a keyed array that has the offset, which isn't possibly undefined. The null or false
     * that a callmap drops from the return type of a function is still there at runtime, so it counts too.
     *
     * @psalm-pure
     */
    private static function hasOffsetThatIsAlwaysSet(Union $type, string $array_key): bool
    {
        // an array that may not be defined has no offset to be set
        if ($type->possibly_undefined
            || $type->possibly_undefined_from_try
            || $type->isNullable()
            || $type->isFalsable()
            || $type->ignore_nullable_issues
            || $type->ignore_falsable_issues
        ) {
            return false;
        }

        $offset = ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($array_key);

        if ($offset === null) {
            return false;
        }

        $atomic_types = $type->getAtomicTypes();

        while ($atomic_types) {
            $atomic_type = array_shift($atomic_types);

            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = array_merge($atomic_types, $atomic_type->as->getAtomicTypes());
                continue;
            }

            if (!$atomic_type instanceof TKeyedArray
                || !isset($atomic_type->properties[$offset])
                || $atomic_type->properties[$offset]->possibly_undefined
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The type of the array of an offset key with a literal key, when it is only sealed shapes that don't list that
     * key
     *
     * @param array<string, Union> $existing_types
     * @psalm-external-mutation-free
     */
    private static function getSealedShapesWithoutOffset(string $key, array $existing_types): ?Union
    {
        $key_parts = self::breakUpPathIntoParts($key);

        if (count($key_parts) < 4 || $key_parts[count($key_parts) - 3] !== '[') {
            return null;
        }

        $offset = ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($key_parts[count($key_parts) - 2]);

        if ($offset === null) {
            return null;
        }

        $base_key = implode('', array_slice($key_parts, 0, -3));
        // the array as assertions reconciled before have left it
        $array_type = $existing_types[$base_key] ?? null;

        if ($array_type === null
            || $array_type->possibly_undefined
            || $array_type->possibly_undefined_from_try
            || $array_type->possibly_filled_by_include
        ) {
            return null;
        }

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TKeyedArray
                || $atomic_type->fallback_params !== null
                || isset($atomic_type->properties[$offset])
            ) {
                return null;
            }
        }

        return $array_type;
    }

    /**
     * @param string[] $suppressed_issues
     */
    private static function triggerIssueForAbsentOffset(
        Union $array_type,
        string $array_key,
        string $key,
        bool $redundant,
        bool $negated,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        $offset = substr($key, strlen($array_key) + 1, -1);
        $message = ($array_type->from_docblock ? 'Docblock-defined type ' : 'Type ')
            . $array_type->getId() . ' for ' . $array_key . ' has no key ' . $offset;
        $dupe_key = $array_type->getId() . ' ' . $offset;

        IssueBuffer::maybeAdd(
            ConditionIssueFactory::create(
                $redundant !== $negated,
                $array_type->from_docblock,
                $message,
                $code_location,
                $dupe_key,
            ),
            $suppressed_issues,
        );
    }

    private static function getStaticPropertyType(
        Codebase $codebase,
        string $fq_class_name,
        string $property_name,
    ): ?Union {
        if (!$codebase->classOrInterfaceExists($fq_class_name)) {
            return null;
        }

        return self::getPropertyType($codebase, $fq_class_name, $property_name);
    }

    /**
     * The key `$x->m()` denotes a call without arguments, so the method's parameters take their defaults (with
     * arguments, `$x->m('a')`, the method has no template the parameters could bind).
     * Templates that neither defaults nor the receiver can bind become `never`, as for an actual call,
     * unless that turns the whole type into `never`: those templates are then left unbound.
     */
    private static function resolveZeroArgCallReturnType(
        Codebase $codebase,
        Union $return_type,
        MethodIdentifier $declaring_method_id,
        TNamedObject $receiver,
    ): Union {
        $method_storage = $codebase->methods->getStorage($declaring_method_id);

        if ($method_storage->if_this_is_type !== null) {
            return $return_type;
        }

        $template_result = new TemplateResult(
            $method_storage->template_types ?? [],
            ClassTemplateParamCollector::collect(
                $codebase,
                $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name),
                $codebase->classlike_storage_provider->get($receiver->value),
                $declaring_method_id->method_name,
                $receiver,
            ) ?? [],
        );

        foreach ($method_storage->params as $offset => $param) {
            if ($param->type && $param->default_type instanceof Union) {
                TemplateStandinTypeReplacer::fillTemplateResult(
                    $param->type,
                    $template_result,
                    $codebase,
                    null,
                    $param->default_type,
                    $offset,
                );
            }
        }

        // replaceTemplateTypes() adds the bounds to never of the templates it can't bind
        $lower_bounds = $template_result->lower_bounds;

        $resolved_type = MethodCallReturnTypeFetcher::replaceTemplateTypes(
            $return_type,
            $template_result,
            $declaring_method_id,
            0,
            $codebase,
        );

        if (!$resolved_type->isNever() || $return_type->isNever()) {
            return $resolved_type;
        }

        $template_result->lower_bounds = $lower_bounds;
        // with no template types, replaceTemplateTypes() doesn't bind the unbound ones to never
        $template_result->template_types = [];

        return MethodCallReturnTypeFetcher::replaceTemplateTypes(
            $return_type,
            $template_result,
            $declaring_method_id,
            0,
            $codebase,
        );
    }

    /**
     * Whether a property keeps the value it holds
     */
    private static function isReadonlyProperty(
        Codebase $codebase,
        string $fq_class_name,
        string $property_name,
    ): bool {
        $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
            $fq_class_name . '::$' . $property_name,
            true,
        );

        if ($declaring_property_class === null) {
            return false;
        }

        $property_storage = $codebase->classlike_storage_provider->get($declaring_property_class)
            ->properties[$property_name] ?? null;

        return $property_storage !== null
            && $property_storage->readonly
            && !$property_storage->allow_private_mutation;
    }

    /**
     * Whether `$a->b` is read through `__get()` of each class `$a` can be
     *
     * @param array<string, Union> $existing_types
     */
    private static function isReadThroughMagicGetter(Codebase $codebase, string $key, array $existing_types): bool
    {
        $key_parts = self::breakUpPathIntoParts($key);
        $property_name = array_pop($key_parts);

        if (array_pop($key_parts) !== '->'
            || !($object_type = $existing_types[implode('', $key_parts)] ?? null)
        ) {
            return false;
        }

        foreach ($object_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject
                || !$codebase->classlike_storage_provider->has($atomic_type->value)
                || $codebase->propertyExists($atomic_type->value . '::$' . $property_name, true)
                || !$codebase->methods->methodExists($codebase, new MethodIdentifier($atomic_type->value, '__get'))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the code reads the property through `__get()`, not being able to access it
     */
    private static function readsPropertyThroughMagicGetter(
        Codebase $codebase,
        string $fq_class_name,
        string $property_name,
        StatementsAnalyzer $statements_analyzer,
        ?CodeLocation $code_location,
    ): bool {
        if (!$codebase->methods->methodExists($codebase, new MethodIdentifier($fq_class_name, '__get'))) {
            return false;
        }

        $self = $statements_analyzer->getFQCLN();

        $source = $statements_analyzer->getSource();

        while (!$source instanceof ClassLikeAnalyzer && $source !== $source->getSource()) {
            $source = $source->getSource();
        }

        // the analysis of a trait doesn't know the class using it: a class of the property, or one of its ancestors,
        // that uses the trait accesses the property, and another class reads it from outside
        if ($source instanceof TraitAnalyzer) {
            $trait_lc = strtolower($source->getFQCLN());
            $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

            foreach ([$fq_class_name, ...array_values($class_storage->parent_classes)] as $candidate) {
                if ($codebase->classlike_storage_provider->has($candidate)
                    && isset($codebase->classlike_storage_provider->get($candidate)->used_traits[$trait_lc])
                ) {
                    return false;
                }
            }

            $self = null;
        }

        return ClassLikeAnalyzer::checkPropertyVisibility(
            $fq_class_name . '::$' . $property_name,
            new Context($self),
            $statements_analyzer,
            $code_location ?? new Raw(
                '',
                $statements_analyzer->getFilePath(),
                $statements_analyzer->getFileName(),
                0,
                0,
            ),
            [],
            false,
        ) !== true;
    }

    private static function getPropertyType(
        Codebase $codebase,
        string $fq_class_name,
        string $property_name,
        ?StatementsAnalyzer $statements_analyzer = null,
        ?CodeLocation $code_location = null,
    ): ?Union {
        $property_id = $fq_class_name . '::$' . $property_name;

        $property_exists = $codebase->propertyExists($property_id, true);

        // a read of a property the code can't access goes through `__get()`, which the `@property` describes
        if (!$property_exists
            || ($statements_analyzer !== null
                && self::readsPropertyThroughMagicGetter(
                    $codebase,
                    $fq_class_name,
                    $property_name,
                    $statements_analyzer,
                    $code_location,
                ))
        ) {
            $class_storage = $codebase->classlike_storage_provider->get(
                $fq_class_name,
            );

            $pseudo_property_type = $class_storage->pseudo_property_get_types['$' . $property_name] ?? null;

            if ($pseudo_property_type !== null) {
                return TypeExpander::expandUnion(
                    $codebase,
                    $pseudo_property_type,
                    $class_storage->name,
                    $class_storage->name,
                    $class_storage->parent_class,
                );
            }

            if (!$property_exists) {
                return null;
            }
        }

        $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
            $property_id,
            true,
        );

        if ($declaring_property_class === null) {
            return null;
        }

        $class_property_type = $codebase->properties->getPropertyType(
            $property_id,
            false,
            null,
            null,
        );

        if ($class_property_type) {
            $declaring_class_storage = $codebase->classlike_storage_provider->get(
                $declaring_property_class,
            );

            return TypeExpander::expandUnion(
                $codebase,
                $class_property_type,
                $declaring_class_storage->name,
                $declaring_class_storage->name,
                null,
            );
        }

        return Type::getMixed();
    }

    /**
     * Whether an assertion narrows a value without checking its kind: `if ($s)`, `$i > 5`, `isset($a[$k])`
     *
     * @psalm-pure
     */
    private static function narrowsOnlyValue(Assertion $assertion): bool
    {
        return $assertion instanceof Truthy
            || $assertion instanceof Falsy
            || $assertion instanceof NonEmpty
            || $assertion instanceof Empty_
            || $assertion instanceof NonEmptyCountable
            || $assertion instanceof NotNonEmptyCountable
            || $assertion instanceof HasAtLeastCount
            || $assertion instanceof HasExactCount
            || $assertion instanceof DoesNotHaveAtLeastCount
            || $assertion instanceof DoesNotHaveExactCount
            || $assertion instanceof HasStringArrayAccess
            || $assertion instanceof HasIntOrStringArrayAccess
            || $assertion instanceof IsGreaterThan
            || $assertion instanceof IsGreaterThanOrEqualTo
            || $assertion instanceof IsLessThan
            || $assertion instanceof IsLessThanOrEqualTo
            || $assertion instanceof IsNotIdentical
            || $assertion instanceof IsNotLooselyEqual
            // that the value is not of a type doesn't prove what it is
            || $assertion instanceof IsNotType;
    }

    /**
     * Whether a part of a type other than an empty value, like `null` or `false`, comes from a docblock
     *
     * @psalm-pure
     */
    private static function isKindFromDocblock(Union $type): bool
    {
        return $type->kind_from_docblock
            || array_any(
                $type->getAtomicTypes(),
                static fn(Atomic $atomic_type): bool => $atomic_type->from_docblock
                    && !$atomic_type instanceof TMixed
                    && !$atomic_type->isFalsy(),
            );
    }

    /**
     * Whether only a docblock says that an assertion about a value always or never holds
     *
     * @psalm-mutation-free
     */
    protected static function isGivenByDocblock(Union|MutableUnion $type, Assertion $assertion): bool
    {
        return $type->from_docblock
            || ($type->kind_from_docblock && ($type->isNever() || self::isCheckOfKind($assertion)));
    }

    /**
     * Whether an assertion checks that an array is a list where only its docblock says so: a guard of the docblock
     *
     * @psalm-pure
     */
    private static function isCheckOfDocblockList(Union|MutableUnion $type, Assertion $assertion): bool
    {
        return ($asserted_list = $assertion->getAtomicType()) instanceof TKeyedArray
            && $asserted_list->is_list
            && ($array_type = $type->getAtomicTypes()['array'] ?? null) instanceof TKeyedArray
            && $array_type->is_list
            && $array_type->refines_native_array;
    }

    /**
     * Whether an assertion says more of a value than that it is not empty: `is_string($s)`, `$s === 'a'` or `$i > 5`,
     * but not `$s !== ''`, `$s !== null` or `$b !== true`
     *
     * @psalm-pure
     */
    private static function isCheckOfKind(Assertion $assertion): bool
    {
        $type = $assertion->getAtomicType();

        return $type === null
            ? $assertion instanceof IsCountable
                || $assertion instanceof IsNotCountable
                || $assertion instanceof IsGreaterThan
                || $assertion instanceof IsGreaterThanOrEqualTo
                || $assertion instanceof IsLessThan
                || $assertion instanceof IsLessThanOrEqualTo
            : !$type->isFalsy() && !($type instanceof TTrue && $assertion->isNegation());
    }

    /**
     * @param  string[]     $suppressed_issues
     */
    protected static function triggerIssueForImpossible(
        Union|MutableUnion $existing_var_type,
        string $old_var_type_string,
        string $key,
        Assertion $assertion,
        bool $redundant,
        bool $negated,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        // a value of the asserted type may still not be of the type within it that is checked
        if ($redundant && $assertion instanceof IsType && $assertion->comparand !== null) {
            return;
        }

        $key = CoalesceAnalyzer::getDisplayName($key, $code_location);

        $assertion_string = Clause::getAssertionDisplayString($assertion);
        $not = str_starts_with($assertion_string, '!');

        if ($not) {
            $assertion_string = substr($assertion_string, 1);
        }

        // what the comparison says, as it is written: `!>5` is the assertion of `<= 5`
        if ($assertion instanceof IsLessThan) {
            $assertion_string = '< ' . $assertion->value;
        } elseif ($assertion instanceof IsGreaterThan) {
            $assertion_string = '> ' . $assertion->value;
        } elseif ($assertion instanceof IsLessThanOrEqualTo) {
            $assertion_string = '<= ' . $assertion->value;
            $not = false;
        } elseif ($assertion instanceof IsGreaterThanOrEqualTo) {
            $assertion_string = '>= ' . $assertion->value;
            $not = false;
        }

        if ($negated) {
            $redundant = !$redundant;
            $not = !$not;
        }

        // a value the variable is, or is not, identical to is written as the type it is
        $described_assertion = ($assertion instanceof IsIdentical || $assertion instanceof IsNotIdentical)
            && ($assertion->type instanceof TLiteralString
                || $assertion->type instanceof TLiteralInt
                || $assertion->type instanceof TLiteralFloat
                || $assertion->type instanceof TEnumCase)
            ? $assertion->type->getId()
            : $assertion_string;

        $existing_var_atomic_types = $existing_var_type->getAtomicTypes();

        $from_docblock = self::isGivenByDocblock($existing_var_type, $assertion)
            || self::isCheckOfDocblockList($existing_var_type, $assertion)
            || (isset($existing_var_atomic_types[$assertion_string])
                && $existing_var_atomic_types[$assertion_string]->from_docblock);

        if ($redundant
            && $existing_var_type->from_property
            && ($assertion instanceof IsIsset || $assertion instanceof IsNotIsset)
        ) {
            if ($existing_var_type->from_static_property) {
                IssueBuffer::maybeAdd(
                    new RedundantPropertyInitializationCheck(
                        'Static property ' . $key . ' with type '
                            . $old_var_type_string
                            . ' has unexpected isset check — should it be nullable?',
                        $code_location,
                    ),
                    $suppressed_issues,
                );
            } else {
                IssueBuffer::maybeAdd(
                    new RedundantPropertyInitializationCheck(
                        'Property ' . $key . ' with type '
                            . $old_var_type_string . ' should already be set in the constructor',
                        $code_location,
                    ),
                    $suppressed_issues,
                );
            }

            return;
        }

        $message = ($from_docblock ? 'Docblock-defined type ' : 'Type ') . $old_var_type_string
            . ' for ' . $key
            . ' is ' . ($redundant === $not ? 'never ' : 'always ') . $described_assertion;
        $dupe_key = $old_var_type_string . ' ' . $assertion_string;

        $is_native_contradiction = !$redundant && !$from_docblock;

        if ($is_native_contradiction && $not) {
            $message .= ', so its negation can never be true';
        }

        $issue = $is_native_contradiction && !$not && $assertion_string === 'null'
            ? new TypeDoesNotContainNull($message, $code_location, $dupe_key)
            : ConditionIssueFactory::create($redundant, $from_docblock, $message, $code_location, $dupe_key);

        IssueBuffer::maybeAdd($issue, $suppressed_issues);
    }

    /**
     * Reports a redundant assertion, or one that leaves no type, and returns $result, or never when there is none
     *
     * @param string[] $suppressed_issues
     * @param self::RECONCILIATION_* $failed_reconciliation
     * @internal
     */
    protected static function finishReconciliation(
        ?Union $result,
        bool $redundant,
        bool $report,
        Union $existing_var_type,
        ?string $key,
        Assertion $assertion,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): Union {
        if ($redundant || $result === null) {
            if ($report && $key !== null && $code_location) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $existing_var_type->getId(),
                    $key,
                    $assertion,
                    $redundant,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            if ($redundant) {
                $failed_reconciliation = self::RECONCILIATION_REDUNDANT;
            }
        }

        if ($result !== null) {
            return $result;
        }

        $failed_reconciliation = self::RECONCILIATION_EMPTY;

        return Type::getNever();
    }

    /**
     * When the offset $key of an array variable or property has no value, as a negated array_key_exists()
     * ($is_absent) or a negated isset() ($is_not_set) that is a clause of its own says, the array, in
     * $existing_types, holds nothing under that literal offset: a shape loses the offset where that was optional,
     * and is no longer one of its types where it was required (where isset() is negated, only if the offset can't
     * hold null), and in the taint graph it no longer holds what it held under that offset, like once that offset is
     * unset (see UnsetAnalyzer).
     *
     * @param array<string, Union> $existing_types
     * @param array<string, bool> $changed_var_ids
     */
    private static function reconcileAbsentArrayValue(
        bool $is_absent,
        bool $is_not_set,
        string $key,
        array &$existing_types,
        array &$changed_var_ids,
        StatementsAnalyzer $statements_analyzer,
        ?CodeLocation $code_location,
    ): void {
        if (!$is_absent && !$is_not_set) {
            return;
        }

        $key_parts = self::breakUpPathIntoParts($key);

        $array_key = $key_parts[count($key_parts) - 2] ?? '';
        $base_key_parts = array_slice($key_parts, 0, -3);

        // the array is a variable or a property, not an offset of another array
        if (count($key_parts) < 4
            || $key_parts[count($key_parts) - 3] !== '['
            || $key_parts[count($key_parts) - 1] !== ']'
            || in_array('[', $base_key_parts, true)
        ) {
            return;
        }

        $base_key = implode('', $base_key_parts);

        if (!isset($existing_types[$base_key])) {
            return;
        }

        // isset() of an offset of a property read through __get() asks __isset() first, which may say it isn't set
        if (!$is_absent
            && self::isReadThroughMagicGetter($statements_analyzer->codebase, $base_key, $existing_types)
        ) {
            return;
        }

        $literal_offset = ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($array_key);

        if ($literal_offset === null) {
            return;
        }

        $offset = is_string($literal_offset) ? TLiteralString::make($literal_offset) : new TLiteralInt($literal_offset);

        $base_type = $existing_types[$base_key];
        $new_base_type = $base_type;
        $atomic_types = [];
        $shape_changed = false;

        foreach ($base_type->getAtomicTypes() as $atomic_type) {
            $property = $atomic_type instanceof TKeyedArray
                ? $atomic_type->properties[$offset->value] ?? null
                : null;

            if ($property === null || (!$is_absent && self::mayHoldNull($property))) {
                $atomic_types[] = $atomic_type;

                continue;
            }

            // a shape that always has the offset can't be the array
            if (!$property->possibly_undefined) {
                $shape_changed = true;

                continue;
            }

            // with a fallback, dropping the offset would let the fallback type stand for it
            if ($atomic_type instanceof TKeyedArray
                && !$atomic_type->is_list
                && !$atomic_type->fallback_params
            ) {
                $properties = $atomic_type->properties;
                unset($properties[$offset->value]);

                if ($properties !== []) {
                    $atomic_type = $atomic_type->setProperties($properties);
                } else {
                    $atomic_type = new TArray([new Union([new TNever()]), new Union([new TNever()])]);
                }

                $shape_changed = true;
            }

            $atomic_types[] = $atomic_type;
        }

        // where no shape can be the array, it keeps its type
        $shape_changed = $shape_changed && $atomic_types;

        // the array changes only where its shape loses the offset
        if ($shape_changed) {
            $new_base_type = $new_base_type->setTypes($atomic_types);
        }

        $graph = $statements_analyzer->taint_flow_graph;

        if ($graph && $code_location && $base_type->parent_nodes) {
            $path_type = ArrayAssignmentAnalyzer::getOverwritePathType($base_type, $offset);

            // only an array surely holds nothing under the offset then
            if ($path_type !== '=') {
                $removal = DataFlowNode::getForAssignment($base_key . ' without ' . $array_key, $code_location);
                $parent_nodes = [];

                // one node per parent node, so that merging the array back with what it was before the check
                // keeps that only (see DataFlowNode::combineParentNodes())
                foreach ($base_type->parent_nodes as $parent_node) {
                    $node = DataFlowNode::getForKeyRemoval($parent_node, $removal);

                    if ($node !== $parent_node) {
                        $graph->addNode($node);
                        $graph->addPath($parent_node, $node, $path_type);
                    }

                    $parent_nodes[$node->id] = $node;
                }

                $new_base_type = $new_base_type->setParentNodes($parent_nodes);
            }
        }

        if ($new_base_type !== $base_type) {
            $existing_types[$base_key] = $new_base_type;

            // what the array holds under its other offsets stays known where only its data flow changed
            if ($shape_changed) {
                $changed_var_ids[$base_key] = true;
            }
        }
    }

    /**
     * The assertion that the value is null, or is not, among those that all hold
     *
     * @param array<array<Assertion>> $assertions
     * @psalm-pure
     */
    private static function getNullCheck(array $assertions): ?Assertion
    {
        foreach ($assertions as $alternatives) {
            foreach ($alternatives as $assertion) {
                if (count($alternatives) === 1 && $assertion->getAtomicType() instanceof TNull) {
                    return $assertion;
                }
            }
        }

        return null;
    }

    /**
     * Whether this is a property of `$this` that is null where the method has not set it
     *
     * @psalm-capabilities read-props
     */
    private static function startsAsNull(
        string $key,
        ?Union $this_type,
        StatementsAnalyzer $statements_analyzer,
    ): bool {
        return $this_type !== null
            && preg_match('/^\$this->([\w\x80-\xff]+)$/D', $key, $matches) === 1
            && InstancePropertyFetchAnalyzer::startsAsNull($statements_analyzer, $this_type, $matches[1]);
    }

    /**
     * A template stands for any type its bound contains, null too where the bound is mixed
     *
     * @internal
     * @psalm-pure
     */
    public static function mayHoldNull(Union $type): bool
    {
        if ($type->isNullable()) {
            return true;
        }

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TConditional
                || ($atomic_type instanceof TMixed && !$atomic_type instanceof TNonEmptyMixed)
                || ($atomic_type instanceof TTemplateParam
                    && !$atomic_type->extra_types
                    && self::mayHoldNull($atomic_type->as))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The negation of a single assertion on a single key is the negated assertion on that key. The negation of
     * several is an alternative, which says nothing of each of them.
     *
     * @param array<string, list<list<Assertion>>> $assertions
     * @return array<string, list<list<Assertion>>>
     * @psalm-pure
     */
    private static function negateNestedAssertions(array $assertions): array
    {
        if (count($assertions) !== 1) {
            return [];
        }

        $key = array_key_first($assertions);
        $key_assertions = $assertions[$key];

        if (count($key_assertions) !== 1 || count($key_assertions[0]) !== 1) {
            return [];
        }

        return [$key => [[$key_assertions[0][0]->getNegation()]]];
    }

    /**
     * What the assertions leave of the type, null if it can't pass them
     *
     * @param array<array<int, Assertion>> $new_type_parts
     * @param array<string, array<string, Union>> $template_type_map
     */
    private static function narrowItem(
        Union $item_type,
        array $new_type_parts,
        string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        bool $negated,
    ): ?Union {
        foreach ($new_type_parts as $new_type_part_parts) {
            $orred_type = null;

            foreach ($new_type_part_parts as $new_type_part_part) {
                if ($new_type_part_part instanceof NestedAssertions) {
                    $new_type_part_part = new Truthy();
                } elseif ($new_type_part_part instanceof NotNestedAssertions) {
                    $new_type_part_part = new Falsy();
                }

                $failed_reconciliation = self::RECONCILIATION_OK;

                $candidate = AssertionReconciler::reconcile(
                    $new_type_part_part,
                    $item_type,
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                    null,
                    [],
                    $failed_reconciliation,
                    $negated,
                );

                // an assertion that the type fails may still give the asserted type
                if ($failed_reconciliation !== self::RECONCILIATION_EMPTY
                    && !$candidate->isUnionEmpty()
                    && !$candidate->isNever()
                ) {
                    $orred_type = Type::combineUnionTypes($candidate, $orred_type, $statements_analyzer->getCodebase());
                }
            }

            if ($orred_type === null) {
                return null;
            }

            $item_type = $orred_type;
        }

        return $item_type;
    }

    /**
     * Whether an offset an array lacks passes the assertions: it reads as null, but fails an assertion that it exists
     *
     * @param array<array<int, Assertion>> $new_type_parts
     * @param array<string, array<string, Union>> $template_type_map
     */
    private static function missingOffsetPassesAssertions(
        array $new_type_parts,
        string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        bool $negated,
    ): bool {
        $parts_for_null = [];

        foreach ($new_type_parts as $new_type_part_parts) {
            $alternatives = [];

            foreach ($new_type_part_parts as $new_type_part_part) {
                if ($new_type_part_part instanceof ArrayKeyDoesNotExist) {
                    continue 2;
                }

                if (!$new_type_part_part instanceof ArrayKeyExists) {
                    $alternatives[] = $new_type_part_part;
                }
            }

            if ($alternatives === []) {
                return false;
            }

            $parts_for_null[] = $alternatives;
        }

        return self::nullPassesAssertions(
            $parts_for_null,
            $key,
            $statements_analyzer,
            $inside_loop,
            $template_type_map,
            $negated,
        );
    }

    /**
     * @param array<array<int, Assertion>> $new_type_parts
     * @param array<string, array<string, Union>> $template_type_map
     */
    private static function nullPassesAssertions(
        array $new_type_parts,
        string $key,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        array $template_type_map,
        bool $negated,
    ): bool {
        foreach ($new_type_parts as $new_type_part_parts) {
            $passes = false;

            foreach ($new_type_part_parts as $new_type_part_part) {
                // what a nested assertion says of the variable is not known here
                if ($new_type_part_part instanceof NestedAssertions
                    || $new_type_part_part instanceof NotNestedAssertions
                ) {
                    $passes = true;

                    break;
                }

                $failed_reconciliation = self::RECONCILIATION_OK;

                $null_candidate = AssertionReconciler::reconcile(
                    $new_type_part_part,
                    Type::getNull(),
                    $key,
                    $statements_analyzer,
                    $inside_loop,
                    $template_type_map,
                    null,
                    [],
                    $failed_reconciliation,
                    $negated,
                );

                // an assertion that null fails may still give the asserted type (`instanceof Exception`)
                if ($failed_reconciliation !== self::RECONCILIATION_EMPTY
                    && ($null_candidate->isNullable() || $null_candidate->hasMixed())
                ) {
                    $passes = true;

                    break;
                }
            }

            if (!$passes) {
                return false;
            }
        }

        return true;
    }

    /**
     * Where isset() is negated, an offset of an array is not set, is null, or holds what the other alternatives of
     * the clause say: the array gets that type for it, optional where the offset may be missing and no other clause
     * says it exists. Returns null where this tells nothing about the array.
     *
     * @param  list<string>          $key_parts
     * @param  array<string, Union>  $existing_types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getPossiblyUnsetArrayValue(
        array $key_parts,
        array $existing_types,
        Union $result_type,
        bool $offset_exists,
    ): ?Union {
        if (count($key_parts) < 4 || $key_parts[count($key_parts) - 1] !== ']') {
            return null;
        }

        $array_key = $key_parts[count($key_parts) - 2];
        $base_key = implode('', array_slice($key_parts, 0, -3));

        // the base of a nested offset may be missing too where isset() is false
        if (str_ends_with($base_key, ']') || !isset($existing_types[$base_key])) {
            return null;
        }

        $offset = ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($array_key);

        if ($offset === null) {
            return null;
        }

        $offset_type = null;
        $possibly_undefined = false;
        $is_generic = false;

        foreach ($existing_types[$base_key]->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                // a list that has an offset has all the offsets before it, a list that may not have it says nothing
                if ($atomic_type->is_list) {
                    return null;
                }

                if (isset($atomic_type->properties[$offset])) {
                    $value_type = $atomic_type->properties[$offset];
                    $possibly_undefined = $possibly_undefined || $value_type->possibly_undefined;
                } elseif ($atomic_type->fallback_params) {
                    $value_type = $atomic_type->fallback_params[1];
                    $possibly_undefined = true;
                } else {
                    $possibly_undefined = true;
                    continue;
                }
            } elseif ($atomic_type instanceof TArray) {
                // a shape with only an optional offset can't say the array is not empty
                if ($atomic_type instanceof TNonEmptyArray) {
                    return null;
                }

                $value_type = $atomic_type->type_params[1];
                $possibly_undefined = true;
                $is_generic = true;
            } elseif ($atomic_type instanceof TNull) {
                continue;
            } else {
                // an assignment to an offset of a value that may not be an array leaves the array type as it is
                return null;
            }

            $offset_type = $offset_type ? Type::combineUnionTypes($offset_type, $value_type) : $value_type;
        }

        if ($offset_type === null) {
            return null;
        }

        // an offset that can hold null may be null where isset() is false, also when it is optional (the reconciled
        // type then reads it as not set); one that can't is not set there. A mixed type stands for null already.
        if (($offset_type->isNullable() || $offset_type->hasMixed()) && !$result_type->hasMixed()) {
            $result_type = Type::combineUnionTypes($result_type, Type::getNull());
        } elseif ($result_type->isNullable()) {
            $builder = $result_type->getBuilder();
            $builder->removeType('null');

            if ($builder->isUnionEmpty()) {
                return null;
            }

            $result_type = $builder->freeze();
        }

        // that an offset of a generic array is missing, null or any mixed value is nothing new: as an optional one, a
        // read of it after the branches would be possibly undefined
        $mixed_type = $result_type->getAtomicTypes()['mixed'] ?? null;
        if ($result_type->isNever()
            || ($is_generic
                && !$offset_exists
                && ($result_type->isNull() || ($mixed_type !== null && $mixed_type::class === TMixed::class)))
        ) {
            return null;
        }

        return $result_type->setPossiblyUndefined($possibly_undefined && !$offset_exists);
    }

    /**
     * Narrows a union of shapes by what is known of one offset: a shape that cannot have the offset so is left out.
     * Returns false where the array is no union of shapes, or the offset is not a literal. $not_set and
     * $key_does_not_exist hold where the negated isset() or array_key_exists() is a clause of its own, $may_be_unset
     * also where it is one alternative of a clause.
     *
     * @param  list<string>          $key_parts
     * @param  array<string, Union>  $existing_types
     * @param  array<string, bool>   $changed_var_ids
     * @param  Closure(): bool       $missing_offset_passes whether a shape without the offset passes the assertions
     * @param (Closure(Union): ?Union)|null $narrow_item
     */
    private static function adjustDisjointShapes(
        array $key_parts,
        array &$existing_types,
        array &$changed_var_ids,
        Union $result_type,
        bool $not_set,
        bool $key_does_not_exist,
        bool $may_be_unset,
        Codebase $codebase,
        Closure $missing_offset_passes,
        ?Closure $narrow_item = null,
        bool $result_includes_object_offsets = true,
    ): bool {
        if (count($key_parts) < 4) {
            return false;
        }

        $array_key = $key_parts[count($key_parts) - 2];
        $base_key_parts = array_slice($key_parts, 0, -3);
        $base_key = implode('', $base_key_parts);
        $base_type = $existing_types[$base_key] ?? null;
        $base_atomic_type = $base_type?->getAtomicTypes()['array'] ?? null;

        if (!$base_type
            || !$base_atomic_type instanceof TKeyedArray
            || !$base_atomic_type->hasDisjointMembers()
        ) {
            return false;
        }

        $offset = ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($array_key);

        if ($offset === null) {
            return false;
        }

        if (!$may_be_unset && $result_type->isNever()) {
            return false;
        }

        $missing_passes = null;
        $shapes = [];
        foreach ($base_atomic_type->getDisjointMembers() as $shape) {
            if (!$shape instanceof TKeyedArray || !isset($shape->properties[$offset])) {
                if ($may_be_unset
                    || $result_type->possibly_undefined
                    || ($missing_passes ??= $missing_offset_passes())
                ) {
                    $shapes[] = $shape;
                }
                continue;
            }

            $property = $shape->properties[$offset];

            // the offset may be unset or null here, and so is not narrowed by the other alternatives
            if ($may_be_unset && !$not_set && !$key_does_not_exist
                && ($property->possibly_undefined || self::mayHoldNull($property))
            ) {
                $shapes[] = $shape;
                continue;
            }

            if ($not_set || $key_does_not_exist) {
                if ($not_set && self::mayHoldNull($property)) {
                    $properties = $shape->properties;
                    $properties[$offset] = Type::getNull()->setPossiblyUndefined($property->possibly_undefined);
                    $shapes[] = $shape->setProperties($properties);
                } elseif ($property->possibly_undefined) {
                    $properties = $shape->properties;
                    unset($properties[$offset]);
                    $shapes[] = $properties !== [] ? $shape->setProperties($properties) : Type::getEmptyArrayAtomic();
                }
                continue;
            }

            // where the shape lacks an optional offset, it is kept without it
            $passes_without_offset = $property->possibly_undefined
                && ($missing_passes ??= $missing_offset_passes());

            $properties = $shape->properties;
            // shapes that only differ by the bound of a template are taken for the same one where branches join
            $common_type = !UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $property, $result_type)
                ? null
                : ($property->hasTemplate()
                    && UnionTypeComparator::isContainedBy(
                        $codebase,
                        $property,
                        $result_type,
                        allow_float_int_equality: false,
                    )
                    ? $property
                    : self::getItemTypeAmong($codebase, $property, $result_type, $narrow_item));

            if ($common_type === null) {
                if ($passes_without_offset) {
                    unset($properties[$offset]);
                    $shapes[] = $properties !== [] ? $shape->setProperties($properties) : Type::getEmptyArrayAtomic();
                }
                continue;
            }

            $properties[$offset] = $common_type->setPossiblyUndefined(
                ($property->possibly_undefined && $result_type->possibly_undefined) || $passes_without_offset,
            );
            $shapes[] = $shape->setProperties($properties);
        }

        $new_base_type = (!$may_be_unset && $result_includes_object_offsets
            ? self::narrowDomCollectionsByOffset($codebase, $base_type, $result_type)
            : $base_type)->getBuilder();
        $new_base_type->removeType('array');

        if ($shapes !== []) {
            foreach (TypeCombiner::combine($shapes, $codebase)->getAtomicTypes() as $atomic_type) {
                $new_base_type->addType($atomic_type);
            }
        }

        if (!$may_be_unset) {
            foreach (self::getTypesWithoutOffset($base_type, $result_type) as $type_key) {
                $new_base_type->removeType($type_key);
            }
        }

        $new_base_type = $new_base_type->isUnionEmpty() ? Type::getNever() : $new_base_type->freeze();

        self::setTypeOfAdjustedArray(
            $base_key_parts,
            $base_key,
            $array_key,
            $existing_types,
            $changed_var_ids,
            $new_base_type,
            false,
            $codebase,
        );

        return true;
    }

    /**
     * The shape with the type of the offset, a list with the items up to the offset. Null for a list spelled out up
     * to an offset past the size of a shaped array.
     *
     * @psalm-capabilities read-props
     */
    private static function setOffsetOfShape(
        TKeyedArray $shape,
        int|string $offset,
        Union $offset_type,
        bool $is_one_of_several_keys,
        bool $offset_is_set,
        ?int $last_list_offset_set,
    ): TKeyedArray|TArray|null {
        $properties = $shape->properties;

        // only one of the keys the offset can be holds what the assertion says, and which one is not known: the
        // items it may be keep the types they have
        if (!$is_one_of_several_keys) {
            $properties[$offset] = $offset_type;
        } elseif (!isset($properties[$offset])) {
            // a list has the item at the smallest key whichever key the offset is
            $properties[$offset] = $shape->is_list
                && $shape->fallback_params
                && $last_list_offset_set !== null
                && ArrayAnalyzer::getLiteralArrayKeyInt($offset) === $last_list_offset_set
                ? $shape->fallback_params[1]
                : $offset_type;
        }

        if (!$shape->is_list) {
            return $shape->setProperties($properties);
        }

        $int_offset = ArrayAnalyzer::getLiteralArrayKeyInt($offset);

        if ($int_offset !== false && $int_offset > Config::getInstance()->max_shaped_array_size) {
            return null;
        }

        if ($offset_is_set && $last_list_offset_set !== null) {
            for ($x = 0; $x <= $last_list_offset_set; $x++) {
                if (isset($properties[$x]) && $properties[$x]->possibly_undefined) {
                    $properties[$x] = $properties[$x]->isNever()
                        && $shape->fallback_params
                        ? $shape->fallback_params[1]
                        : $properties[$x]->setPossiblyUndefined(false);
                }
            }
        }

        if ($int_offset !== false && ($int_offset === 0 || isset($properties[$int_offset - 1]))) {
            return $shape->setProperties($properties);
        }

        if ($shape->fallback_params && $int_offset !== false) {
            $fallback = $shape->fallback_params[1];
            for ($x = 0; $x < $int_offset; $x++) {
                $properties[$x] ??= $fallback->setPossiblyUndefined(
                    $last_list_offset_set === null || $x > $last_list_offset_set,
                );
            }
            ksort($properties);

            return $shape->setProperties($properties);
        }

        // This should actually be a paradox
        return TKeyedArray::make(
            $properties,
            null,
            $shape->fallback_params,
            false,
            $shape->from_docblock,
        );
    }

    /**
     * $value_may_stand_for_a_missing_offset holds where the value may be the null of an offset the array doesn't
     * have: the array gets the offset as an optional one, and a non-empty generic array keeps its type
     *
     * @param  string[]                  $key_parts
     * @param  array<string, Union>  $existing_types
     * @param  array<string, bool>       $changed_var_ids
     * @param (Closure(Union): ?Union)|null $narrow_item
     */
    private static function adjustTKeyedArrayType(
        array $key_parts,
        array &$existing_types,
        array &$changed_var_ids,
        Union $result_type,
        bool $value_may_stand_for_a_missing_offset,
        Codebase $codebase,
        ?Closure $narrow_item = null,
        bool $result_includes_object_offsets = true,
    ): void {
        $original_key_parts = $key_parts;
        array_pop($key_parts);
        $array_key = array_pop($key_parts);
        array_pop($key_parts);

        if ($array_key === null) {
            throw new UnexpectedValueException('Not expecting null array key');
        }

        $base_key = implode('', $key_parts);

        self::adjustDomCollectionOffsetType(
            $key_parts,
            $base_key,
            $array_key,
            $existing_types,
            $changed_var_ids,
            $result_type,
            $codebase,
            $result_includes_object_offsets,
            $value_may_stand_for_a_missing_offset,
        );

        $array_key_offsets = [];
        if (str_starts_with($array_key, '$')) {
            if (!isset($existing_types[$array_key])) {
                return;
            }
            $t = $existing_types[$array_key];
            foreach ($t->getAtomicTypes() as $lit) {
                if ($lit instanceof TLiteralInt || $lit instanceof TLiteralString) {
                    $array_key_offsets []= $lit->value;
                    continue;
                }
                return;
            }
        } else {
            $literal_offset = ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($array_key);

            // the value of a constant such as `static::class` isn't known
            if ($literal_offset === null) {
                return;
            }

            $array_key_offsets []= $literal_offset;
        }

        $key_is_set = !$result_type->possibly_undefined && !$result_type->isNever();
        $last_list_offset_set = $value_may_stand_for_a_missing_offset
            || (count($array_key_offsets) === 1 ? $result_type->isNever() : !$key_is_set)
            ? null
            : self::getLastListOffsetSet($array_key_offsets);

        $result_type = $result_type->setPossiblyUndefined(
            $result_type->possibly_undefined || count($array_key_offsets) > 1,
        );

        foreach ($array_key_offsets as $array_key_offset) {
            if (isset($existing_types[$base_key])) {
                foreach ($existing_types[$base_key]->getAtomicTypes() as $base_atomic_type) {
                    // the array that has the offset is the one the template is bound by
                    if ($base_atomic_type instanceof TTemplateParam && !$base_atomic_type->as->isMixed()) {
                        $new_base_type = self::getTypeWithAdjustedTemplateBound(
                            $original_key_parts,
                            $base_key,
                            $existing_types[$base_key],
                            $base_atomic_type,
                            $result_type,
                            $value_may_stand_for_a_missing_offset,
                            $codebase,
                            $narrow_item,
                        );

                        if ($new_base_type === null) {
                            continue;
                        }

                        self::setTypeOfAdjustedArray(
                            $key_parts,
                            $base_key,
                            $array_key,
                            $existing_types,
                            $changed_var_ids,
                            $new_base_type,
                            $value_may_stand_for_a_missing_offset,
                            $codebase,
                        );
                        break;
                    }

                    if (($base_atomic_type instanceof TKeyedArray
                        || ($base_atomic_type instanceof TArray && !$base_atomic_type->isEmptyArray())
                        || $base_atomic_type instanceof TClassStringMap)
                        // an offset the array doesn't declare is what its value type says already where it may be
                        // missing: as an optional one, a later read of it would be possibly undefined
                        && (!$value_may_stand_for_a_missing_offset
                            || ($base_atomic_type instanceof TKeyedArray
                                && isset($base_atomic_type->properties[$array_key_offset])))
                    ) {
                        // a list has no negative key, so the offset is one of the others
                        if ($base_atomic_type instanceof TKeyedArray
                            && $base_atomic_type->is_list
                            && count($array_key_offsets) > 1
                            && ($int_array_key_offset = ArrayAnalyzer::getLiteralArrayKeyInt($array_key_offset))
                                !== false
                            && $int_array_key_offset < 0
                        ) {
                            break;
                        }

                        $new_base_type = $existing_types[$base_key];

                        $offset_type = self::getOffsetTypeOfArray(
                            $base_atomic_type,
                            $array_key_offset,
                            count($array_key_offsets) === 1,
                            $result_type,
                        );

                        $offset_is_set = $offset_type === $result_type
                            ? $key_is_set
                            : !$offset_type->possibly_undefined && !$offset_type->isNever();

                        // the offset was read from the other types of the union too: the array only gets what its own
                        // items can be
                        $offset_is_never_set = false;
                        $item_type = self::hasOtherNonNullType($new_base_type, $base_atomic_type)
                            ? self::getItemType($base_atomic_type, $array_key_offset)
                            : null;

                        if ($item_type !== null && !$offset_type->isNever()) {
                            // which of several keys the offset is isn't known: the item keeps its type
                            $common_type = count($array_key_offsets) > 1
                                ? $item_type
                                : self::getItemTypeAmong($codebase, $item_type, $offset_type, $narrow_item);

                            if ($common_type === null) {
                                $may_be_missing = $offset_type->possibly_missing_offset
                                    || !self::isSetAndNotNull($offset_type);

                                // an array that lacks the offset passes the assertions, its other items say nothing
                                if ($may_be_missing
                                    && !($base_atomic_type instanceof TKeyedArray
                                        && isset($base_atomic_type->properties[$array_key_offset]))
                                ) {
                                    break;
                                }

                                $offset_is_never_set = !$may_be_missing;
                                $offset_is_set = false;
                                $offset_type = $offset_type->setPossiblyUndefined($may_be_missing);
                                $common_type = Type::getNever();
                            }

                            $offset_type = $offset_type->setTypes($common_type->getAtomicTypes());
                        }

                        // a key the array always has cannot be left without a value: no array of that shape can be
                        $shape_is_impossible = $offset_is_never_set
                            || ($base_atomic_type instanceof TKeyedArray
                                && count($array_key_offsets) === 1
                                && $offset_type->isNever()
                                && isset($base_atomic_type->properties[$array_key_offset])
                                && !$base_atomic_type->properties[$array_key_offset]->possibly_undefined);

                        if ($shape_is_impossible) {
                            // the array is left out below
                        } elseif ($base_atomic_type instanceof TArray) {
                            // where a missing offset passes the assertions (a falsy one), the array may lack it: it
                            // stays what it was, unless the offset is optional already (`!isset()`)
                            if (!$result_type->possibly_missing_offset || $result_type->possibly_undefined) {
                                $fallback_key_type = $base_atomic_type->type_params[0];
                                $fallback_value_type = $base_atomic_type->type_params[1];

                                $base_atomic_type = TKeyedArray::make(
                                    [
                                    $array_key_offset => $offset_type,
                                    ],
                                    null,
                                    $fallback_key_type->isNever() ? null : [$fallback_key_type, $fallback_value_type],
                                );
                            }
                        } elseif ($base_atomic_type instanceof TClassStringMap) {
                            // do nothing
                        } else {
                            $base_atomic_type = self::setOffsetOfShape(
                                $base_atomic_type,
                                $array_key_offset,
                                $offset_type,
                                count($array_key_offsets) > 1,
                                $offset_is_set,
                                $last_list_offset_set,
                            );

                            if ($base_atomic_type === null) {
                                continue;
                            }
                        }

                        $new_base_type_builder = $new_base_type->getBuilder();

                        if ($shape_is_impossible) {
                            $new_base_type_builder->removeType($base_atomic_type->getKey());
                        } else {
                            $new_base_type_builder->addType($base_atomic_type);
                        }

                        if (count($array_key_offsets) === 1) {
                            foreach (self::getTypesWithoutOffset($new_base_type, $result_type) as $type_key) {
                                $new_base_type_builder->removeType($type_key);
                            }
                        }

                        $new_base_type = $new_base_type_builder->isUnionEmpty()
                            ? Type::getNever()
                            : $new_base_type_builder->freeze();

                        self::setTypeOfAdjustedArray(
                            $key_parts,
                            $base_key,
                            $array_key,
                            $existing_types,
                            $changed_var_ids,
                            $new_base_type,
                            $value_may_stand_for_a_missing_offset,
                            $codebase,
                        );
                        break;
                    }
                }
            }
        }
    }

    /**
     * A value assertion can narrow a DOM collection or a ResourceBundle even when it says nothing about any one
     * array key.
     *
     * @param string[] $key_parts
     * @param array<string, Union> $existing_types
     * @param array<string, bool> $changed_var_ids
     */
    private static function adjustDomCollectionOffsetType(
        array $key_parts,
        string $base_key,
        string $array_key,
        array &$existing_types,
        array &$changed_var_ids,
        Union $result_type,
        Codebase $codebase,
        bool $result_includes_object_offsets,
        bool $value_may_stand_for_a_missing_offset,
    ): void {
        if (!$result_includes_object_offsets
            || $value_may_stand_for_a_missing_offset
            || !isset($existing_types[$base_key])
        ) {
            return;
        }

        $base_type = $existing_types[$base_key];
        $narrowed_base_type = self::narrowDomCollectionsByOffset($codebase, $base_type, $result_type);

        if ($narrowed_base_type !== $base_type) {
            self::setTypeOfAdjustedArray(
                $key_parts,
                $base_key,
                $array_key,
                $existing_types,
                $changed_var_ids,
                $narrowed_base_type,
                false,
                $codebase,
            );
        }
    }

    /**
     * Gives an array the type it was narrowed to by its offset $array_key, in the array it is itself an offset of too
     *
     * @param  string[]              $base_key_parts
     * @param  array<string, Union>  $existing_types
     * @param  array<string, bool>   $changed_var_ids
     */
    private static function setTypeOfAdjustedArray(
        array $base_key_parts,
        string $base_key,
        string $array_key,
        array &$existing_types,
        array &$changed_var_ids,
        Union $new_base_type,
        bool $value_may_stand_for_a_missing_offset,
        Codebase $codebase,
    ): void {
        $changed_var_ids[$base_key . '[' . $array_key . ']'] = true;

        if (str_ends_with($base_key, ']')) {
            self::adjustTKeyedArrayType(
                $base_key_parts,
                $existing_types,
                $changed_var_ids,
                $new_base_type,
                $value_may_stand_for_a_missing_offset,
                $codebase,
            );
        }

        $existing_types[$base_key] = $new_base_type;
    }

    /**
     * A list that has an offset has all the offsets before it: when the offset can be several keys, a list has all the
     * offsets up to the smallest one it can have
     *
     * @param list<int|string> $array_key_offsets
     * @psalm-pure
     */
    private static function getLastListOffsetSet(array $array_key_offsets): ?int
    {
        $last_list_offset_set = null;

        foreach ($array_key_offsets as $array_key_offset) {
            $int_array_key_offset = ArrayAnalyzer::getLiteralArrayKeyInt($array_key_offset);

            if ($int_array_key_offset === false) {
                return null;
            }

            if ($int_array_key_offset >= 0) {
                $last_list_offset_set = $last_list_offset_set === null
                    ? $int_array_key_offset
                    : min($last_list_offset_set, $int_array_key_offset);
            }
        }

        return $last_list_offset_set;
    }

    /**
     * The type of the array with the bound of its template adjusted for the offset, or null where that changes nothing
     *
     * @param string[] $key_parts
     * @param (Closure(Union): ?Union)|null $narrow_item
     */
    private static function getTypeWithAdjustedTemplateBound(
        array $key_parts,
        string $base_key,
        Union $base_type,
        TTemplateParam $template_type,
        Union $result_type,
        bool $value_may_stand_for_a_missing_offset,
        Codebase $codebase,
        ?Closure $narrow_item,
    ): ?Union {
        $bound_types = [$base_key => $template_type->as];
        $bound_changed_var_ids = [];

        self::adjustTKeyedArrayType(
            $key_parts,
            $bound_types,
            $bound_changed_var_ids,
            $result_type,
            $value_may_stand_for_a_missing_offset,
            $codebase,
            $narrow_item,
            result_includes_object_offsets: false,
        );

        if ($bound_changed_var_ids === []) {
            return null;
        }

        return $base_type->getBuilder()
            ->addType($template_type->replaceAs($bound_types[$base_key]))
            ->freeze();
    }

    /**
     * The type an offset the array is narrowed by gets in it
     *
     * @psalm-pure
     */
    private static function getOffsetTypeOfArray(
        Atomic $array_type,
        int|string $offset,
        bool $is_single_offset,
        Union $result_type,
    ): Union {
        if ($array_type instanceof TKeyedArray && $is_single_offset && isset($array_type->properties[$offset])) {
            return self::getNarrowedOffsetType($array_type->properties[$offset], $result_type);
        }

        return $result_type;
    }

    /**
     * Whether an offset or a property of the union may be read from another of its types than this one
     *
     * @psalm-pure
     */
    private static function hasOtherNonNullType(Union $type, Atomic $read_type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type !== $read_type && !$atomic_type instanceof TNull) {
                return true;
            }
        }

        return false;
    }

    /**
     * The type the array gives its item at the offset, null where it says nothing of it
     *
     * @psalm-pure
     */
    private static function getItemType(Atomic $array_type, int|string $offset): ?Union
    {
        if ($array_type instanceof TKeyedArray) {
            return $array_type->properties[$offset] ?? $array_type->fallback_params[1] ?? null;
        }

        return $array_type instanceof TArray ? $array_type->type_params[1] : null;
    }

    /**
     * What an item or a property can be when its value is one of $type, null if it can be none of it
     *
     * @param (Closure(Union): ?Union)|null $narrow_item
     */
    private static function getItemTypeAmong(
        Codebase $codebase,
        Union $item_type,
        Union $type,
        ?Closure $narrow_item,
    ): ?Union {
        // $type already is what the assertions leave of a mixed item
        if ($narrow_item !== null && !$item_type->hasMixed()) {
            $item_type = $narrow_item($item_type);

            if ($item_type === null) {
                return null;
            }
        }

        // an int isn't a float here, or `float|int` narrowed to `0|float` would keep the ints that aren't 0
        if (UnionTypeComparator::isContainedBy($codebase, $type, $item_type, allow_float_int_equality: false)) {
            return $type;
        }

        if (UnionTypeComparator::isContainedBy($codebase, $item_type, $type, allow_float_int_equality: false)) {
            return $item_type;
        }

        $common_type = Type::intersectUnionTypes($item_type, $type, $codebase, allow_float_int_equality: false);

        if ($common_type !== null) {
            return $common_type;
        }

        return UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $item_type, $type) ? $item_type : null;
    }

    /**
     * @psalm-pure
     */
    private static function isSetAndNotNull(Union $type): bool
    {
        return !$type->possibly_undefined && !$type->isNever() && !self::mayHoldNull($type);
    }

    /**
     * The keys of the types whose offset cannot be of type $offset_type: the offset of null is null, and the one of a
     * string is a string. The offset of an int, a float or a bool is null too, but the type of the offset leaves that
     * null out, so it does not tell whether the condition holds for them.
     *
     * @return list<string>
     * @psalm-pure
     */
    private static function getTypesWithoutOffset(Union $type, Union $offset_type): array
    {
        if (!self::isSetAndNotNull($offset_type)) {
            return [];
        }

        $offset_may_be_string = CastAnalyzer::mayBeString($offset_type);
        $type_keys = [];

        foreach ($type->getAtomicTypes() as $key => $atomic_type) {
            if ($atomic_type instanceof TNull || ($atomic_type instanceof TString && !$offset_may_be_string)) {
                $type_keys[] = $key;
            }
        }

        return $type_keys;
    }

    /**
     * An offset-value assertion rules out a DOM collection or a ResourceBundle if its declared item type cannot
     * satisfy it.
     */
    private static function narrowDomCollectionsByOffset(
        Codebase $codebase,
        Union $type,
        Union $offset_type,
    ): Union {
        if (!self::isSetAndNotNull($offset_type)) {
            return $type;
        }

        $narrowed_type = null;

        foreach ($type->getAtomicTypes() as $key => $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                $bound = self::narrowDomCollectionsByOffset($codebase, $atomic_type->as, $offset_type);
                if ($bound !== $atomic_type->as) {
                    $narrowed_type ??= $type->getBuilder();
                    $narrowed_type->removeType($key);
                    if (!$bound->isNever()) {
                        $narrowed_type->addType($atomic_type->replaceAs($bound));
                    }
                }
            } elseif ($atomic_type instanceof TNamedObject
                && ($declared_type = ArrayFetchAnalyzer::getDeclaredNativeOffsetType(
                    $codebase,
                    $atomic_type,
                )) !== null
                && !UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $declared_type, $offset_type)
            ) {
                $narrowed_type ??= $type->getBuilder();
                $narrowed_type->removeType($key);
            }
        }

        if ($narrowed_type === null) {
            return $type;
        }

        return $narrowed_type->isUnionEmpty() ? Type::getNever() : $narrowed_type->freeze();
    }

    /**
     * Reading an offset the array doesn't have gives null: the null the offset was narrowed to may stand for the
     * offset being unset, and only does where the offset can't hold null.
     *
     * @psalm-pure
     */
    private static function getNarrowedOffsetType(Union $offset_type, Union $result_type): Union
    {
        if (!$result_type->isNullable()) {
            return $result_type;
        }

        if (self::mayHoldNull($offset_type)) {
            return $result_type->setPossiblyUndefined(
                $result_type->possibly_undefined || $offset_type->possibly_undefined,
            );
        }

        $non_null_types = self::withoutNull($result_type);

        if ($non_null_types !== []) {
            return $result_type->setTypes($non_null_types)->setPossiblyUndefined($offset_type->possibly_undefined);
        }

        // the offset is not set, which tells nothing of its value
        return $offset_type->possibly_undefined ? $offset_type : Type::getNever();
    }

    /**
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function withoutNull(Union $type): array
    {
        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNull) {
                $atomic_types[] = $atomic_type;
            }
        }

        return $atomic_types;
    }

    /**
     * @psalm-pure
     */
    private static function canAddPropertyToShape(Atomic $type): bool
    {
        return $type::class === TObject::class
            || ($type instanceof TObjectWithProperties && $type->properties !== []);
    }

    /**
     * Narrowing `$obj->prop` also narrows `prop` in the object shape of `$obj`.
     *
     * @param list<string> $key_parts
     * @param array<string, Union> $existing_types
     * @param array<string, bool> $changed_var_ids
     * @param (Closure(Union): ?Union)|null $narrow_item
     */
    private static function adjustTObjectWithPropertiesType(
        array $key_parts,
        array &$existing_types,
        array &$changed_var_ids,
        Union $result_type,
        Codebase $codebase,
        ?Closure $narrow_item = null,
    ): void {
        $property_name = array_pop($key_parts);
        $divider = array_pop($key_parts);

        if ($divider !== '->' || $property_name === null || !$key_parts) {
            return;
        }

        $base_key = implode('', $key_parts);

        if (!isset($existing_types[$base_key])) {
            return;
        }

        $base_type = $existing_types[$base_key];
        $result_type = $result_type->setPossiblyUndefined(false);
        // the property of null is null
        $base_may_be_null = self::mayHoldNull($result_type);
        $has_shape = false;

        // an object has the properties its type doesn't name too, of any type
        $adds_property = !$result_type->hasMixed() && !$result_type->isNever();

        foreach ($base_type->getAtomicTypes() as $base_atomic_type) {
            $has_shape = $has_shape
                || ($base_atomic_type instanceof TObjectWithProperties
                    && isset($base_atomic_type->properties[$property_name]))
                || ($adds_property && self::canAddPropertyToShape($base_atomic_type));
        }

        if (!$has_shape) {
            return;
        }

        $new_atomic_types = [];
        $changed = false;

        foreach ($base_type->getAtomicTypes() as $base_atomic_type) {
            if ($base_atomic_type instanceof TNull && !$base_may_be_null) {
                $changed = true;

                continue;
            }

            if ($adds_property
                && self::canAddPropertyToShape($base_atomic_type)
                && !isset($base_atomic_type->properties[$property_name])
            ) {
                $new_atomic_types[] = $base_atomic_type instanceof TObjectWithProperties
                    ? $base_atomic_type
                        ->setProperties([...$base_atomic_type->properties, $property_name => $result_type])
                        ->setNarrowedFrom([...$base_atomic_type->narrowed_from, $property_name => Type::getMixed()])
                    : new TObjectWithProperties(
                        [$property_name => $result_type],
                        [],
                        [],
                        $base_atomic_type->from_docblock,
                        [$property_name => Type::getMixed()],
                    );
                $changed = true;

                continue;
            }

            if (!$base_atomic_type instanceof TObjectWithProperties
                || !isset($base_atomic_type->properties[$property_name])
            ) {
                $new_atomic_types[] = $base_atomic_type;

                continue;
            }

            $narrowed_type = $result_type;

            // where the property can't hold null, the null it was narrowed to is that of a null object
            if ($result_type->isNullable() && !self::mayHoldNull($base_atomic_type->properties[$property_name])) {
                $non_null_types = self::withoutNull($result_type);

                if ($non_null_types === []) {
                    $new_atomic_types[] = $base_atomic_type;

                    continue;
                }

                $narrowed_type = $result_type->setTypes($non_null_types);
            }

            // the property was read from the other objects of the union too
            if (!$narrowed_type->isNever() && self::hasOtherNonNullType($base_type, $base_atomic_type)) {
                $common_type = self::getItemTypeAmong(
                    $codebase,
                    $base_atomic_type->properties[$property_name],
                    $narrowed_type,
                    $narrow_item,
                );

                if ($common_type === null) {
                    // an object without the property may pass the assertions
                    if ($base_may_be_null && $base_atomic_type->properties[$property_name]->possibly_undefined) {
                        $new_atomic_types[] = $base_atomic_type;
                    } else {
                        $changed = true;
                    }

                    continue;
                }

                $narrowed_type = $narrowed_type->setTypes($common_type->getAtomicTypes());
            }

            if (!$base_atomic_type->properties[$property_name]->equals($narrowed_type)) {
                $properties = $base_atomic_type->properties;
                $narrowed_from = $base_atomic_type->narrowed_from;
                $narrowed_from[$property_name] ??= $properties[$property_name];
                $properties[$property_name] = $narrowed_type;
                $base_atomic_type = $base_atomic_type->setProperties($properties)->setNarrowedFrom($narrowed_from);
                $changed = true;
            }

            $new_atomic_types[] = $base_atomic_type;
        }

        if (!$changed || !$new_atomic_types) {
            return;
        }

        $new_base_type = $base_type->setTypes($new_atomic_types);
        $existing_types[$base_key] = $new_base_type;
        $changed_var_ids[$base_key . '->' . $property_name] = true;

        self::adjustTObjectWithPropertiesType(
            $key_parts,
            $existing_types,
            $changed_var_ids,
            $new_base_type,
            $codebase,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    protected static function refineArrayKey(Union $key_type): Union
    {
        return ArrayType::refineKeyType($key_type);
    }

    /**
     * The taints a value can't hold once the checks of $new_type_parts passed, whatever it was before
     *
     * @param array<array<Assertion>> $new_type_parts
     * @psalm-pure
     */
    private static function getTaintsRemovedByChecks(array $new_type_parts, int $input_taints): int
    {
        $removed_taints = 0;

        foreach ($new_type_parts as $alternatives) {
            $removed_by_alternatives = $input_taints;

            foreach ($alternatives as $alternative) {
                $removed_by_alternatives &= self::getTaintsRemovedByCheck($alternative, $input_taints);
            }

            $removed_taints |= $alternatives === [] ? 0 : $removed_by_alternatives;
        }

        return $removed_taints;
    }

    /**
     * Whether a check compares the value with one that may be something else than its type says
     *
     * @param array<array<Assertion>> $new_type_parts
     * @psalm-pure
     */
    private static function checksTypeVariable(array $new_type_parts): bool
    {
        foreach ($new_type_parts as $alternatives) {
            foreach ($alternatives as $alternative) {
                if ($alternative instanceof InArray
                    ? $alternative->type->isFromTypeVariable()
                    : $alternative->getAtomicType()?->isFromTypeVariable() === true
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function getTaintsRemovedByCheck(Assertion $assertion, int $input_taints): int
    {
        if ($assertion instanceof InArray) {
            $checked_type = $assertion->type;
        } elseif ($assertion instanceof IsType
            || $assertion instanceof IsIdentical
            || $assertion instanceof IsLooselyEqual
        ) {
            $checked_type = new Union([$assertion->type]);
        } else {
            return 0;
        }

        // a numeric string, such as one ending with spaces, can loosely equal another one or a number
        if (!$assertion instanceof IsType && !$assertion instanceof IsIdentical) {
            foreach ($checked_type->getAtomicTypes() as $atomic_type) {
                if (!$atomic_type instanceof TLiteralString || is_numeric($atomic_type->value)) {
                    return 0;
                }
            }
        }

        return $checked_type->getTaintsToRemove($input_taints);
    }

    /**
     * The taints a value can't carry once it matches the patterns of $new_type_parts (see MatchesPattern): those
     * of a pattern it must match, or that every alternative of a clause removes: another pattern, or a check only a
     * value that can't carry them passes (`$x === '' || preg_match('/^[a-z]+$/D', $x)`). With $while_whole, those it
     * can't carry as long as it stays whole, but for those it can't carry at all.
     *
     * @param array<array<Assertion>> $new_type_parts
     * @psalm-pure
     */
    private static function getTaintsRemovedByPatterns(
        array $new_type_parts,
        ?Union $existing_type,
        int $input_taints,
        bool $while_whole = false,
    ): int {
        $existing_node_ids = null;
        $removed_taints = 0;

        foreach ($new_type_parts as $alternatives) {
            $removed_by_alternatives = null;
            $has_pattern = false;

            foreach ($alternatives as $alternative) {
                if (!$alternative instanceof MatchesPattern) {
                    $has_pattern = $has_pattern || $alternative instanceof PassesCtype;
                    $removed = match (true) {
                        $alternative instanceof PassesCtype => $alternative->removed_taints,
                        $alternative instanceof Falsy,
                        $alternative instanceof Empty_,
                        $alternative instanceof IsNotIsset => $input_taints,
                        default => self::getTaintsRemovedByCheck($alternative, $input_taints),
                    };
                    $removed_by_alternatives = ($removed_by_alternatives ?? $removed) & $removed;
                    continue;
                }

                $has_pattern = true;

                if ($existing_node_ids === null && $alternative->parent_node_ids !== null) {
                    $existing_node_ids = array_keys($existing_type->parent_nodes ?? []);
                    sort($existing_node_ids);
                }

                $removed = !$alternative->negated
                    && ($alternative->parent_node_ids === null || $alternative->parent_node_ids === $existing_node_ids)
                    ? $alternative->removed_taints | ($while_whole ? $alternative->whole_removed_taints : 0)
                    : 0;
                $removed_by_alternatives = ($removed_by_alternatives ?? $removed) & $removed;
            }

            $removed_taints |= $has_pattern ? $removed_by_alternatives ?? 0 : 0;
        }

        return $removed_taints;
    }

    /**
     * @internal
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$broken_paths = [];
    }

    /**
     * Whether the code is the one of a trait, or of an ancestor whose constructor is followed for a child
     *
     * @internal
     */
    protected static function isAnalysedForAnotherClass(
        StatementsAnalyzer $statements_analyzer,
        Union $this_type,
    ): bool {
        if ($statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer) {
            return true;
        }

        $code_class = $statements_analyzer->getFQCLN();

        foreach ($this_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject
                && ($code_class === null || strtolower($atomic_type->value) !== strtolower($code_class))
            ) {
                return true;
            }
        }

        return false;
    }
}
