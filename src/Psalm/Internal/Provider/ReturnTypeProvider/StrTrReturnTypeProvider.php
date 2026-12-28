<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\Base64Characters;
use Psalm\Internal\Codebase\DecodingCalls;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Provider\FunctionCallEffectsInterface;
use Psalm\Internal\Provider\TypeOnlyReturnTypeProviderInterface;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Type;
use Psalm\Type\Union;
use UnexpectedValueException;

/**
 * @internal
 */
final class StrTrReturnTypeProvider implements TypeOnlyReturnTypeProviderInterface, FunctionCallEffectsInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'strtr',
        ];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        return Type::getString();
    }

    #[Override]
    public static function applyCallEffects(FunctionReturnTypeProviderEvent $event): array
    {
        $statements_source = $event->getStatementsSource();
        if (!$statements_source instanceof StatementsAnalyzer) {
            throw new UnexpectedValueException();
        }

        if ($statements_source->data_flow_graph) {
            $call_args = $event->getCallArgs();
            $function_id = $event->getFunctionId();
            $code_location = $event->getCodeLocation();

            $function_return_sink = DataFlowNode::getForCallableReturn(
                $function_id,
                $code_location,
            );

            $statements_source->data_flow_graph->addNode($function_return_sink);
            $types = [];

            foreach ($call_args as $i => $arg) {
                $name = $arg->unpack ? null : ($arg->name ? $arg->name->name : ['string', 'from', 'to'][$i] ?? null);

                if ($name !== null) {
                    $types[$name] = $statements_source->node_data->getType($arg->value);
                }
            }

            $path_type = DecodingCalls::getTranslationPathType($types['from'] ?? null, $types['to'] ?? null) ?? 'arg';

            [$removed_taints, $added_taints] = Base64Characters::getRemovedAndAddedTaints(
                $statements_source,
                $function_id,
                $call_args,
            );

            foreach ($call_args as $i => $_) {
                $function_param_sink = DataFlowNode::getForCallableArg(
                    'builtin',
                    $function_id,
                    $i,
                    $code_location,
                );

                $statements_source->data_flow_graph->addNode($function_param_sink);

                // it can remove text before a value, or put some there
                $statements_source->data_flow_graph->addPath(
                    $function_param_sink,
                    $function_return_sink,
                    $path_type,
                    $added_taints,
                    0,
                    $removed_taints,
                    TaintShadows::ALL,
                );
            }

            return [$function_return_sink->id => $function_return_sink];
        }

        return [];
    }
}
