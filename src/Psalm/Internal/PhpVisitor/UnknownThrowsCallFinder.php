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
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;

/**
 * Finds a call of a function-like body whose exceptions are not those its callee declares, or an include
 *
 * @internal
 */
final class UnknownThrowsCallFinder extends NodeVisitorAbstract
{
    public bool $found = false;

    /**
     * @param array<string, bool> $calls_with_known_throws by the start and end offsets of the call or of its name
     */
    public function __construct(
        private readonly array $calls_with_known_throws,
        private readonly Codebase $codebase,
        private readonly Aliases $aliases,
        private readonly NodeDataProvider $node_data,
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
                && (!$this->hasKnownThrows($node) || $this->passesACallable($node)))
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
            $known = $this->calls_with_known_throws[
                $located_node->getStartFilePos() . ':' . $located_node->getEndFilePos()
            ] ?? null;

            if ($known !== null) {
                return $known;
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

    /**
     * Whether the call is given something it may call, whose exceptions the body doesn't collect
     */
    private function passesACallable(PhpParser\Node\Expr\CallLike $call): bool
    {
        foreach ($call->getArgs() as $arg) {
            if ($arg->value instanceof PhpParser\Node\Expr\Closure
                || $arg->value instanceof PhpParser\Node\Expr\ArrowFunction
                || ($arg->value instanceof PhpParser\Node\Expr\CallLike && $arg->value->isFirstClassCallable())
            ) {
                return true;
            }

            $arg_type = $this->node_data->getType($arg->value);

            if ($arg_type === null || $arg_type->hasCallableType() || $arg_type->hasMixed()) {
                return true;
            }

            foreach ($arg_type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TCallableString
                    || ($atomic_type instanceof TKeyedArray && $atomic_type->is_callable)
                    || $atomic_type instanceof TCallableObject
                    || ($atomic_type instanceof TNamedObject
                        && $this->codebase->methodExists($atomic_type->value . '::__invoke'))
                ) {
                    return true;
                }
            }
        }

        return false;
    }
}
