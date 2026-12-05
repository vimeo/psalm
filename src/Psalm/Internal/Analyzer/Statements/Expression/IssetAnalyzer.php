<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\InvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanAnd;
use Psalm\Node\Expr\VirtualIsset;
use Psalm\Type;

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
        InstancePropertyFetchAnalyzer::analyze($statements_analyzer, $isset_var, $context);

        return $context->vars_in_scope[$var_id] ?? Type::getMixed();
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Isset_ $stmt,
        Context $context,
    ): void {
        if (count($stmt->vars) > 1) {
            // each variable is only evaluated when the ones before it are set
            $and = null;

            foreach ($stmt->vars as $isset_var) {
                $single_isset = new VirtualIsset([$isset_var], $isset_var->getAttributes());
                $and = $and === null
                    ? $single_isset
                    : new VirtualBooleanAnd($and, $single_isset, $stmt->getAttributes());
            }

            ExpressionAnalyzer::analyze($statements_analyzer, $and, $context);
            $statements_analyzer->node_data->setType($stmt, Type::getBool());

            return;
        }

        foreach ($stmt->vars as $isset_var) {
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
        }

        $statements_analyzer->node_data->setType($stmt, Type::getBool());
    }

    public static function analyzeIssetVar(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): void {
        $context->inside_isset = true;
        $context->isset_root_id = spl_object_id($stmt);

        ExpressionAnalyzer::analyze($statements_analyzer, $stmt, $context);

        $context->inside_isset = false;
        $context->isset_root_id = 0;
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
