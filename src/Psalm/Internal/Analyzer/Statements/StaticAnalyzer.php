<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use Closure;
use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\ReferenceConstraint;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Issue\ImpureStaticVariable;
use Psalm\Issue\ReferenceConstraintViolation;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Union;

use function is_string;
use function strtolower;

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
        $codebase = $statements_analyzer->getCodebase();

        $statements_analyzer->signalMutation(
            Capabilities::READ_GLOBALS | Capabilities::WRITE_GLOBALS,
            $context,
            'static variable',
            ImpureStaticVariable::class,
            $stmt,
        );

        foreach ($stmt->vars as $var) {
            if (!is_string($var->var->name)) {
                continue;
            }

            $var_id = '$' . $var->var->name;

            $doc_comment = $stmt->getDocComment();

            $comment_type = null;

            if ($doc_comment) {
                $var_comments = CommentAnalyzer::getVarComments($doc_comment, $statements_analyzer, $var->var);
                $comment_type = CommentAnalyzer::populateVarTypesFromDocblock(
                    $var_comments,
                    $var->var,
                    $context,
                    $statements_analyzer,
                );
            }

            if ($var->default) {
                if (ExpressionAnalyzer::analyze($statements_analyzer, $var->default, $context) === false) {
                    return;
                }

                if ($comment_type
                    && ($var_default_type = $statements_analyzer->node_data->getType($var->default))
                    && !UnionTypeComparator::isContainedBy(
                        $codebase,
                        $var_default_type,
                        $comment_type,
                    )
                ) {
                    IssueBuffer::maybeAdd(
                        new ReferenceConstraintViolation(
                            $var_id . ' of type ' . $comment_type->getId() . ' cannot be assigned type '
                                . $var_default_type->getId(),
                            new CodeLocation($statements_analyzer, $var),
                        ),
                    );
                }
            }

            FunctionLikeAnalyzer::unbindByRefParam($codebase, $context, $var_id);
            $context->forgetReferencesPossiblyBound($var_id);

            // the variable is bound to the static variable instead: what it was bound to by reference keeps its value
            if (isset($context->references_in_scope[$var_id]) || ($context->referenced_counts[$var_id] ?? 0) > 0) {
                $context->removePossibleReference($var_id);
            }

            if ($comment_type) {
                $context->byref_constraints[$var_id] = new ReferenceConstraint(
                    $comment_type,
                    declared_type: $comment_type,
                );
            }

            if ($context->check_variables) {
                $context->vars_in_scope[$var_id] = self::bindToStaticVariable(
                    $statements_analyzer,
                    $context,
                    $var,
                    $var_id,
                    $comment_type
                        ?: self::getTypeOfUnwrittenStaticVariable($statements_analyzer, $var)
                        ?: Type::getMixed(),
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
    }

    /**
     * A static variable holds what an earlier call left in it, so it is only of the type of its initializer when
     * the function-like never writes it: no assignment, increment, unset, reference, by-reference use or iteration,
     * and no call it is an argument of, which may take it by reference. A function-like returning by reference may
     * hand it to a caller that writes it.
     *
     * The initializer runs once, and its value is shared by every instance and (from PHP 8.1) every subclass
     * inheriting the method, so a type naming a template or `static` holds for the first call only.
     */
    private static function getTypeOfUnwrittenStaticVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\StaticVar $var,
    ): ?Union {
        $source = $statements_analyzer->getSource();
        $default_type = $var->default ? $statements_analyzer->node_data->getType($var->default) : null;

        if (!$default_type
            || !$source instanceof FunctionLikeAnalyzer
            || !is_string($var->var->name)
            || $source->getFunctionLikeNode()->returnsByRef()
        ) {
            return null;
        }

        $template_collector = new TemplateTypeCollector(true);
        $template_collector->traverse($default_type);
        $static_visitor = new ContainsStaticVisitor();
        $static_visitor->traverse($default_type);

        if ($template_collector->getTemplateTypes() !== [] || $static_visitor->matches()) {
            return null;
        }

        $name = $var->var->name;
        $names_variable = static fn(?PhpParser\Node $node): bool => $node !== null
            && self::isFoundInScope(
                [$node],
                static fn(PhpParser\Node $inner): bool => $inner instanceof PhpParser\Node\Expr\Variable
                    && $inner->name === $name,
            );

        $written = self::isFoundInScope(
            $source->getFunctionLikeNode()->getStmts() ?? [],
            static fn(PhpParser\Node $node): bool => match (true) {
                $node instanceof PhpParser\Node\Expr\Assign,
                $node instanceof PhpParser\Node\Expr\AssignOp => $names_variable($node->var),
                $node instanceof PhpParser\Node\Expr\AssignRef => $names_variable($node->var)
                    || $names_variable($node->expr),
                $node instanceof PhpParser\Node\Expr\PreInc,
                $node instanceof PhpParser\Node\Expr\PreDec,
                $node instanceof PhpParser\Node\Expr\PostInc,
                $node instanceof PhpParser\Node\Expr\PostDec => $names_variable($node->var),
                $node instanceof PhpParser\Node\Arg => $names_variable($node->value),
                $node instanceof PhpParser\Node\ArrayItem => $node->byRef && $names_variable($node->value),
                $node instanceof PhpParser\Node\ClosureUse => $node->byRef && $node->var->name === $name,
                $node instanceof PhpParser\Node\Stmt\Foreach_ => $names_variable($node->valueVar)
                    || $names_variable($node->keyVar)
                    || ($node->byRef && $names_variable($node->expr)),
                $node instanceof PhpParser\Node\Stmt\Catch_ => $node->var?->name === $name,
                $node instanceof PhpParser\Node\Stmt\Unset_,
                $node instanceof PhpParser\Node\Stmt\Global_ => $names_variable($node),
                $node instanceof PhpParser\Node\StaticVar => $node !== $var && $node->var->name === $name,
                // a variable variable, an included file, eval() or extract() may write any variable
                $node instanceof PhpParser\Node\Expr\Variable => !is_string($node->name),
                $node instanceof PhpParser\Node\Expr\Include_,
                $node instanceof PhpParser\Node\Expr\Eval_ => true,
                $node instanceof PhpParser\Node\Expr\FuncCall => $node->name instanceof PhpParser\Node\Name
                    && strtolower($node->name->getLast()) === 'extract',
                default => false,
            },
        );

        return $written ? null : $default_type;
    }

    /**
     * Whether a node of the current scope matches: the body of a closure, an arrow function, a function or a class
     * has variables of its own, so only what a closure uses is looked at.
     *
     * @param array<PhpParser\Node> $nodes
     * @param Closure(PhpParser\Node): bool $filter
     */
    private static function isFoundInScope(array $nodes, Closure $filter): bool
    {
        $visitor = new class ($filter) extends PhpParser\NodeVisitorAbstract {
            public bool $found = false;

            /** @param Closure(PhpParser\Node): bool $filter */
            public function __construct(
                private readonly Closure $filter,
            ) {
            }

            #[Override]
            public function enterNode(PhpParser\Node $node): ?int
            {
                if ($node instanceof PhpParser\Node\Expr\ArrowFunction
                    || $node instanceof PhpParser\Node\Stmt\Function_
                    || $node instanceof PhpParser\Node\Stmt\ClassLike
                ) {
                    return PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                $candidates = $node instanceof PhpParser\Node\Expr\Closure ? $node->uses : [$node];

                foreach ($candidates as $candidate) {
                    if (($this->filter)($candidate)) {
                        $this->found = true;

                        return PhpParser\NodeVisitor::STOP_TRAVERSAL;
                    }
                }

                return $node instanceof PhpParser\Node\Expr\Closure
                    ? PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN
                    : null;
            }
        };

        $traverser = new PhpParser\NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($nodes);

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
        PhpParser\Node\StaticVar $var,
        string $var_id,
        Union $type,
    ): Union {
        $source = $statements_analyzer->getSource();
        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if (!$taint_flow_graph || !$source instanceof FunctionLikeAnalyzer) {
            return $type;
        }

        $static_node = DataFlowNode::getForStaticVariable($source->getId(), $var_id);

        $taint_flow_graph->addNode($static_node);
        $taint_flow_graph->addSharedState($static_node);

        $default_type = $var->default ? $statements_analyzer->node_data->getType($var->default) : null;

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

            foreach ($context->vars_in_scope[$var_id]->parent_nodes as $parent_node) {
                $taint_flow_graph->addPath($parent_node, $out_node, '=');
            }
        }
    }
}
