<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\SyntaxVersionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\ReferenceConstraint;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\ContainsObjectShapeVisitor;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Issue\ImpureStaticVariable;
use Psalm\Issue\InvalidScope;
use Psalm\Issue\ReferenceConstraintViolation;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Union;

use function is_string;

/**
 * @internal
 */
final class StaticAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Static_ $stmt,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $statements_analyzer->signalMutation(
            Capabilities::READ_GLOBALS | Capabilities::WRITE_GLOBALS,
            $context,
            'static variable',
            ImpureStaticVariable::class,
            $stmt,
        );

        $var_types = AssignmentAnalyzer::getDeclaredVarTypes($statements_analyzer, $stmt, $context);

        foreach ($stmt->vars as $var) {
            if (!is_string($var->var->name)) {
                continue;
            }

            $var_id = '$' . $var->var->name;

            $comment_type = $var_types[$var_id] ?? null;
            $default_type = null;

            if ($var->default) {
                SyntaxVersionAnalyzer::analyzeInitializer(
                    $statements_analyzer,
                    [$var->default],
                    $statements_analyzer->getSuppressedIssues(),
                );

                $was_inside_general_use = $context->inside_general_use;
                $context->inside_general_use = true;
                $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $var->default, $context);
                $context->inside_general_use = $was_inside_general_use;

                if ($analyzed === false) {
                    return;
                }

                $default_type = $statements_analyzer->node_data->getType($var->default);

                if ($comment_type
                    && $default_type
                    && !UnionTypeComparator::isContainedBy($codebase, $default_type, $comment_type)
                ) {
                    IssueBuffer::maybeAdd(
                        new ReferenceConstraintViolation(
                            $var_id . ' of type ' . $comment_type->getId() . ' cannot be assigned type '
                                . $default_type->getId(),
                            new CodeLocation($statements_analyzer, $var),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }

            if ($var_id === '$this' && IssueBuffer::acceptsOrRecords(
                new InvalidScope(
                    'Cannot use ' . $var_id . ' as static variable',
                    new CodeLocation($statements_analyzer, $var->var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            )) {
                continue;
            }

            $type = $comment_type
                ?? ($default_type && self::keepsItsInitialType($statements_analyzer, $var->var, $default_type)
                    ? $default_type
                    : Type::getMixed());

            AssignmentAnalyzer::releaseVariable($statements_analyzer, $context, $var_id, $type);

            if ($comment_type) {
                $context->byref_constraints[$var_id] = new ReferenceConstraint(
                    $comment_type,
                    declared_type: $comment_type,
                );
            }

            $context->vars_in_scope[$var_id] = self::bindToStaticVariable(
                $statements_analyzer,
                $context,
                $var_id,
                $type,
                $default_type,
            );
            $context->vars_possibly_in_scope[$var_id] = true;
            $context->assigned_var_ids[$var_id] = (int) $stmt->getAttribute('startFilePos');
            $statements_analyzer->byref_uses[$var_id] = true;

            $location = new CodeLocation($statements_analyzer, $var);

            $statements_analyzer->registerVariable(
                $var_id,
                $location,
                $context->branch_point,
            );
        }
    }

    /**
     * A static variable holds what an earlier call left in it, so it is only of the type of its initializer when
     * the function-like never writes it (see FormulaGenerator::getWrittenExprs()). A call it is an argument of may
     * take it by reference, and a function-like returning by reference may hand it to a caller that writes it.
     *
     * The initializer runs once, and its value is shared by every instance and (from PHP 8.1) every subclass
     * inheriting the method, so a type naming a template or `static` holds for the first call only. What holds an
     * object, a copy of the variable included, may write its properties, so an object shape does too.
     */
    private static function keepsItsInitialType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $var,
        Union $default_type,
    ): bool {
        $source = $statements_analyzer->getSource();

        if (!$source instanceof FunctionLikeAnalyzer || $source->getFunctionLikeNode()->returnsByRef()) {
            return false;
        }

        $template_collector = new TemplateTypeCollector(true);
        $template_collector->traverse($default_type);
        if ($template_collector->getTemplateTypes() !== []
            || (new ContainsStaticVisitor())->isIn($default_type)
            || (new ContainsObjectShapeVisitor())->isIn($default_type)
        ) {
            return false;
        }

        $stmts = $source->getFunctionLikeNode()->getStmts() ?? [];

        foreach (FormulaGenerator::getWrittenExprs($stmts, true) as $written) {
            while ($written instanceof PhpParser\Node\Expr\ArrayDimFetch
                || $written instanceof PhpParser\Node\Expr\PropertyFetch
            ) {
                $written = $written->var;
            }

            // its own declaration is no write
            if ($written instanceof PhpParser\Node\Expr\Variable
                && $written !== $var
                && $written->name === $var->name
            ) {
                return false;
            }
        }

        return !self::mayWriteAnyVariable($stmts);
    }

    /**
     * Whether a node of the current scope may write any variable: the body of a closure, an arrow function, a
     * function or a class has variables of its own
     *
     * @param array<PhpParser\Node> $stmts
     */
    private static function mayWriteAnyVariable(array $stmts): bool
    {
        $visitor = new class extends PhpParser\NodeVisitorAbstract {
            public bool $found = false;

            /**
             * @psalm-capabilities read-props|write-this-props|write-refs
             */
            #[Override]
            public function enterNode(PhpParser\Node $node): ?int
            {
                if (ExpressionIdentifier::mayWriteAnyVariable($node)) {
                    $this->found = true;

                    return PhpParser\NodeVisitor::STOP_TRAVERSAL;
                }

                return $node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike
                    ? PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN
                    : null;
            }
        };

        $traverser = new PhpParser\NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->found;
    }

    /**
     * The static variable of the function-like analyzed holds what all its calls leave in it (see
     * DataFlowNode::getForStaticVariable()), as a static property does: the variable bound to it, of type
     * $type, reads it, and its default and what the variable holds after each statement flow into it (see
     * taintBoundStaticVariables()).
     */
    private static function bindToStaticVariable(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        Union $type,
        ?Union $default_type,
    ): Union {
        $source = $statements_analyzer->getSource();
        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if (!$taint_flow_graph || !$source instanceof FunctionLikeAnalyzer) {
            return $type;
        }

        $static_node = DataFlowNode::getForStaticVariable($source->getId(), $var_id, $source->getStorage());

        $taint_flow_graph->addNode($static_node);
        $taint_flow_graph->addSharedState($static_node);

        foreach ($default_type->parent_nodes ?? [] as $parent_node) {
            $taint_flow_graph->addPath($parent_node, $static_node, '=');
        }

        // what the variable holds when it stops referencing the static variable, as for a by-reference parameter
        $context->by_ref_param_out_nodes[$var_id] = $static_node;

        return $type->addParentNodes([$static_node->id => $static_node]);
    }

    /**
     * A variable bound to a static variable is it: what it holds after each statement flows into it, as the
     * function-like may run again before it returns, through a call it makes, and read it.
     */
    public static function taintBoundStaticVariables(StatementsAnalyzer $statements_analyzer, Context $context): void
    {
        if (!$context->by_ref_param_out_nodes
            || !$taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()
        ) {
            return;
        }

        foreach ($context->by_ref_param_out_nodes as $var_id => $out_node) {
            if (!isset($context->vars_in_scope[$var_id]) || !$taint_flow_graph->isSharedState($out_node)) {
                continue;
            }

            $parent_nodes = $context->vars_in_scope[$var_id]->parent_nodes;

            // most variables hold what they did after the previous statement
            if ($taint_flow_graph->hasPlainPaths($parent_nodes, $out_node)) {
                continue;
            }

            foreach ($parent_nodes as $parent_node) {
                $taint_flow_graph->addPath($parent_node, $out_node, '=');
            }
        }
    }
}
