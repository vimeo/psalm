<?php

declare(strict_types=1);

namespace Psalm\Internal\DataFlow;

use Override;
use Psalm\Internal\Codebase\TaintFlowGraph;

/**
 * A call whose taint nodes are specialized to its call site on the condition that the function turns out pure (see
 * TaintFlowGraph::isCallSpecialized())
 *
 * @internal
 * @psalm-immutable
 */
final class RecordedSpeculativeCall extends RecordedOperation
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $specialization_key,
        public readonly string $function_node_id,
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function withRenamedClass(string $from_class, string $to_class): self
    {
        return new self(
            DataFlowNode::renameClass($this->specialization_key, $from_class, $to_class),
            DataFlowNode::renameClass($this->function_node_id, $from_class, $to_class),
        );
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function mentionsClass(string $class): bool
    {
        return DataFlowNode::mentionsClass($this->specialization_key, $class)
            || DataFlowNode::mentionsClass($this->function_node_id, $class);
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getFingerprint(): string
    {
        return "speculative\0" . $this->specialization_key . "\0" . $this->function_node_id;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function replay(TaintFlowGraph $graph): void
    {
        $graph->addSpeculativeCall($this->specialization_key, $this->function_node_id);
    }
}
