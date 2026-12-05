<?php

declare(strict_types=1);

namespace Psalm\Internal\DataFlow;

use Override;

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
}
