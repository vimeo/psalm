<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\Internal\Provider\NodeDataProvider;

use function array_any;
use function array_map;
use function is_string;
use function strtolower;

/**
 * @internal
 */
final class VariableOrigins
{
    private const ATTRIBUTE = 'variableOrigins';

    private const PASSED_ATTRIBUTE = 'passedVariables';

    /**
     * Whether the function-like creates the objects the variable holds: true when it only assigns objects it creates to
     * it (and for `$this` in a constructor), false for a parameter or a variable a closure captures that it never
     * assigns (and `$this`), null when that isn't known. Something else may hold the objects too.
     *
     * @param NodeDataProvider $node_data tells which arguments the calls analysed so far took by reference
     */
    public static function isCreated(FunctionLike $function, string $var_id, NodeDataProvider $node_data): ?bool
    {
        /** @var array<string, bool>|null $origins */
        $origins = $function->getAttribute(self::ATTRIBUTE);

        if ($origins === null) {
            $origins = self::find($function);
        }

        /** @var array<string, non-empty-list<Variable>> $passed */
        $passed = $function->getAttribute(self::PASSED_ATTRIBUTE, []);

        return isset($origins[$var_id])
            && !array_any($passed[$var_id] ?? [], $node_data->isWrittenByReference(...))
                ? $origins[$var_id]
                : null;
    }

    /**
     * What the assignments of the function-like tell. The variables it passes to calls are kept apart: only the
     * analysis of a call tells whether it takes them by reference.
     *
     * @return array<string, bool>
     */
    private static function find(FunctionLike $function): array
    {
        $origins = [
            '$this' => $function instanceof Stmt\ClassMethod && strtolower($function->name->name) === '__construct',
        ];

        $assigned = [];
        $passed = [];

        foreach ([...$function->getParams(), ...($function instanceof Expr\Closure ? $function->uses : [])] as $given) {
            if (!$given->var instanceof Variable || !is_string($given->var->name)) {
                continue;
            }

            if ($given->byRef) {
                // may be assigned elsewhere
                $assigned['$' . $given->var->name] = false;
            } else {
                $origins['$' . $given->var->name] = false;
            }
        }

        $finder = new NodeFinder();

        foreach ($finder->find($function->getStmts() ?? [], self::mayAssign(...)) as $node) {
            if ($node instanceof Expr\Assign && $node->var instanceof Variable) {
                if (is_string($node->var->name)) {
                    $id = '$' . $node->var->name;
                    $assigned[$id] = ($assigned[$id] ?? true)
                        && !isset($origins[$id])
                        && ($node->expr instanceof Expr\New_ || $node->expr instanceof Expr\Clone_);
                }

                continue;
            }

            if ($node instanceof Node\Arg) {
                if ($node->value instanceof Variable && is_string($node->value->name)) {
                    $passed['$' . $node->value->name][] = $node->value;
                }

                continue;
            }

            foreach (self::getTargets($node) as $target) {
                foreach (self::getAssignedVariables($target) as $id) {
                    $assigned[$id] = false;
                }
            }
        }

        foreach ($assigned as $id => $is_created) {
            if ($is_created) {
                $origins[$id] = true;
            } else {
                unset($origins[$id]);
            }
        }

        $function->setAttribute(self::ATTRIBUTE, $origins);
        $function->setAttribute(self::PASSED_ATTRIBUTE, $passed);

        return $origins;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function mayAssign(Node $node): bool
    {
        return $node instanceof Expr\Assign
            || $node instanceof Expr\AssignRef
            || $node instanceof Expr\AssignOp
            || $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\Catch_
            || $node instanceof Stmt\Global_
            || $node instanceof Stmt\Static_
            || $node instanceof Node\Arg
            || (($node instanceof Node\ClosureUse || $node instanceof Node\ArrayItem) && $node->byRef);
    }

    /**
     * @return list<Node>
     * @psalm-capabilities read-props
     */
    private static function getTargets(Node $node): array
    {
        return match (true) {
            $node instanceof Expr\AssignRef => [$node->var, $node->expr],
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp => [$node->var],
            $node instanceof Stmt\Foreach_ => $node->keyVar === null
                ? [$node->valueVar]
                : [$node->keyVar, $node->valueVar],
            $node instanceof Stmt\Catch_ => $node->var === null ? [] : [$node->var],
            $node instanceof Stmt\Global_ => $node->vars,
            $node instanceof Stmt\Static_ => array_map(
                static fn(Node\StaticVar $static): Variable => $static->var,
                $node->vars,
            ),
            $node instanceof Node\ClosureUse => [$node->var],
            $node instanceof Node\ArrayItem => [$node->value],
            default => [],
        };
    }

    /**
     * The variables an assignment to the target assigns: none for `$a->p` or `$a['k']`, which leave `$a` as it is
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getAssignedVariables(Node $target): array
    {
        if ($target instanceof Variable) {
            return is_string($target->name) ? ['$' . $target->name] : [];
        }

        $ids = [];

        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $ids = [...$ids, ...self::getAssignedVariables($item->value)];
                }
            }
        }

        return $ids;
    }
}
