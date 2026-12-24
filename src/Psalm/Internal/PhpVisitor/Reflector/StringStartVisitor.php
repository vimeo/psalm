<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use Override;
use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

use function spl_object_id;
use function strtolower;

/**
 * Collects in one traversal what StringStartScanner reads: the strings and calls of all the nodes, and the nodes of the
 * statements of the function-likes given (see StringStartBody)
 *
 * @internal
 */
final class StringStartVisitor extends NodeVisitorAbstract
{
    /** @var array<string, true> The values of the strings, lowercase */
    public array $strings = [];

    /** @var list<CallLike> */
    public array $calls = [];

    /** @var list<CallLike> Those that aren't in a class declared in the nodes, which is scanned on its own */
    public array $own_calls = [];

    /** @var array<int, StringStartBody> By the spl_object_id() of the function-likes */
    private array $bodies = [];

    /** @var array<int, StringStartBody> By the spl_object_id() of the statements of the function-likes */
    private array $bodies_by_stmt = [];

    private ?StringStartBody $body = null;

    private ?Node $body_stmt = null;

    /** How many closures, functions and classes declared in the statement of the body being traversed are open */
    private int $nested = 0;

    /** How many classes declared in the nodes are open */
    private int $nested_classes = 0;

    /**
     * @param array<Node> $nodes
     * @param iterable<FunctionLike> $function_likes declared in the nodes
     */
    public static function collect(array $nodes, iterable $function_likes): self
    {
        $visitor = new self();
        foreach ($function_likes as $function_like) {
            $body = new StringStartBody();
            $visitor->bodies[spl_object_id($function_like)] = $body;
            foreach ($function_like->getStmts() ?? [] as $stmt) {
                $visitor->bodies_by_stmt[spl_object_id($stmt)] = $body;
            }
        }

        (new NodeTraverser($visitor))->traverse($nodes);

        return $visitor;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function getBody(FunctionLike $function_like): StringStartBody
    {
        return $this->bodies[spl_object_id($function_like)] ?? new StringStartBody();
    }

    #[Override]
    public function enterNode(Node $node): ?int
    {
        if ($this->body === null && isset($this->bodies_by_stmt[spl_object_id($node)])) {
            $this->body = $this->bodies_by_stmt[spl_object_id($node)];
            $this->body_stmt = $node;
        }

        if ($node instanceof String_) {
            $this->strings[strtolower($node->value)] = true;
        } elseif ($node instanceof CallLike) {
            $this->calls[] = $node;
            if ($this->nested_classes === 0) {
                $this->own_calls[] = $node;
            }
        } elseif ($node instanceof ClassLike) {
            $this->nested_classes++;
        }

        $body = $this->body;
        if ($body === null) {
            return null;
        }

        if ($node instanceof Assign) {
            $body->assigns[] = $node;
        } elseif ($node instanceof Variable) {
            $body->variables[] = $node;
        } elseif ($node instanceof Return_) {
            $body->return_count++;
            if ($this->nested === 0) {
                $body->own_exits[] = $node;
            }
        } elseif ($node instanceof Yield_ || $node instanceof YieldFrom) {
            if ($this->nested === 0) {
                $body->own_exits[] = $node;
            }
        } elseif ($node instanceof MagicConst) {
            if ($this->nested === 0) {
                $body->own_magic_constants[] = $node;
            }
        } elseif ($node instanceof FunctionLike || $node instanceof ClassLike) {
            $this->nested++;
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function leaveNode(Node $node): null
    {
        if ($node instanceof ClassLike) {
            $this->nested_classes--;
        }

        if ($this->body === null) {
            return null;
        }

        if ($node instanceof FunctionLike || $node instanceof ClassLike) {
            $this->nested--;
        }

        if ($node === $this->body_stmt) {
            $this->body = null;
            $this->body_stmt = null;
        }

        return null;
    }
}
