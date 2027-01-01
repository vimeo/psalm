<?php

declare(strict_types=1);

namespace Psalm\Internal\Algebra;

use PhpParser;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\FileSource;
use Psalm\Internal\Algebra;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\MatchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeReceiverState;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Codebase\TaintValidations;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanAnd;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanOr;
use Psalm\Node\Expr\BinaryOp\VirtualEqual;
use Psalm\Node\Expr\BinaryOp\VirtualGreater;
use Psalm\Node\Expr\BinaryOp\VirtualGreaterOrEqual;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\BinaryOp\VirtualNotEqual;
use Psalm\Node\Expr\BinaryOp\VirtualNotIdentical;
use Psalm\Node\Expr\BinaryOp\VirtualSmaller;
use Psalm\Node\Expr\BinaryOp\VirtualSmallerOrEqual;
use Psalm\Node\Expr\VirtualArrayDimFetch;
use Psalm\Node\Expr\VirtualBooleanNot;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualEmpty;
use Psalm\Node\Expr\VirtualIsset;
use Psalm\Node\Expr\VirtualPropertyFetch;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Node\Expr\VirtualThrow;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\NotInArray;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNull;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function intdiv;
use function is_array;
use function is_string;
use function reset;
use function spl_object_id;
use function str_starts_with;
use function substr;

use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class FormulaGenerator
{
    /** the cost of 8 ternaries, each in the condition of the next */
    private const MAX_CONDITION_EXPANSION_COST = 2 ** 8 - 1;

     /**
     * @return list<Clause>
     */
    public static function getFormula(
        int $conditional_object_id,
        int $creating_object_id,
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase = null,
        bool $inside_negation = false,
        bool $cache = true,
    ): array {
        $node_data = $cache && $source instanceof StatementsAnalyzer
            && ($conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
                || $conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr)
            ? $source->node_data
            : null;

        // an `||` or `&&` chain asks for the formula of each of its left operands, which hold the rest of the chain
        $cached_formula = $node_data?->getFormula($conditional);

        if ($cached_formula !== null && $cached_formula[1] === $inside_negation) {
            [$cached_conditional_id, , $cached_clauses] = $cached_formula;

            return $cached_conditional_id === $conditional_object_id
                ? $cached_clauses
                : array_map(
                    static fn(Clause $clause): Clause => $clause->withConditionalId(
                        $cached_conditional_id,
                        $conditional_object_id,
                    ),
                    $cached_clauses,
                );
        }

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            $left_clauses = self::getFormula(
                $conditional_object_id,
                spl_object_id($conditional->left),
                $conditional->left,
                $this_class_name,
                $source,
                $codebase,
                $inside_negation,
                $cache,
            );

            $right_clauses = self::getFormula(
                $conditional_object_id,
                spl_object_id($conditional->right),
                $conditional->right,
                $this_class_name,
                $source,
                $codebase,
                $inside_negation,
                $cache,
            );

            $clauses = $conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
                ? self::combineAndedClauses(
                    $left_clauses,
                    $right_clauses,
                    $conditional->right,
                    $this_class_name,
                    $source,
                )
                : self::combineOredClauses(
                    $left_clauses,
                    $right_clauses,
                    $conditional->right,
                    $conditional_object_id,
                    $this_class_name,
                    $source,
                );

            $node_data?->setFormula($conditional, $conditional_object_id, $inside_negation, $clauses);
            // only the next level of the chain reads them again
            $node_data?->forgetFormula($conditional->left);
            $node_data?->forgetFormula($conditional->right);

            return $clauses;
        }

        $expansion = self::expandXor($conditional, $this_class_name, $source)
            ?? self::expandTernary($conditional, $this_class_name, $source);

        if ($expansion !== null) {
            // a long chain doubles the clauses with each operand: it then asserts nothing
            try {
                $expansion_clauses = self::getFormula(
                    $conditional_object_id,
                    $conditional_object_id,
                    $expansion,
                    $this_class_name,
                    $source,
                    $codebase,
                    $inside_negation,
                    false,
                );
            } catch (ComplicatedExpressionException) {
                $expansion_clauses = null;
            }

            if ($expansion_clauses !== null) {
                // the halves of the expansion are no conditions of their own: one that is already known doesn't make
                // the condition redundant
                return array_map(
                    static fn(Clause $clause): Clause => $clause->asGenerated(),
                    $expansion_clauses,
                );
            }
        }

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
        ) {
            $compared_bool = self::getComparedBool($conditional, $source);

            if ($compared_bool !== null) {
                $conditional_call_clauses = self::getConditionalCallFormula(
                    $conditional_object_id,
                    $creating_object_id,
                    $compared_bool[0],
                    $this_class_name,
                    $source,
                    $compared_bool[1],
                );

                if ($conditional_call_clauses !== null) {
                    return $conditional_call_clauses;
                }

                // the negation of several `@psalm-assert-if-true` assertions is one clause, as that of `!f()`
                if ($compared_bool[1]
                    && $compared_bool[0] instanceof PhpParser\Node\Expr\CallLike
                    && count(self::getNodeData($source)?->getIfTrueAssertions($compared_bool[0]) ?? []) > 1
                    // a call that is always true is compared with false for nothing: the comparison reports it
                    && !self::getNodeData($source)?->getType($compared_bool[0])?->isTrue()
                ) {
                    return self::getFormula(
                        $conditional_object_id,
                        $creating_object_id,
                        new VirtualBooleanNot($compared_bool[0], $conditional->getAttributes()),
                        $this_class_name,
                        $source,
                        $codebase,
                        $inside_negation,
                        $cache,
                    );
                }
            }

            // `($a?->p !== null) === true`, and the `true === ($a?->p !== null)` of an arm of `match (true)`, assert
            // what `$a?->p !== null` does
            if ($compared_bool !== null
                && ($compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\Identical
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\Equal
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\Greater
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\Smaller
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\Instanceof_
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\Empty_
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\Cast\Bool_
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\Ternary
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\Match_
                    || $compared_bool[0] instanceof PhpParser\Node\Expr\FuncCall)
            ) {
                // reports a comparison with the bool that is redundant or never holds
                AssertionFinder::scrapeAssertions(
                    $conditional,
                    $this_class_name,
                    $source,
                    $codebase,
                    $inside_negation,
                    $cache,
                );

                return self::getFormula(
                    $conditional_object_id,
                    spl_object_id($compared_bool[0]),
                    $compared_bool[1]
                        ? new VirtualBooleanNot($compared_bool[0], $conditional->getAttributes())
                        : $compared_bool[0],
                    $this_class_name,
                    $source,
                    $codebase,
                    $inside_negation,
                    $cache,
                );
            }

            $bool_comparison_clauses = self::getNullsafeMethodCallBoolComparisonClauses(
                $conditional,
                $conditional_object_id,
                $creating_object_id,
                $this_class_name,
                $source,
            );

            if ($bool_comparison_clauses !== null) {
                // reports a comparison the return type of the method makes impossible or redundant
                AssertionFinder::scrapeAssertions(
                    $conditional,
                    $this_class_name,
                    $source,
                    $codebase,
                    $inside_negation,
                    $cache,
                );

                return $bool_comparison_clauses;
            }
        }

        $equivalent = self::getEquivalentCondition($conditional, $this_class_name, $source);

        if ($equivalent !== null) {
            [$equivalent_condition, $is_analysed] = $equivalent;

            return self::getFormula(
                $conditional_object_id,
                $creating_object_id,
                $equivalent_condition,
                $this_class_name,
                $source,
                $codebase,
                $inside_negation,
                $cache && $is_analysed,
            );
        }

        if ($conditional instanceof PhpParser\Node\Expr\BooleanNot) {
            $compared_bool = self::getComparedBool($conditional->expr, $source);

            $conditional_call_clauses = self::getConditionalCallFormula(
                $conditional_object_id,
                spl_object_id($conditional->expr),
                $compared_bool[0] ?? $conditional->expr,
                $this_class_name,
                $source,
                !($compared_bool[1] ?? false),
            );

            if ($conditional_call_clauses !== null) {
                return $conditional_call_clauses;
            }

            // where the call a variable is assigned in the condition returns false, the variable is falsy too
            if ($conditional->expr instanceof PhpParser\Node\Expr\Assign
                && self::isConditionalCall($conditional->expr->expr, $source)
                && ($assigned_var_id = ExpressionIdentifier::getExtendedVarId(
                    $conditional->expr->var,
                    $this_class_name,
                    $source,
                )) !== null
            ) {
                $assigned_call_clauses = self::getConditionalCallFormula(
                    $conditional_object_id,
                    spl_object_id($conditional->expr),
                    $conditional->expr->expr,
                    $this_class_name,
                    $source,
                    true,
                );

                if ($assigned_call_clauses !== null) {
                    // what the call asserts of the previous value of the variable it overwrites says nothing of the
                    // value it holds after the assignment
                    $assigned_ids = self::getAssignedTargetIds(
                        $conditional->expr,
                        $this_class_name,
                        self::getNodeData($source),
                    );

                    $assigned_call_clauses = self::withoutClausesMentioning($assigned_call_clauses, $assigned_ids);

                    $falsy = new Falsy();
                    $assigned_call_clauses[] = new Clause(
                        [$assigned_var_id => [(string) $falsy => $falsy]],
                        $conditional_object_id,
                        spl_object_id($conditional->expr),
                    );

                    return $assigned_call_clauses;
                }
            }

            return Algebra::negateFormula(
                self::getFormula(
                    $conditional_object_id,
                    spl_object_id($conditional->expr),
                    $conditional->expr,
                    $this_class_name,
                    $source,
                    $codebase,
                    !$inside_negation,
                    $cache,
                ),
            );
        }

        $conditional_ref = ExpressionIdentifier::getPositionId($conditional);

        $nullsafe_call = $conditional instanceof PhpParser\Node\Expr\Assign ? $conditional->expr : $conditional;

        if ($nullsafe_call instanceof PhpParser\Node\Expr\NullsafeMethodCall) {
            $receiver_id = ExpressionIdentifier::getExtendedVarId($nullsafe_call->var, $this_class_name, $source);

            $result_id = $conditional instanceof PhpParser\Node\Expr\Assign
                ? ExpressionIdentifier::getExtendedVarId($conditional->var, $this_class_name, $source)
                : $conditional_ref;

            if ($receiver_id !== null && $result_id !== null) {
                // a truthy result means the receiver wasn't null, but a falsy one says nothing about it
                $not_null = new IsNotType(new TNull());
                $truthy = new Truthy();
                $falsy = new Falsy();

                $truthy_clause = new Clause(
                    [$result_id => [(string) $truthy => $truthy]],
                    $conditional_object_id,
                    $creating_object_id,
                );

                if (self::argumentsMayReassign($nullsafe_call, $receiver_id, $this_class_name, $source)) {
                    return [$truthy_clause];
                }

                $clauses = [
                    $truthy_clause,
                    new Clause(
                        [$result_id => [(string) $falsy => $falsy], $receiver_id => [(string) $not_null => $not_null]],
                        $conditional_object_id,
                        $creating_object_id,
                    ),
                ];

                // where the call is truthy, the method was called and returned true
                if ($nullsafe_call === $conditional) {
                    $custom_assertions = AssertionFinder::getCustomAssertions(
                        $nullsafe_call,
                        $this_class_name,
                        $source,
                    );

                    $clauses = [
                        ...$clauses,
                        ...self::getNullsafeCallAssertionClauses(
                            $custom_assertions,
                            $receiver_id,
                            $conditional_object_id,
                            $creating_object_id,
                        ),
                    ];
                }

                return $clauses;
            }
        }

        $conditional_call_clauses = self::getConditionalCallFormula(
            $conditional_object_id,
            $creating_object_id,
            $conditional,
            $this_class_name,
            $source,
            false,
        );

        if ($conditional_call_clauses !== null) {
            return $conditional_call_clauses;
        }

        $assertions_cache = $cache ? self::getNodeData($source) : null;
        $anded_assertions = $assertions_cache?->getAssertions($conditional);

        if ($anded_assertions === null) {
            $anded_assertions = AssertionFinder::scrapeAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $inside_negation,
                $cache,
            );

            $assertions_cache?->setAssertions($conditional, $anded_assertions);
        }

        $clauses = self::getClausesOfAssertions($anded_assertions, $conditional_object_id, $creating_object_id);

        $truthy = new Truthy();

        // with a clause of the call's own truthiness, the negation says nothing about the pseudo-variables
        if ($conditional instanceof PhpParser\Node\Expr\FuncCall
            && array_any(
                $clauses,
                static fn(Clause $clause): bool => array_any(
                    array_keys($clause->possibilities),
                    Context::isSymbolCheckVarId(...),
                ),
            )
            && AssertionFinder::isSymbolExistsCheck($conditional, $source)
        ) {
            $clauses[] = new Clause(
                [$conditional_ref => [(string) $truthy => $truthy]],
                $conditional_object_id,
                $creating_object_id,
            );
        }

        if ($clauses === []) {
            $possibilities = [$conditional_ref => [(string) $truthy => $truthy]];
            $non_empty_string_comparison = AssertionFinder::getOneWayNonEmptyStringLengthComparison(
                $conditional,
                $this_class_name,
                $source,
            );
            $empty_string = TLiteralString::make('');

            // `strlen($s) < 3` holds where `$s` is empty, so it's false only where `$s` isn't
            if ($non_empty_string_comparison !== null && !$non_empty_string_comparison[1]) {
                $is_empty_string = new IsIdentical($empty_string);
                $possibilities[$non_empty_string_comparison[0]] = [(string) $is_empty_string => $is_empty_string];
            }

            $clauses = [new Clause($possibilities, $conditional_object_id, $creating_object_id)];

            // `strlen($s) === 3` holds only where `$s` isn't empty, a clause of its own so that its negation says
            // nothing about `$s`
            if ($non_empty_string_comparison !== null && $non_empty_string_comparison[1]) {
                $is_non_empty_string = new IsNotIdentical($empty_string);
                $clauses[] = new Clause(
                    [$non_empty_string_comparison[0] => [(string) $is_non_empty_string => $is_non_empty_string]],
                    $conditional_object_id,
                    $creating_object_id,
                );
            }
        }

        // `$a?->p !== null` holds only if `$a` isn't null, a clause of its own so that its negation says nothing about
        // `$a`: `$a?->p === null` is also true for a null `$a->p`
        foreach (self::getReceiversOfANullsafeChainThatIsNotNull(
            $conditional,
            true,
            $this_class_name,
            $source,
        ) as $receiver_id) {
            $not_null = new IsNotType(new TNull());
            // with conditional id 0, a receiver that is never null is only reported at its `?->`
            $receiver_clause = new Clause(
                [$receiver_id => [(string) $not_null => $not_null]],
                0,
                $creating_object_id,
                false,
                true,
                true,
            );

            // `$a?->p === true` already asserts the receiver through the truthiness of `$a?->p`, and a repeated
            // clause is reported as redundant
            if (!array_any(
                $clauses,
                static fn(Clause $clause): bool => $clause->hash === $receiver_clause->hash,
            )) {
                $clauses[] = $receiver_clause;
            }
        }

        // `$a?->p === null` is also true where `$a` is null
        foreach (self::getReceiversOfANullsafeChainThatIsNotNull(
            $conditional,
            false,
            $this_class_name,
            $source,
        ) as $receiver_id) {
            $null = new IsType(new TNull());
            $clauses = array_map(
                static fn(Clause $clause): Clause => isset($clause->possibilities[$receiver_id])
                    ? $clause
                    : new Clause(
                        [...$clause->possibilities, $receiver_id => [(string) $null => $null]],
                        $conditional_object_id,
                        $creating_object_id,
                        false,
                        $clause->reconcilable,
                        $clause->generated,
                        $clause->redefined_vars,
                    ),
                $clauses,
            );
        }

        return $clauses;
    }

    /**
     * @param list<Clause> $left_clauses
     * @param list<Clause> $right_clauses
     * @return list<Clause>
     */
    private static function combineAndedClauses(
        array $left_clauses,
        array $right_clauses,
        PhpParser\Node\Expr $right,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        // what the left side tested of the previous value of a variable the right one assigns says nothing of the
        // value that follows the assignment
        $right_assigned_ids = self::getAssignedTargetIds($right, $this_class_name, self::getNodeData($source));

        if ($right_assigned_ids !== []) {
            $left_clauses = self::renameAssignedHaystacks(
                self::withoutClausesMentioning($left_clauses, $right_assigned_ids),
                $right_assigned_ids,
                $right,
            );
        }

        return [...$left_clauses, ...$right_clauses];
    }

    /**
     * @param list<Clause> $left_clauses
     * @param list<Clause> $right_clauses
     * @return list<Clause>
     */
    private static function combineOredClauses(
        array $left_clauses,
        array $right_clauses,
        PhpParser\Node\Expr $right,
        int $conditional_object_id,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        // the right side is only evaluated where the left one is false: a clause that says nothing of what it assigns
        // (see Algebra::combineOredClauses()) can't keep what the left one tested of the previous value
        $right_assigned_var_ids = array_any(
            $right_clauses,
            static fn(Clause $clause): bool => $clause->wedge || !$clause->reconcilable,
        )
            ? self::getAssignedVarIds($right, $this_class_name, self::getNodeData($source))
            : [];

        if ($right_assigned_var_ids !== []) {
            $right_clauses = array_map(
                static fn(Clause $clause): Clause => $clause->wedge || !$clause->reconcilable
                    ? new Clause(
                        $clause->possibilities,
                        $clause->creating_conditional_id,
                        $clause->creating_object_id,
                        $clause->wedge,
                        $clause->reconcilable,
                        $clause->generated,
                        [...$clause->redefined_vars, ...$right_assigned_var_ids],
                    )
                    : $clause,
                $right_clauses,
            );
        }

        return Algebra::combineOredClauses($left_clauses, $right_clauses, $conditional_object_id);
    }

    /**
     * The condition that has the formula of another one, and whether it is part of the analysed code: the assertions
     * of a node made here can't be cached
     *
     * @return array{PhpParser\Node\Expr, bool}|null
     */
    private static function getEquivalentCondition(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): ?array {
        if ($conditional instanceof PhpParser\Node\Expr\BooleanNot) {
            if ($conditional->expr instanceof PhpParser\Node\Expr\BooleanNot) {
                return [$conditional->expr->expr, true];
            }

            $negation = self::getEquivalentNegation(
                $conditional->expr,
                $conditional->getAttributes(),
                $this_class_name,
                $source,
            );

            return $negation === null ? null : [$negation, false];
        }

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
        ) {
            $nullsafe_expansion = self::expandNullsafePropertyNullComparison($conditional, $source)
                ?? self::expandNullsafeChainNullComparison($conditional, $this_class_name, $source);

            if ($nullsafe_expansion !== null) {
                return [$nullsafe_expansion, false];
            }

            $is_equality = $conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
                || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal;
            $is_loose = $conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal
                || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotEqual;

            // the bool that makes the comparison the negation of its operand first: `$a === false`, `$a !== true`
            foreach ([!$is_equality, $is_equality] as $bool) {
                $position = $bool
                    ? AssertionFinder::hasTrueVariable($conditional, self::getNodeData($source))
                    : AssertionFinder::hasFalseVariable($conditional, self::getNodeData($source));

                if ($position === null) {
                    continue;
                }

                $operand = $position === AssertionFinder::ASSIGNMENT_TO_RIGHT
                    ? $conditional->left
                    : $conditional->right;

                if ($is_loose || self::isCompoundCondition($operand, $this_class_name, $source)) {
                    return [
                        $bool === $is_equality
                            ? $operand
                            : new VirtualBooleanNot($operand, $conditional->getAttributes()),
                        true,
                    ];
                }
            }

            // `preg_match(...) !== 1` is `!(preg_match(...) === 1)`: where it doesn't hold, the subject and the groups
            // are what a match gives
            if (AssertionFinder::isPatternMismatchComparison($conditional, $source)) {
                $attributes = $conditional->getAttributes();

                return [
                    new VirtualBooleanNot(
                        new VirtualIdentical($conditional->left, $conditional->right, $attributes),
                        $attributes,
                    ),
                    false,
                ];
            }

            return null;
        }

        // `$a?->b() ?? false` is truthy exactly when `$a?->b()` is, and falsy where it is falsy or null
        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Coalesce) {
            return self::isFalsyLiteral($conditional->right)
                && ($conditional->left instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                    || $conditional->left instanceof PhpParser\Node\Expr\NullsafeMethodCall
                    || $conditional->left instanceof PhpParser\Node\Expr\PropertyFetch
                    || $conditional->left instanceof PhpParser\Node\Expr\MethodCall)
                && AssertionFinder::getReceiversOfNullsafeLinks($conditional->left) !== []
                ? [$conditional->left, true]
                : null;
        }

        if ($conditional instanceof PhpParser\Node\Expr\Empty_) {
            $nullsafe_expansion = $conditional instanceof VirtualEmpty
                ? null
                : self::expandEmptyOfNullsafeChain($conditional, $this_class_name, $source);

            return $nullsafe_expansion === null ? null : [$nullsafe_expansion, false];
        }

        $bool_cast_operand = $conditional instanceof PhpParser\Node\Expr\Cast\Bool_
            ? $conditional->expr
            : AssertionFinder::getBoolvalArgument($conditional, $source);

        return $bool_cast_operand === null ? null : [$bool_cast_operand, true];
    }

    /**
     * A condition that holds where $expr is falsy, if its formula says more than the negation of the one of $expr
     *
     * @param array<string, mixed> $negation_attributes the attributes of the `!`
     */
    private static function getEquivalentNegation(
        PhpParser\Node\Expr $expr,
        array $negation_attributes,
        ?string $this_class_name,
        FileSource $source,
    ): ?PhpParser\Node\Expr {
        $ternary = self::getTernary($expr, $source);

        if ($ternary?->if !== null) {
            return new VirtualTernary(
                $ternary->cond,
                new VirtualBooleanNot($ternary->if, $negation_attributes),
                new VirtualBooleanNot($ternary->else, $negation_attributes),
                $ternary->getAttributes(),
            );
        }

        if ($ternary !== null) {
            $expansion = self::expandTernary($ternary, $this_class_name, $source);

            return $expansion === null ? null : new VirtualBooleanNot($expansion, $negation_attributes);
        }

        $opposite_comparison = self::getOppositeComparison($expr, $source);

        if ($opposite_comparison !== null) {
            return $opposite_comparison;
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            return new VirtualBooleanAnd(
                new VirtualBooleanNot($expr->left, $negation_attributes),
                new VirtualBooleanNot($expr->right, $negation_attributes),
                $expr->getAttributes(),
            );
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            return new VirtualBooleanOr(
                new VirtualBooleanNot($expr->left, $negation_attributes),
                new VirtualBooleanNot($expr->right, $negation_attributes),
                $expr->getAttributes(),
            );
        }

        // `!empty($a[$b[0]])` is `isset($a[$b[0]]) && $a[$b[0]]`: an offset without an id has no assertion of its own,
        // but isset() still says its array is set
        return self::isEmptyOfOffsetWithoutId($expr, $this_class_name, $source)
            ? new VirtualIsset([$expr->expr], $expr->getAttributes())
            : null;
    }

    /**
     * The ids of the receivers of the `?->` of the chain whose result isn't null where the condition is $holds: those
     * of `$a?->p` where `$a?->p === $x` holds with an `$x` that can't be null, where `$a?->p !== null`, `$a?->p > 0`,
     * `$a?->p instanceof A`, `is_string($a?->p)` or `$a?->p` itself does, and where `is_null($a?->p)` doesn't
     *
     * @return list<string>
     */
    private static function getReceiversOfANullsafeChainThatIsNotNull(
        PhpParser\Node\Expr $conditional,
        bool $holds,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        if (!$source instanceof StatementsAnalyzer) {
            return [];
        }

        $chain = null;
        // what is evaluated after a receiver is read, and may change it
        $evaluated_after = [];

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Greater
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Smaller
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual
        ) {
            foreach ([[$conditional->left, $conditional->right], [$conditional->right, $conditional->left]] as [
                $operand,
                $other_operand,
            ]) {
                if (AssertionFinder::getReceiversOfNullsafeLinks(self::getChainWithItsValue($operand)) !== []
                    && self::excludesNull($conditional, $other_operand, $holds, $source->node_data)
                ) {
                    $chain = $operand;

                    if ($operand === $conditional->left) {
                        $evaluated_after[] = $other_operand;
                    }

                    break;
                }
            }
        } elseif ($conditional instanceof PhpParser\Node\Expr\Instanceof_) {
            $chain = $holds ? $conditional->expr : null;
            $evaluated_after[] = $conditional->class;
        } elseif (AssertionFinder::getReceiversOfNullsafeLinks($conditional) !== []) {
            $chain = $holds ? $conditional : null;
        } else {
            $chain = AssertionFinder::getNullsafeChainCheckedNotToBeNull($conditional, $holds, $source);
        }

        if ($chain === null) {
            return [];
        }

        $receiver_ids = [];

        // `($x = $a?->p) !== null` checks the chain that is assigned, and the assignment may change a receiver
        $chain_with_its_value = self::getChainWithItsValue($chain);

        while ($chain instanceof PhpParser\Node\Expr\BinaryOp\Coalesce && $chain !== $chain_with_its_value) {
            $chain = $chain->left;
        }

        if ($chain !== $chain_with_its_value) {
            $evaluated_after[] = $chain;
            $chain = $chain_with_its_value;
        }

        while ($chain instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $chain instanceof PhpParser\Node\Expr\PropertyFetch
            || $chain instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $chain instanceof PhpParser\Node\Expr\MethodCall
            || $chain instanceof PhpParser\Node\Expr\NullsafeMethodCall
        ) {
            if ($chain instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                if ($chain->dim !== null) {
                    $evaluated_after[] = $chain->dim;
                }
            } else {
                $evaluated_after[] = $chain->name;
            }

            if (($chain instanceof PhpParser\Node\Expr\MethodCall
                    || $chain instanceof PhpParser\Node\Expr\NullsafeMethodCall)
                && !$chain->isFirstClassCallable()
            ) {
                $evaluated_after = [...$evaluated_after, ...$chain->getArgs()];
            }

            if ($chain instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $chain instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ) {
                $receiver_id = ExpressionIdentifier::getExtendedVarId(
                    self::withoutNullsafeFetches($chain->var),
                    $this_class_name,
                    $source,
                );

                if ($receiver_id !== null
                    && !self::mayReassign($evaluated_after, $receiver_id, $this_class_name, $source)
                ) {
                    $receiver_ids[] = $receiver_id;
                }
            }

            $chain = $chain->var;
        }

        return $receiver_ids;
    }

    /**
     * Whether null can't be the operand compared with $other_operand where the comparison is $holds
     *
     * @psalm-capabilities read-props
     */
    private static function excludesNull(
        PhpParser\Node\Expr\BinaryOp $comparison,
        PhpParser\Node\Expr $other_operand,
        bool $holds,
        NodeDataProvider $node_data,
    ): bool {
        $other_operand_type = $node_data->getType($other_operand);

        if ($comparison instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $comparison instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
        ) {
            return $holds === $comparison instanceof PhpParser\Node\Expr\BinaryOp\Identical
                ? $other_operand_type && !NullsafeChainState::canBeNull($other_operand_type)
                : self::isNullLiteral($other_operand);
        }

        // null is loosely equal to every falsy value but '0', and smaller than the other values
        $is_equal_to_null = self::isFalsyLiteral($other_operand)
            && !($other_operand instanceof PhpParser\Node\Scalar\String_ && $other_operand->value === '0');
        $is_greater_than_null = $other_operand_type !== null && $other_operand_type->isAlwaysTruthy();

        if ($comparison instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $comparison instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
        ) {
            return $holds === $comparison instanceof PhpParser\Node\Expr\BinaryOp\Equal
                ? $is_greater_than_null
                : $is_equal_to_null;
        }

        $is_strict = $comparison instanceof PhpParser\Node\Expr\BinaryOp\Greater
            || $comparison instanceof PhpParser\Node\Expr\BinaryOp\Smaller;
        $is_greater = $comparison instanceof PhpParser\Node\Expr\BinaryOp\Greater
            || $comparison instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual;

        if ($other_operand === $comparison->left) {
            $is_greater = !$is_greater;
        }

        // the comparison says the operand is greater: `$a?->p > 0`, also `0 < $a?->p` and `!($a?->p <= 0)`
        if ($is_greater === $holds) {
            return $is_strict === $holds || $is_greater_than_null;
        }

        return $is_strict === $holds && $is_equal_to_null;
    }

    /**
     * The expression whose value another one always has: `$a?->p` for `$x = $a?->p` and for `$a?->p ?? null`
     *
     * @psalm-capabilities read-props
     */
    public static function getChainWithItsValue(PhpParser\Node\Expr $expr): PhpParser\Node\Expr
    {
        while (true) {
            if ($expr instanceof PhpParser\Node\Expr\Assign) {
                $expr = $expr->expr;
            } elseif ($expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce && self::isNullLiteral($expr->right)) {
                $expr = $expr->left;
            } else {
                return $expr;
            }
        }
    }

    /**
     * The expressions that were all evaluated, from left to right, where the condition has the result, each with its
     * own result: `$a || $b`, `!(!$a && !$b)` and `($a || $b) === true` are false where both `$a` and `$b` are
     *
     * @return non-empty-list<array{PhpParser\Node\Expr, bool}>
     * @psalm-mutation-free
     */
    public static function getExprsEvaluatedWhere(PhpParser\Node\Expr $cond, bool $result): array
    {
        if ($cond instanceof PhpParser\Node\Expr\BooleanNot) {
            return self::getExprsEvaluatedWhere($cond->expr, !$result);
        }

        $compared_condition = self::getComparedCondition($cond);

        if ($compared_condition !== null) {
            return self::getExprsEvaluatedWhere($compared_condition[0], $compared_condition[1] === $result);
        }

        if ($result
            ? ($cond instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $cond instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd)
            : ($cond instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                || $cond instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr)
        ) {
            return [
                ...self::getExprsEvaluatedWhere($cond->left, $result),
                ...self::getExprsEvaluatedWhere($cond->right, $result),
            ];
        }

        return [[$cond, $result]];
    }

    /**
     * The `&&`, `||` or negation that a comparison with `true` or `false` tests, and its result where the comparison
     * holds: always a bool, it has the other result where the comparison doesn't hold
     *
     * @return array{PhpParser\Node\Expr, bool}|null
     * @psalm-mutation-free
     */
    private static function getComparedCondition(PhpParser\Node\Expr $expr): ?array
    {
        if (!$expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
            && !$expr instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            && !$expr instanceof PhpParser\Node\Expr\BinaryOp\Equal
            && !$expr instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
        ) {
            return null;
        }

        $is_equality = $expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Equal;

        foreach ([[$expr->left, $expr->right], [$expr->right, $expr->left]] as [$constant, $operand]) {
            if (AssertionFinder::isBoolLiteral($constant)
                && ($operand instanceof PhpParser\Node\Expr\BooleanNot
                    || $operand instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                    || $operand instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
                    || $operand instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                    || $operand instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr)
            ) {
                return [$operand, AssertionFinder::isBoolLiteral($constant, $is_equality)];
            }
        }

        return null;
    }

    /**
     * The variables that the right side of an `||` of the expression assigns, and its left side doesn't: where the
     * whole expression is false the right side has run, so what the negated left side says of them is about the
     * value they had before
     *
     * @return array<string, true>
     */
    public static function getVarsAssignedByOredRightSides(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        ?NodeDataProvider $node_data,
    ): array {
        $operands = self::getExprsEvaluatedWhere($expr, false);

        if (count($operands) === 1) {
            return [];
        }

        // what the operands on the left of each one assign, from the leftmost one
        $left_assigned_var_ids = self::getAssignedVarIds($operands[0][0], $this_class_name, $node_data);
        $var_ids = [];

        foreach (array_slice($operands, 1) as [$right_side]) {
            $right_assigned_var_ids = self::getAssignedVarIds($right_side, $this_class_name, $node_data);
            $var_ids = [...$var_ids, ...array_diff_key($right_assigned_var_ids, $left_assigned_var_ids)];
            $left_assigned_var_ids += $right_assigned_var_ids;
        }

        return $var_ids;
    }

    /**
     * The clauses that say nothing of the variables the expression assigns, or of an item or property of one: what
     * they said is about the value the variables had before
     *
     * @param list<Clause> $clauses
     * @return list<Clause>
     */
    public static function withoutClausesOfVarsAssignedIn(
        array $clauses,
        ?PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        ?NodeDataProvider $node_data,
    ): array {
        if (!$clauses || !$expr) {
            return $clauses;
        }

        $assigned_var_ids = self::getAssignedVarIds($expr, $this_class_name, $node_data);

        return self::withoutClausesMentioning($clauses, $assigned_var_ids);
    }

    /**
     * @param list<Clause> $clauses
     * @param array<string, true> $assigned_ids
     * @return list<Clause>
     * @psalm-pure
     */
    private static function withoutClausesMentioning(array $clauses, array $assigned_ids): array
    {
        return $assigned_ids === []
            ? $clauses
            : array_values(array_filter(
                $clauses,
                static fn(Clause $clause): bool => !self::mentionsAnyAssigned($clause, $assigned_ids),
            ));
    }

    /**
     * The negation of the formula of a condition
     *
     * Where the right side of an `&&` or `||` of the condition assigns a variable, the formula either leaves out what
     * the left side tested of it (`A && B`, also `!(A || B)`) or tests its old and new value in one clause (`A || B`,
     * also `!(A && B)`). The negation is then made from the negated condition, where each side is only evaluated where
     * the sides before it let it be.
     *
     * Otherwise, a formula too big to negate is only made from the negated condition with
     * $rebuild_when_too_complicated, as its expansion is not bounded the same way. A formula with an assertion the
     * negation drops (`=int` has no usable negation) is also made from the negated condition, as negating a negated
     * call gives that assertion back (`if (!isFive($x)) return;`).
     *
     * @param list<Clause> $clauses
     * @return list<Clause>
     * @throws ComplicatedExpressionException
     */
    public static function getNegatedFormula(
        array $clauses,
        PhpParser\Node\Expr $conditional,
        int $conditional_object_id,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
        bool $rebuild_when_too_complicated = false,
    ): array {
        if (!self::hasAssigningRightSide($conditional, $this_class_name, self::getNodeData($source))) {
            if (self::hasLossyNegation($conditional, $this_class_name, $source, $codebase)) {
                try {
                    return self::getFormula(
                        $conditional_object_id,
                        $conditional_object_id,
                        new VirtualBooleanNot(self::replaceComparedBools($conditional, $source)),
                        $this_class_name,
                        $source,
                        $codebase,
                        false,
                    );
                } catch (ComplicatedExpressionException) {
                    // negated below
                }
            }

            try {
                return Algebra::negateFormula($clauses);
            } catch (ComplicatedExpressionException $e) {
                if (!$rebuild_when_too_complicated) {
                    throw $e;
                }
            }
        }

        return self::getFormula(
            $conditional_object_id,
            $conditional_object_id,
            new VirtualBooleanNot($conditional),
            $this_class_name,
            $source,
            $codebase,
            false,
        );
    }

    /**
     * The clauses of a condition without what they say of an offset or a property of a variable that is mixed in
     * $context, which isn't tracked (see Clause::forgetItemsOfMixedVars()), unless a clause of the condition is about
     * the variable itself (`is_array($a) && isset($a["k"])`). As for an `if`, whose body gets what the right side of an
     * `&&` condition sees (see AndAnalyzer), an `&&` condition keeps them.
     *
     * @param list<Clause> $clauses
     * @return list<Clause>
     * @psalm-capabilities read-props
     */
    public static function forgetItemsOfMixedVarsOf(
        array $clauses,
        PhpParser\Node\Expr $conditional,
        Context $context,
        int $conditional_object_id,
    ): array {
        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            return $clauses;
        }

        $mixed_vars = self::getMixedVarsNotInClauses($clauses, $context);

        if ($mixed_vars === []) {
            return $clauses;
        }

        $checked_set_items = self::getItemsCheckedWhereSet($clauses);

        return array_map(
            static fn(Clause $clause): Clause
                => $clause->forgetItemsOfMixedVars($mixed_vars, $conditional_object_id, $checked_set_items),
            $clauses,
        );
    }

    /**
     * The offsets and properties that a condition checks where it also says they are set
     * (`is_string($a["k"] ?? null)`): their clauses are kept, as those of `isset($a["k"]) && is_string($a["k"])` are
     *
     * @param list<Clause> $clauses
     * @return array<string, true>
     * @psalm-pure
     */
    public static function getItemsCheckedWhereSet(array $clauses): array
    {
        $set_items = [];
        $clause_counts = [];

        foreach ($clauses as $clause) {
            foreach ($clause->possibilities as $var_id => $assertions) {
                $clause_counts[$var_id] = ($clause_counts[$var_id] ?? 0) + 1;

                if (count($clause->possibilities) === 1
                    && count($assertions) === 1
                    && reset($assertions) instanceof IsIsset
                ) {
                    $set_items[$var_id] = true;
                }
            }
        }

        return array_filter(
            $set_items,
            static fn(string $var_id): bool => $clause_counts[$var_id] > 1,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The variables that are mixed in $context and that no clause is about, with whether each may be unset
     *
     * @param list<Clause> $clauses
     * @return array<string, bool>
     * @psalm-capabilities read-props
     */
    private static function getMixedVarsNotInClauses(array $clauses, Context $context): array
    {
        $mixed_vars = [];

        foreach ($context->vars_in_scope as $var_id => $type) {
            if ($type->isMixed()) {
                $mixed_vars[$var_id] = $type->possibly_undefined || $type->possibly_undefined_from_try;
            }
        }

        foreach ($clauses as $clause) {
            $mixed_vars = array_diff_key($mixed_vars, $clause->possibilities);
        }

        return $mixed_vars;
    }

    /**
     * Where the negation of a condition only holds if a mixed variable that may be unset is set
     * (`while (!isset($a["k"]))`), clauses saying it is set, for a condition forgetItemsOfMixedVarsOf() was applied to
     *
     * @param list<Clause> $clauses the clauses of the condition, with those on mixed variables
     * @return list<Clause>
     */
    public static function getNegatedSetMixedVarClausesOf(
        array $clauses,
        PhpParser\Node\Expr $conditional,
        Context $context,
        int $conditional_object_id,
        FileSource $source,
        ?Codebase $codebase,
    ): array {
        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            return [];
        }

        return self::getNegatedSetMixedVarClauses(
            $clauses,
            self::getMixedVarsNotInClauses($clauses, $context),
            $conditional,
            $conditional_object_id,
            $context->self,
            $source,
            $codebase,
        );
    }

    /**
     * Where the negation of a condition only holds if a mixed variable that may be unset is set
     * (`if (!isset($a["k"])) return;`), clauses saying it is set: the negation of a clause on its offset is otherwise
     * unknown
     *
     * @param list<Clause> $cond_clauses the clauses of the condition, with those on mixed variables
     * @param array<string, bool> $mixed_vars whether each mixed variable may be unset
     * @return list<Clause>
     */
    public static function getNegatedSetMixedVarClauses(
        array $cond_clauses,
        array $mixed_vars,
        PhpParser\Node\Expr $conditional,
        int $conditional_object_id,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
    ): array {
        if (!in_array(true, $mixed_vars, true)) {
            return [];
        }

        try {
            $negated_clauses = self::getNegatedFormula(
                Algebra::simplifyCNF($cond_clauses),
                $conditional,
                $conditional_object_id,
                $this_class_name,
                $source,
                $codebase,
                true,
            );
        } catch (ComplicatedExpressionException) {
            return [];
        }

        $set_clauses = [];

        foreach ($negated_clauses as $clause) {
            $set_clause = $clause->forgetItemsOfMixedVars(
                array_diff_key($mixed_vars, $clause->possibilities),
                $conditional_object_id,
                [],
            );

            if ($set_clause !== $clause && !$set_clause->wedge) {
                $set_clauses[] = $set_clause;
            }
        }

        return $set_clauses;
    }

    /**
     * Whether the condition negates an expression whose formula has an assertion the negation drops
     */
    private static function hasLossyNegation(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
        bool $negated = false,
    ): bool {
        if ($conditional instanceof PhpParser\Node\Expr\BooleanNot) {
            return self::hasLossyNegation($conditional->expr, $this_class_name, $source, $codebase, !$negated);
        }

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            return self::hasLossyNegation($conditional->left, $this_class_name, $source, $codebase, $negated)
                || self::hasLossyNegation($conditional->right, $this_class_name, $source, $codebase, $negated);
        }

        $compared_bool = self::getComparedBool($conditional, $source);

        if ($compared_bool !== null) {
            [$operand, $operand_negated] = $compared_bool;

            return self::hasLossyNegation(
                $operand,
                $this_class_name,
                $source,
                $codebase,
                $negated !== $operand_negated,
            );
        }

        if (self::isConditionalCall($conditional, $source)
            || ($conditional instanceof PhpParser\Node\Expr\Assign
                && self::isConditionalCall($conditional->expr, $source))
        ) {
            return true;
        }

        if (!$negated) {
            // the negations of `empty($a[$b[0]])` and `$a > $b` have clauses their formulas have not
            return self::isEmptyOfOffsetWithoutId($conditional, $this_class_name, $source)
                || self::getOppositeComparison($conditional, $source) !== null;
        }

        $formula = self::getFormula(
            spl_object_id($conditional),
            spl_object_id($conditional),
            $conditional,
            $this_class_name,
            $source,
            $codebase,
            true,
        );

        foreach ($formula as $clause) {
            if (!$clause->wedge && $clause->calculateNegation()->partial_negation) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-assert-if-true PhpParser\Node\Expr\CallLike $conditional
     */
    private static function isConditionalCall(PhpParser\Node\Expr $conditional, FileSource $source): bool
    {
        if (!($conditional instanceof PhpParser\Node\Expr\FuncCall
                || $conditional instanceof PhpParser\Node\Expr\MethodCall
                || $conditional instanceof PhpParser\Node\Expr\StaticCall)
            || $conditional->isFirstClassCallable()
            || !$source instanceof StatementsAnalyzer
        ) {
            return false;
        }

        $if_false_assertions = $source->node_data->getIfFalseAssertions($conditional);

        // the result of a validation says what the validated value matches instead (see AssertionFinder)
        return (($if_false_assertions ?? []) !== []
                || $source->node_data->getAssertionsOfSomeTargets($conditional) !== [[], []])
            && TaintValidations::getAssertions($source, $conditional) === [];
    }

    /**
     * The formula of a call with `@psalm-assert-if-false` assertions or with targets that assert different things, or
     * with $negated of its negation: the assertions of that side hold, and those of the other side don't all hold,
     * except on the variables the first ones, or those only some targets make on that side, are about
     * (`@psalm-assert-if-true string $s` with `@psalm-assert-if-false null $s`). Null for another expression.
     *
     * @return list<Clause>|null
     */
    private static function getConditionalCallFormula(
        int $conditional_object_id,
        int $creating_object_id,
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
        bool $negated,
    ): ?array {
        if (!self::isConditionalCall($conditional, $source)) {
            return null;
        }

        $assertions = AssertionFinder::getConditionalCallAssertions($conditional, $this_class_name, $source);

        if ($assertions === null) {
            return null;
        }

        [$holding, $failing, , $failing_complete, $holding_of_some_targets] = $negated
            ? [$assertions[1], $assertions[0], $assertions[3], $assertions[2], $assertions[5]]
            : $assertions;

        $clauses = self::getClausesOfAssertions($holding, $conditional_object_id, $creating_object_id);

        // the other side doesn't fail as a whole where one of its tags asserted nothing or only some targets make one
        $failing_clauses = $failing_complete
            ? self::getClausesOfAssertions($failing, $conditional_object_id, $creating_object_id)
            : [];

        if ($failing_clauses === []) {
            if ($clauses !== []) {
                return $clauses;
            }

            $assertion = $negated ? new Falsy() : new Truthy();

            return [new Clause(
                [ExpressionIdentifier::getPositionId($conditional) => [(string) $assertion => $assertion]],
                $conditional_object_id,
                $creating_object_id,
            )];
        }

        $asserted_vars = [];

        foreach ([
            ...$clauses,
            ...self::getClausesOfAssertions($holding_of_some_targets, $conditional_object_id, $creating_object_id),
        ] as $clause) {
            $asserted_vars += $clause->possibilities;
        }

        foreach (Algebra::negateFormula($failing_clauses) as $clause) {
            if ($clause->wedge || array_diff_key($clause->possibilities, $asserted_vars)) {
                $clauses[] = $clause;
            }
        }

        return $clauses;
    }

    /**
     * @param list<array<string, non-empty-list<non-empty-list<Assertion>>>> $anded_assertions
     * @return list<Clause>
     * @psalm-pure
     */
    private static function getClausesOfAssertions(
        array $anded_assertions,
        int $conditional_object_id,
        int $creating_object_id,
    ): array {
        $clauses = [];

        foreach ($anded_assertions as $assertions) {
            foreach ($assertions as $var => $anded_types) {
                $redefined = false;

                if (str_starts_with($var, '=')) {
                    $var = substr($var, 1);
                    $redefined = true;
                }

                foreach ($anded_types as $orred_types) {
                    $mapped_orred_types = [];
                    foreach ($orred_types as $orred_type) {
                        $mapped_orred_types[(string)$orred_type] = $orred_type;
                    }
                    $clauses[] = new Clause(
                        [$var => $mapped_orred_types],
                        $conditional_object_id,
                        $creating_object_id,
                        false,
                        true,
                        // `isset($a)` with another check of `$a` is not redundant on its own
                        $orred_types[0]->hasEquality()
                            || (count($anded_types) > 1 && $orred_types[0] instanceof IsIsset),
                        $redefined ? [$var => true] : [],
                    );
                }
            }
        }

        return $clauses;
    }

    /**
     * @psalm-assert-if-true PhpParser\Node\Expr\Empty_ $conditional
     */
    private static function isEmptyOfOffsetWithoutId(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): bool {
        return $conditional instanceof PhpParser\Node\Expr\Empty_
            && $conditional->expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            && ExpressionIdentifier::getExtendedVarId($conditional->expr, $this_class_name, $source) === null;
    }

    /**
     * The comparison that holds when an order comparison of a variable is false (`$a <= $b` for `$a > $b`).
     * The bounds the comparison takes from the int type of the other operand can't be negated, so the negation is
     * the formula of this comparison. Neither can what a call that isn't false asserts (`strpos($a, 'x') === false`).
     */
    private static function getOppositeComparison(
        PhpParser\Node\Expr $conditional,
        FileSource $source,
    ): ?PhpParser\Node\Expr\BinaryOp {
        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
        ) {
            $false_position = AssertionFinder::hasFalseVariable($conditional, self::getNodeData($source));
            $call = $false_position === AssertionFinder::ASSIGNMENT_TO_LEFT ? $conditional->right : $conditional->left;

            if ($false_position === null || !$call instanceof PhpParser\Node\Expr\CallLike) {
                return null;
            }

            [$left, $right, $attributes] = [$conditional->left, $conditional->right, $conditional->getAttributes()];

            if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical) {
                return self::getNodeData($source)?->getIfTrueAssertions($call) !== null
                    ? new VirtualNotIdentical($left, $right, $attributes)
                    : null;
            }

            // every `@psalm-assert-if-false` tag holds where the call returned false, which the negation of what
            // several say where it didn't can't tell
            return count(self::getNodeData($source)?->getIfFalseAssertions($call) ?? []) > 1
                || (self::getNodeData($source)?->getAssertionsOfSomeTargets($call)[1] ?? []) !== []
                ? new VirtualIdentical($left, $right, $attributes)
                : null;
        }

        if (!$conditional instanceof PhpParser\Node\Expr\BinaryOp
            || !self::canBoundAVariable($conditional->left, $conditional->right)
        ) {
            return null;
        }

        $left = $conditional->left;
        $right = $conditional->right;
        $attributes = $conditional->getAttributes();

        return match (true) {
            $conditional instanceof PhpParser\Node\Expr\BinaryOp\Greater
                => new VirtualSmallerOrEqual($left, $right, $attributes),
            $conditional instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
                => new VirtualSmaller($left, $right, $attributes),
            $conditional instanceof PhpParser\Node\Expr\BinaryOp\Smaller
                => new VirtualGreaterOrEqual($left, $right, $attributes),
            $conditional instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual
                => new VirtualGreater($left, $right, $attributes),
            default => null,
        };
    }

    /**
     * Whether one operand is a variable and the other a variable, a property or an item
     *
     * @psalm-pure
     */
    private static function canBoundAVariable(PhpParser\Node\Expr $left, PhpParser\Node\Expr $right): bool
    {
        $other = $left instanceof PhpParser\Node\Expr\Variable ? $right : $left;

        return ($left instanceof PhpParser\Node\Expr\Variable || $right instanceof PhpParser\Node\Expr\Variable)
            && ($other instanceof PhpParser\Node\Expr\Variable
                || $other instanceof PhpParser\Node\Expr\PropertyFetch
                || $other instanceof PhpParser\Node\Expr\StaticPropertyFetch
                || $other instanceof PhpParser\Node\Expr\ArrayDimFetch);
    }

    /**
     * The condition with each comparison of a bool with `true` or `false` replaced by that bool or its negation
     */
    private static function replaceComparedBools(
        PhpParser\Node\Expr $conditional,
        FileSource $source,
    ): PhpParser\Node\Expr {
        if ($conditional instanceof PhpParser\Node\Expr\BooleanNot) {
            $expr = self::replaceComparedBools($conditional->expr, $source);

            return $expr === $conditional->expr
                ? $conditional
                : new VirtualBooleanNot($expr, $conditional->getAttributes());
        }

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            $left = self::replaceComparedBools($conditional->left, $source);
            $right = self::replaceComparedBools($conditional->right, $source);

            if ($left === $conditional->left && $right === $conditional->right) {
                return $conditional;
            }

            return $conditional instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
                ? new VirtualBooleanAnd($left, $right, $conditional->getAttributes())
                : new VirtualBooleanOr($left, $right, $conditional->getAttributes());
        }

        $compared_bool = self::getComparedBool($conditional, $source);

        if ($compared_bool === null) {
            return $conditional;
        }

        [$operand, $operand_negated] = $compared_bool;
        $operand = self::replaceComparedBools($operand, $source);

        return $operand_negated ? new VirtualBooleanNot($operand, $conditional->getAttributes()) : $operand;
    }

    /**
     * The bool that a comparison with `true` or `false` tests, and whether it tests its negation
     * (`f() === false`, also `switch (true) { case !f(): }`)
     *
     * @return array{PhpParser\Node\Expr, bool}|null
     * @psalm-capabilities read-props
     */
    private static function getComparedBool(PhpParser\Node\Expr $conditional, FileSource $source): ?array
    {
        if (!$conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            && !$conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            && !$conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal
            && !$conditional instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
        ) {
            return null;
        }

        foreach ([[$conditional->left, $conditional->right], [$conditional->right, $conditional->left]] as $sides) {
            [$constant, $operand] = $sides;

            if (!AssertionFinder::isBoolLiteral($constant)) {
                continue;
            }

            $operand_type = self::getNodeData($source)?->getType($operand);

            if ($operand_type === null || !$operand_type->isBool()) {
                return null;
            }

            $is_equality = $conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
                || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal;

            return [$operand, AssertionFinder::isBoolLiteral($constant, false) === $is_equality];
        }

        return null;
    }

    /**
     * Whether the expression is a condition made of others, whose formula a strict comparison with a bool takes:
     * `($a || $b) === false` is `!($a || $b)`
     */
    private static function isCompoundCondition(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        FileSource $source,
    ): bool {
        return $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalXor
            || $expr instanceof PhpParser\Node\Expr\BooleanNot
            || ($expr instanceof PhpParser\Node\Expr\Isset_ && count($expr->vars) > 1)
            || self::isEmptyOfOffsetWithoutId($expr, $this_class_name, $source);
    }

    /**
     * `$a xor $b` as `($a || $b) && (!$a || !$b)`; both sides always run, unlike those of `||`, so one that assigns
     * is not expanded
     */
    private static function expandXor(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): ?PhpParser\Node\Expr {
        if (!$conditional instanceof PhpParser\Node\Expr\BinaryOp\LogicalXor
            || self::getAssignedVarIds($conditional->left, $this_class_name, self::getNodeData($source))
            || self::getAssignedVarIds($conditional->right, $this_class_name, self::getNodeData($source))
        ) {
            return null;
        }

        $attributes = $conditional->getAttributes();

        return new VirtualBooleanAnd(
            new VirtualBooleanOr($conditional->left, $conditional->right, $attributes),
            new VirtualBooleanOr(
                new VirtualBooleanNot($conditional->left, $conditional->left->getAttributes()),
                new VirtualBooleanNot($conditional->right, $conditional->right->getAttributes()),
                $attributes,
            ),
            $attributes,
        );
    }

    /**
     * `$a ? $b : $c` as `($a && $b) || (!$a && $c)`, or as `$a && $b` where `$c` is never true, `$a ? true : false`
     * as `$a`, and `$a ?: $b` as `$a || $b`
     */
    private static function expandTernary(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): ?PhpParser\Node\Expr {
        $ternary = self::getTernary($conditional, $source);

        if ($ternary === null) {
            return null;
        }

        if ($ternary->if === null) {
            if (self::getConstantResult($ternary->else) === false) {
                return $ternary->cond;
            }

            return self::neverReturns($ternary->else)
                || self::getAssignedVarIds($ternary->else, $this_class_name, self::getNodeData($source))
                    ? null
                    : new VirtualBooleanOr($ternary->cond, $ternary->else, $conditional->getAttributes());
        }

        // the condition is evaluated once, so one that assigns is not expanded
        if (self::getAssignedVarIds($ternary->cond, $this_class_name, self::getNodeData($source))) {
            return null;
        }

        // past an arm that never returns, the condition already holds (or doesn't) in the context
        if (self::neverReturns($ternary->else)) {
            return $ternary->if;
        }

        if (self::neverReturns($ternary->if)) {
            return $ternary->else;
        }

        $attributes = $conditional->getAttributes();
        $negated_cond = new VirtualBooleanNot($ternary->cond, $ternary->cond->getAttributes());
        $if_result = self::getConstantResult($ternary->if);
        $else_result = self::getConstantResult($ternary->else);

        if ($if_result !== null && $else_result !== null && $if_result !== $else_result) {
            return $if_result ? $ternary->cond : $negated_cond;
        }

        if ($if_result === null || $else_result === null) {
            if ($if_result !== null) {
                return $if_result
                    ? new VirtualBooleanOr($ternary->cond, $ternary->else, $attributes)
                    : new VirtualBooleanAnd($negated_cond, $ternary->else, $attributes);
            }

            if ($else_result !== null) {
                return $else_result
                    ? new VirtualBooleanOr($negated_cond, $ternary->if, $attributes)
                    : new VirtualBooleanAnd($ternary->cond, $ternary->if, $attributes);
            }
        }

        if (self::getExpansionCost($ternary->cond, self::MAX_CONDITION_EXPANSION_COST)
            > self::MAX_CONDITION_EXPANSION_COST
        ) {
            Perf\Collector::cap('formula.expanded_ternary.condition_too_costly');

            return null;
        }

        return new VirtualBooleanOr(
            new VirtualBooleanAnd($ternary->cond, $ternary->if, $attributes),
            new VirtualBooleanAnd($negated_cond, $ternary->else, $attributes),
            $attributes,
        );
    }

    /**
     * The work the expansion of a condition takes. A ternary or `match (true)` there is expanded with and without its
     * negation (`!($a ? $b : $c)` is `$a ? !$b : !$c`), so its own condition counts twice; one in a call argument or
     * a closure is analysed on its own. The walk stops once the cost is past $max.
     *
     * @psalm-capabilities read-props
     */
    private static function getExpansionCost(PhpParser\Node\Expr $expr, int $max): int
    {
        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            return self::getExpansionCost($expr->expr, $max);
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalXor
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
        ) {
            $cost = self::getExpansionCost($expr->left, $max);

            return $cost > $max ? $cost : $cost + self::getExpansionCost($expr->right, $max - $cost);
        }

        if ($expr instanceof PhpParser\Node\Expr\Ternary) {
            $cost = 1 + 2 * self::getExpansionCost($expr->cond, intdiv($max - 1, 2));

            if ($cost <= $max && $expr->if !== null) {
                $cost += self::getExpansionCost($expr->if, $max - $cost);
            }

            return $cost > $max ? $cost : $cost + self::getExpansionCost($expr->else, $max - $cost);
        }

        if (!$expr instanceof PhpParser\Node\Expr\Match_
            || !$expr->cond instanceof PhpParser\Node\Expr\ConstFetch
            || $expr->cond->name->toLowerString() !== 'true'
        ) {
            return 0;
        }

        // each arm with conditions is a ternary whose else is the rest of the match
        $cost = 0;

        foreach ($expr->arms as $arm) {
            if ($arm->conds !== null) {
                $cost++;

                foreach ($arm->conds as $cond) {
                    if ($cost > $max) {
                        return $cost;
                    }

                    $cost += 2 * self::getExpansionCost($cond, intdiv($max - $cost, 2));
                }
            }

            if ($cost > $max) {
                return $cost;
            }

            $cost += self::getExpansionCost($arm->body, $max - $cost);
        }

        return $cost;
    }

    /**
     * The ternary the expression is, or the one a `match (true)` on bools stands for
     */
    private static function getTernary(PhpParser\Node\Expr $expr, FileSource $source): ?PhpParser\Node\Expr\Ternary
    {
        if ($expr instanceof PhpParser\Node\Expr\Ternary) {
            return $expr;
        }

        if (!$expr instanceof PhpParser\Node\Expr\Match_
            || !$expr->cond instanceof PhpParser\Node\Expr\ConstFetch
            || $expr->cond->name->toLowerString() !== 'true'
        ) {
            return null;
        }

        $node_data = self::getNodeData($source);
        // without a default arm, a value no arm matches throws
        $ternary = new VirtualThrow($expr->cond, $expr->getAttributes());
        $arms = [];

        foreach ($expr->arms as $arm) {
            if ($arm->conds === null) {
                $ternary = $arm->body;
            } else {
                $arms[] = $arm;
            }
        }

        foreach (array_reverse($arms) as $arm) {
            $arm_cond = null;

            foreach ($arm->conds ?? [] as $cond) {
                $type = $node_data?->getType($cond);

                if ($type === null || !$type->isBool()) {
                    return null;
                }

                $arm_cond = $arm_cond === null
                    ? $cond
                    : new VirtualBooleanOr($arm_cond, $cond, $arm->getAttributes());
            }

            if ($arm_cond !== null) {
                $ternary = new VirtualTernary($arm_cond, $arm->body, $ternary, $arm->getAttributes());
            }
        }

        return $ternary instanceof VirtualTernary ? $ternary : null;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function neverReturns(PhpParser\Node\Expr $expr): bool
    {
        while ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            $expr = $expr->expr;
        }

        return $expr instanceof PhpParser\Node\Expr\Throw_ || $expr instanceof PhpParser\Node\Expr\Exit_;
    }

    /**
     * Whether a literal is truthy, null for any other expression
     *
     * @psalm-capabilities read-props
     */
    private static function getConstantResult(PhpParser\Node\Expr $expr): ?bool
    {
        $negated = false;

        while ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            $expr = $expr->expr;
            $negated = !$negated;
        }

        if (self::isFalsyLiteral($expr)) {
            return $negated;
        }

        return $expr instanceof PhpParser\Node\Expr\ConstFetch && $expr->name->toLowerString() === 'true'
            ? !$negated
            : null;
    }

    /**
     * Whether an &&, an || or an arm anywhere in the node, closures included, assigns where it may be skipped
     */
    private static function hasAssigningRightSide(
        PhpParser\Node $node,
        ?string $this_class_name,
        ?NodeDataProvider $node_data,
    ): bool {
        if (($node instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
                || $node instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr)
            && self::getAssignedVarIds($node->right, $this_class_name, $node_data) !== []
        ) {
            return true;
        }

        if (($node instanceof PhpParser\Node\Expr\Ternary || $node instanceof PhpParser\Node\Expr\Match_)
            && self::getAssignedVarIds($node, $this_class_name, $node_data) !== []
        ) {
            return true;
        }

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $sub_node */
            $sub_node = $node->{$name};

            if ($sub_node instanceof PhpParser\Node) {
                if (self::hasAssigningRightSide($sub_node, $this_class_name, $node_data)) {
                    return true;
                }
            } elseif (is_array($sub_node)) {
                /** @var mixed $item */
                foreach ($sub_node as $item) {
                    if ($item instanceof PhpParser\Node
                        && self::hasAssigningRightSide($item, $this_class_name, $node_data)
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The variables an expression assigns, or assigns an item or property of, including those it passes to by-reference
     * parameters once it was analysed with $node_data
     *
     * @return array<string, true>
     */
    public static function getAssignedVarIds(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        ?NodeDataProvider $node_data,
    ): array {
        return self::getRootVarIds(self::getWrittenExprs([$expr], false, $node_data), $this_class_name);
    }

    /**
     * @param list<PhpParser\Node\Expr|string> $targets see getWrittenExprs()
     * @return array<string, true>
     */
    public static function getRootVarIds(array $targets, ?string $this_class_name): array
    {
        $var_ids = [];

        foreach ($targets as $target) {
            $var_id = is_string($target) ? $target : ExpressionIdentifier::getRootVarId($target, $this_class_name);

            if ($var_id !== null) {
                $var_ids[$var_id] = true;
            }
        }

        return $var_ids;
    }

    /**
     * Whether the clause tests what one of the assignments writes, an item or property of it, the array holding it, or
     * an offset or property it names
     *
     * @param array<string, true> $assigned_ids
     * @psalm-pure
     */
    public static function mentionsAnyAssigned(Clause $clause, array $assigned_ids): bool
    {
        foreach ($clause->possibilities as $var => $_) {
            if (self::isChangedByAnyAssigned($var, $assigned_ids)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $assigned_ids
     * @psalm-pure
     */
    public static function isChangedByAnyAssigned(string $var, array $assigned_ids): bool
    {
        foreach ($assigned_ids as $assigned_id => $_) {
            if ($var === $assigned_id
                || str_starts_with($var, $assigned_id . '[')
                || str_starts_with($var, $assigned_id . '->')
                || str_starts_with($assigned_id, $var . '[')
                || ExpressionIdentifier::dependsOnVar($var, $assigned_id)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * What `in_array($n, $a)` says of `$n` still holds once $expr changes `$a`, but it is about the array `$a` was: an
     * id that is no variable keeps it apart from what `$a` is now
     *
     * @param list<Clause> $clauses
     * @param array<string, true> $assigned_ids
     * @return list<Clause>
     * @psalm-capabilities read-props
     */
    private static function renameAssignedHaystacks(
        array $clauses,
        array $assigned_ids,
        PhpParser\Node\Expr $expr,
    ): array {
        foreach ($clauses as $i => $clause) {
            $possibilities = [];
            $renamed = false;

            foreach ($clause->possibilities as $var => $assertions) {
                foreach ($assertions as $key => $assertion) {
                    if (($assertion instanceof InArray || $assertion instanceof NotInArray)
                        && $assertion->haystack !== null
                        && self::isChangedByAnyAssigned($assertion->haystack, $assigned_ids)
                    ) {
                        $assertion = new ($assertion::class)(
                            $assertion->type,
                            '*' . (int) $expr->getAttribute('startFilePos') . ':' . $assertion->haystack,
                            $assertion->always_held,
                        );
                        $key = (string) $assertion;
                        $renamed = true;
                    }

                    $possibilities[$var][$key] = $assertion;
                }
            }

            if ($renamed) {
                $clauses[$i] = new Clause(
                    $possibilities,
                    $clause->creating_conditional_id,
                    $clause->creating_object_id,
                    $clause->wedge,
                    $clause->reconcilable,
                    $clause->generated,
                    $clause->redefined_vars,
                );
            }
        }

        return $clauses;
    }

    /**
     * What an expression assigns: `$a['x']` for `$a['x'] = 1`, and the array holding an item of an unknown
     * offset, `$a` for `$a[$i] = 1`
     *
     * @return array<string, true>
     */
    private static function getAssignedTargetIds(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        ?NodeDataProvider $node_data,
    ): array {
        $target_ids = [];

        foreach (self::getWrittenExprs([$expr], false, $node_data) as $target) {
            $exact = true;
            $target_id = is_string($target)
                ? $target
                : self::getAssignedTargetId($target, $this_class_name, $exact);

            if ($target_id !== null) {
                $target_ids[$target_id] = true;
            }
        }

        return $target_ids;
    }

    /**
     * @param-out bool $exact
     */
    private static function getAssignedTargetId(
        PhpParser\Node\Expr $target,
        ?string $this_class_name,
        bool &$exact,
    ): ?string {
        if ($target instanceof PhpParser\Node\Expr\Variable
            || $target instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            return ExpressionIdentifier::getVarId($target, $this_class_name);
        }

        if ($target instanceof PhpParser\Node\Expr\PropertyFetch) {
            $object_id = self::getAssignedTargetId($target->var, $this_class_name, $exact);

            if ($object_id === null || !$exact) {
                return $object_id;
            }

            if (!$target->name instanceof PhpParser\Node\Identifier) {
                $exact = false;

                return $object_id;
            }

            return $object_id . '->' . $target->name->name;
        }

        if ($target instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $array_id = self::getAssignedTargetId($target->var, $this_class_name, $exact);

            if ($array_id === null || !$exact) {
                return $array_id;
            }

            if (!$target->dim instanceof PhpParser\Node\Scalar\String_
                && !$target->dim instanceof PhpParser\Node\Scalar\Int_
            ) {
                $exact = false;

                return $array_id;
            }

            return $array_id . '[' . ExpressionIdentifier::getLiteralOffsetId($target->dim->value) . ']';
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getNodeData(FileSource $source): ?NodeDataProvider
    {
        return $source instanceof StatementsAnalyzer ? $source->node_data : null;
    }

    /**
     * Clauses for a nullsafe method call compared strictly against a bool, e.g. `$a?->m() === false`.
     *
     * The assertion scraped for a nullsafe call (its receiver is not null) only describes the call's truthy
     * side, so the equality paths cannot negate it or use it raw: a falsy result says nothing about the
     * receiver, and a result identical to `false` even proves the receiver was not null, as a null receiver
     * makes the call null rather than false.
     *
     * @return list<Clause>|null
     */
    private static function getNullsafeMethodCallBoolComparisonClauses(
        PhpParser\Node\Expr\BinaryOp $conditional,
        int $conditional_object_id,
        int $creating_object_id,
        ?string $this_class_name,
        FileSource $source,
    ): ?array {
        if ((!$conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
                && !$conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical)
            || (!$conditional->left instanceof PhpParser\Node\Expr\NullsafeMethodCall
                && !$conditional->right instanceof PhpParser\Node\Expr\NullsafeMethodCall)
        ) {
            return null;
        }

        $true_position = AssertionFinder::hasTrueVariable($conditional, self::getNodeData($source));
        $literal_is_true = $true_position !== null;
        $position = $true_position ?? AssertionFinder::hasFalseVariable($conditional, self::getNodeData($source));

        if ($position === null) {
            return null;
        }

        $nullsafe_call = $position === AssertionFinder::ASSIGNMENT_TO_RIGHT
            ? $conditional->left
            : $conditional->right;

        if (!$nullsafe_call instanceof PhpParser\Node\Expr\NullsafeMethodCall) {
            return null;
        }

        $receiver_id = ExpressionIdentifier::getExtendedVarId($nullsafe_call->var, $this_class_name, $source);

        if ($receiver_id === null) {
            return null;
        }

        $result_id = ExpressionIdentifier::getPositionId($nullsafe_call);

        $negated = $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical;

        // the character the result must have on the side the condition asserts: identical to `true` and
        // not identical to `false` both assert a truthy result, the other two a falsy one
        $asserted_truthy = $literal_is_true !== $negated;
        $asserted = $asserted_truthy ? new Truthy() : new Falsy();
        $asserted_key = (string) $asserted;

        // the call may have changed the receiver, so what it was when called says nothing about it afterwards
        $receiver_may_change = self::argumentsMayReassign($nullsafe_call, $receiver_id, $this_class_name, $source)
            || ($nullsafe_call === $conditional->left
                && self::mayReassign([$conditional->right], $receiver_id, $this_class_name, $source));

        if ($negated) {
            if ($receiver_may_change) {
                return [new Clause([], $conditional_object_id, $creating_object_id, true)];
            }

            // `!== true` is the negation of `=== true`, which also gives the assertions of the method
            $custom_assertions = $literal_is_true
                ? AssertionFinder::getCustomAssertions($nullsafe_call, $this_class_name, $source)
                : [];

            if ($custom_assertions) {
                $truthy = new Truthy();
                $falsy = new Falsy();
                $not_null = new IsNotType(new TNull());

                return Algebra::negateFormula([
                    new Clause(
                        [$result_id => [(string) $truthy => $truthy]],
                        $conditional_object_id,
                        $creating_object_id,
                    ),
                    new Clause(
                        [$result_id => [(string) $falsy => $falsy], $receiver_id => [(string) $not_null => $not_null]],
                        $conditional_object_id,
                        $creating_object_id,
                    ),
                    ...self::getNullsafeCallAssertionClauses(
                        $custom_assertions,
                        $receiver_id,
                        $conditional_object_id,
                        $creating_object_id,
                    ),
                ]);
            }

            // the result has the asserted character, or the receiver is null (which makes the call null,
            // and null is not identical to either bool)
            $null = new IsType(new TNull());

            return [
                new Clause(
                    [$result_id => [$asserted_key => $asserted], $receiver_id => [(string) $null => $null]],
                    $conditional_object_id,
                    $creating_object_id,
                ),
            ];
        }

        // the result has the asserted character, which also means the receiver was not null
        $opposite = $asserted_truthy ? new Falsy() : new Truthy();
        $opposite_key = (string) $opposite;
        $not_null = new IsNotType(new TNull());

        $asserted_clause = new Clause(
            [$result_id => [$asserted_key => $asserted]],
            $conditional_object_id,
            $creating_object_id,
        );

        if ($receiver_may_change) {
            return [$asserted_clause];
        }

        // where the call is identical to true, the method was called and returned true
        $custom_assertions = $asserted_truthy
            ? AssertionFinder::getCustomAssertions($nullsafe_call, $this_class_name, $source)
            : [];

        return [
            $asserted_clause,
            new Clause(
                [$result_id => [$opposite_key => $opposite], $receiver_id => [(string) $not_null => $not_null]],
                $conditional_object_id,
                $creating_object_id,
            ),
            ...self::getNullsafeCallAssertionClauses(
                $custom_assertions,
                $receiver_id,
                $conditional_object_id,
                $creating_object_id,
            ),
        ];
    }

    /**
     * The clauses of the assertions of a nullsafe call for where it was called
     *
     * @param list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>> $custom_assertions
     * @return list<Clause>
     */
    private static function getNullsafeCallAssertionClauses(
        array $custom_assertions,
        string $receiver_id,
        int $conditional_object_id,
        int $creating_object_id,
    ): array {
        $not_null = new IsNotType(new TNull());
        $clauses = [];

        foreach ($custom_assertions as $assertions) {
            // the receiver is not null where the call was made: said first, so that an assertion on the receiver
            // (`@psalm-assert-if-true =self<T> $this`) doesn't make that a redundant check
            if (isset($assertions[$receiver_id])) {
                $clauses[] = new Clause(
                    [$receiver_id => [(string) $not_null => $not_null]],
                    $conditional_object_id,
                    $creating_object_id,
                );
            }

            foreach ($assertions as $var => $anded_types) {
                foreach ($anded_types as $orred_types) {
                    $mapped_orred_types = [];
                    foreach ($orred_types as $orred_type) {
                        $mapped_orred_types[(string) $orred_type] = $orred_type;
                    }

                    $clauses[] = new Clause(
                        [$var => $mapped_orred_types],
                        $conditional_object_id,
                        $creating_object_id,
                        false,
                        true,
                        $orred_types[0]->hasEquality(),
                    );
                }
            }
        }

        return $clauses;
    }

    /**
     * Whether the arguments of the call can reassign its receiver: by passing it (or what holds it) to a call, which
     * may take it by reference, by assigning it, or by capturing it by reference in a closure. Once the call was
     * analysed with $node_data, only what it passes to by-reference parameters counts of what it passes to calls.
     */
    public static function argumentsMayReassign(
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\NullsafeMethodCall $call,
        string $receiver_id,
        ?string $this_class_name,
        FileSource $source,
        ?NodeDataProvider $node_data = null,
    ): bool {
        if ($call->isFirstClassCallable()) {
            return false;
        }

        return self::mayReassign($call->getArgs(), $receiver_id, $this_class_name, $source, $node_data);
    }

    /**
     * Whether evaluating the nodes can reassign the receiver, see argumentsMayReassign()
     *
     * @param array<PhpParser\Node> $nodes
     */
    public static function mayReassign(
        array $nodes,
        string $receiver_id,
        ?string $this_class_name,
        FileSource $source,
        ?NodeDataProvider $node_data = null,
    ): bool {
        $targets = self::getWrittenExprs($nodes, $node_data === null, $node_data);

        foreach ($targets as $target) {
            $target_id = is_string($target)
                ? $target
                : ExpressionIdentifier::getExtendedVarId($target, $this_class_name, $source);

            if ($target_id !== null
                && ($target_id === $receiver_id
                    || str_starts_with($receiver_id, $target_id . '->')
                    || str_starts_with($receiver_id, $target_id . '['))
            ) {
                return true;
            }
        }

        // `$a[$i]` is another item once `$i` is assigned, but not where `$i` is only passed to a call
        if ($node_data === null) {
            $targets = self::getWrittenExprs($nodes, false, self::getNodeData($source));
        }

        foreach ($targets as $target) {
            $target_id = is_string($target)
                ? $target
                : ExpressionIdentifier::getExtendedVarId($target, $this_class_name, $source);

            if ($target_id !== null && ExpressionIdentifier::dependsOnVar($receiver_id, $target_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The expressions the nodes assign in the current scope, and with $with_arguments what they pass to calls, which
     * may take them by reference (with $node_data, only what they pass to by-reference parameters). The body of a
     * closure assigns its own variables: only what it uses by reference is the outer scope's. What a reference is taken
     * to counts as assigned, as it may be written through the reference, and so does what `global` and `static` bind.
     * With $node_data, the ids of the variables a closure that is called, or passed to a call, captures by reference
     * are included too, and those of the properties the calls in the right operand of an `&&` or `||` or in a branch of
     * a ternary may have written.
     *
     * @param array<PhpParser\Node> $nodes
     * @return list<PhpParser\Node\Expr|string>
     */
    public static function getWrittenExprs(
        array $nodes,
        bool $with_arguments,
        ?NodeDataProvider $node_data = null,
    ): array {
        $iterated = [];
        $targets = self::getExprsWrittenAsAWhole($nodes, $with_arguments, $node_data, $iterated);

        return [...$targets, ...$iterated];
    }

    /**
     * As getWrittenExprs(), with what a foreach iterates by reference apart: the loop only writes its items
     *
     * @param array<PhpParser\Node> $nodes
     * @param list<PhpParser\Node\Expr> $iterated
     * @param-out list<PhpParser\Node\Expr> $iterated
     * @return list<PhpParser\Node\Expr|string>
     */
    public static function getExprsWrittenAsAWhole(
        array $nodes,
        bool $with_arguments,
        ?NodeDataProvider $node_data,
        array &$iterated,
    ): array {
        $targets = [];

        foreach ($nodes as $node) {
            self::addWrittenExprs($node, $with_arguments, $node_data, $targets, $iterated);
        }

        return $targets;
    }

    /**
     * @param list<PhpParser\Node\Expr|string> $targets
     * @param-out list<PhpParser\Node\Expr|string> $targets
     * @param list<PhpParser\Node\Expr> $iterated
     * @param-out list<PhpParser\Node\Expr> $iterated
     */
    private static function addWrittenExprs(
        PhpParser\Node $node,
        bool $with_arguments,
        ?NodeDataProvider $node_data,
        array &$targets,
        array &$iterated,
    ): void {
        // most nodes: they write nothing and hold no other node
        if (($node instanceof PhpParser\Node\Expr\Variable && is_string($node->name))
            || $node instanceof PhpParser\Node\Name
            || $node instanceof PhpParser\Node\Identifier
        ) {
            return;
        }

        if ($node instanceof PhpParser\Node\Expr\Closure) {
            foreach ($node->uses as $use) {
                if ($use->byRef) {
                    $targets[] = $use->var;
                }
            }

            return;
        }

        if ($node instanceof PhpParser\Node\Expr\ArrowFunction
            || $node instanceof PhpParser\Node\Stmt\Function_
            || $node instanceof PhpParser\Node\Stmt\ClassLike
        ) {
            return;
        }

        $callable = null;

        if ($node instanceof PhpParser\Node\Arg) {
            if ($with_arguments || $node_data?->isWrittenByReference($node->value)) {
                $targets[] = $node->value;
            }

            $callable = $node->value;
        } elseif ($node instanceof PhpParser\Node\Expr\FuncCall && $node->name instanceof PhpParser\Node\Expr) {
            $callable = $node->name;
        }

        foreach ($callable === null ? [$node] : [$node, $callable] as $caller) {
            if ($caller instanceof PhpParser\Node\Expr) {
                foreach ($node_data?->getVarIdsWrittenByCall($caller) ?? [] as $var_id => $_) {
                    $targets[] = $var_id;
                }
            }
        }

        // the ternary that stands for an arm of a `match (true)` has the attributes of the arm
        if ($node_data !== null
            && ($node instanceof PhpParser\Node\MatchArm || $node instanceof VirtualTernary)
        ) {
            /** @var array<string, true> $forgotten */
            $forgotten = $node->getAttribute(MatchAnalyzer::FORGOTTEN_FROM_ARM, []);
            $targets = [...$targets, ...array_keys($forgotten)];
        }

        if (ExpressionIdentifier::isVarWrite($node)) {
            self::addAssignedExprs($node->var, $targets);
        }

        if ($node instanceof PhpParser\Node\Expr\AssignRef
            || ($node instanceof PhpParser\Node\Expr\Assign && self::bindsItemByReference($node->var))
        ) {
            $targets[] = $node->expr;
        } elseif ($node instanceof PhpParser\Node\ArrayItem && $node->byRef) {
            $targets[] = $node->value;
        } elseif ($node instanceof PhpParser\Node\Stmt\Foreach_) {
            self::addAssignedExprs($node->valueVar, $targets);

            if ($node->keyVar !== null) {
                self::addAssignedExprs($node->keyVar, $targets);
            }

            if ($node->byRef || self::bindsItemByReference($node->valueVar)) {
                $iterated[] = $node->expr;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Unset_ || $node instanceof PhpParser\Node\Stmt\Global_) {
            foreach ($node->vars as $var) {
                $targets[] = $var;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Catch_ && $node->var !== null) {
            $targets[] = $node->var;
        } elseif ($node instanceof PhpParser\Node\StaticVar) {
            $targets[] = $node->var;
        }

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $sub_node */
            $sub_node = $node->{$name};

            if ($sub_node instanceof PhpParser\Node) {
                self::addWrittenExprs($sub_node, $with_arguments, $node_data, $targets, $iterated);
            } elseif (is_array($sub_node)) {
                /** @var mixed $item */
                foreach ($sub_node as $item) {
                    if ($item instanceof PhpParser\Node) {
                        self::addWrittenExprs($item, $with_arguments, $node_data, $targets, $iterated);
                    }
                }
            }
        }
    }

    /**
     * Whether a destructuring binds an item to a reference: `[&$a]`, `[[$a, &$b]]`
     *
     * @psalm-mutation-free
     */
    public static function bindsItemByReference(PhpParser\Node\Expr $target): bool
    {
        if ($target instanceof PhpParser\Node\Expr\List_ || $target instanceof PhpParser\Node\Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null && ($item->byRef || self::bindsItemByReference($item->value))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<PhpParser\Node\Expr|string> $targets
     * @param-out list<PhpParser\Node\Expr|string> $targets
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addAssignedExprs(PhpParser\Node\Expr $var, array &$targets): void
    {
        if (!$var instanceof PhpParser\Node\Expr\List_ && !$var instanceof PhpParser\Node\Expr\Array_) {
            $targets[] = $var;

            return;
        }

        foreach ($var->items as $item) {
            if ($item !== null) {
                self::addAssignedExprs($item->value, $targets);
            }
        }
    }

    /**
     * `$a?->b === null` is `$a === null || $a->b === null` and `$a?->b !== null` is `$a !== null && $a->b !== null`.
     * The copies of the receiver have no types, as the receiver of a nullsafe fetch is typed without the null that
     * the comparison tests it for.
     */
    private static function expandNullsafePropertyNullComparison(
        PhpParser\Node\Expr\BinaryOp $conditional,
        FileSource $source,
    ): ?PhpParser\Node\Expr {
        $nullsafe_fetch = self::getOperandComparedWithNull($conditional);

        if (!$nullsafe_fetch instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
            return null;
        }

        $receiver = self::copyWithoutTypes($nullsafe_fetch->var);

        if ($receiver === null) {
            return null;
        }

        $attributes = $conditional->getAttributes();
        $receiver_comparison = self::createNullComparison($conditional, $receiver);

        $strict = $conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical;

        // a property that can't be null (or loosely equal to null) says nothing: it is the receiver that was checked.
        // A fetch that is null only by short-circuiting has a property that is never null itself
        $property_type = AssertionFinder::getNullsafePropertyType($nullsafe_fetch, $source);

        if (($property_type !== null
                && ($strict ? !$property_type->isNullable() : $property_type->isAlwaysTruthy()))
            || ($strict && NullsafeChainState::of($nullsafe_fetch) === NullsafeChainState::ShortCircuit)
        ) {
            return $receiver_comparison;
        }

        // the property is only compared where the receiver isn't null, so `$a?->b?->c` is `$a->b->c` there, and
        // `($a = f())?->b` is `$a->b`
        $property_fetch = new VirtualPropertyFetch(
            self::withoutRootAssignment(self::withoutNullsafeFetches($receiver)),
            $nullsafe_fetch->name,
            $nullsafe_fetch->getAttributes(),
        );

        $property_comparison = self::createNullComparison($conditional, $property_fetch);

        return $conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal
            ? new VirtualBooleanOr($receiver_comparison, $property_comparison, $attributes)
            : new VirtualBooleanAnd($receiver_comparison, $property_comparison, $attributes);
    }

    /**
     * A chain with several `?->` that is null only by short-circuiting (`$a?->b?->c()`) is null exactly when the
     * receiver of its last `?->` is (`$a?->b`), which is expanded in turn. With a single `?->`, AssertionFinder asserts
     * on its receiver.
     */
    private static function expandNullsafeChainNullComparison(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): ?PhpParser\Node\Expr {
        if (!$conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            && !$conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
        ) {
            return null;
        }

        $chain = self::getOperandComparedWithNull($conditional);

        if ($chain === null
            || $chain instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || NullsafeChainState::of($chain) !== NullsafeChainState::ShortCircuit
        ) {
            return null;
        }

        $receiver = null;
        $nullsafe_links = 0;
        $calls = [];
        $link = $chain;

        while ($link instanceof PhpParser\Node\Expr\PropertyFetch
            || $link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $link instanceof PhpParser\Node\Expr\MethodCall
            || $link instanceof PhpParser\Node\Expr\NullsafeMethodCall
        ) {
            if ($link instanceof PhpParser\Node\Expr\MethodCall
                || $link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ) {
                $calls[] = $link;
            }

            if ($link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ) {
                $nullsafe_links++;
                $receiver ??= $link->var;
            }

            $link = $link->var;
        }

        if ($receiver === null || $nullsafe_links < 2) {
            return null;
        }

        $receiver_id = ExpressionIdentifier::getExtendedVarId(
            self::withoutNullsafeFetches($receiver),
            $this_class_name,
            $source,
        );

        if ($receiver_id === null) {
            return null;
        }

        // an argument that writes a receiver of the chain (`$a?->b?->c($a = null)`) changes what it is
        foreach ($calls as $call) {
            if (self::argumentsMayReassign(
                $call,
                $receiver_id,
                $this_class_name,
                $source,
                self::getNodeData($source),
            )) {
                return null;
            }
        }

        $receiver = self::copyWithoutTypes($receiver);

        return $receiver === null ? null : self::createNullComparison($conditional, $receiver);
    }

    /**
     * `empty($a?->b['k'])` is `empty($a?->b['k']) || $a === null`: it is true where the chain short-circuits, so a
     * chain that is not empty has non-null receivers. The copies of the receivers have no types, as in
     * expandNullsafePropertyNullComparison().
     */
    private static function expandEmptyOfNullsafeChain(
        PhpParser\Node\Expr\Empty_ $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): ?PhpParser\Node\Expr {
        $attributes = $conditional->getAttributes();
        $expansion = null;

        foreach (AssertionFinder::getReceiversOfNullsafeLinks($conditional->expr) as $receiver) {
            $receiver_copy = self::copyWithoutTypes($receiver);

            if ($receiver_copy === null) {
                continue;
            }

            $receiver_copy = self::withoutNullsafeFetches($receiver_copy);

            if (ExpressionIdentifier::getExtendedVarId($receiver_copy, $this_class_name, $source) === null) {
                continue;
            }

            $state = AssertionFinder::getNullsafeReceiverState($receiver, $source);

            // a receiver that cannot be null says nothing, and a variable that may be undefined or an item that the
            // array may not have is checked like isset() does
            if ($state === NullsafeReceiverState::NotNull) {
                continue;
            }

            $is_null = $state === NullsafeReceiverState::Undefined
                ? new VirtualBooleanNot(new VirtualIsset([$receiver_copy], $attributes), $attributes)
                : new VirtualIdentical(
                    $receiver_copy,
                    new VirtualConstFetch(new PhpParser\Node\Name('null'), $attributes),
                    $attributes,
                );

            $expansion = $expansion === null ? $is_null : new VirtualBooleanOr($expansion, $is_null, $attributes);
        }

        return $expansion === null
            ? null
            : new VirtualBooleanOr(
                new VirtualEmpty(self::withoutNullsafeFetches($conditional->expr), $attributes),
                $expansion,
                $attributes,
            );
    }

    /**
     * A copy of an expression, whose nodes have no types
     */
    private static function copyWithoutTypes(PhpParser\Node\Expr $expr): ?PhpParser\Node\Expr
    {
        $traverser = new PhpParser\NodeTraverser(new PhpParser\NodeVisitor\CloningVisitor());
        $copy = $traverser->traverse([$expr])[0] ?? null;

        return $copy instanceof PhpParser\Node\Expr ? $copy : null;
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function getOperandComparedWithNull(PhpParser\Node\Expr\BinaryOp $comparison): ?PhpParser\Node\Expr
    {
        return match (true) {
            self::isNullLiteral($comparison->right) => $comparison->left,
            self::isNullLiteral($comparison->left) => $comparison->right,
            default => null,
        };
    }

    /**
     * A comparison with null like $like, with $operand in place of the operand compared with null. It has the position
     * of $operand, as a condition without a variable is identified by its position: the two comparisons
     * `f()?->b !== null` expands to are not the same condition.
     */
    private static function createNullComparison(
        PhpParser\Node\Expr\BinaryOp $like,
        PhpParser\Node\Expr $operand,
    ): PhpParser\Node\Expr\BinaryOp {
        [$left, $right] = self::isNullLiteral($like->right) ? [$operand, $like->right] : [$like->left, $operand];
        $attributes = $operand->getAttributes();

        return match (true) {
            $like instanceof PhpParser\Node\Expr\BinaryOp\Identical => new VirtualIdentical($left, $right, $attributes),
            $like instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
                => new VirtualNotIdentical($left, $right, $attributes),
            $like instanceof PhpParser\Node\Expr\BinaryOp\Equal => new VirtualEqual($left, $right, $attributes),
            default => new VirtualNotEqual($left, $right, $attributes),
        };
    }

    /**
     * What a chain of properties and offsets reads once the assignment at its root is done: `$a->b` for
     * `($a = f())->b`
     */
    private static function withoutRootAssignment(PhpParser\Node\Expr $expr): PhpParser\Node\Expr
    {
        if ($expr instanceof PhpParser\Node\Expr\Assign
            || $expr instanceof PhpParser\Node\Expr\AssignRef
            || $expr instanceof PhpParser\Node\Expr\AssignOp
        ) {
            // `[$a] = f()` gives what f() returns, and `$a[]` can't be read
            return $expr->var instanceof PhpParser\Node\Expr\Variable
                || $expr->var instanceof PhpParser\Node\Expr\PropertyFetch
                || $expr->var instanceof PhpParser\Node\Expr\StaticPropertyFetch
                    ? $expr->var
                    : $expr;
        }

        if ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $var = self::withoutRootAssignment($expr->var);

            return $var === $expr->var ? $expr : new VirtualArrayDimFetch($var, $expr->dim, $expr->getAttributes());
        }

        if ($expr instanceof PhpParser\Node\Expr\PropertyFetch) {
            $var = self::withoutRootAssignment($expr->var);

            return $var === $expr->var ? $expr : new VirtualPropertyFetch($var, $expr->name, $expr->getAttributes());
        }

        return $expr;
    }

    /**
     * A chain of properties and offsets with every `?->` replaced by `->`
     */
    public static function withoutNullsafeFetches(PhpParser\Node\Expr $expr): PhpParser\Node\Expr
    {
        if ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $var = self::withoutNullsafeFetches($expr->var);

            if ($var !== $expr->var) {
                return new VirtualArrayDimFetch($var, $expr->dim, $expr->getAttributes());
            }
        }

        if ($expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $expr instanceof PhpParser\Node\Expr\PropertyFetch
        ) {
            $var = self::withoutNullsafeFetches($expr->var);

            if ($var !== $expr->var || $expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
                return new VirtualPropertyFetch($var, $expr->name, $expr->getAttributes());
            }
        }

        return $expr;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isNullLiteral(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\ConstFetch && $expr->name->toLowerString() === 'null';
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function isFalsyLiteral(PhpParser\Node\Expr $expr): bool
    {
        return ($expr instanceof PhpParser\Node\Expr\ConstFetch
                && in_array($expr->name->toLowerString(), ['false', 'null'], true))
            || ($expr instanceof PhpParser\Node\Scalar\Int_ && $expr->value === 0)
            || ($expr instanceof PhpParser\Node\Scalar\Float_ && $expr->value === 0.0)
            || ($expr instanceof PhpParser\Node\Scalar\String_ && in_array($expr->value, ['', '0'], true))
            || ($expr instanceof PhpParser\Node\Expr\Array_ && $expr->items === []);
    }
}
