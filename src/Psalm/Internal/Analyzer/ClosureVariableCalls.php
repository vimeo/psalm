<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Override;
use PhpParser;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use Psalm\Codebase;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Union;
use UnexpectedValueException;

use function count;
use function in_array;
use function is_string;
use function strtolower;

/**
 * Finds the closures with an untyped parameter that a function-like assigns to a variable it only calls, so that
 * such a parameter can take what the calls give it
 *
 * @internal
 */
final class ClosureVariableCalls extends NodeVisitorAbstract
{
    /** functions that read or write the variables of the scope by name */
    public const SCOPE_FUNCTIONS = ['compact', 'extract', 'get_defined_vars', 'parse_str'];

    /** @var array<string, int> */
    private array $assignments = [];

    /** @var array<string, PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction> */
    private array $closures = [];

    /** @var array<string, true> */
    private array $other_uses = [];

    private bool $scope_is_dynamic = false;

    /** an arrow function captures each variable of the enclosing scope it names, also those it calls */
    private int $arrow_function_depth = 0;

    private readonly NodeTraverser $traverser;

    /**
     * @psalm-capabilities read-props
     */
    private function __construct()
    {
        $this->traverser = new NodeTraverser($this);
    }

    /**
     * The untyped parameters of each such closure, by variable id and offset. The types an earlier analysis
     * inferred for them are forgotten. A variable the body starts with (a parameter, a captured variable) may hold
     * another value, or give the closure out through a reference, so it is left out.
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param array<string, mixed> $vars_in_scope
     * @return array<string, non-empty-array<int, FunctionLikeParameter>>
     */
    public static function find(array $stmts, Codebase $codebase, string $file_path, array $vars_in_scope): array
    {
        $finder = new self();
        $finder->traverser->traverse($stmts);

        if ($finder->scope_is_dynamic) {
            return [];
        }

        $params_by_var = [];

        foreach ($finder->closures as $var_id => $closure) {
            if ($finder->assignments[$var_id] !== 1
                || isset($finder->other_uses[$var_id])
                || isset($vars_in_scope[$var_id])
            ) {
                continue;
            }

            $closure_id = strtolower($file_path)
                . ':' . $closure->getLine()
                . ':' . (int) $closure->getAttribute('startFilePos')
                . ':-:closure';

            try {
                $storage = $codebase->getClosureStorage($file_path, $closure_id);
            } catch (UnexpectedValueException) {
                continue;
            }

            $params = [];

            foreach ($storage->params as $offset => $param) {
                if ($param->signature_type === null
                    && ($param->type === null || $param->type_inferred)
                    && !$param->by_ref
                    && !$param->is_variadic
                ) {
                    $param->type = null;
                    $param->type_inferred = false;
                    $params[$offset] = $param;
                }
            }

            if ($params !== []) {
                $params_by_var[$var_id] = $params;
            }
        }

        return $params_by_var;
    }

    /**
     * Gives each parameter the union of the arguments the calls pass for it, if every call passes one of a known
     * type or leaves out a parameter with a default
     *
     * @param array<string, non-empty-array<int, FunctionLikeParameter>> $params_by_var
     * @param array<string, list<list<?Union>>|false> $calls_by_var
     */
    public static function inferParamTypes(array $params_by_var, array $calls_by_var, Codebase $codebase): void
    {
        foreach ($params_by_var as $var_id => $params) {
            $calls = $calls_by_var[$var_id] ?? false;

            if ($calls === false || $calls === []) {
                continue;
            }

            foreach ($params as $offset => $param) {
                $param_type = null;

                foreach ($calls as $arg_types) {
                    if ($offset < count($arg_types)) {
                        $arg_type = $arg_types[$offset];
                    } else {
                        $arg_type = $param->default_type instanceof Union ? $param->default_type : null;
                    }

                    if ($arg_type === null || $arg_type->hasMixed()) {
                        $param_type = null;
                        break;
                    }

                    $param_type = Type::combineUnionTypes($param_type, $arg_type, $codebase);
                }

                if ($param_type !== null) {
                    $param->type = $param_type->setProperties(['by_ref' => false, 'from_array_key' => false]);
                    $param->type_inferred = true;
                }
            }
        }
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($this->scope_is_dynamic) {
            return NodeVisitor::STOP_TRAVERSAL;
        }

        if ($node instanceof PhpParser\Node\Stmt\Function_ || $node instanceof PhpParser\Node\Stmt\ClassLike) {
            // its own scope
            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\Closure) {
            $this->traverser->traverse($node->uses);

            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\ArrowFunction) {
            ++$this->arrow_function_depth;
            $this->traverser->traverse([$node->expr]);
            --$this->arrow_function_depth;

            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\Eval_
            || $node instanceof PhpParser\Node\Expr\Include_
            || $node instanceof PhpParser\Node\Stmt\Global_
            || $node instanceof PhpParser\Node\Stmt\Static_
            || ($node instanceof PhpParser\Node\Expr\Variable && !is_string($node->name))
            || ($node instanceof PhpParser\Node\Expr\FuncCall
                && $node->name instanceof PhpParser\Node\Name
                && in_array(strtolower($node->name->getLast()), self::SCOPE_FUNCTIONS, true))
        ) {
            $this->scope_is_dynamic = true;

            return NodeVisitor::STOP_TRAVERSAL;
        }

        // only a statement of its own: an assignment whose value goes somewhere else too (`$alias = $f = ...`) is
        // another use
        if ($node instanceof PhpParser\Node\Stmt\Expression
            && ($assign = $node->expr) instanceof PhpParser\Node\Expr\Assign
            && $assign->var instanceof PhpParser\Node\Expr\Variable
            && is_string($assign->var->name)
            && ($assign->expr instanceof PhpParser\Node\Expr\Closure
                || $assign->expr instanceof PhpParser\Node\Expr\ArrowFunction)
        ) {
            $var_id = '$' . $assign->var->name;
            $this->assignments[$var_id] = ($this->assignments[$var_id] ?? 0) + 1;
            $this->closures[$var_id] = $assign->expr;
            $this->traverser->traverse([$assign->expr]);

            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\FuncCall
            && $node->name instanceof PhpParser\Node\Expr\Variable
            && is_string($node->name->name)
            && $this->arrow_function_depth === 0
        ) {
            // a call of the closure
            $this->traverser->traverse($node->args);

            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\Variable && is_string($node->name)) {
            $this->other_uses['$' . $node->name] = true;
        }

        return null;
    }
}
