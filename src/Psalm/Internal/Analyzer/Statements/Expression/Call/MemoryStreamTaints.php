<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_any;
use function array_slice;
use function str_starts_with;
use function strtolower;

/**
 * The streams that hold what is written to them, for it to be read back: those of `php://memory` and `php://temp`, and
 * temporary files. What is written to others goes elsewhere: the reads of a socket don't give what was written to it.
 *
 * @internal
 */
final class MemoryStreamTaints
{
    /** The offset of the stream, and that of the first argument written to it, with their number or null for the rest */
    private const WRITERS = [
        'fputcsv' => [0, 1, 1],
        'fprintf' => [0, 1, null],
        'fputs' => [0, 1, 1],
        'fwrite' => [0, 1, 1],
        'stream_copy_to_stream' => [1, 0, 1],
        'vfprintf' => [0, 1, 2],
    ];

    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        Context $context,
        Union $stmt_type,
    ): Union {
        $function_id = strtolower($function_id);

        if (($function_id !== 'fopen' && $function_id !== 'tmpfile' && !isset(self::WRITERS[$function_id]))
            || $stmt->isFirstClassCallable()
            || !$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()
        ) {
            return $stmt_type;
        }

        $args = $stmt->getArgs();

        if (array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack || $arg->name !== null)) {
            return $stmt_type;
        }

        if (!isset(self::WRITERS[$function_id])) {
            if ($function_id === 'tmpfile' || self::opensMemory($statements_analyzer, $args[0] ?? null)) {
                $stream_node = DataFlowNode::getForAssignment(
                    'memory stream',
                    new CodeLocation($statements_analyzer, $stmt),
                );
                $graph->addNode($stream_node);
                $graph->addMemoryStream($stream_node);

                return $stmt_type->addParentNodes([$stream_node->id => $stream_node]);
            }

            return $stmt_type;
        }

        [$stream_offset, $written_offset, $written_count] = self::WRITERS[$function_id];

        if (!isset($args[$stream_offset])) {
            return $stmt_type;
        }

        $stream = $args[$stream_offset]->value;
        $var_id = ExpressionIdentifier::getExtendedVarId(
            $stream,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        $stream_type = $statements_analyzer->node_data->getType($stream);

        if ($var_id === null
            || $stream_type === null
            || !isset($context->vars_in_scope[$var_id])
            || !array_any($stream_type->parent_nodes, $graph->isOfAMemoryStream(...))
        ) {
            return $stmt_type;
        }

        $written_node = null;

        foreach (array_slice($args, $written_offset, $written_count) as $arg) {
            foreach ($statements_analyzer->node_data->getType($arg->value)->parent_nodes ?? [] as $parent_node) {
                $written_node ??= DataFlowNode::getForAssignment(
                    'written to ' . $var_id,
                    new CodeLocation($statements_analyzer, $stmt),
                );
                $graph->addNode($written_node);
                $graph->addPath($parent_node, $written_node, '=');
            }
        }

        if ($written_node !== null) {
            $context->vars_in_scope[$var_id]
                = $context->vars_in_scope[$var_id]->addParentNodes([$written_node->id => $written_node]);

            self::taintProperty($statements_analyzer, $graph, $stream, $written_node);
        }

        return $stmt_type;
    }

    /**
     * What is written to the stream a property holds is read back from it in the other methods
     */
    private static function taintProperty(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Expr $stream,
        DataFlowNode $written_node,
    ): void {
        if (!$stream instanceof PhpParser\Node\Expr\PropertyFetch
            || !$stream->name instanceof PhpParser\Node\Identifier
        ) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        foreach ($statements_analyzer->node_data->getType($stream->var)?->getAtomicTypes() ?? [] as $atomic) {
            if (!$atomic instanceof TNamedObject) {
                continue;
            }

            $property_id = $atomic->value . '::$' . $stream->name->name;
            $declaring_class = $codebase->classOrInterfaceExists($atomic->value)
                ? $codebase->properties->getDeclaringClassForProperty($property_id, true)
                : null;

            if ($declaring_class === null) {
                continue;
            }

            $property_node = DataFlowNode::getForPropertyFetch($declaring_class . '::$' . $stream->name->name);
            $graph->addNode($property_node);
            $graph->addPath($written_node, $property_node, '=');
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function opensMemory(StatementsAnalyzer $statements_analyzer, ?PhpParser\Node\Arg $arg): bool
    {
        $type = $arg === null ? null : $statements_analyzer->node_data->getType($arg->value);

        if ($type === null || !$type->isSingleStringLiteral() || $type->containsFromTypeVariable()) {
            return false;
        }

        $name = strtolower($type->getSingleStringLiteral()->value);

        return $name === 'php://memory' || str_starts_with($name, 'php://temp');
    }
}
