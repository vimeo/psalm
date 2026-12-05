<?php

declare(strict_types=1);

namespace Psalm\Internal\DataFlow;

use Override;
use Psalm\Internal\Codebase\TaintFlowGraph;

/**
 * @internal
 * @psalm-immutable
 */
final class RecordedNodeOperation extends RecordedOperation
{
    public const NODE = 'node';
    public const SOURCE = 'source';
    public const SINK = 'sink';
    public const SHARED = 'shared';

    /**
     * @param self::NODE|self::SOURCE|self::SINK|self::SHARED $kind
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $kind,
        public readonly DataFlowNode $node,
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function withRenamedClass(string $from_class, string $to_class): self
    {
        return new self($this->kind, $this->node->withRenamedClass($from_class, $to_class));
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function mentionsClass(string $class): bool
    {
        return $this->node->mentionsClassName($class);
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getFingerprint(): string
    {
        return $this->kind . "\0" . $this->node->getFingerprint();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function replay(TaintFlowGraph $graph): void
    {
        match ($this->kind) {
            self::NODE => $graph->addNode($this->node),
            self::SOURCE => $graph->addSource($this->node),
            self::SINK => $graph->addSink($this->node),
            self::SHARED => $graph->addSharedState($this->node),
        };
    }
}
