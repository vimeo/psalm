<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\DecodingCalls;
use Psalm\Internal\Codebase\HardcodedSecrets;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;
use UnexpectedValueException;

/**
 * @internal
 */
final class StrTrReturnTypeProvider implements FunctionReturnTypeProviderInterface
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
        $statements_source = $event->getStatementsSource();
        if (!$statements_source instanceof StatementsAnalyzer) {
            throw new UnexpectedValueException();
        }

        $type = Type::getString();

        if ($statements_source->data_flow_graph) {
            $call_args = $event->getCallArgs();
            $function_id = $event->getFunctionId();
            $code_location = $event->getCodeLocation();

            $function_return_sink = DataFlowNode::getForCallableReturn(
                'builtin',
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

            // the characters or strings it replaces and puts in their place are joined with the string
            $arg_types = [];
            foreach ($call_args as $i => $arg) {
                $arg_types[$i] = $arg->unpack ? null : $statements_source->node_data->getType($arg->value);
            }
            $joined_removed_taints = HardcodedSecrets::removedFromJoinedArgs($arg_types);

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
                    0,
                    $joined_removed_taints[$i] ?? 0,
                    0,
                    TaintShadows::ALL,
                );
            }

            return $type->setParentNodes([$function_return_sink->id => $function_return_sink]);
        }

        return $type;
    }
}
