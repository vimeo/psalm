<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\InvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualIsset;
use Psalm\Type;
use Psalm\Type\Reconciler;

use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function count;
use function spl_object_id;

/**
 * @internal
 */
final class IssetAnalyzer
{
    /**
     * The type of the property the fetch gave the context, if it did
     */
    private static function analyzeThisPropertyFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $isset_var,
        string $var_id,
        Context $context,
    ): Type\Union {
        // isset() only tests whether the property is there: one the class doesn't declare is not reported
        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = true;

        InstancePropertyFetchAnalyzer::analyze($statements_analyzer, $isset_var, $context);

        $context->inside_isset = $was_inside_isset;

        return $context->vars_in_scope[$var_id] ?? Type::getMixed();
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Isset_ $stmt,
        Context $context,
    ): void {
        $last_offset = count($stmt->vars) - 1;

        // the types the arguments before the current one narrowed, and what they were before
        $narrowed_types = [];
        $types_before_narrowing = [];

        foreach ($stmt->vars as $offset => $isset_var) {
            if ($isset_var instanceof PhpParser\Node\Expr\PropertyFetch
                && $isset_var->var instanceof PhpParser\Node\Expr\Variable
                && $isset_var->var->name === 'this'
                && $isset_var->name instanceof PhpParser\Node\Identifier
            ) {
                $var_id = '$this->' . $isset_var->name->name;

                if (!isset($context->vars_in_scope[$var_id])) {
                    $context->vars_in_scope[$var_id] = isset($context->vars_in_scope['$this'])
                        ? self::analyzeThisPropertyFetch($statements_analyzer, $isset_var, $var_id, $context)
                        : Type::getMixed();
                    $context->vars_possibly_in_scope[$var_id] = true;
                }
            } elseif (!self::isValidStatement($isset_var)) {
                IssueBuffer::maybeAdd(
                    new InvalidArgument(
                        'Isset only works with variables and array elements',
                        new CodeLocation($statements_analyzer->getSource(), $isset_var),
                        'empty',
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            self::analyzeIssetVar($statements_analyzer, $isset_var, $context);

            if ($offset !== $last_offset) {
                // each argument is only evaluated when the ones before it are set
                self::narrowToIsset(
                    $statements_analyzer,
                    $stmt,
                    $isset_var,
                    $context,
                    $narrowed_types,
                    $types_before_narrowing,
                );
            }
        }

        self::forgetChangedNarrowings($context, $narrowed_types, $types_before_narrowing);

        foreach ($types_before_narrowing as $var_id => $type) {
            if ($type === null) {
                unset($context->vars_in_scope[$var_id]);
            } else {
                $context->vars_in_scope[$var_id] = $type;
            }
        }

        $statements_analyzer->node_data->setType($stmt, Type::getBool());
    }

    /**
     * @param array<string, Type\Union> $narrowed_types
     * @param array<string, Type\Union|null> $types_before_narrowing
     */
    private static function narrowToIsset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Isset_ $stmt,
        PhpParser\Node\Expr $isset_var,
        Context $context,
        array &$narrowed_types,
        array &$types_before_narrowing,
    ): void {
        $single_isset = new VirtualIsset([$isset_var], $stmt->getAttributes());
        $cond_id = spl_object_id($single_isset);

        $clauses = FormulaGenerator::getFormula(
            $cond_id,
            $cond_id,
            $single_isset,
            $context->self,
            $statements_analyzer,
            $statements_analyzer->getCodebase(),
        );

        $active_assertions = [];
        $assertions = Algebra::getTruthsFromFormula($clauses, $cond_id, active_truths: $active_assertions);

        if (!$assertions) {
            return;
        }

        // a later argument may have assigned a variable narrowed before it
        self::forgetChangedNarrowings($context, $narrowed_types, $types_before_narrowing);

        $changed_var_ids = [];

        // the location of the whole isset(), where a redundant argument is also reported when it is a condition
        [$vars_in_scope] = Reconciler::reconcileKeyedTypes(
            $assertions,
            $active_assertions,
            $context->vars_in_scope,
            $context->references_in_scope,
            $changed_var_ids,
            array_fill_keys(array_keys($assertions), true),
            $statements_analyzer,
            $statements_analyzer->getTemplateTypeMap() ?? [],
            $context->inside_loop,
            new CodeLocation($statements_analyzer->getSource(), $stmt),
            $context->inside_negation,
        );

        foreach ($changed_var_ids as $var_id => $_) {
            if (!array_key_exists($var_id, $types_before_narrowing)) {
                $types_before_narrowing[$var_id] = $context->vars_in_scope[$var_id] ?? null;
            }

            if (isset($vars_in_scope[$var_id])) {
                $context->vars_in_scope[$var_id] = $narrowed_types[$var_id] = $vars_in_scope[$var_id];
            }
        }
    }

    /**
     * @param array<string, Type\Union> $narrowed_types
     * @param array<string, Type\Union|null> $types_before_narrowing
     * @psalm-capabilities read-props
     */
    private static function forgetChangedNarrowings(
        Context $context,
        array &$narrowed_types,
        array &$types_before_narrowing,
    ): void {
        foreach ($types_before_narrowing as $var_id => $_) {
            // reading a property again stores it with the data-flow nodes of the read, which is not an assignment
            if (!isset($narrowed_types[$var_id], $context->vars_in_scope[$var_id])
                || !$context->vars_in_scope[$var_id]->equals($narrowed_types[$var_id], false, false)
            ) {
                unset($types_before_narrowing[$var_id], $narrowed_types[$var_id]);
            }
        }
    }

    public static function analyzeIssetVar(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): void {
        NullsafeAnalyzer::markIssetChain($stmt);

        // isset mode is restored, not left: a nullsafe fetch in isset mode checks with isset() whether the array has
        // its receiver
        $was_inside_isset = $context->inside_isset;
        $was_isset_root_id = $context->isset_root_id;

        $context->inside_isset = true;
        $context->isset_root_id = spl_object_id($stmt);

        ExpressionAnalyzer::analyze($statements_analyzer, $stmt, $context);

        $context->inside_isset = $was_inside_isset;
        $context->isset_root_id = $was_isset_root_id;
    }

    /**
     * @psalm-pure
     */
    private static function isValidStatement(PhpParser\Node\Expr $stmt): bool
    {
        return $stmt instanceof PhpParser\Node\Expr\Variable
            || $stmt instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $stmt instanceof PhpParser\Node\Expr\PropertyFetch
            || $stmt instanceof PhpParser\Node\Expr\StaticPropertyFetch
            || $stmt instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $stmt instanceof PhpParser\Node\Expr\ClassConstFetch
            || $stmt instanceof PhpParser\Node\Expr\AssignRef;
    }
}
