<?php

declare(strict_types=1);

namespace Psalm\Internal\DataFlow;

use Override;
use Psalm\Internal\Codebase\TaintFlowGraph;

use function implode;

/**
 * @internal
 * @psalm-immutable
 */
final class RecordedPathOperation extends RecordedOperation
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly DataFlowNode $from,
        public readonly DataFlowNode $to,
        public readonly string $path_type,
        public readonly int $added_taints,
        public readonly int $removed_taints,
        public readonly int $position_removed_taints,
        public readonly int $restored_taints,
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function withRenamedClass(string $from_class, string $to_class): self
    {
        return new self(
            $this->from->withRenamedClass($from_class, $to_class),
            $this->to->withRenamedClass($from_class, $to_class),
            $this->path_type,
            $this->added_taints,
            $this->removed_taints,
            $this->position_removed_taints,
            $this->restored_taints,
        );
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function mentionsClass(string $class): bool
    {
        return $this->from->mentionsClassName($class)
            || $this->to->mentionsClassName($class)
            || DataFlowNode::mentionsClass($this->path_type, $class);
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getFingerprint(): string
    {
        return implode("\0", [
            'path',
            $this->from->getFingerprint(),
            $this->to->getFingerprint(),
            $this->path_type,
            $this->added_taints,
            $this->removed_taints,
            $this->position_removed_taints,
            $this->restored_taints,
        ]);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function replay(TaintFlowGraph $graph): void
    {
        $graph->addPath(
            $this->from,
            $this->to,
            $this->path_type,
            $this->added_taints,
            $this->removed_taints,
            $this->position_removed_taints,
            $this->restored_taints,
        );
    }
}
