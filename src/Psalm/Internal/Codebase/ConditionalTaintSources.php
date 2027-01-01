<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Union;

use function array_filter;

/**
 * The sources of `@psalm-taint-source (<conditional>)`: the taints of what a call returns are those of the conditional
 * type resolved with the arguments of the call, as for conditional sinks (see ConditionalTaintSinks). A condition the
 * arguments don't decide gives the taints of both branches.
 *
 * @internal
 */
final class ConditionalTaintSources
{
    /**
     * $type, the type of what the call returns, with a source of the taints the conditional types resolve to
     *
     * @param array<array-key, Arg> $args
     * @param MethodIdentifier|null $method_id the method called: one implementing or overriding a source is one too,
     *                                         unless it has sources of its own
     */
    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        FunctionLikeStorage $storage,
        array $args,
        string $cased_function_id,
        CodeLocation $call_location,
        Union $type,
        ?MethodIdentifier $method_id = null,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        if (($storage->taints?->conditional_taint_sources ?? []) !== []) {
            $source_storages = [$storage];
        } elseif ($method_id !== null) {
            $source_storages = array_filter(
                MethodCallReturnTypeFetcher::getInheritedSources($codebase, $method_id, $storage),
                static fn(MethodStorage $source): bool => ($source->taints?->conditional_taint_sources ?? []) !== [],
            );
        } else {
            return $type;
        }

        if ($source_storages === []) {
            return $type;
        }

        $types_by_param = self::getTypesByParam($statements_analyzer, $storage, $args);

        $taints = 0;
        foreach ($source_storages as $source_storage) {
            $template_result = ConditionalTaintSinks::getTemplateResult($source_storage, $types_by_param);

            foreach ($source_storage->taints?->conditional_taint_sources ?? [] as $source) {
                $taints |= ConditionalTaintSinks::getTaints(
                    $codebase,
                    TypeExpander::expandUnion(
                        $codebase,
                        TemplateInferredTypeReplacer::replace($source, $template_result, $codebase),
                        null,
                        null,
                        null,
                        true,
                        true,
                    ),
                    $source_storage->location,
                );
            }
        }

        // as for the sources of the whole return (see FunctionCallReturnTypeFetcher::taintUsingStorage())
        $taints &= ~($storage->taints?->removed_taints ?? 0)
            & ~($storage->signature_return_type?->getTaintsToRemove($codebase->getInputTaints()) ?? 0);

        if ($taints === 0) {
            return $type;
        }

        $source = DataFlowNode::getForTaint($cased_function_id . '-source', $call_location, $taints);

        $graph->addSource($source);

        return $type->addParentNodes([$source->id => $source]);
    }

    /**
     * The types of the arguments by the offsets of the parameters taking them, null if that isn't known
     *
     * @param array<array-key, Arg> $args
     * @return array<int, Union|null>|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getTypesByParam(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        array $args,
    ): ?array {
        $args_by_param = TaintStore::getArgsByParam($storage, $args);

        if ($args_by_param === null) {
            return null;
        }

        $types_by_param = [];
        foreach ($args_by_param as $offset => $param_args) {
            $param_type = null;
            foreach ($param_args as $arg) {
                $arg_type = $statements_analyzer->node_data->getType($arg->value);
                if ($arg_type === null) {
                    $param_type = null;

                    break;
                }

                $param_type = $param_type === null ? $arg_type : Type::combineUnionTypes($param_type, $arg_type);
            }

            $types_by_param[$offset] = $param_type;
        }

        return $types_by_param;
    }
}
