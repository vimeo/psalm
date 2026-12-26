<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use PhpParser\Node\Expr;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Type\Union;

/**
 * @internal
 * @psalm-immutable
 */
final readonly class AfterAssignmentAnalysisEvent
{
    /**
     * @param ?Union $assigned_type null if the assignment is not valid, or binds a reference
     * @param Context $context the scope after the assignment
     */
    public function __construct(
        public Expr $target,
        public ?Union $assigned_type,
        public Context $context,
        public StatementsAnalyzer $statements_analyzer,
    ) {
    }
}
