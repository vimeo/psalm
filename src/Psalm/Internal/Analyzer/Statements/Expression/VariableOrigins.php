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

use function array_all;
use function array_any;
use function array_fill_keys;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function is_string;
use function strtolower;

/**
 * @internal
 */
final class VariableOrigins
{
    private const ATTRIBUTE = 'variableOrigins';

    /** Stands for the variable `$$name` names, which may be any */
    private const ANY_VARIABLE = '$';

    /**
     * Whether the function-like creates the objects the variable holds: true when it only assigns objects it creates to
     * it (and for `$this` in a constructor), false for a parameter or a variable a closure captures that it never
     * assigns (and `$this`), null when that isn't known. Something else may hold the objects too.
     *
     * @param NodeDataProvider $node_data tells which arguments the calls analysed so far took by reference
     */
    public static function isCreated(FunctionLike $function, string $var_id, NodeDataProvider $node_data): ?bool
    {
        $given = self::find($function)['given'][$var_id] ?? null;

        if ($given !== null) {
            return self::isPassedByReference($function, $var_id, $node_data) ? null : $given;
        }

        $values = self::getAssignedValues($function, $var_id, $node_data);

        return $values !== null
            && array_all(
                $values,
                static fn(Expr $value): bool => $value instanceof Expr\New_ || $value instanceof Expr\Clone_,
            )
                ? true
                : null;
    }

    /**
     * The only values the variable may hold: those the function-like assigns to it. Null when it may get others: from
     * the caller, by reference, from a loop...
     *
     * @param NodeDataProvider $node_data tells which arguments the calls analysed so far took by reference
     * @return non-empty-list<Expr>|null
     */
    public static function getAssignedValues(
        FunctionLike $function,
        string $var_id,
        NodeDataProvider $node_data,
    ): ?array {
        return self::isPassedByReference($function, $var_id, $node_data)
            ? null
            : self::find($function)['values'][$var_id] ?? null;
    }

    private static function isPassedByReference(
        FunctionLike $function,
        string $var_id,
        NodeDataProvider $node_data,
    ): bool {
        $passed = self::find($function)['passed'];

        return array_any(
            [...$passed[$var_id] ?? [], ...$passed[self::ANY_VARIABLE] ?? []],
            $node_data->isWrittenByReference(...),
        );
    }

    /**
     * What the assignments of the function-like tell: the values it assigns to each variable, null when it may get
     * others. The variables it is given and never assigns, and those it passes to calls, are kept apart: only the
     * analysis of a call tells whether it takes them by reference.
     *
     * @return array{
     *     given: array<string, bool>,
     *     values: array<string, non-empty-list<Expr>|null>,
     *     passed: array<string, non-empty-list<Variable>>,
     * }
     */
    private static function find(FunctionLike $function): array
    {
        /**
         * @var array{
         *     given: array<string, bool>,
         *     values: array<string, non-empty-list<Expr>|null>,
         *     passed: array<string, non-empty-list<Variable>>,
         * }|null $origins
         */
        $origins = $function->getAttribute(self::ATTRIBUTE);

        if ($origins !== null) {
            return $origins;
        }

        // whether the function-like creates the object
        $given = [
            '$this' => $function instanceof Stmt\ClassMethod && strtolower($function->name->name) === '__construct',
        ];

        $values = [];
        $passed = [];

        foreach ([...$function->getParams(), ...($function instanceof Expr\Closure ? $function->uses : [])] as $param) {
            if (!$param->var instanceof Variable || !is_string($param->var->name)) {
                continue;
            }

            $id = '$' . $param->var->name;
            $given[$id] = false;

            if ($param->byRef) {
                // may be assigned elsewhere
                $values[$id] = null;
            }
        }

        $finder = new NodeFinder();

        foreach ($finder->find($function->getStmts() ?? [], self::mayAssign(...)) as $node) {
            if ($node instanceof Expr\Assign && $node->var instanceof Variable && is_string($node->var->name)) {
                $id = '$' . $node->var->name;

                if (!array_key_exists($id, $values) || $values[$id] !== null) {
                    $values[$id][] = $node->expr;
                }

                continue;
            }

            if ($node instanceof Node\Arg) {
                if ($node->value instanceof Variable) {
                    $passed[self::getId($node->value)][] = $node->value;
                }

                continue;
            }

            if (ExpressionIdentifier::mayWriteAnyVariable($node)) {
                $values[self::ANY_VARIABLE] = null;
            }

            foreach (self::getTargets($node) as $target) {
                foreach (self::getAssignedVariables($target) as $id) {
                    $values[$id] = null;
                }
            }
        }

        if (array_key_exists(self::ANY_VARIABLE, $values)) {
            $values = array_fill_keys(array_keys($values), null);
        }

        foreach (array_intersect_key($given, $values) as $id => $_) {
            $values[$id] = null;
            unset($given[$id]);
        }

        $origins = ['given' => $given, 'values' => $values, 'passed' => $passed];
        $function->setAttribute(self::ATTRIBUTE, $origins);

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
            // a `$$name` that is only read writes nothing
            || (!$node instanceof Variable && ExpressionIdentifier::mayWriteAnyVariable($node))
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

    /** @psalm-capabilities read-props */
    private static function getId(Variable $variable): string
    {
        return is_string($variable->name) ? '$' . $variable->name : self::ANY_VARIABLE;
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
            return [self::getId($target)];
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
