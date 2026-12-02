<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Storage\Capabilities;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_map;
use function array_replace;
use function count;
use function is_array;
use function is_string;
use function max;
use function spl_object_id;
use function strtolower;

/**
 * Finds the objects created in a function-like body with `new` or `clone` that are destroyed there: those that don't
 * leave it on every path, by being returned, thrown, yielded, stored in something that outlives the call, or given to
 * a call that may keep them.
 *
 * Follows which local variables hold each of them, themselves or in an array, an object or a closure. What a call
 * gives back, or a property or an element holds, is assumed to hold what it can.
 *
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 * @psalm-type Value = array{objects: array<int, bool>, vars: array<string, true>} The objects a value is (true) or may
 *     hold (false), and the variables it is, or is part of
 */
final class DestroyedObjectFinder
{
    /** Holds an object until the end of the expression that creates it */
    private const TEMPORARY = '#temporary';

    /** @var array<int, Expr> the `new` and `clone` expressions that create an object with a destructor */
    private array $created = [];

    /** @var array<int, string> */
    private array $names = [];

    /** @var array<int, true> */
    private array $destroyed = [];

    /** @var array<string, true> the variables others may hold too: global, static, references */
    private array $shared_vars = [];

    /** @var array<string, string> the variables that are references to other ones */
    private array $references = [];

    private int $loop_depth = 0;

    /** @var array<int, list<HeldObjects>> what is held at the breaks of the loop of each depth */
    private array $breaks = [];

    /** @var array<int, list<HeldObjects>> */
    private array $continues = [];

    private int $try_depth = 0;

    /** @var array<int, list<HeldObjects>> what is held at the throws caught by the try of each depth */
    private array $throws = [];

    private readonly Codebase $codebase;

    /**
     * @param array<int, Union> $created_types the types of the objects with a destructor that the expressions create
     * @psalm-capabilities read-props
     */
    private function __construct(
        private readonly StatementsAnalyzer $statements_analyzer,
        private readonly array $created_types,
    ) {
        $this->codebase = $statements_analyzer->getCodebase();
    }

    /**
     * @param list<Stmt> $stmts
     * @param array<Node\Param> $params
     * @param array<int, Union> $created_types the types of the objects with a destructor that the expressions create,
     *     by their object ids
     * @return list<array{Expr, Union, string}> what creates each object, its type, and what to call it
     */
    public static function find(
        StatementsAnalyzer $statements_analyzer,
        array $stmts,
        array $params,
        array $created_types,
    ): array {
        $finder = new self($statements_analyzer, $created_types);

        foreach ($params as $param) {
            if ($param->byRef) {
                $finder->share($param->var);
            }
        }

        $finder->findReferences($stmts);

        $held = new HeldObjects();

        foreach ($params as $param) {
            if ($param->default !== null) {
                $value = $finder->analyzeExpr($param->default, $held);

                if ($param->isPromoted()) {
                    $finder->escape($value, $held);
                } else {
                    $finder->assign($param->var, $value, $held);
                }

                $finder->endExpression($held);
            }
        }

        $finder->analyzeStmts($stmts, $held);
        $finder->leave($held);

        $destroyed = [];

        foreach ($finder->destroyed as $id => $_) {
            if (isset($finder->created[$id], $created_types[$id])) {
                $destroyed[] = [$finder->created[$id], $created_types[$id], $finder->names[$id] ?? 'the new object'];
            }
        }

        return $destroyed;
    }

    /**
     * @param list<Stmt> $stmts
     */
    private function findReferences(array $stmts): void
    {
        $node_finder = new NodeFinder();

        foreach ($node_finder->findInstanceOf($stmts, Expr\AssignRef::class) as $assign) {
            $this->addReference($assign->var, $assign->expr);
        }

        foreach ($node_finder->findInstanceOf($stmts, Stmt\Foreach_::class) as $foreach) {
            if ($foreach->byRef) {
                $this->addReference($foreach->valueVar, $foreach->expr);
            }
        }

        foreach ($node_finder->findInstanceOf($stmts, Node\StaticVar::class) as $static_var) {
            $this->share($static_var->var);
        }

        foreach ($node_finder->findInstanceOf($stmts, Stmt\Global_::class) as $global) {
            foreach ($global->vars as $var) {
                $this->share($var);
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addReference(Expr $reference, Expr $expr): void
    {
        $root = $expr;

        while ($root instanceof Expr\ArrayDimFetch) {
            $root = $root->var;
        }

        if ($reference instanceof Variable
            && is_string($reference->name)
            && $root instanceof Variable
            && is_string($root->name)
        ) {
            $reference_root = $this->getVarId($reference->name);
            $expr_root = $this->getVarId($root->name);

            if ($reference_root !== $expr_root) {
                $this->references[$reference_root] = $expr_root;
            }

            return;
        }

        $this->share($reference);
        $this->share($root);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function share(Node $var): void
    {
        if ($var instanceof Variable && is_string($var->name)) {
            $this->shared_vars[$this->getVarId($var->name)] = true;
        }
    }

    /** @psalm-mutation-free */
    private function getVarId(string $name): string
    {
        $var_id = '$' . $name;

        while (isset($this->references[$var_id])) {
            $var_id = $this->references[$var_id];
        }

        return $var_id;
    }

    /**
     * @param array<Node> $stmts
     */
    private function analyzeStmts(array $stmts, HeldObjects $held): void
    {
        foreach ($stmts as $stmt) {
            if ($held->is_unreachable) {
                return;
            }

            if ($stmt instanceof Stmt) {
                $this->analyzeStmt($stmt, $held);
            }
        }
    }

    private function analyzeStmt(Stmt $stmt, HeldObjects $held): void
    {
        if ($stmt instanceof Stmt\Expression) {
            $value = $this->analyzeExpr($stmt->expr, $held);

            if ($stmt->expr instanceof Expr\New_) {
                // charged where the new object is discarded
                $id = spl_object_id($stmt->expr);
                unset($value['objects'][$id], $held->holders[$id]);
            }

            $this->endExpression($held);
        } elseif ($stmt instanceof Stmt\Return_) {
            if ($stmt->expr !== null) {
                $this->escape($this->analyzeExpr($stmt->expr, $held), $held);
            }

            $this->leave($held);
        } elseif ($stmt instanceof Stmt\If_) {
            $this->analyzeIf($stmt, $held);
        } elseif ($stmt instanceof Stmt\While_) {
            $this->analyzeLoop([], [$stmt->cond], $stmt->stmts, [], $held);
        } elseif ($stmt instanceof Stmt\For_) {
            $this->analyzeLoop($stmt->init, $stmt->cond, $stmt->stmts, $stmt->loop, $held);
        } elseif ($stmt instanceof Stmt\Do_) {
            $this->analyzeLoop([], [$stmt->cond], $stmt->stmts, [], $held, true);
        } elseif ($stmt instanceof Stmt\Foreach_) {
            $this->analyzeForeach($stmt, $held);
        } elseif ($stmt instanceof Stmt\Switch_) {
            $this->analyzeSwitch($stmt, $held);
        } elseif ($stmt instanceof Stmt\TryCatch) {
            $this->analyzeTry($stmt, $held);
        } elseif ($stmt instanceof Stmt\Break_ || $stmt instanceof Stmt\Continue_) {
            $depth = $stmt->num instanceof Node\Scalar\Int_ ? $stmt->num->value : 1;
            $loop_depth = max(0, $this->loop_depth - $depth + 1);

            if ($stmt instanceof Stmt\Break_) {
                $this->breaks[$loop_depth][] = clone $held;
            } else {
                $this->continues[$loop_depth][] = clone $held;
            }

            $held->is_unreachable = true;
        } elseif ($stmt instanceof Stmt\Unset_) {
            foreach ($stmt->vars as $var) {
                if ($var instanceof Variable && is_string($var->name)) {
                    $this->release($this->getVarId($var->name), $held);
                } else {
                    $this->analyzeExpr($var, $held);
                }
            }

            $this->endExpression($held);
        } elseif ($stmt instanceof Stmt\Goto_) {
            $this->leave($held);
        } elseif (!$stmt instanceof Stmt\Function_ && !$stmt instanceof Stmt\ClassLike) {
            foreach (self::getSubNodes($stmt) as $sub_node) {
                if ($sub_node instanceof Stmt) {
                    $this->analyzeStmts([$sub_node], $held);
                } elseif ($sub_node instanceof Expr) {
                    $this->analyzeExpr($sub_node, $held);
                    $this->endExpression($held);
                }
            }
        }
    }

    private function analyzeIf(Stmt\If_ $stmt, HeldObjects $held): void
    {
        $ends = [];

        foreach ([$stmt, ...$stmt->elseifs] as $branch) {
            $this->analyzeExpr($branch->cond, $held);
            $this->endExpression($held);
            $if_held = clone $held;
            $this->assumeCondition($branch->cond, true, $if_held);
            $this->assumeCondition($branch->cond, false, $held);
            $this->analyzeStmts($branch->stmts, $if_held);
            $ends[] = $if_held;
        }

        $this->analyzeStmts($stmt->else->stmts ?? [], $held);
        $held->join($ends);
    }

    /**
     * A variable that is null, or falsy, holds none of the objects
     */
    private function assumeCondition(Expr $cond, bool $is_true, HeldObjects $held): void
    {
        if ($cond instanceof Expr\BooleanNot) {
            $this->assumeCondition($cond->expr, !$is_true, $held);
        } elseif ($cond instanceof Expr\BinaryOp
            && ($is_true ? $cond instanceof Expr\BinaryOp\BooleanAnd : $cond instanceof Expr\BinaryOp\BooleanOr)
        ) {
            $this->assumeCondition($cond->left, $is_true, $held);
            $this->assumeCondition($cond->right, $is_true, $held);
        } elseif ($cond instanceof Variable && is_string($cond->name)) {
            if (!$is_true) {
                $this->forgetHolder($this->getVarId($cond->name), $held);
            }
        } elseif ($cond instanceof Expr\Isset_) {
            if (!$is_true && count($cond->vars) === 1) {
                foreach ($cond->vars as $var) {
                    $this->assumeCondition($var, false, $held);
                }
            }
        } elseif ($cond instanceof Expr\BinaryOp\Identical || $cond instanceof Expr\BinaryOp\NotIdentical) {
            $operand = match (true) {
                self::isNull($cond->left) => $cond->right,
                self::isNull($cond->right) => $cond->left,
                default => null,
            };

            if ($operand instanceof Variable && $is_true === $cond instanceof Expr\BinaryOp\Identical) {
                $this->assumeCondition($operand, false, $held);
            }
        }
    }

    /** @psalm-capabilities read-props */
    private static function isNull(Expr $expr): bool
    {
        return $expr instanceof Expr\ConstFetch && strtolower($expr->name->toString()) === 'null';
    }

    /**
     * The objects only the variable could hold were not created on the path where it holds none
     */
    private function forgetHolder(string $var_id, HeldObjects $held): void
    {
        foreach ($held->holders as $id => $holders) {
            if (($holders[$var_id] ?? false) === true) {
                unset($held->holders[$id]);
            }
        }
    }

    /**
     * @param array<Expr> $init
     * @param array<Expr> $cond
     * @param array<Stmt> $stmts
     * @param array<Expr> $step
     */
    private function analyzeLoop(
        array $init,
        array $cond,
        array $stmts,
        array $step,
        HeldObjects $held,
        bool $is_do = false,
    ): void {
        $this->analyzeExprs($init, $held);
        $is_endless = $cond === [] || array_any(
            $cond,
            static fn(Expr $expr): bool => ($expr instanceof Expr\ConstFetch
                    && strtolower($expr->name->toString()) === 'true')
                || ($expr instanceof Node\Scalar\Int_ && $expr->value !== 0),
        );
        $breaks = [];
        $ends = [];

        for ($pass = 0; $pass < 2; $pass++) {
            $this->enterLoop();

            if (!$is_do) {
                $this->analyzeExprs($cond, $held);
                $ends[] = clone $held;
            }

            $this->analyzeStmts($stmts, $held);
            $breaks = [...$breaks, ...$this->leaveLoop($held)];
            $this->analyzeExprs($is_do ? $cond : $step, $held);
            $ends[] = clone $held;
        }

        if ($is_endless) {
            $held->is_unreachable = true;
            $held->join($breaks);

            return;
        }

        $held->join([...($is_do ? [] : $ends), ...$breaks]);
    }

    private function analyzeForeach(Stmt\Foreach_ $stmt, HeldObjects $held): void
    {
        $value = $this->analyzeExpr($stmt->expr, $held);
        $iterated = '#iterated' . spl_object_id($stmt);

        foreach ($value['objects'] as $id => $_) {
            $held->hold($id, $iterated, false);
        }

        $this->endExpression($held);
        $ends = [clone $held];
        $breaks = [];
        // the elements of an array are not the array
        $value['objects'] = array_map(static fn(bool $_): bool => false, $value['objects']);

        for ($pass = 0; $pass < 2; $pass++) {
            $this->enterLoop();

            if ($stmt->keyVar !== null) {
                $this->assign($stmt->keyVar, ['objects' => [], 'vars' => []], $held);
            }

            $this->assign($stmt->valueVar, $value, $held);
            $this->endExpression($held);
            $this->analyzeStmts($stmt->stmts, $held);
            $breaks = [...$breaks, ...$this->leaveLoop($held)];
            $ends[] = clone $held;
        }

        $held->join([...$ends, ...$breaks]);
        $this->release($iterated, $held);
    }

    private function analyzeSwitch(Stmt\Switch_ $stmt, HeldObjects $held): void
    {
        $this->analyzeExprs([$stmt->cond], $held);
        $before = clone $held;
        $has_default = false;
        $this->enterLoop();
        $held->is_unreachable = true;

        foreach ($stmt->cases as $case) {
            $has_default = $has_default || $case->cond === null;

            if ($case->cond !== null) {
                $this->analyzeExprs([$case->cond], $before);
            }

            $held->join([clone $before]);
            $this->analyzeStmts($case->stmts, $held);
        }

        $held->join([...($has_default ? [] : [$before]), ...$this->leaveLoop($held)]);
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    private function enterLoop(): void
    {
        $this->loop_depth++;
        $this->breaks[$this->loop_depth] = [];
        $this->continues[$this->loop_depth] = [];
    }

    /**
     * @return list<HeldObjects> what is held at the breaks
     */
    private function leaveLoop(HeldObjects $held): array
    {
        $held->join($this->continues[$this->loop_depth] ?? []);
        $breaks = $this->breaks[$this->loop_depth] ?? [];
        unset($this->breaks[$this->loop_depth], $this->continues[$this->loop_depth]);
        $this->loop_depth--;

        return $breaks;
    }

    private function analyzeTry(Stmt\TryCatch $stmt, HeldObjects $held): void
    {
        $before = clone $held;

        if ($stmt->catches !== []) {
            $this->try_depth++;
        }

        $this->analyzeStmts($stmt->stmts, $held);
        $throws = [];

        if ($stmt->catches !== []) {
            $throws = $this->throws[$this->try_depth] ?? [];
            unset($this->throws[$this->try_depth]);
            $this->try_depth--;
        }

        $ends = [];
        $before->join([clone $held, ...$throws]);

        foreach ($stmt->catches as $catch) {
            $caught = clone $before;

            if ($catch->var !== null) {
                $this->assign($catch->var, ['objects' => [], 'vars' => []], $caught);
            }

            $this->analyzeStmts($catch->stmts, $caught);
            $ends[] = $caught;
        }

        $held->join($ends);

        if ($stmt->finally !== null) {
            $was_unreachable = $held->is_unreachable;
            $held->is_unreachable = false;
            $this->analyzeStmts($stmt->finally->stmts, $held);

            if ($was_unreachable) {
                $held->is_unreachable = true;
            }
        }
    }

    /**
     * @param array<Expr> $exprs
     */
    private function analyzeExprs(array $exprs, HeldObjects $held): void
    {
        foreach ($exprs as $expr) {
            $this->analyzeExpr($expr, $held);
            $this->endExpression($held);
        }
    }

    /**
     * @return Value
     */
    private function analyzeExpr(Expr $expr, HeldObjects $held): array
    {
        $value = $this->analyzeExprValue($expr, $held);

        if ($value['objects'] !== []) {
            $type = $this->statements_analyzer->node_data->getType($expr);

            if ($type !== null && self::holdsNoObject($type)) {
                $value = ['objects' => [], 'vars' => []];
            }
        }

        return $value;
    }

    /**
     * @return Value
     */
    private function analyzeExprValue(Expr $expr, HeldObjects $held): array
    {
        if ($expr instanceof Variable) {
            return is_string($expr->name)
                ? $this->getVarValue($this->getVarId($expr->name), $held)
                : ['objects' => [], 'vars' => []];
        }

        if ($expr instanceof Expr\Assign) {
            $value = $this->analyzeExpr($expr->expr, $held);
            $id = spl_object_id($expr->expr);

            if (isset($this->created[$id]) && $expr->var instanceof Variable && is_string($expr->var->name)) {
                $this->names[$id] = '$' . $expr->var->name;
            }

            $this->assign($expr->var, $value, $held);

            return $value;
        }

        if ($expr instanceof Expr\AssignRef) {
            return $this->analyzeExpr($expr->expr, $held);
        }

        if ($expr instanceof Expr\AssignOp) {
            $without = clone $held;
            $value = $this->analyzeExpr($expr->expr, $held);
            $this->addTo($expr->var, $value, $held);

            if ($expr instanceof Expr\AssignOp\Coalesce) {
                $held->join([$without]);
            }

            return self::union($value, $this->analyzeExpr($expr->var, $held));
        }

        if ($expr instanceof Expr\New_
            || $expr instanceof Expr\FuncCall
            || $expr instanceof Expr\MethodCall
            || $expr instanceof Expr\NullsafeMethodCall
            || $expr instanceof Expr\StaticCall
        ) {
            return $this->analyzeCall($expr, $held);
        }

        if ($expr instanceof Expr\Clone_) {
            $value = $this->analyzeExpr($expr->expr, $held);
            // the clone holds what the original holds, not the original
            $value = [
                'objects' => array_filter($value['objects'], static fn(bool $is_object): bool => !$is_object),
                'vars' => [],
            ];

            return $this->create($expr, $value, $held);
        }

        return $this->analyzeContainerExpr($expr, $held)
            ?? $this->analyzeBranchingExpr($expr, $held)
            ?? $this->analyzeLeavingExpr($expr, $held);
    }

    /**
     * @return Value|null
     */
    private function analyzeContainerExpr(Expr $expr, HeldObjects $held): ?array
    {
        if ($expr instanceof Expr\Closure) {
            $value = ['objects' => [], 'vars' => []];

            foreach ($expr->uses as $use) {
                if (is_string($use->var->name)) {
                    $value = self::union($value, $this->getVarValue($this->getVarId($use->var->name), $held));
                }
            }

            return self::asHeld($value);
        }

        if ($expr instanceof Expr\ArrowFunction) {
            $value = ['objects' => [], 'vars' => []];

            foreach ((new NodeFinder())->findInstanceOf([$expr->expr], Variable::class) as $variable) {
                if (is_string($variable->name)) {
                    $value = self::union($value, $this->getVarValue($this->getVarId($variable->name), $held));
                }
            }

            return self::asHeld($value);
        }

        if ($expr instanceof Expr\Array_ || $expr instanceof Expr\List_) {
            $value = ['objects' => [], 'vars' => []];

            foreach ($expr->items as $item) {
                if ($item !== null) {
                    if ($item->key !== null) {
                        $this->analyzeExpr($item->key, $held);
                    }

                    $value = self::union($value, $this->analyzeExpr($item->value, $held));
                }
            }

            return self::asHeld($value);
        }

        if ($expr instanceof Expr\PropertyFetch
            || $expr instanceof Expr\NullsafePropertyFetch
            || $expr instanceof Expr\ArrayDimFetch
        ) {
            $value = $this->analyzeExpr($expr->var, $held);

            foreach (self::getSubNodes($expr) as $sub_node) {
                if ($sub_node instanceof Expr && $sub_node !== $expr->var) {
                    $this->analyzeExpr($sub_node, $held);
                }
            }

            // what an object holds is not the object
            return [
                'objects' => array_filter($value['objects'], static fn(bool $is_object): bool => !$is_object),
                'vars' => $expr instanceof Expr\ArrayDimFetch ? $value['vars'] : [],
            ];
        }

        return null;
    }

    /**
     * @return Value|null
     */
    private function analyzeBranchingExpr(Expr $expr, HeldObjects $held): ?array
    {
        if ($expr instanceof Expr\Ternary) {
            $cond_value = $this->analyzeExpr($expr->cond, $held);
            $else_held = clone $held;
            $this->assumeCondition($expr->cond, true, $held);
            $this->assumeCondition($expr->cond, false, $else_held);
            $if_value = $expr->if !== null ? $this->analyzeExpr($expr->if, $held) : $cond_value;
            $else_value = $this->analyzeExpr($expr->else, $else_held);

            return self::joinBranches([[$if_value, $held], [$else_value, $else_held]], $held);
        }

        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            $left_value = $this->analyzeExpr($expr->left, $held);
            $right_held = clone $held;
            $this->assumeCondition($expr->left, false, $right_held);
            $right_value = $this->analyzeExpr($expr->right, $right_held);

            return self::joinBranches([[$left_value, $held], [$right_value, $right_held]], $held);
        }

        if ($expr instanceof Expr\BinaryOp\BooleanAnd
            || $expr instanceof Expr\BinaryOp\BooleanOr
            || $expr instanceof Expr\BinaryOp\LogicalAnd
            || $expr instanceof Expr\BinaryOp\LogicalOr
        ) {
            $this->analyzeExpr($expr->left, $held);
            $right_held = clone $held;
            $this->analyzeExpr($expr->right, $right_held);
            $held->join([$right_held]);

            return ['objects' => [], 'vars' => []];
        }

        if ($expr instanceof Expr\Match_) {
            $this->analyzeExpr($expr->cond, $held);
            $branches = [];

            foreach ($expr->arms as $arm) {
                foreach ($arm->conds ?? [] as $cond) {
                    $this->analyzeExpr($cond, $held);
                }

                $arm_held = clone $held;
                $branches[] = [$this->analyzeExpr($arm->body, $arm_held), $arm_held];
            }

            $held->is_unreachable = true;

            return self::joinBranches($branches, $held);
        }

        return null;
    }

    /**
     * @return Value
     */
    private function analyzeLeavingExpr(Expr $expr, HeldObjects $held): array
    {
        if ($expr instanceof Expr\Yield_ || $expr instanceof Expr\YieldFrom) {
            foreach (self::getSubNodes($expr) as $sub_node) {
                if ($sub_node instanceof Expr) {
                    $this->escape($this->analyzeExpr($sub_node, $held), $held);
                }
            }

            return ['objects' => [], 'vars' => []];
        }

        if ($expr instanceof Expr\Throw_) {
            // what is thrown leaves the function, or reaches a catch of it through its variable
            $this->escape($this->analyzeExpr($expr->expr, $held), $held);

            if ($this->try_depth > 0) {
                $held->replaced = [];
                $this->throws[$this->try_depth][] = clone $held;
                $held->is_unreachable = true;

                return ['objects' => [], 'vars' => []];
            }

            $this->leave($held);

            return ['objects' => [], 'vars' => []];
        }

        if ($expr instanceof Expr\Exit_) {
            if ($expr->expr !== null) {
                $this->analyzeExpr($expr->expr, $held);
            }

            $this->leave($held);

            return ['objects' => [], 'vars' => []];
        }

        $value = ['objects' => [], 'vars' => []];

        foreach (self::getSubNodes($expr) as $sub_node) {
            if ($sub_node instanceof Expr) {
                $value = self::union($value, $this->analyzeExpr($sub_node, $held));
            }
        }

        return $expr instanceof Expr\ErrorSuppress
            || $expr instanceof Expr\Cast\Array_
            || $expr instanceof Expr\Cast\Object_
            || $expr instanceof Expr\BinaryOp\Plus
            ? $value
            : ['objects' => [], 'vars' => []];
    }

    /**
     * @return Value
     */
    private function analyzeCall(
        Expr\New_|Expr\FuncCall|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call,
        HeldObjects $held,
    ): array {
        $receiver = match (true) {
            $call instanceof Expr\MethodCall, $call instanceof Expr\NullsafeMethodCall => $call->var,
            $call instanceof Expr\FuncCall && $call->name instanceof Expr => $call->name,
            default => null,
        };
        $receiver_value = $receiver !== null
            ? $this->analyzeExpr($receiver, $held)
            : ['objects' => [], 'vars' => []];
        $arg_value = ['objects' => [], 'vars' => []];
        $args = $call->isFirstClassCallable() ? [] : $call->getArgs();

        foreach ($args as $arg) {
            $arg_value = self::union($arg_value, $this->analyzeExpr($arg->value, $held));
        }

        if ($call instanceof Expr\FuncCall
            && $call->name instanceof Node\Name
            && strtolower($call->name->getLast()) === 'compact'
        ) {
            foreach ($args as $arg) {
                if ($arg->value instanceof Node\Scalar\String_) {
                    $arg_value = self::union(
                        $arg_value,
                        $this->getVarValue($this->getVarId($arg->value->value), $held),
                    );
                }
            }
        }

        if ($arg_value['objects'] !== []) {
            $this->keepArguments($call, $receiver, $args, $arg_value, $held);
        }

        $value = self::union(
            self::asHeld($arg_value),
            $this->getReceiverInResult($call, $receiver_value),
        );

        // a call may let what it is given get into what it gives back, whatever variables it is in
        $value['vars'] = [];

        return $this->create($call, $value, $held);
    }

    /**
     * Where a call may keep its arguments
     *
     * @param list<Arg> $args
     * @param Value $value
     */
    private function keepArguments(
        Expr\New_|Expr\FuncCall|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call,
        ?Expr $receiver,
        array $args,
        array $value,
        HeldObjects $held,
    ): void {
        $capabilities = $this->getCalleeCapabilities($call);

        if (($capabilities & Capabilities::WRITE_GLOBALS) !== 0) {
            $this->escape($value, $held);

            return;
        }

        if (($capabilities & Capabilities::WRITE_THIS_PROPS) !== 0) {
            if ($receiver !== null) {
                $this->addTo($receiver, $value, $held, true);
            } elseif ($call instanceof Expr\StaticCall) {
                // parent::method()
                $this->escape($value, $held);
            }
        }

        if (($capabilities & (Capabilities::WRITE_PROPS | Capabilities::WRITE_REFS)) === 0) {
            return;
        }

        $containers = $receiver !== null && ($capabilities & Capabilities::WRITE_PROPS) !== 0 ? [$receiver] : [];

        foreach ($args as $arg) {
            $containers[] = $arg->value;
        }

        foreach ($containers as $container) {
            $type = $this->statements_analyzer->node_data->getType($container);

            if ($type !== null && self::holdsNoObject($type) && !$type->hasArray()) {
                continue;
            }

            $container_value = $this->getContainerValue($container, $held);

            // what is already held by the container is not put in it
            $this->addTo(
                $container,
                [
                    'objects' => array_diff_key($value['objects'], $container_value['objects']),
                    'vars' => array_diff_key($value['vars'], $container_value['vars']),
                ],
                $held,
                ($capabilities & Capabilities::WRITE_REFS) === 0,
            );
        }
    }

    /**
     * @return Value
     * @psalm-capabilities read-props
     */
    private function getContainerValue(Expr $container, HeldObjects $held): array
    {
        return $container instanceof Variable && is_string($container->name)
            ? $this->getVarValue($this->getVarId($container->name), $held)
            : ['objects' => [], 'vars' => []];
    }

    /**
     * What a call is made on is given back by a fluent method, and held by a closure or an iterator made of it
     *
     * @param Value $receiver_value
     * @return Value
     */
    private function getReceiverInResult(Expr $call, array $receiver_value): array
    {
        $type = $receiver_value['objects'] !== [] ? $this->statements_analyzer->node_data->getType($call) : null;
        $objects = [];

        foreach ($receiver_value['objects'] as $id => $_) {
            if ($type === null
                || array_any(
                    $type->getAtomicTypes(),
                    fn(Atomic $result): bool => $this->mayBeOrHold($result, $id),
                )
            ) {
                $objects[$id] = false;
            }
        }

        return ['objects' => $objects, 'vars' => []];
    }

    private function mayBeOrHold(Atomic $result, int $id): bool
    {
        if ($result instanceof TArray) {
            return array_any(
                $result->type_params[1]->getAtomicTypes(),
                fn(Atomic $element): bool => $this->mayBeOrHold($element, $id),
            );
        }

        if ($result instanceof TKeyedArray) {
            return array_any(
                $result->getGenericValueType()->getAtomicTypes(),
                fn(Atomic $element): bool => $this->mayBeOrHold($element, $id),
            );
        }

        if (!$result instanceof TNamedObject
            || $result instanceof TClosure
            || $result->isIterable($this->codebase)
        ) {
            return !$result instanceof Scalar && !$result instanceof TNull && !$result instanceof TVoid;
        }

        $type = $this->created_types[$id] ?? null;

        return $type === null || array_any(
            $type->getAtomicTypes(),
            fn(Atomic $object): bool => AtomicTypeComparator::canBeIdentical($this->codebase, $object, $result),
        );
    }

    /**
     * @return CapabilitySet
     */
    private function getCalleeCapabilities(Expr $call): int
    {
        $capabilities = NewAnalyzer::getCalleeCapabilities($call);

        if ($capabilities !== null) {
            return $capabilities;
        }

        if ($call instanceof Expr\FuncCall && $call->name instanceof Expr) {
            $capabilities = Capabilities::NONE;
            $callable_type = $this->statements_analyzer->node_data->getType($call->name);

            foreach ($callable_type?->getAtomicTypes() ?? [] as $callable) {
                $capabilities |= $callable instanceof TClosure ? $callable->getCapabilities() : Capabilities::ALL;
            }

            return $callable_type !== null ? $capabilities : Capabilities::ALL;
        }

        return Capabilities::ALL;
    }

    /**
     * @param Value $value what the new object holds
     * @return Value
     */
    private function create(Expr $expr, array $value, HeldObjects $held): array
    {
        $id = spl_object_id($expr);

        if (!isset($this->created_types[$id])) {
            return $value;
        }

        $value = self::asHeld($value);
        $this->created[$id] = $expr;
        $held->create($id, self::TEMPORARY);
        $value['objects'][$id] = true;

        return $value;
    }

    /**
     * @return Value
     * @psalm-capabilities read-props
     */
    private function getVarValue(string $var_id, HeldObjects $held): array
    {
        $objects = [];

        foreach ($held->holders as $id => $holders) {
            if (isset($holders[$var_id])) {
                $objects[$id] = $holders[$var_id];
            }
        }

        return ['objects' => $objects, 'vars' => [$var_id => true]];
    }

    /**
     * @param Value $value
     */
    private function assign(Expr $target, array $value, HeldObjects $held): void
    {
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->assign($item->value, self::asHeld($value), $held);
                }
            }
        } elseif ($target instanceof Variable && is_string($target->name)) {
            $var_id = $this->getVarId($target->name);

            if (isset($this->shared_vars[$var_id])) {
                $this->escape($value, $held);

                return;
            }

            foreach ($held->assign($var_id, $value['objects']) as $id) {
                $this->destroyed[$id] = true;
            }

            if (array_diff_key($value['vars'], $held->escaped_vars) === [] && $value['vars'] !== []) {
                $held->escaped_vars[$var_id] = true;
            }
        } else {
            $this->addTo($target, $value, $held);
        }
    }

    /**
     * Puts a value in a property, an element, or anything a call may put it in
     *
     * @param Value $value
     */
    private function addTo(Expr $container, array $value, HeldObjects $held, bool $is_object = false): void
    {
        if ($value['objects'] === [] && $value['vars'] === []) {
            return;
        }

        while (true) {
            if ($container instanceof Expr\PropertyFetch || $container instanceof Expr\NullsafePropertyFetch) {
                $container = $container->var;
                $is_object = true;
            } elseif ($container instanceof Expr\ArrayDimFetch) {
                $container = $container->var;
                $type = $this->statements_analyzer->node_data->getType($container);
                $is_object = $type !== null && !$type->hasArray() && $type->hasObjectType();
            } else {
                break;
            }
        }

        $type = $this->statements_analyzer->node_data->getType($container);

        if ($container instanceof Variable && is_string($container->name) && $container->name !== 'this') {
            $var_id = $this->getVarId($container->name);

            if (!isset($this->shared_vars[$var_id])
                && (!$is_object
                    || $type === null
                    || ($type->reference_free && !isset($held->escaped_vars[$var_id])))
            ) {
                foreach ($value['objects'] as $id => $_) {
                    $held->hold($id, $var_id, false);
                }

                return;
            }
        } elseif ($type !== null && $type->reference_free) {
            return;
        }

        $this->escape($value, $held);
    }

    /**
     * @param Value $value
     */
    private function escape(array $value, HeldObjects $held): void
    {
        foreach ($value['objects'] as $id => $_) {
            unset($held->holders[$id]);
        }

        $held->escaped_vars = [...$held->escaped_vars, ...$value['vars']];
    }

    private function release(string $var_id, HeldObjects $held): void
    {
        foreach ($held->assign($var_id, []) as $id) {
            $this->destroyed[$id] = true;
        }
    }

    private function endExpression(HeldObjects $held): void
    {
        $held->replaced = [];
        $this->release(self::TEMPORARY, $held);
    }

    /**
     * The end of the function-like on this path
     */
    private function leave(HeldObjects $held): void
    {
        if (!$held->is_unreachable) {
            foreach ($held->holders as $id => $_) {
                $this->destroyed[$id] = true;
            }
        }

        $held->is_unreachable = true;
    }

    /**
     * The value of an expression that has one of several, without the objects that only some of the branches give
     * although the others have them too
     *
     * @param list<array{Value, HeldObjects}> $branches
     * @return Value
     */
    private static function joinBranches(array $branches, HeldObjects $held): array
    {
        $joined = ['objects' => [], 'vars' => []];
        $others = [];

        foreach ($branches as [$value, $branch_held]) {
            if (!$branch_held->is_unreachable) {
                $joined = self::union($joined, $value);
            }

            if ($branch_held !== $held) {
                $others[] = $branch_held;
            }
        }

        foreach ($joined['objects'] as $id => $_) {
            foreach ($branches as [$value, $branch_held]) {
                if (!$branch_held->is_unreachable
                    && isset($branch_held->holders[$id])
                    && !isset($value['objects'][$id])
                ) {
                    unset($joined['objects'][$id]);
                }
            }
        }

        $held->join($others);

        return $joined;
    }

    /**
     * @param Value $value
     * @return Value
     * @psalm-pure
     */
    private static function asHeld(array $value): array
    {
        return [
            'objects' => array_map(static fn(bool $_): bool => false, $value['objects']),
            'vars' => $value['vars'],
        ];
    }

    /**
     * @param Value $value
     * @param Value $other_value
     * @return Value
     * @psalm-pure
     */
    private static function union(array $value, array $other_value): array
    {
        return [
            'objects' => array_replace($value['objects'], $other_value['objects']),
            'vars' => array_replace($value['vars'], $other_value['vars']),
        ];
    }

    /**
     * @return list<Node>
     */
    private static function getSubNodes(Node $node): array
    {
        $sub_nodes = [];

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $sub_node */
            $sub_node = $node->$name;

            /** @var mixed $item */
            foreach (is_array($sub_node) ? $sub_node : [$sub_node] as $item) {
                if ($item instanceof Node) {
                    $sub_nodes[] = $item;
                }
            }
        }

        return $sub_nodes;
    }

    /**
     * Only scalars and arrays of them: not even a closure or an iterator, which may hold an object
     *
     * @psalm-pure
     */
    public static function holdsNoObject(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray) {
                if (!self::holdsNoObject($atomic_type->type_params[1])) {
                    return false;
                }
            } elseif ($atomic_type instanceof TKeyedArray) {
                if (!self::holdsNoObject($atomic_type->getGenericValueType())) {
                    return false;
                }
            } elseif (!$atomic_type instanceof Scalar
                && !$atomic_type instanceof TNull
                && !$atomic_type instanceof TVoid
                && !$atomic_type instanceof TNever
            ) {
                return false;
            }
        }

        return true;
    }
}
