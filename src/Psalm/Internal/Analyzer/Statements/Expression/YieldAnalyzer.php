<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

/**
 * @internal
 */
final class YieldAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Yield_ $stmt,
        Context $context,
    ): bool {
        self::checkGeneratorConstructorOrDestructor($statements_analyzer, $stmt);

        $var_comment_type = AssignmentAnalyzer::applyVarComments($statements_analyzer, $stmt, $context, true);

        if ($stmt->key
            && !self::analyzeYieldedExpression($statements_analyzer, $stmt->key, $context, 'arraykey-assignment')
        ) {
            return false;
        }

        if ($stmt->value
            && !self::analyzeYieldedExpression($statements_analyzer, $stmt->value, $context, 'arrayvalue-assignment')
        ) {
            return false;
        }

        $codebase = $statements_analyzer->codebase;

        $source = $statements_analyzer->getSource();

        $declared_send_type = $source instanceof FunctionLikeAnalyzer
            ? self::getDeclaredSendType(
                $codebase,
                $context,
                $source->getFunctionLikeStorage($statements_analyzer)->return_type,
            )
            : null;

        $awaited_type = $stmt->value
            ? self::getAwaitedType(
                $codebase,
                $context,
                $var_comment_type ?? $statements_analyzer->node_data->getType($stmt->value) ?? Type::getMixed(),
                $declared_send_type,
            )
            : null;

        foreach ([$stmt->key, $stmt->value] as $yielded_expr) {
            if ($yielded_expr !== null) {
                ObjectHandOffAnalyzer::forgetFreshness(
                    $statements_analyzer,
                    $context,
                    $yielded_expr,
                    $statements_analyzer->node_data->getType($yielded_expr),
                );
            }
        }

        if ($stmt->value && $source instanceof FunctionLikeAnalyzer && $source->getFunctionLikeNode()->returnsByRef()) {
            PropertyWrites::record($statements_analyzer, $context, $stmt->value);
        }

        ObjectHandOffAnalyzer::forgetWhatMayChangeWhileSuspended($statements_analyzer, $context);

        if ($source instanceof FunctionLikeAnalyzer && !$source->getSource() instanceof TraitAnalyzer) {
            $source->examineParamTypes($statements_analyzer, $context, $codebase, $stmt);
        }

        $statements_analyzer->node_data->setType(
            $stmt,
            self::taintYieldResult(
                $statements_analyzer,
                $context,
                $stmt,
                // without a declared Generator, what the caller sends is unknown
                $awaited_type ?? $declared_send_type ?? Type::getMixed(),
            ),
        );

        return true;
    }

    /**
     * @param 'arraykey-assignment'|'arrayvalue-assignment' $path_type
     */
    private static function analyzeYieldedExpression(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
        string $path_type,
    ): bool {
        $was_inside_call = $context->inside_call;
        $context->inside_call = true;
        $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $expr, $context);
        $context->inside_call = $was_inside_call;

        if (!$analyzed) {
            return false;
        }

        self::taintGenerator(
            $statements_analyzer,
            $context,
            $statements_analyzer->node_data->getType($expr),
            $path_type,
        );

        return true;
    }

    /**
     * What a coroutine runner sends back for a yielded value: what the `@psalm-yield` of its class says. For a part of
     * the union without one, it is the declared send type or, if that says nothing, the value itself. Null when no
     * part has a `@psalm-yield`.
     */
    private static function getAwaitedType(
        Codebase $codebase,
        Context $context,
        Union $yielded_type,
        ?Union $declared_send_type,
    ): ?Union {
        $awaited_types = [];

        foreach ($yielded_type->getAtomicTypes() as $key => $atomic_type) {
            $awaited_type = $atomic_type instanceof TNamedObject
                ? self::getAwaitedTypeOfObject($codebase, $context, $atomic_type)
                : null;

            if ($awaited_type !== null) {
                $awaited_types[$key] = $awaited_type;
            }
        }

        if ($awaited_types === []) {
            return null;
        }

        if ($declared_send_type?->isMixed()) {
            $declared_send_type = null;
        }

        $sent_type = null;

        foreach ($yielded_type->getAtomicTypes() as $key => $atomic_type) {
            $sent_type = Type::combineUnionTypes(
                $sent_type,
                $awaited_types[$key] ?? $declared_send_type ?? new Union([$atomic_type], [
                    'ignore_nullable_issues' => $yielded_type->ignore_nullable_issues,
                    'ignore_falsable_issues' => $yielded_type->ignore_falsable_issues,
                ]),
                $codebase,
            );
        }

        // keeps the data flow of the yielded value
        return $yielded_type->getBuilder()->substitute($yielded_type, $sent_type)->freeze();
    }

    private static function getAwaitedTypeOfObject(
        Codebase $codebase,
        Context $context,
        TNamedObject $object_type,
    ): ?Union {
        if (!$codebase->classlikes->classOrInterfaceExists($object_type->value, null, $context)) {
            return null;
        }

        $storage = $codebase->classlike_storage_provider->get($object_type->value);

        if (!$storage->details?->yield) {
            return null;
        }

        $declaring_storage = $storage->details?->declaring_yield_fqcn !== null
            ? $codebase->classlike_storage_provider->get($storage->details?->declaring_yield_fqcn)
            : $storage;

        $awaited_type = TypeExpander::expandUnion(
            $codebase,
            $storage->details?->yield,
            $object_type->value,
            $object_type->value,
            null,
        );

        $declaring_template_types = $declaring_storage->getClassTemplateTypes();

        if ($declaring_template_types === []) {
            return $awaited_type;
        }

        if (!$object_type instanceof TGenericObject) {
            $object_type = new TGenericObject(
                $object_type->value,
                $storage->getClassTemplateTypes() ?: $declaring_template_types,
            );
        }

        return AtomicPropertyFetchAnalyzer::localizePropertyType(
            $codebase,
            $awaited_type,
            $object_type,
            $storage,
            $declaring_storage,
            false,
        );
    }

    private static function getDeclaredSendType(Codebase $codebase, Context $context, ?Union $return_type): ?Union
    {
        foreach ($return_type?->getAtomicTypes() ?? [] as $atomic_type) {
            if ($atomic_type instanceof TGenericObject && $atomic_type->value === 'Generator') {
                $send_type = $atomic_type->type_params[2] ?? Type::getMixed();

                // nothing is sent to a generator of a void send type: `yield` is null there
                return $send_type->isVoid()
                    ? Type::getNull()
                    : self::expandSendType($codebase, $context, $send_type);
            }
        }

        return null;
    }

    /**
     * The send type of the declared return type, with constants, `self` and `static` resolved: `static` has the
     * templates of the class
     */
    public static function expandSendType(Codebase $codebase, Context $context, Union $send_type): Union
    {
        $class_storage = $context->self !== null
            ? $codebase->classlike_storage_provider->get($context->self)
            : null;

        return TypeExpander::expandUnion(
            $codebase,
            $send_type,
            $context->self,
            $class_storage !== null
                ? ClassAnalyzer::getThisObjectType($class_storage, $class_storage->name, ($class_storage->flags & ClassLikeStorage::FINAL) === 0)
                : null,
            $context->parent,
            final: $class_storage !== null && ($class_storage->flags & ClassLikeStorage::FINAL) !== 0,
        );
    }

    /**
     * The value of a yield expression is what is sent to the generator (see TaintFlowGraph::linkGeneratorSends())
     */
    private static function taintYieldResult(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\Yield_ $stmt,
        Union $yield_type,
    ): Union {
        $sent_node = self::getSentNode($statements_analyzer, $context);

        if (!$sent_node || !$statements_analyzer->taint_flow_graph) {
            return $yield_type;
        }

        $yield_node = DataFlowNode::getForAssignment('yield', new CodeLocation($statements_analyzer, $stmt));

        $statements_analyzer->taint_flow_graph->addNode($yield_node);
        $statements_analyzer->taint_flow_graph->addPath($sent_node, $yield_node, '=');

        return $yield_type->addParentNodes([$yield_node->id => $yield_node]);
    }

    /**
     * What is sent to a generator delegating to another (`yield from`) is sent to the latter
     */
    public static function taintDelegatedSends(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $delegate_type,
    ): void {
        $sent_node = self::getSentNode($statements_analyzer, $context);

        if (!$sent_node || !$delegate_type->parent_nodes || !$statements_analyzer->taint_flow_graph) {
            return;
        }

        $statements_analyzer->taint_flow_graph->addGeneratorSend($sent_node, $delegate_type->parent_nodes);
    }

    /**
     * The node of what is sent to the generators of the function-like analyzed, recorded in the taint graph
     */
    private static function getSentNode(StatementsAnalyzer $statements_analyzer, Context $context): ?DataFlowNode
    {
        $graph = $statements_analyzer->taint_flow_graph;
        $source = $statements_analyzer->getSource();

        if (!$graph || !$source instanceof FunctionLikeAnalyzer) {
            return null;
        }

        $storage = $source->getFunctionLikeStorage($statements_analyzer);

        if (!$storage->location) {
            return null;
        }

        $cased_method_id = self::getCasedGeneratorId($source, $context);

        $sent_node = DataFlowNode::getForGeneratorSend($cased_method_id, $storage);

        $graph->addNode($sent_node);
        $graph->addGenerator(DataFlowNode::getForMethodReturn($cased_method_id, $storage), $sent_node);

        return $sent_node;
    }

    /**
     * What a generator yields flows into what it returns, which a foreach iterates over (see ForeachAnalyzer)
     *
     * @param 'arraykey-assignment'|'arrayvalue-assignment'|'yield-from' $path_type
     */
    public static function taintGenerator(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?Union $yielded_type,
        string $path_type,
    ): void {
        $source = $statements_analyzer->getSource();

        if (!$statements_analyzer->data_flow_graph
            || !$yielded_type
            || !$yielded_type->parent_nodes
            || !$source instanceof FunctionLikeAnalyzer
        ) {
            return;
        }

        $storage = $source->getFunctionLikeStorage($statements_analyzer);

        if (!$storage->location) {
            return;
        }

        $generator_node = DataFlowNode::getForMethodReturn(self::getCasedGeneratorId($source, $context), $storage);

        $statements_analyzer->data_flow_graph->addNode($generator_node);

        foreach ($yielded_type->parent_nodes as $parent_node) {
            $statements_analyzer->data_flow_graph->addPath($parent_node, $generator_node, $path_type);
        }
    }

    /**
     * The id of the function-like a generator is returned by: the body of a method of a trait is analyzed as one
     * of each class using it (see FunctionLikeAnalyzer::getBodyMethodId())
     *
     * @param FunctionLikeAnalyzer<*> $source
     * @psalm-capabilities read-props
     */
    private static function getCasedGeneratorId(FunctionLikeAnalyzer $source, Context $context): string
    {
        return $source->getSource() instanceof TraitAnalyzer
            ? $source->getCorrectlyCasedMethodId($context->self)
            : $source->getCorrectlyCasedMethodId();
    }

    public static function checkGeneratorConstructorOrDestructor(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Yield_|PhpParser\Node\Expr\YieldFrom $stmt,
    ): void {
        $method_name = MethodAnalyzer::getConstructorOrDestructorName($statements_analyzer);

        if ($method_name !== null) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage(
                        'Making ' . $method_name . '() a generator',
                        8_06_00,
                        null,
                    ),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }
}
