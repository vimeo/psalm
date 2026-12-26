<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;

/**
 * Finds a call of a function-like body whose exceptions are not those its callee declares, or an include
 *
 * @internal
 */
final class UnknownThrowsCallFinder extends NodeVisitorAbstract
{
    public bool $found = false;

    /**
     * @param array<string, true> $calls_with_known_throws by the start and end offsets of the call or of its name
     */
    public function __construct(
        private readonly array $calls_with_known_throws,
        private readonly Codebase $codebase,
        private readonly Aliases $aliases,
    ) {
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike) {
            // its calls run when it is called
            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\Include_ || $node instanceof PhpParser\Node\Expr\Eval_
            || ($node instanceof PhpParser\Node\Expr\CallLike
                && !$node->isFirstClassCallable()
                && !$this->hasKnownThrows($node))
        ) {
            $this->found = true;

            return NodeVisitor::STOP_TRAVERSAL;
        }

        return null;
    }

    private function hasKnownThrows(PhpParser\Node\Expr\CallLike $call): bool
    {
        $located_nodes = [$call];

        if ($call instanceof PhpParser\Node\Expr\MethodCall
            || $call instanceof PhpParser\Node\Expr\NullsafeMethodCall
            || $call instanceof PhpParser\Node\Expr\StaticCall
        ) {
            $located_nodes[] = $call->name;
        }

        if ($call instanceof PhpParser\Node\Expr\New_ || $call instanceof PhpParser\Node\Expr\StaticCall) {
            $located_nodes[] = $call->class;
        }

        foreach ($located_nodes as $located_node) {
            if (isset($this->calls_with_known_throws[
                $located_node->getStartFilePos() . ':' . $located_node->getEndFilePos()
            ])) {
                return true;
            }
        }

        // a class without a constructor throws nothing when it is created
        if (!$call instanceof PhpParser\Node\Expr\New_
            || !$call->class instanceof PhpParser\Node\Name
            || $call->class->isSpecialClassName()
        ) {
            return false;
        }

        $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameObject($call->class, $this->aliases);

        return $this->codebase->classExists($fq_class_name)
            && !$this->codebase->methodExists($fq_class_name . '::__construct');
    }
}
