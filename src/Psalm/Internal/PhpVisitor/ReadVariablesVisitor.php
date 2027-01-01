<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\Node\Expr;

use function array_intersect_key;
use function array_pop;
use function is_string;
use function spl_object_id;
use function strtolower;

/**
 * Collects the variables that a function reads, and those it writes, in its own scope
 *
 * @internal
 */
final class ReadVariablesVisitor extends PhpParser\NodeVisitorAbstract
{
    /** @var array<string, true> */
    public array $read_variables = [];

    /** @var array<string, true> */
    public array $written_variables = [];

    /**
     * Those only captured by reference by closures that don't read them
     *
     * @var array<string, true>
     */
    public array $captured_variables = [];

    /** Whether `include`, `eval()`, `get_defined_vars()`, `compact($name)` or `$$name` may read any variable */
    public bool $reads_every_variable = false;

    /** @var list<Expr\Include_> */
    public array $includes = [];

    /**
     * @param array<int, true> $written_nodes by object id
     */
    private function __construct(
        private array $written_nodes,
        private readonly bool $includes_read_every_variable,
    ) {
    }

    /**
     * @param array<PhpParser\Node> $nodes the code of the function
     * @param bool $includes_read_every_variable false if the caller looks at what the included files read
     */
    public static function collect(array $nodes, bool $includes_read_every_variable = true): self
    {
        $visitor = new self(self::getWrittenNodes($nodes), $includes_read_every_variable);
        $traverser = new PhpParser\NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($nodes);

        return $visitor;
    }

    /**
     * @param array<string, mixed> $var_ids the variables by id (`$x`)
     * @psalm-mutation-free
     */
    public function mayReadAny(array $var_ids): bool
    {
        return $this->reads_every_variable || array_intersect_key($this->read_variables, $var_ids) !== [];
    }

    /**
     * The variables and properties that the code writes, and doesn't read, by object id
     *
     * @param array<PhpParser\Node> $nodes
     * @return array<int, true>
     */
    public static function getWrittenNodes(array $nodes): array
    {
        $node_finder = new PhpParser\NodeFinder();
        $targets = [];

        foreach ($node_finder->findInstanceOf($nodes, Expr\Assign::class) as $assignment) {
            $targets[] = $assignment->var;
        }

        foreach ($node_finder->findInstanceOf($nodes, PhpParser\Node\Stmt\Foreach_::class) as $foreach) {
            $targets[] = $foreach->keyVar;
            $targets[] = $foreach->valueVar;
        }

        foreach ($node_finder->findInstanceOf($nodes, PhpParser\Node\Stmt\Catch_::class) as $catch) {
            $targets[] = $catch->var;
        }

        $written_nodes = [];

        while ($targets) {
            $target = array_pop($targets);

            if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
                foreach ($target->items as $item) {
                    $targets[] = $item?->value;
                }
            } elseif ($target !== null) {
                $written_nodes[spl_object_id($target)] = true;
            }
        }

        return $written_nodes;
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof Expr\Closure) {
            $closure_reads = null;

            foreach ($node->uses as $use) {
                // a variable captured by value is read when the closure is created
                if ($use->byRef && is_string($use->var->name)) {
                    $closure_reads ??= self::collect($node->stmts);

                    if (!$closure_reads->mayReadAny(['$' . $use->var->name => true])) {
                        $this->captured_variables['$' . $use->var->name] = true;

                        continue;
                    }
                }

                $this->addVariable($use->var);
            }

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Stmt\Function_
            || $node instanceof PhpParser\Node\Stmt\ClassLike
            // of an arrow function, which reads the variables of this scope
            || $node instanceof PhpParser\Node\Param
        ) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Stmt\Expression) {
            // `$i++;` reads `$i` only to write it, `$i ??= f();` also to tell whether to call `f()`
            if (($node->expr instanceof Expr\AssignOp && !$node->expr instanceof Expr\AssignOp\Coalesce)
                || $node->expr instanceof Expr\PreInc
                || $node->expr instanceof Expr\PostInc
                || $node->expr instanceof Expr\PreDec
                || $node->expr instanceof Expr\PostDec
            ) {
                $this->written_nodes[spl_object_id($node->expr->var)] = true;
            }
        } elseif ($node instanceof Expr\Variable) {
            $this->addVariable($node);
        } elseif ($node instanceof Expr\Include_) {
            $this->includes[] = $node;
            $this->reads_every_variable = $this->reads_every_variable || $this->includes_read_every_variable;
        } elseif ($node instanceof Expr\Eval_) {
            $this->reads_every_variable = true;
        } elseif ($node instanceof Expr\FuncCall && $node->name instanceof PhpParser\Node\Name
            // these functions can't be called dynamically
            && !$node->isFirstClassCallable()
        ) {
            $function_name = strtolower($node->name->getLast());

            if ($function_name === 'get_defined_vars') {
                $this->reads_every_variable = true;
            } elseif ($function_name === 'compact') {
                foreach ($node->getArgs() as $arg) {
                    $this->addCompactedVariables($arg->value);
                }
            }
        }

        return null;
    }

    /**
     * @param Expr $names a name, or an array of names, that may be nested
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addCompactedVariables(Expr $names): void
    {
        if ($names instanceof PhpParser\Node\Scalar\String_) {
            $this->read_variables['$' . $names->value] = true;
        } elseif ($names instanceof Expr\Array_) {
            foreach ($names->items as $item) {
                $this->addCompactedVariables($item->value);
            }
        } else {
            $this->reads_every_variable = true;
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addVariable(Expr\Variable $variable): void
    {
        if (!is_string($variable->name)) {
            $this->reads_every_variable = true;
        } elseif (isset($this->written_nodes[spl_object_id($variable)])) {
            $this->written_variables['$' . $variable->name] = true;
        } else {
            $this->read_variables['$' . $variable->name] = true;
        }
    }
}
