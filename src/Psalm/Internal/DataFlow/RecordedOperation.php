<?php

declare(strict_types=1);

namespace Psalm\Internal\DataFlow;

use Psalm\Internal\Codebase\TaintFlowGraph;

/**
 * What the analysis added to a taint graph while it was recorded (see TaintFlowGraph::startRecording())
 *
 * @internal
 * @psalm-immutable
 */
abstract class RecordedOperation
{
    /**
     * The operation the analysis of the body of an inherited method for $to_class adds where the one for $from_class
     * added this one (see InheritedMethodTaints)
     *
     * @psalm-mutation-free
     */
    abstract public function withRenamedClass(string $from_class, string $to_class): self;

    /**
     * @psalm-mutation-free
     */
    abstract public function mentionsClass(string $class): bool;

    /**
     * What tells this operation from others: what it adds to the graph
     *
     * @psalm-mutation-free
     */
    abstract public function getFingerprint(): string;

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    abstract public function replay(TaintFlowGraph $graph): void;
}
